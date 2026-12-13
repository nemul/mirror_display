# mirror_display

Smart-Mirror auf einem **Raspberry Pi 4 (2 GB)** (läuft auf dem DAKboard-OS-Image, ohne DAKboard-Dienst) mit hochkant montiertem Display und
kapazitiver Touch-Steuerung über einen **Adafruit MPR121** (I2C).

Chromium läuft im Kiosk-Modus und lädt die lokale Wrapper-Seite `index.html`. Diese pollt
jede Sekunde `status.json` und blendet das passende iframe ein. Den Modus schreibt der
Python-Touch-Service.

```
MPR121 ──I2C──► toggle_hdmi.py ──schreibt──► status.json ◄──pollt (1 s)── index.html (Chromium Kiosk)
                     │                                                        │
                     └── xrandr / xset (HDMI ein/aus)                         └── iframes: dashboard, departures,
                                                                                   news, wordclock, countdown, radar, comic
```

## Pin-Belegung

| Pin | Funktion |
|-----|----------|
| 0 | HDMI-2 ein/aus (xrandr + DPMS) |
| 1 | Dashboard (`dashboard.html`) · **doppelt tippen:** Entsorgungskalender 8049 Höngg (`entsorgung.html`) |
| 2 | Verbindungen nach Milchbuck ab Segantinistrasse und Winzerstrasse (`departures.html`) · **doppelt tippen:** Winzerstrasse → Zürich HB, Echtzeit (`tram-hb.html`) |
| 3 | News (`news.html`, SRF-RSS) · **doppelt tippen:** Live-Cams Uetliberg + Scuol (`webcams.html`) |
| 4 | Wortuhr · **doppelt tippen:** Comic des Tages (`comic.html`) |
| 5 | Countdown bis Neujahr (`countdown.html`) · **doppelt tippen:** Niederschlagsradar (`radar.html`) |

Die Belegung steht in `PAGES` in `toggle_hdmi.py`. Pins mit `'double'` warten 0,35 s auf einen
zweiten Tipp, alle anderen schalten sofort. Nach jedem Umschalten werden Touches 1,5 s lang
ignoriert, um Störspitzen beim Bildschirmwechsel abzufangen.

Neue Seite hinzufügen: HTML nach `web/wordclock/`, ein iframe plus Eintrag in der Namensliste in
`index.html`, Zeile in `PAGES`.

## Struktur

```
mpr121-toggle/   Touch-Service (Python), requirements.txt
systemd/         mpr121-toggle.service
startup/         browser.sh (Chromium-Kiosk, von DAKOS aufgerufen)
web/wordclock/   Wrapper + Seiten (→ /var/www/html/wordclock/), vendor/leaflet/
deploy.sh        Repo-Stand auf den Pi ausrollen
```

### Seiten

