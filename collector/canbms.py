"""Pylontech-protocol CAN battery emulator: lets an inverter that only accepts a "PYLON" battery (the SOFAR ME3000SP)
see the real battery, using the JBD BMS's RS485 readings.

The Pylontech low-voltage protocol is battery-speaks-first at 500 kbit/s, standard 11-bit IDs, little-endian:
  0x351  charge voltage limit (0.1 V), charge current limit (0.1 A), discharge current limit (0.1 A),
         discharge voltage limit (0.1 V)
  0x355  state of charge (%), state of health (%)
  0x356  pack voltage (0.01 V), current (0.1 A, + = charging), temperature (0.1 degC)
  0x359  protection flags (2 bytes), alarm flags (2 bytes), module count, "PN"
  0x35C  request flags: bit 7 charge enable, bit 6 discharge enable
  0x35E  manufacturer name "PYLON"
The inverter answers with 0x305 (keep-alive) once it hears the battery.

Safety rules:
  * Nothing is sent unless the device's "can_bms" setting has "enabled": true.
  * Nothing is sent when the BMS reading is older than max_age_s (default 30 s): the inverter then stops hearing a
    battery and falls back to its BMS-communication fault (battery idle), instead of acting on stale values.
  * Charge current goes to 0 (and charge-enable is cleared) when the BMS has its charge FET off, reports a charge-side
    protection, the highest cell reaches cell_high_v, or the battery is too cold/hot to charge; it tapers above
    cell_taper_v. Discharge goes to 0 likewise (discharge FET off, discharge protection, lowest cell at cell_low_v, too
    hot). The BMS's own protection still acts independently in hardware.
"""
import json
import logging
import os
import socket
import struct
import threading
import time

log = logging.getLogger(__name__)

DEFAULTS = {
    "iface": "can0",
    "charge_v": 56.0,        # charge voltage limit: full for this 16-cell LiFePO4 pack (BMS alarms at 56.2 V)
    "discharge_v": 50.0,     # discharge voltage limit (same as the inverter's DEFAULT "Min. discharge")
    "charge_a": 50.0,        # max charge current
    "discharge_a": 50.0,     # max discharge current (the old DC breaker trips at about 64 A)
    "max_age_s": 30,         # stop sending when the BMS reading is older than this
    "cell_taper_v": 3.50,    # highest cell at/above this: charge current tapers to taper_a
    "taper_a": 5.0,
    "cell_high_v": 3.55,     # highest cell at/above this: no charging
    "cell_low_v": 2.90,      # lowest cell at/below this: no discharging
    "charge_min_temp": 2.0,  # LiFePO4: no charging below this (degC)
    "max_temp": 50.0,        # no charging or discharging at/above this (degC)
    "period_s": 1.0,
    "gap_ms": 50,            # pause between frames: some inverter CAN controllers drop frames sent back-to-back
}

FRAME_IDS = (0x351, 0x355, 0x356, 0x359, 0x35C, 0x35E)
INVERTER_KEEPALIVE = 0x305


def options(cfg_value):
    """The device's "can_bms" setting merged over the defaults (numbers only for the numeric keys)."""
    o = dict(DEFAULTS)
    for k, v in (cfg_value or {}).items():
        if k in DEFAULTS and k != "iface":
            o[k] = float(v)
        elif k in ("iface", "enabled"):
            o[k] = v
        elif k == "order" and v:   # send order for testing, e.g. "359,351,355,356,35C,35E" (unknown IDs ignored)
            try:
                o["order"] = [int(x, 16) for x in str(v).replace(" ", "").split(",") if x]
            except ValueError:
                pass
    return o


def ordered(frames, order):
    """frames re-sorted by the configured order; frames not named keep their place after the named ones."""
    if not order:
        return frames
    rank = {i: n for n, i in enumerate(order)}
    return sorted(frames, key=lambda f: rank.get(f[0], len(order)))


def _has(faults, *words):
    return any(w in faults for w in words)


