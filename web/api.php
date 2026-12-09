<?php
// Read-only JSON/CSV API over the solar logger SQLite database.
//   api.php?action=site                                   site totals + all devices with status
//   api.php?action=device&id=ID                           one device: info, fields, latest values
//   api.php?action=day&date=YYYY-MM-DD[&device=ID]        readings for a local day
//   api.php?action=daily&days=30[&device=ID]              per-day energy
//   api.php?action=monthly[&device=ID]                    per-month energy, all history
//   api.php?action=events&device=ID[&limit=100]           fault/event log
//   api.php?action=csv&from=YYYY-MM-DD&to=YYYY-MM-DD[&device=ID]
//   api.php?action=savings                                value of generation using configured tariffs
//   api.php?action=usage                                  household use per day: from solar, battery, grid; costs
//   api.php?action=green                                  site power now/today/lifetime as CO2, trees, km, home-days

require __DIR__ . '/inc/common.php';
const STALE_SECONDS = 600;
const DAYLIGHT_MARGIN = 1800;   // devices may still report up to 30 min outside sunrise/sunset
// Batteries store energy rather than generate it: keep them out of site generation charts and savings.
const NOT_BATTERY = "device NOT IN (SELECT id FROM devices WHERE type = 'battery')";

function site_info() {
    $cfg = load_config();
    $site = $cfg['site'] ?? [];
    $now = time();
    $info = ['name' => $site['name'] ?? 'Solar', 'daylight' => true, 'sunrise' => null, 'sunset' => null];
    if (isset($site['lat'], $site['lon'])) {
        $sun = date_sun_info($now, $site['lat'], $site['lon']);
        $info['sunrise'] = $sun['sunrise'];
        $info['sunset'] = $sun['sunset'];
        $info['daylight'] = $now >= $sun['sunrise'] - DAYLIGHT_MARGIN && $now <= $sun['sunset'] + DAYLIGHT_MARGIN;
    }
    return $info;
}

// retired | online | night | no_data | unreachable | error | never
function device_state($status, $daylight, $now) {
    if (!empty($status['retired'])) return 'retired';
    if (!$status || !$status['last_poll']) return 'never';
    $fresh = $status['last_ok'] && ($now - $status['last_ok']) <= STALE_SECONDS;
    if ($status['status'] === 'ok' && $fresh) return 'online';
    // Solar inverters sleep at night; a battery inverter that stops answering is a real problem at any hour.
    if (!$daylight && ($status['type'] ?? '') !== 'battery' && in_array($status['status'], ['ok', 'no_data', 'unreachable'])) return 'night';
    return $status['status'] === 'ok' ? 'no_data' : $status['status'];
}

