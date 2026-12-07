#!/bin/sh
# Turn the Pylontech CAN battery emulator on or off.
#   sudo can-test on [BITRATE] [ORDER]   can0 out of listen-only, emulator enabled
#                         BITRATE: 500000 (Pylontech standard, default), or e.g. 250000 / 125000 for testing
#                         ORDER: send order for testing, e.g. 359,351,355,356,35C,35E
#   Unplug and replug the adapter's USB before "on" to clear any frame stuck from an earlier test.
#   sudo can-test off     emulator disabled and can0 back to listen-only (transmits nothing)
#   can-test status       what the emulator is doing
# A USB reconnect always brings can0 back in listen-only (udev rule), which stops transmission by itself.
set -eu
CFG=/etc/solar-logger/config.json
STATUS=/var/lib/solar-logger/can-bms.json
setcfg() {   # $1 = true/false, $2 = optional send order: set "can_bms" on the (first active) ME3000SP
  python3 - "$CFG" "$1" "${2:-}" <<'PY'
import json, os, sys
path, on, order = sys.argv[1], sys.argv[2] == "true", sys.argv[3]
cfg = json.load(open(path, encoding="utf-8"))
devs = [d for d in cfg["devices"] if d.get("driver") == "me3000" and not d.get("retired")]
if not devs: sys.exit("no ME3000SP in the config")
d = devs[0]; d["can_bms"] = {**d.get("can_bms", {}), "enabled": on}
if on:
    d["can_bms"]["order"] = order          # "" = the normal order
    if order: print("send order:", order)
st = os.stat(path); tmp = path + ".tmp"
with open(tmp, "w", encoding="utf-8") as f: json.dump(cfg, f, indent=2, ensure_ascii=False)
os.chown(tmp, st.st_uid, st.st_gid); os.chmod(tmp, st.st_mode & 0o777); os.replace(tmp, path)
print(f"{d['id']}: CAN battery emulator {'enabled' if on else 'disabled'}")
PY
}
canmode() {  # $1 = on/off for listen-only
  ip link set can0 down
  if [ "$1" = off ]; then
    # transmitting: one-shot (an unacknowledged frame is dropped, not retried for ever and blocking the queue;
    # the emulator re-sends every frame each second anyway). Fall back if the adapter firmware lacks it.
    ip link set can0 type can bitrate "$BITRATE" listen-only off one-shot on 2>/dev/null       && echo "can0: transmit enabled (one-shot)"       || { ip link set can0 type can bitrate "$BITRATE" listen-only off; echo "can0: transmit enabled (one-shot not supported)"; }
  else
    ip link set can0 type can bitrate 500000 listen-only on one-shot off 2>/dev/null       || ip link set can0 type can bitrate 500000 listen-only on
  fi
  ip link set can0 up
}
BITRATE=500000
ORDER=""
CMD="${1:-status}"; [ $# -gt 0 ] && shift
for a in "$@"; do
  case "$a" in
    *[!0-9]*|"") ORDER="$a" ;;
    *) [ "$a" -ge 10000 ] && [ "$a" -le 1000000 ] && BITRATE="$a" || { echo "bitrate $a? (e.g. 500000, 250000, 125000)"; exit 2; } ;;
  esac
done
case "$CMD" in
  on)  [ "$(id -u)" -eq 0 ] || { echo "run with sudo"; exit 1; }
       ip link show can0 >/dev/null 2>&1 || { echo "can0 not present: plug the adapter in"; exit 1; }
       setcfg false >/dev/null
       canmode off; echo "can0: $BITRATE bit/s"; setcfg true "$ORDER"; sleep 4; cat "$STATUS"; echo ;;
  off) [ "$(id -u)" -eq 0 ] || { echo "run with sudo"; exit 1; }
       setcfg false
       ip link show can0 >/dev/null 2>&1 && canmode on
       echo "can0 listen-only again"; sleep 2; cat "$STATUS" 2>/dev/null; echo ;;
  status) cat "$STATUS" 2>/dev/null || echo "no status yet"; echo
       ip -details link show can0 2>/dev/null | grep -E "state|LISTEN" || echo "can0 not present" ;;
  *) echo "usage: can-test on [BITRATE] [ORDER] | off | status"; exit 2 ;;
esac