def build_frames(bms, o):
    """(frames, summary) for one BMS reading. frames = [(can_id, bytes)]. Raises ValueError if a needed value is
    missing, so that nothing is sent rather than a guess."""
    need = ("soc", "batt_v", "batt_a", "cell_min_v", "cell_max_v", "temp_min", "temp_max", "charge_fet", "discharge_fet")
    missing = [k for k in need if bms.get(k) is None]
    if missing:
        raise ValueError("BMS reading lacks " + ", ".join(missing))
    faults = "" if bms.get("faults", "None") == "None" else str(bms["faults"])
    cmax, cmin = float(bms["cell_max_v"]), float(bms["cell_min_v"])
    tmin, tmax = float(bms["temp_min"]), float(bms["temp_max"])

    why_c = []
    charge_a = o["charge_a"]
    if bms["charge_fet"] != "Yes":
        why_c.append("BMS charge switch off")
    if _has(faults, "cell over-voltage", "pack over-voltage", "charge over-current", "charge over-temperature",
            "charge under-temperature", "short circuit", "front-end chip error", "MOSFETs locked"):
        why_c.append("BMS protection: " + faults)
    if cmax >= o["cell_high_v"]:
        why_c.append(f"highest cell {cmax:.3f} V")
    if tmin < o["charge_min_temp"]:
        why_c.append(f"too cold to charge ({tmin:g} degC)")
    if tmax >= o["max_temp"]:
        why_c.append(f"too hot ({tmax:g} degC)")
    if why_c:
        charge_a = 0.0
    elif cmax >= o["cell_taper_v"]:
        charge_a = min(charge_a, o["taper_a"])

    why_d = []
    discharge_a = o["discharge_a"]
    if bms["discharge_fet"] != "Yes":
        why_d.append("BMS discharge switch off")
    if _has(faults, "cell under-voltage", "pack under-voltage", "discharge over-current", "discharge over-temperature",
            "discharge under-temperature", "short circuit", "front-end chip error", "MOSFETs locked"):
        why_d.append("BMS protection: " + faults)
    if cmin <= o["cell_low_v"]:
        why_d.append(f"lowest cell {cmin:.3f} V")
    if tmax >= o["max_temp"]:
        why_d.append(f"too hot ({tmax:g} degC)")
    if why_d:
        discharge_a = 0.0

    # 0x359 protection (bytes 0-1) and alarm (bytes 2-3) flags, Pylontech bit layout
    p0 = (2 if _has(faults, "cell over-voltage", "pack over-voltage") else 0) \
        | (4 if _has(faults, "cell under-voltage", "pack under-voltage") else 0) \
        | (8 if _has(faults, "over-temperature") else 0) \
        | (16 if _has(faults, "under-temperature") else 0) \
        | (128 if _has(faults, "discharge over-current", "short circuit") else 0)
    p1 = (1 if _has(faults, "charge over-current") else 0) | (8 if _has(faults, "front-end chip error", "MOSFETs locked") else 0)
    a0 = (2 if cmax >= o["cell_taper_v"] else 0) | (4 if cmin <= o["cell_low_v"] + 0.1 else 0) \
        | (8 if tmax >= o["max_temp"] - 5 else 0) | (16 if tmin < o["charge_min_temp"] else 0)
    req = (0x80 if charge_a > 0 else 0) | (0x40 if discharge_a > 0 else 0)
    soc = max(0, min(100, int(round(float(bms["soc"])))))

    frames = [
        (0x351, struct.pack("<HhhH", round(o["charge_v"] * 10), round(charge_a * 10), round(discharge_a * 10),
                            round(o["discharge_v"] * 10))),
        (0x355, struct.pack("<HH", soc, 100)),
        (0x356, struct.pack("<hhh", round(float(bms["batt_v"]) * 100), round(float(bms["batt_a"]) * 10), round(tmax * 10))),
        # 8 bytes: protection, alarm, module count, then zeros (layout used by emulators confirmed on the ME3000SP;
        # a 7-byte "...PN" variant is never acknowledged by it)
        (0x359, bytes([p0, p1, a0, 0, 1, 0, 0, 0])),
        (0x35C, bytes([req, 0])),
        (0x35E, b"PYLON   "),
    ]
    # pad every frame to 8 bytes: the Pylontech spec allows shorter ones, but some inverter firmware only accepts DLC 8
    frames = [(i, d.ljust(8, b"\0")) for i, d in frames]
    summary = {"soc": soc, "charge_a": charge_a, "discharge_a": discharge_a, "charge_v": o["charge_v"],
               "no_charge": "; ".join(why_c), "no_discharge": "; ".join(why_d)}
    return frames, summary


def pack_frame(can_id, data):
    """Linux SocketCAN struct can_frame."""
    return struct.pack("=IB3x8s", can_id, len(data), data.ljust(8, b"\0"))