function devices_with_latest($db, $site, $id = null) {
    $now = time();
    $sql = 'SELECT d.*, s.last_poll, s.last_ok, s.status, s.detail FROM devices d
            LEFT JOIN device_status s ON s.device = d.id WHERE ' . ($id === null ? 'd.enabled = 1' : 'd.id = :id') .
           ' ORDER BY d.sort, d.name';
    $stmt = $db->prepare($sql);
    if ($id !== null) $stmt->bindValue(':id', $id);
    $devices = rows($stmt);
    $latest = $db->prepare('SELECT ts, power_w, energy_today_kwh, energy_total_kwh, data FROM readings
                            WHERE device = :d ORDER BY ts DESC LIMIT 1');
    $first = $db->prepare('SELECT MIN(ts) FROM readings WHERE device = :d');
    // The battery's history is saved every few minutes, but its newest values are kept from every poll.
    $live = $db->prepare('SELECT ts, live FROM device_snapshot WHERE device = :d');
    $cfg = load_config();
    $devCfg = array_column($cfg['devices'] ?? [], null, 'id');
    foreach ($devices as &$d) {
        // Battery inverters: which BMS is their battery (null = none) and whether their CT is fitted.
        if ($d['driver'] === 'me3000') {
            $c = $devCfg[$d['id']] ?? [];
            $d['bms'] = $c ? linked_bms_id($cfg, $c) : null;
            $d['has_ct'] = (bool)($c['has_ct'] ?? true);
        }
        $d['fields'] = json_decode($d['fields'], true);
        $d['retired'] = (bool)$d['retired'];
        $latest->bindValue(':d', $d['id']);
        $r = rows($latest)[0] ?? null;
        $latest->reset();
        $first->bindValue(':d', $d['id']);
        $d['first_ts'] = $first->execute()->fetchArray(SQLITE3_NUM)[0];
        $first->reset();
        if ($r) $r['data'] = json_decode($r['data'], true);
        if ($d['type'] === 'battery') {
            $live->bindValue(':d', $d['id']);
            $snap = rows($live)[0] ?? null;
            $live->reset();
            if ($snap && (!$r || $snap['ts'] > $r['ts'])) {
                $r = ['ts' => $snap['ts'], 'power_w' => null, 'energy_today_kwh' => null,
                      'energy_total_kwh' => null, 'data' => json_decode($snap['live'], true)];
            }
        } elseif ($d['type'] === 'charger') {
            // DC charger: history every few minutes, newest power from every poll; today's kWh from the history.
            $live->bindValue(':d', $d['id']);
            $snap = rows($live)[0] ?? null;
            $live->reset();
            if ($snap && $r && $snap['ts'] > $r['ts']) {
                $data = json_decode($snap['live'], true);
                $r = ['ts' => $snap['ts'], 'power_w' => $data['pac'] ?? $r['power_w'],
                      'energy_today_kwh' => $r['energy_today_kwh'], 'energy_total_kwh' => null, 'data' => $data];
            }
        }
        $d['latest'] = $r;
        $d['state'] = device_state($d, $site['daylight'], $now);
        // Today's energy only counts if the latest reading is from today.
        $d['energy_today_kwh'] = ($r && date('Y-m-d', $r['ts']) === date('Y-m-d')) ? $r['energy_today_kwh'] : 0;
        $d['power_w'] = $d['state'] === 'online' && $r ? $r['power_w'] : null;
    }
    return $devices;
}

$action = $_GET['action'] ?? 'site';

// Browser-side error reports (from common.js) go to Apache's error log.
if ($action === 'clientlog') {
    $r = json_decode(substr((string)file_get_contents('php://input'), 0, 2000), true) ?: [];
    $clean = fn($s) => preg_replace('/[^\x20-\x7E]/', '?', substr((string)$s, 0, 500));
    error_log(sprintf('solar-client %s [%s] %s | %s | %s', $_SERVER['REMOTE_ADDR'] ?? '?', $clean($r['kind'] ?? ''),
                      $clean($r['msg'] ?? ''), $clean($r['page'] ?? ''), $clean($r['ua'] ?? '')));
    http_response_code(204);
    exit;
}

try {
    $db = db();
} catch (Exception $e) {
    http_response_code(503);
    json_out(['error' => 'database unavailable']);
    exit;
}

switch ($action) {
case 'site':
    $site = site_info();
    $devices = devices_with_latest($db, $site);
    $totals = ['power_w' => 0, 'energy_today_kwh' => 0, 'energy_total_kwh' => 0, 'rated_w' => 0,
               'online' => 0, 'count' => 0, 'retired' => 0];
    foreach ($devices as $d) {
        // Retired equipment counts toward site lifetime energy only.
        $totals['energy_total_kwh'] += $d['latest']['energy_total_kwh'] ?? 0;
        if ($d['retired']) { $totals['retired']++; continue; }
        $totals['count']++;
        if ($d['state'] === 'online') $totals['online']++;
        if ($d['type'] === 'battery') continue;  // not generation
        $totals['power_w'] += $d['power_w'] ?? 0;
        $totals['energy_today_kwh'] += $d['energy_today_kwh'] ?? 0;
        $totals['rated_w'] += $d['rated_w'] ?? 0;
    }
    json_out(['now' => time(), 'site' => $site, 'totals' => $totals, 'devices' => $devices]);
    break;

case 'device':
    $site = site_info();
    $devices = devices_with_latest($db, $site, $_GET['id'] ?? '');
    if (!$devices) { http_response_code(404); json_out(['error' => 'unknown device']); break; }
    json_out(['now' => time(), 'site' => $site, 'device' => $devices[0]]);
    break;

case 'day':
    [$from, $to] = local_day_bounds($_GET['date'] ?? date('Y-m-d'));
    $sql = 'SELECT device, ts, power_w, energy_today_kwh' . (isset($_GET['device']) ? ', data' : '') .
           ' FROM readings WHERE ts >= :f AND ts < :t' . (isset($_GET['device']) ? ' AND device = :d' : ' AND ' . NOT_BATTERY) . ' ORDER BY ts';
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':f', $from, SQLITE3_INTEGER);
    $stmt->bindValue(':t', $to, SQLITE3_INTEGER);
    if (isset($_GET['device'])) $stmt->bindValue(':d', $_GET['device']);
    $out = rows($stmt);
    foreach ($out as &$r) if (isset($r['data'])) $r['data'] = json_decode($r['data'], true);
    json_out(['from' => $from, 'to' => $to, 'rows' => $out]);
    break;

case 'daily':
    $days = max(1, min(3660, (int)($_GET['days'] ?? 30)));
    [$from] = local_day_bounds(date('Y-m-d', strtotime('-' . ($days - 1) . ' days')));
    $sql = "SELECT device, date(ts, 'unixepoch', 'localtime') AS day, MAX(energy_today_kwh) AS energy_kwh,
                   MAX(power_w) AS peak_w
            FROM readings WHERE ts >= :f" . (isset($_GET['device']) ? ' AND device = :d' : ' AND ' . NOT_BATTERY) .
           ' GROUP BY device, day ORDER BY day';
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':f', $from, SQLITE3_INTEGER);
    if (isset($_GET['device'])) $stmt->bindValue(':d', $_GET['device']);
    json_out(['rows' => rows($stmt)]);
    break;

