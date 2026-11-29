#!/usr/bin/env python3
"""
Touch-Steuerung für den Spiegel-Display (Adafruit MPR121 über I2C).

Pin-Belegung:
  0: HDMI-2 ein/aus (xrandr + DPMS, Portrait/90°)
  1: Dashboard
  2: Abfahrten (Departures)
  3: News
  4: Wortuhr  (Toggle mit DAKboard-Ansicht)
  5: Radar    (Toggle mit DAKboard-Ansicht)

Der Modus wird nach /var/www/html/wordclock/status.json geschrieben; der
Wrapper index.html pollt die Datei jede Sekunde und blendet das passende
iframe ein.

Robuste Version: Flankenerkennung statt blockierender while-Schleifen pro Pin,
plus kurze Ignorier-Phase nach jedem Display-/Screen-Wechsel (gegen elektrische
Störspitzen beim Umschalten).

Optional (aktuell keinem Pin zugeordnet): run_api_call() schaltet DAKboard-
Screens per API. Zugangsdaten kommen aus der Umgebung (DAKBOARD_API_KEY,
DAKBOARD_DEVICE_ID), z. B. über /home/dakboard/mpr121-toggle/.env.
"""
import time
import os
import json
import threading
import subprocess
import logging
import board
import busio
import adafruit_mpr121

# Logging konfigurieren
logging.basicConfig(
    filename='/home/dakboard/mpr121-toggle/toggle.log',
    level=logging.INFO,
    format='%(asctime)s %(message)s'
)

# X-Umgebungsvariablen für xrandr und xset
os.environ['DISPLAY'] = ':0'
os.environ['XAUTHORITY'] = '/home/dakboard/.Xauthority'

# I2C und MPR121 initialisieren
i2c = busio.I2C(board.SCL, board.SDA)
mpr121 = adafruit_mpr121.MPR121(i2c)

# Initialer Display-Status (True = an)
display_on = True
HDMI_NAME = 'HDMI-2'
ROTATION = 'left'

# Anzeige-Status (dakboard / wordclock / news / radar)
STATUS_FILE = '/var/www/html/wordclock/status.json'
current_mode = 'dakboard'

# Nach einem Umschalten (Screen/Wordclock/Radar/HDMI) wird die Touch-Auswertung
# für diese Zeit ausgesetzt, um Störspitzen beim Bildschirmwechsel zu ignorieren.
IGNORE_AFTER_SWITCH = 1.5  # Sekunden
ignore_until = 0.0


def run_cmd(cmd):
    """Hilfsfunktion zum Ausführen eines Kommandos mit Logging."""
    logging.info(f"Running command: {' '.join(cmd)}")
    try:
        subprocess.run(cmd, check=True)
    except subprocess.CalledProcessError as e:
        logging.error(f"Error executing: {' '.join(cmd)}; {e}")


def toggle_hdmi():
    """Schaltet das HDMI-Display ein/aus, setzt Rotation und DPMS."""
    global display_on
    if display_on:
        cmds = [
            ['xrandr', '--output', HDMI_NAME, '--off'],
            ['xset', 'dpms', 'force', 'off']
        ]
    else:
        cmds = [
            ['xrandr', '--output', HDMI_NAME, '--auto', '--rotate', ROTATION],
            ['xset', 'dpms', 'force', 'on']
        ]
    for cmd in cmds:
        run_cmd(cmd)
    display_on = not display_on
    state = 'OFF' if not display_on else 'ON'
    logging.info(f"Toggled HDMI to {state}")


def run_api_call(screen_id):
    """API-Call zu DAKboard mittels curl, läuft in eigenem Thread (non-blocking)."""
    api_key = os.environ.get('DAKBOARD_API_KEY', '')
    device_id = os.environ.get('DAKBOARD_DEVICE_ID', '')
    if not api_key or not device_id:
        logging.error("DAKBOARD_API_KEY/DAKBOARD_DEVICE_ID nicht gesetzt - API-Call übersprungen")
        return

    def worker():
        url = f"https://dakboard.com/api/2/devices/{device_id}?api_key={api_key}"
        cmd = [
            "curl", "--silent", "--location",
            "--request", "PUT",
            url,
            "--data-raw", f"screen_id={screen_id}"
        ]
        logging.info(f"Sending API call for screen {screen_id} via curl")
        try:
            result = subprocess.run(cmd, capture_output=True, text=True, check=True)
            logging.info(f"CURL Response: {result.stdout.strip()}")
        except subprocess.CalledProcessError as e:
            # Nicht {e} loggen: enthält die URL inkl. API-Key
            logging.error(f"CURL API call failed for screen {screen_id} (exit {e.returncode})")

    threading.Thread(target=worker, daemon=True).start()


def set_mode(mode):
    """mode: 'dakboard' / 'wordclock' / 'news' / 'radar' - schreibt status.json für den Wrapper."""
    try:
        with open(STATUS_FILE, 'w') as f:
            json.dump({"mode": mode}, f)
        logging.info(f"Display-Modus gesetzt: {mode}")
    except Exception as e:
        logging.error(f"Konnte status.json nicht schreiben: {e}")


def start_ignore_phase():
    """Setzt eine kurze Sperre, in der Touches ignoriert werden (gegen Störspitzen)."""
    global ignore_until
    ignore_until = time.monotonic() + IGNORE_AFTER_SWITCH
    logging.info(f"Touch-Ignorierphase gestartet ({IGNORE_AFTER_SWITCH}s)")


logging.info("Starting MPR121 xrandr & DAKboard toggle service (Portrait mode, edge-triggered)")

# Zustand der letzten Abfrage pro Pin (0-11), für Flankenerkennung
prev_touched = [False] * 12

while True:
    now = time.monotonic()

    touched_now = mpr121.touched()  # Bitmaske aller 12 Kanäle in einem I2C-Call
    touched_bits = [bool(touched_now & (1 << p)) for p in range(12)]

    if now < ignore_until:
        prev_touched = touched_bits
        time.sleep(0.05)
        continue

    for pin in range(12):
        # Nur reagieren bei steigender Flanke: vorher nicht berührt, jetzt berührt
        if touched_bits[pin] and not prev_touched[pin]:
            if pin == 0:
                logging.info("Touch detected on Pin 0")
                toggle_hdmi()
                start_ignore_phase()

            elif pin == 1:
                logging.info("Touch detected on Pin 1")
                current_mode = 'dashboard'
                set_mode(current_mode)
                start_ignore_phase()

            elif pin == 2:
                logging.info("Touch detected on Pin 2")
                current_mode = 'departures'
                set_mode(current_mode)
                start_ignore_phase()

            elif pin == 3:
                logging.info("Touch detected on Pin 3")
                current_mode = 'news'
                set_mode(current_mode)
                start_ignore_phase()

            elif pin == 4:
                logging.info("Touch detected on Pin 4 (main screen cycle)")
                # Pin 4 toggelt die Wortuhr unabhängig von der vorherigen Ansicht.
                current_mode = 'dakboard' if current_mode == 'wordclock' else 'wordclock'
                set_mode(current_mode)
                start_ignore_phase()

            elif pin == 5:
                logging.info("Touch detected on Pin 5")
                current_mode = 'radar' if current_mode != 'radar' else 'dakboard'
                set_mode(current_mode)
                start_ignore_phase()

    prev_touched = touched_bits
    time.sleep(0.05)