- **index.html** ist der Wrapper. Er wartet per Long-Polling (`status-wait.php`) auf Änderungen in `status.json` und schaltet die iframes um. Externe Seiten (`data-src`) lädt er erst beim Anzeigen und entlädt sie nach 10 min wieder; zurzeit sind alle Seiten lokal.
- **dashboard.html** zeigt Uhr, Wetter (Open-Meteo), Kalender (`calendar-feed.php`) sowie USD/EUR/CHF und BTC. Unter dem Kalender steht ein ausführlicher Wetterbericht: ein aus den Stundenwerten erzeugter Text (Tagesabschnitte, Niederschlag mit Spitze, Temperaturverlauf, Wind/Böen, bei Schnee Neuschnee und Nullgradgrenze), Kennzahlen (gefühlt, Sonnenaufgang, Sonnenstunden, UV, Niederschlagssumme, Böen) und ein 12-Stunden-Verlauf mit Temperaturkurve und Niederschlagsbalken. Ab 19 Uhr beschreibt der Bericht den nächsten Tag.
- **news.html** und **news-feed.php** liefern die SRF-News per RSS, serverseitig 5 min gecacht.
- **calendar-feed.php** liest die private Google-iCal-URL aus `/etc/magic-mirror/google-calendar-url`. Die URL liegt bewusst **nicht** im Repo.
- **countdown.html** ist ein animierter Countdown bis Neujahr mit Funkeln und Feuerwerk. In den letzten 10 s läuft ein grosser Sekunden-Countdown, danach folgt 24 h lang „Prosit Neujahr“, anschliessend startet er automatisch fürs nächste Jahr. Testen mit `countdown.html?test=15`.
- **radar.html** zeigt das Niederschlagsradar Schweiz im Stil klassischer Schweizer Radarkarten: graugrünes Relief, Seen, Landesgrenzen, Städte, Legende in mm/h und eine Zeitleiste. Die Daten kommen von RainViewer (letzte ~2 h). Die Kacheln werden im Browser über die RainViewer-Farbtabelle in mm/h zurückgerechnet und neu eingefärbt. Die Zeitleiste kann bereits Prognose-Frames darstellen. Leaflet, Grenzen und Seen liegen lokal unter `vendor/`. Die Seite lädt nur, solange sie sichtbar ist, und bleibt unter RainViewers Limit von 100 Requests/min.
- **comic.html** und **comic-feed.php** zeigen den Comic des Tages aus The Far Side „Daily Dose“, als Ausweich-Quelle einen hochformatigen xkcd. Die Seite wird einmal täglich ausgelesen, die Bilder liegen lokal in `cache/comic/` (7 Tage). Bis zu 2 Cartoons stehen untereinander, bei mehr wird alle 40 s weitergeblättert. Die Strichzeichnungen werden für den Spiegel invertiert, `?invert=0` zeigt die Originale.
- **departures.html** und **milchbuck-feed.php** zeigen je die nächsten 4 Verbindungen nach Zürich, Milchbuck ab Segantinistrasse und ab Winzerstrasse: Abfahrt, Ankunft, Umstiege, Linien, Verspätungen, Ausfälle und Störungsmeldungen. Grundlage ist der OJP-2.0-TripRequest; Verbindungen, die mit einem Fussweg zu einer anderen Haltestelle beginnen, werden ausgeblendet, ein Fussweg am Schluss wird in die Ankunft eingerechnet. Rückfall ohne Schlüssel: transport.opendata.ch `/connections`. Diagnose: `curl -s 'http://localhost/wordclock/milchbuck-feed.php?nocache=1'`, rohes OJP-XML mit `?raw=1&from=seg` bzw. `from=win` (nur von localhost).
- **ojp-lib.php** enthält die gemeinsamen OJP-/HTTP-Helfer der Fahrplan-Feeds.
- **tram-hb.html** und **tram-hb-feed.php** zeigen die Abfahrten ab Zürich, Winzerstrasse, nur Kurse Richtung Hauptbahnhof (Kurs hält danach an einer HB-Haltestelle). Alles läuft lokal auf dem Pi. Quelle ist OJP 2.0 von opentransportdata.swiss mit Echtzeit, Ausfällen, „hält nicht am HB“ und Störungsmeldungen. Der API-Schlüssel liegt in `/etc/magic-mirror/ojp-api-key`. Benötigt `php-xml` (installiert `deploy.sh` bei Bedarf und startet den Webserver neu). Ohne Schlüssel oder bei OJP-Fehlern fällt das Skript auf transport.opendata.ch zurück (Fahrplan + Verspätungen, **keine** Ausfälle). Die Seite zeigt oben an, welche Quelle aktiv ist. Serverseitig 30 s gecacht, aktualisiert nur, solange sichtbar. Diagnose: `curl -s 'http://localhost/wordclock/tram-hb-feed.php?nocache=1' | python3 -m json.tool`
- **webcams.html** und **webcam-feed.php** zeigen zwei 360°-Roundshot-Panoramen übereinander: oben Uetliberg (Uto Kulm), darunter Scuol. Jedes Panorama schwenkt endlos und ruckelfrei; darunter zeigt eine Übersicht mit Rahmen den aktuellen Ausschnitt. Der Pi lädt die Bilder höchstens alle 10 min, verkleinert sie mit PHP-GD auf 900 px Höhe und speichert sie in `cache/webcam/`, damit Chromium nie das 66-MP-Original dekodieren muss. Die Kamera-ID ermittelt der Feed aus `og:image` der Roundshot-Seite (Kandidaten-Subdomains in `CAMS`) und merkt sie sich 7 Tage. Diagnose (nur von localhost): `curl -s 'http://localhost/wordclock/webcam-feed.php?debug=1'`.
- **entsorgung.html** und **entsorgung-feed.php** zeigen die Abfuhrtermine der Stadt Zürich für PLZ 8049 (Kehricht, Karton, Papier, Bioabfall, mobiler Recyclinghof nur Standort Schule Lachenzelg – `MOBILE_STATIONS`) aus der OpenERZ-API: oben die nächste Abfuhr (Heute/Morgen hervorgehoben, heutige Abfuhr ab 12 Uhr ausgeblendet), darunter der nächste Termin je Art und die nächsten vier Wochen. Der Feed holt 120 Tage im Voraus, cached 6 h und liefert bei API-Ausfall den letzten Stand. Hat die Stadt den Kalender fürs neue Jahr noch nicht veröffentlicht, steht unten ein Hinweis. PLZ ändern: `ZIP` in `entsorgung-feed.php`. Diagnose: `curl -s http://localhost/wordclock/entsorgung-feed.php`.
- **wordclock.html** ist die Wortuhr.

## Installation / Update

```bash
git clone https://github.com/nemul/mirror_display.git ~/mirror_display
cd ~/mirror_display && ./deploy.sh
```

Google-Kalender verbinden:

```bash
sudo mkdir -p /etc/magic-mirror
echo 'https://calendar.google.com/calendar/ical/…/basic.ics' | sudo tee /etc/magic-mirror/google-calendar-url
sudo chmod 640 /etc/magic-mirror/google-calendar-url && sudo chgrp www-data /etc/magic-mirror/google-calendar-url
```

Echtzeit-Fahrplan (OJP 2.0) verbinden. Schlüssel kostenlos auf https://api-manager.opentransportdata.swiss für die API „OJP 2.0“:

```bash
sudo mkdir -p /etc/magic-mirror
echo 'DEIN_OJP_SCHLUESSEL' | sudo tee /etc/magic-mirror/ojp-api-key >/dev/null
sudo chmod 640 /etc/magic-mirror/ojp-api-key && sudo chgrp www-data /etc/magic-mirror/ojp-api-key
```

## Diagnose

```bash
systemctl status mpr121-toggle
tail -f /home/dakboard/mpr121-toggle/toggle.log
cat /var/www/html/wordclock/status.json
sudo systemctl restart dakos-browser     # nötig nach Änderungen an index.html
```

## Secrets

Keine Zugangsdaten im Repo. Die Kalender-URL und der OJP-Schlüssel kommen aus `/etc/magic-mirror/`.
`.gitignore` schliesst `.env`, Logs, Backups und den Cache aus.