case 'monthly':
    // Past months never change, but summing them means scanning every reading (about 2 s on a Pi 3). So the whole
    // answer is reused for MONTHLY_TTL seconds, and when it is rebuilt, finished months come from a second cache
    // that is only redone when the number of readings before this month changes (history imported or cleared in
    // Admin); just the current month is summed again.
    $answer = dirname(DB_PATH) . '/cache-monthly-answer-' . md5($_GET['device'] ?? '(site)') . '.json';
    if (is_readable($answer) && time() - filemtime($answer) < 300) {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        readfile($answer);
        break;
    }
    $where = isset($_GET['device']) ? 'device = :d' : NOT_BATTERY;
    $monthly = function ($range) use ($db, $where) {
        $stmt = $db->prepare("SELECT device, substr(day, 1, 7) AS month, SUM(e) AS energy_kwh, COUNT(*) AS days FROM (
              SELECT device, date(ts, 'unixepoch', 'localtime') AS day, MAX(energy_today_kwh) AS e
              FROM readings WHERE $where AND $range
              GROUP BY device, day)
            GROUP BY device, month ORDER BY month");
        if (isset($_GET['device'])) $stmt->bindValue(':d', $_GET['device']);
        $stmt->bindValue(':ms', MONTH_START, SQLITE3_INTEGER);
        return rows($stmt);
    };
    define('MONTH_START', strtotime(date('Y-m-01 00:00:00')));
    $fp = $db->prepare("SELECT COUNT(*) FROM readings WHERE $where AND ts < :ms");
    if (isset($_GET['device'])) $fp->bindValue(':d', $_GET['device']);
    $fp->bindValue(':ms', MONTH_START, SQLITE3_INTEGER);
    $count = (int)$fp->execute()->fetchArray(SQLITE3_NUM)[0];
    $file = dirname(DB_PATH) . '/cache-monthly-' . md5($_GET['device'] ?? '(site)') . '.json';
    $cache = is_readable($file) ? json_decode((string)file_get_contents($file), true) : null;
    if (!is_array($cache) || ($cache['month_start'] ?? 0) !== MONTH_START || ($cache['count'] ?? -1) !== $count) {
        $cache = ['month_start' => MONTH_START, 'count' => $count, 'rows' => $monthly('ts < :ms')];
        @file_put_contents($file . '.tmp', json_encode($cache)) && @rename($file . '.tmp', $file);
    }
    $out = ['rows' => array_merge($cache['rows'], $monthly('ts >= :ms'))];
    @file_put_contents($answer . '.tmp', json_encode($out)) && @rename($answer . '.tmp', $answer);
    json_out($out);
    break;

