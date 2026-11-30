<?php
/**
 * Long-Polling für den Wrapper: antwortet sofort, sobald sich der Modus in status.json
 * von ?mode=... unterscheidet, spätestens nach WAIT_S Sekunden mit dem aktuellen Stand.
 * Ersetzt das sekündliche Abfragen von status.json: Reaktion ~50 ms statt bis zu 1 s,
 * und nur noch ~3 statt 60 Requests pro Minute.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
const STATUS = __DIR__ . '/status.json';
const WAIT_S = 20;
const STEP_US = 50000;

$known = isset($_GET['mode']) ? (string)$_GET['mode'] : '';
ignore_user_abort(false);
set_time_limit(WAIT_S + 10);

function read_mode() {
    // status.json wird nicht atomar geschrieben – bei halbem Inhalt kurz erneut lesen
    for ($i = 0; $i < 3; $i++) {
        $raw = @file_get_contents(STATUS);
        $data = $raw ? json_decode($raw, true) : null;
        if (is_array($data) && isset($data['mode'])) return (string)$data['mode'];
        usleep(10000);
    }
    return null;
}

$deadline = microtime(true) + WAIT_S;
do {
    $mode = read_mode();
    if ($mode !== null && $mode !== $known) break;
    if (connection_aborted()) exit;
    usleep(STEP_US);
} while (microtime(true) < $deadline);

echo json_encode(['mode' => $mode ?? ($known ?: 'dashboard')]);
