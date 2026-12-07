#!/bin/sh
# Install the Savings page "Grid import on selected days" picker (savings.html). Run from the staging folder: sudo sh install-pick-days.sh
set -eu
[ "$(id -u)" -eq 0 ] || { echo "run with sudo"; exit 1; }
cd "$(dirname "$0")"
stamp=$(date +%Y%m%d-%H%M)
cp -p /var/www/html/savings.html "/var/www/html/savings.html.bak-$stamp"
install -m 644 savings.html /var/www/html/savings.html
echo "Installed. Backup: /var/www/html/savings.html.bak-$stamp. Refresh the Savings page."