case 'events':
    $limit = max(1, min(2000, (int)($_GET['limit'] ?? 100)));
    $stmt = $db->prepare('SELECT ts, code, source FROM events WHERE device = :d ORDER BY ts DESC LIMIT :n');
    $stmt->bindValue(':d', $_GET['device'] ?? '');
    $stmt->bindValue(':n', $limit, SQLITE3_INTEGER);
    $recent = rows($stmt);
    $stmt = $db->prepare("SELECT CASE WHEN code LIKE 'Calictime%' THEN 'Calictime' ELSE code END AS code,
                                 COUNT(*) AS n, MAX(ts) AS last_ts
                          FROM events WHERE device = :d GROUP BY 1 ORDER BY n DESC");
    $stmt->bindValue(':d', $_GET['device'] ?? '');
    json_out(['recent' => $recent, 'counts' => rows($stmt)]);
    break;

case 'savings':
    $cfg = load_config();
    $periods = tariff_periods($cfg);
    $devCfg = [];
    foreach ($cfg['devices'] ?? [] as $d) $devCfg[$d['id']] = $d;
    $names = [];
    foreach (rows($db->prepare('SELECT id, name, retired FROM devices ORDER BY sort')) as $d) $names[$d['id']] = $d;

    $daily = rows($db->prepare("SELECT device, date(ts, 'unixepoch', 'localtime') AS day, MAX(energy_today_kwh) AS kwh
                                FROM readings WHERE " . NOT_BATTERY . " GROUP BY device, day ORDER BY day"));
    $today = date('Y-m-d'); $month = date('Y-m'); $year = date('Y');
    $since365 = date('Y-m-d', strtotime('-365 days'));
    $tot = ['today' => 0, 'month' => 0, 'year' => 0, 'all' => 0, 'last365' => 0,
            'kwh_today' => 0, 'kwh_month' => 0, 'kwh_year' => 0, 'kwh_all' => 0];
    $monthly = []; $yearly = []; $perDevice = [];
    foreach ($daily as $r) {
        $kwh = (float)$r['kwh'];
        $val = $kwh * rate_for_day($periods, $r['day']);
        $m = substr($r['day'], 0, 7); $y = substr($r['day'], 0, 4);
        $key = $r['device'] . '|' . $m;
        $monthly[$key] ??= ['device' => $r['device'], 'month' => $m, 'kwh' => 0, 'value' => 0];
        $monthly[$key]['kwh'] += $kwh; $monthly[$key]['value'] += $val;
        $yearly[$y] ??= ['year' => $y, 'kwh' => 0, 'value' => 0];
        $yearly[$y]['kwh'] += $kwh; $yearly[$y]['value'] += $val;
        $perDevice[$r['device']] ??= ['kwh' => 0, 'value' => 0, 'last365' => 0];
        $perDevice[$r['device']]['kwh'] += $kwh; $perDevice[$r['device']]['value'] += $val;
        $tot['all'] += $val; $tot['kwh_all'] += $kwh;
        if ($r['day'] === $today) { $tot['today'] += $val; $tot['kwh_today'] += $kwh; }
        if ($m === $month) { $tot['month'] += $val; $tot['kwh_month'] += $kwh; }
        if ($y === $year) { $tot['year'] += $val; $tot['kwh_year'] += $kwh; }
        if ($r['day'] > $since365) { $tot['last365'] += $val; $perDevice[$r['device']]['last365'] += $val; }
    }

    // Payback: install cost vs value generated, per device and for active equipment overall.
    $devices = []; $cost = 0; $recovered = 0;
    foreach ($names as $id => $d) {
        $c = (float)($devCfg[$id]['install_cost'] ?? 0);
        $p = $perDevice[$id] ?? ['kwh' => 0, 'value' => 0, 'last365' => 0];
        $devices[] = ['id' => $id, 'name' => $d['name'], 'retired' => (bool)$d['retired'], 'kwh' => $p['kwh'],
                      'value' => $p['value'], 'install_cost' => $c ?: null,
                      'install_date' => $devCfg[$id]['install_date'] ?? null,
                      'payback_pct' => $c ? min(100, $p['value'] / $c * 100) : null];
        if ($c && !$d['retired']) { $cost += $c; $recovered += $p['value']; }
    }
    // Remaining time is estimated from the whole site's last 365 days (new equipment has little history).
    $remaining = max(0, $cost - $recovered);
    $payback = ['cost' => $cost, 'recovered' => $recovered, 'annual_estimate' => $tot['last365'],
                'years_remaining' => $cost && $tot['last365'] > 0 ? $remaining / $tot['last365'] : null];

    json_out(['currency' => $cfg['tariffs']['currency'] ?? 'NZD', 'symbol' => $cfg['tariffs']['symbol'] ?? '$',
              'periods' => $periods, 'current_rate' => rate_for_day($periods, $today),
              'totals' => $tot, 'monthly' => array_values($monthly), 'yearly' => array_values($yearly),
              'devices' => $devices, 'payback' => $payback]);
    break;

case 'usage':
    // Household use from the battery inverter whose CT is on the grid cable (ME3000SP daily counters).
    // House use = what the house drew; it came from the grid (import), the battery (discharge) or solar directly.
    $cfg = load_config();
    $periods = tariff_periods($cfg);
    $src = null;
    foreach ($cfg['devices'] ?? [] as $d)
        if (($d['driver'] ?? '') === 'me3000' && ($d['enabled'] ?? true) && !($d['retired'] ?? false) && ($d['has_ct'] ?? true)) { $src = $d; break; }
    if (!$src) { json_out(['available' => false]); break; }
    $st = $db->prepare("SELECT date(ts, 'unixepoch', 'localtime') AS day,
            MAX(json_extract(data, '$.load_today')) AS used, MAX(json_extract(data, '$.bought_today')) AS imported,
            MAX(json_extract(data, '$.sold_today')) AS exported, MAX(json_extract(data, '$.charge_today')) AS charged,
            MAX(json_extract(data, '$.discharge_today')) AS discharged, MAX(json_extract(data, '$.gen_today')) AS solar_ac
        FROM readings WHERE device = :d GROUP BY day HAVING used IS NOT NULL ORDER BY day");
    $st->bindValue(':d', $src['id']);
    $rate = function ($day, $key) use ($periods) {
        if (!$periods) return 0.0;
        $use = $periods[0];
        foreach ($periods as $p) { if ($p['from'] <= $day) $use = $p; else break; }
        return (float)($use[$key] ?? 0);
    };
    // The battery counters are DC-side: what left the battery, which is more than reached the house (conversion
    // losses, the inverter's own standby use). So split house use on the AC side instead: solar used directly is
    // the solar CT's generation less what was exported and what went into charging (DC charge / efficiency);
    // the battery supplied whatever house use is left after grid and solar.
    $chargeEff = 0.94;   // ME3000SP datasheet: charge efficiency 94.1 %
    $days = [];
    foreach (rows($st) as $r) {
        $used = (float)$r['used']; $grid = (float)$r['imported'];
        if ($r['solar_ac'] !== null) {
            $solar = (float)$r['solar_ac'] - (float)$r['exported'] - (float)$r['charged'] / $chargeEff;
            $solar = min(max(0, $solar), max(0, $used - $grid));
            // The battery can't have delivered more than left it; on a partial day (logging started mid-day)
            // the counters don't line up, so cap it and count the rest as solar.
            $batt = min(max(0, $used - $grid - $solar), (float)$r['discharged']);
            $solar = max(0, $used - $grid - $batt);
        } else {   // no solar CT reading: fall back to the DC discharge counter
            $batt = min((float)$r['discharged'], max(0, $used - $grid));
            $solar = max(0, $used - $grid - $batt);
        }
        $imp = $rate($r['day'], 'import_rate'); $exp = $rate($r['day'], 'export_rate');
        $days[] = [
            'day' => $r['day'], 'used' => round($used, 2), 'grid' => round($grid, 2), 'battery' => round($batt, 2),
            'solar' => round($solar, 2),
            'battery_dc_out' => round((float)$r['discharged'], 2),   // the raw counter, for the table / checks
            'exported' => round((float)$r['exported'], 2), 'charged' => round((float)$r['charged'], 2),
            'grid_cost' => round($grid * $imp, 2), 'export_credit' => round((float)$r['exported'] * $exp, 2),
            'without_system' => round($used * $imp, 2),         // the same use bought entirely from the grid
        ];
    }
    json_out(['available' => true, 'source' => $src['name'] ?? $src['id'], 'since' => $days[0]['day'] ?? null,
              'symbol' => $cfg['tariffs']['symbol'] ?? '$', 'days' => $days]);
    break;

case 'green':
    // Whole-site generation as environmental impact (no per-device detail).
    $site = site_info();
    $devices = devices_with_latest($db, $site);
    $g = green_settings(load_config());
    $now_w = 0; $online = 0; $active = 0; $today = 0; $lifetime = 0; $first = null; $last = null;
    foreach ($devices as $d) {
        if ($d['type'] === 'battery') continue;  // a healthy battery must not make a dead solar logger look "online"
        $lifetime += $d['latest']['energy_total_kwh'] ?? 0;
        if ($d['first_ts'] && (!$first || $d['first_ts'] < $first)) $first = $d['first_ts'];
        if ($d['retired']) continue;
        $active++;
        $now_w += $d['power_w'] ?? 0;
        $today += $d['energy_today_kwh'] ?? 0;
        if ($d['state'] === 'online') $online++;
        if ($d['latest'] && (!$last || $d['latest']['ts'] > $last)) $last = $d['latest']['ts'];
    }
    $lifetime += $g['lifetime_adjust_kwh'];
    // online: live figure; night: sun is down; stale: no fresh readings in daylight (not the same as 0 kW)
    $state = $online ? 'online' : (!$site['daylight'] ? 'night' : 'stale');
    $impact = function ($kwh) use ($g) {
        $co2 = $kwh * $g['co2_kg_per_kwh'];
        return ['kwh' => $kwh, 'co2_kg' => $co2,
                'trees' => $g['tree_kg_per_year'] > 0 ? $co2 / $g['tree_kg_per_year'] : null,
                'car_km' => $g['car_kg_per_km'] > 0 ? $co2 / $g['car_kg_per_km'] : null,
                'home_days' => $g['home_kwh_per_day'] > 0 ? $kwh / $g['home_kwh_per_day'] : null];
    };
    $since = $g['install_date'] ?: ($first ? date('Y-m-d', $first) : null);
    json_out(['now' => time(), 'name' => $site['name'], 'daylight' => $site['daylight'],
              'sunrise' => $site['sunrise'], 'sunset' => $site['sunset'],
              'state' => $state, 'now_kw' => $state === 'online' ? $now_w / 1000 : null, 'last_reading' => $last,
              'today' => $impact($today), 'lifetime' => $impact($lifetime),
              'system' => ['panels' => $g['panels'], 'panel_w' => $g['panel_w'], 'arrays' => $g['arrays'],
                           'kwp' => $g['kwp'], 'since' => $since],
              'settings' => $g]);
    break;

case 'csv':
    [$from] = local_day_bounds($_GET['from'] ?? date('Y-m-d'));
    [, $to] = local_day_bounds($_GET['to'] ?? date('Y-m-d'));
    $sql = 'SELECT device, ts, power_w, energy_today_kwh, energy_total_kwh, data FROM readings
            WHERE ts >= :f AND ts < :t' . (isset($_GET['device']) ? ' AND device = :d' : '') . ' ORDER BY ts';
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':f', $from, SQLITE3_INTEGER);
    $stmt->bindValue(':t', $to, SQLITE3_INTEGER);
    if (isset($_GET['device'])) $stmt->bindValue(':d', $_GET['device']);
    $all = rows($stmt);
    $keys = [];
    foreach ($all as &$r) { $r['data'] = json_decode($r['data'], true) ?: []; $keys += array_flip(array_keys($r['data'])); }
    $keys = array_keys($keys);
    $name = 'solar-' . ($_GET['device'] ?? 'site') . '-' . date('Ymd', $from) . '-' . date('Ymd', $to - 1) . '.csv';
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $name) . '"');
    $out = fopen('php://output', 'w');
    fputcsv($out, array_merge(['local_time', 'device', 'ts', 'power_w', 'energy_today_kwh', 'energy_total_kwh'], $keys));
    foreach ($all as $r) {
        $line = [date('Y-m-d H:i:s', $r['ts']), $r['device'], $r['ts'], $r['power_w'], $r['energy_today_kwh'], $r['energy_total_kwh']];
        foreach ($keys as $k) $line[] = $r['data'][$k] ?? '';
        fputcsv($out, $line);
    }
    break;

default:
    http_response_code(400);
    json_out(['error' => 'unknown action']);
}
