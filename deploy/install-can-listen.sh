#!/bin/sh
# Install the can0 listen-only auto bring-up rule and bring can0 up now. Run: sudo sh install-can-listen.sh
set -eu
[ "$(id -u)" -eq 0 ] || { echo "run with sudo"; exit 1; }
cd "$(dirname "$0")"
install -m 644 80-can0-listen.rules /etc/udev/rules.d/80-can0-listen.rules
udevadm control --reload-rules
if ip link show can0 >/dev/null 2>&1; then
  ip link set can0 down
  ip link set can0 type can bitrate 500000 listen-only on
  ip link set can0 up
fi
ip -details link show can0 | grep -E "state|LISTEN" || echo "can0 not present (plug the adapter in)"
echo "Installed: can0 comes up listen-only at 500 kbit/s whenever the adapter connects."
