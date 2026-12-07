#!/bin/sh
# Install Pi control's "full-battery mode" (poller.py) and its switch on the battery page (battery.php).
# The mode stays off until ticked on Admin > Battery. Run from the staging folder: sudo sh install-fulldc.sh
set -eu
[ "$(id -u)" -eq 0 ] || { echo "run with sudo"; exit 1; }
cd "$(dirname "$0")"
stamp=$(date +%Y%m%d-%H%M)
cp -p /opt/solar-logger/collector/poller.py "/opt/solar-logger/collector/poller.py.bak-$stamp"
cp -p /var/www/html/admin/battery.php "/var/www/html/admin/battery.php.bak-$stamp"
install -m 755 poller.py /opt/solar-logger/collector/poller.py
install -m 644 canbms.py /opt/solar-logger/collector/canbms.py
install -m 644 battery.php /var/www/html/admin/battery.php
systemctl restart solar-poller
sleep 3
systemctl is-active solar-poller
echo "Installed. Backups: *.bak-$stamp. Tick 'When the battery is full, run the house from it' on Admin > Battery and Save."