class CanBmsEmulator(threading.Thread):
    """Sends the Pylontech frames once a second while enabled and the BMS reading is fresh.

    get_opts() -> options dict (with "enabled") or None; get_bms() -> (ts, reading) or None. Both are called from this
    thread and must only read. Status is kept in self.status and written to status_path for the web pages."""

    def __init__(self, get_opts, get_bms, status_path=None, sock_factory=None, clock=time.time, sleep=time.sleep):
        super().__init__(name="can-bms", daemon=True)
        self.get_opts, self.get_bms, self.status_path = get_opts, get_bms, status_path
        self.sock_factory = sock_factory or self._open
        self.clock, self.sleep = clock, sleep
        self.sock = None
        self.iface = None
        self.stop_flag = False
        self.status = {"state": "off", "detail": "", "since": None, "last_sent": None, "frames_sent": 0,
                       "inverter_seen": None, "other_ids": {}, "summary": None}
        self._written = 0

    @staticmethod
    def _open(iface):
        s = socket.socket(socket.AF_CAN, socket.SOCK_RAW, socket.CAN_RAW)
        s.bind((iface,))
        s.setblocking(False)
        return s

    def _close(self):
        if self.sock:
            try:
                self.sock.close()
            except OSError:
                pass
        self.sock = None

    def _set(self, state, detail=""):
        if state != self.status["state"] or detail != self.status["detail"]:
            log.info("CAN battery emulator: %s%s", state, f" ({detail})" if detail else "")
            self.status.update(state=state, detail=detail, since=int(self.clock()))
            self._write(force=True)

    def _write(self, force=False):
        now = self.clock()
        if not self.status_path or (not force and now - self._written < 5):
            return
        self._written = now
        try:
            tmp = self.status_path + ".tmp"
            with open(tmp, "w", encoding="utf-8") as f:
                json.dump({**self.status, "updated": int(now)}, f)
            os.replace(tmp, self.status_path)
        except OSError as e:
            log.warning("CAN battery emulator: cannot write status: %s", e)

    def _drain(self, now):
        """Read what the inverter sends (non-blocking)."""
        while self.sock:
            try:
                raw = self.sock.recv(16)
            except (BlockingIOError, InterruptedError):
                return
            except OSError:
                return
            if len(raw) < 16:
                return
            can_id = struct.unpack("=I", raw[:4])[0] & 0x1FFFFFFF
            if can_id == INVERTER_KEEPALIVE:
                if not self.status["inverter_seen"]:
                    log.info("CAN battery emulator: inverter is answering (0x305)")
                self.status["inverter_seen"] = int(now)
            elif can_id not in FRAME_IDS:
                k = f"{can_id:#05x}"
                self.status["other_ids"][k] = int(now)

    def tick(self):
        """One cycle: returns seconds to wait before the next."""
        now = self.clock()
        o = self.get_opts()
        if not o or not o.get("enabled"):
            self._close()
            self._set("off")
            return 1.0
        if self.sock is None or self.iface != o["iface"]:
            self._close()
            try:
                self.sock = self.sock_factory(o["iface"])
                self.iface = o["iface"]
            except OSError as e:
                self._set("no interface", f"{o['iface']}: {e.strerror or e}")
                return 5.0
        self._drain(now)
        got = self.get_bms()
        if not got:
            self._set("waiting", "no BMS reading yet")
            return 1.0
        ts, bms = got
        age = now - ts
        if age > o["max_age_s"]:
            self._set("stopped", f"BMS reading is {age:.0f} s old (limit {o['max_age_s']:.0f} s)")
            self._write()
            return 1.0
        try:
            frames, summary = build_frames(bms, o)
        except (ValueError, TypeError) as e:
            self._set("stopped", str(e))
            return 1.0
        try:
            for k, (can_id, data) in enumerate(ordered(frames, o.get("order"))):
                if k and o["gap_ms"] > 0:
                    self.sleep(o["gap_ms"] / 1000)
                self.sock.send(pack_frame(can_id, data))
        except OSError as e:
            # e.g. the interface is down, in listen-only mode, or the adapter was unplugged
            self._close()
            self._set("send failed", f"{o['iface']}: {e.strerror or e}")
            return 5.0
        self.status["last_sent"] = int(now)
        self.status["frames_sent"] += len(frames)
        self.status["summary"] = summary
        seen = self.status["inverter_seen"]
        self._set("sending", "inverter answering" if seen and now - seen < 10 else "no answer from the inverter yet")
        self._write()
        return o["period_s"]

    def run(self):
        while not self.stop_flag:
            try:
                wait = self.tick()
            except Exception:
                log.exception("CAN battery emulator: unexpected error")
                self._close()
                wait = 5.0
            self.sleep(wait)
