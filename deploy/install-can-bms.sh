#!/bin/sh
# Install the Pylontech CAN battery emulator (collector/canbms.py + poller.py). It stays OFF until can-test.sh on.
# Run from the staging folder: sudo sh install-can-bms.sh
set -eu
[ "$(id -u)" -eq 0 ] || { echo "run with sudo"; exit 1; }
cd "$(dirname "$0")"
stamp=$(date +%Y%m%d-%H%M)
cp -p /opt/solar-logger/collector/poller.py "/opt/solar-logger/collector/poller.py.bak-$stamp"
install -m 755 poller.py /opt/solar-logger/collector/poller.py
install -m 644 canbms.py /opt/solar-logger/collector/canbms.py
install -m 755 can-test.sh /usr/local/bin/can-test
systemctl restart solar-poller
sleep 3
systemctl is-active solar-poller
echo "Installed (emulator off). Backup: /opt/solar-logger/collector/poller.py.bak-$stamp"
echo "Test with: sudo can-test on   |   stop with: sudo can-test off   |   status: can-test status"
