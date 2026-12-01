#!/bin/bash
# Repo-Stand auf den Pi ausrollen. Auf dem Pi im Repo-Verzeichnis ausführen.
set -euo pipefail
cd "$(dirname "$0")"

APP=/home/dakboard/mpr121-toggle
WEB=/var/www/html/wordclock

echo "→ Touch-Service"
install -m 755 mpr121-toggle/toggle_hdmi.py "$APP/toggle_hdmi.py"
install -m 644 mpr121-toggle/requirements.txt "$APP/requirements.txt"
[ -d "$APP/venv" ] || python3 -m venv "$APP/venv"
"$APP/venv/bin/pip" install -q -r "$APP/requirements.txt"

echo "→ PHP-Erweiterungen"
# tram-hb-feed.php braucht DOM/XML für die OJP-Antworten, webcam-feed.php GD zum Verkleinern der Panoramen
PKGS=""
php -r 'exit(class_exists("DOMDocument") ? 0 : 1);' || PKGS="$PKGS php-xml"
php -r 'exit(function_exists("imagecreatefromstring") ? 0 : 1);' || PKGS="$PKGS php-gd"
if [ -n "$PKGS" ]; then
  sudo apt-get update -q && sudo apt-get install -y $PKGS
  # laufenden Webserver/PHP-Dienst neu starten, damit die Erweiterung geladen wird
  for svc in lighttpd nginx php8.2-fpm apache2; do
    if systemctl is-active --quiet "$svc"; then sudo systemctl restart "$svc"; fi
  done
fi

echo "→ Webseiten"
sudo mkdir -p "$WEB"
sudo rsync -a --exclude status.json --exclude cache/ web/wordclock/ "$WEB/"
sudo mkdir -p "$WEB/cache/comic" "$WEB/cache/webcam"
sudo chown -R www-data:www-data "$WEB/cache"
sudo touch "$WEB/status.json"
sudo chown dakboard:www-data "$WEB/status.json"
sudo chmod 664 "$WEB/status.json"

echo "→ Browser-Start"
install -m 755 startup/browser.sh /home/dakboard/startup/browser.sh

echo "→ systemd"
sudo install -m 644 systemd/mpr121-toggle.service /etc/systemd/system/mpr121-toggle.service
sudo systemctl daemon-reload
sudo systemctl restart mpr121-toggle
sudo systemctl restart dakos-browser

echo "✓ Fertig"
