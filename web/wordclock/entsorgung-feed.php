<?php
// Entsorgungskalender Stadt Zürich für eine PLZ (Standard 8049 Höngg) über die OpenERZ API.
// Liefert die Termine der nächsten ~10 Wochen als JSON. Cache 6 h; ist die API nicht
// erreichbar, wird der letzte gute Stand ausgeliefert (mit "stale": true).
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const ZIP = '8049';
const API = 'https://openerz.metaodi.ch/api/calendar.json';
const CACHE_TTL = 6 * 3600;
const DAYS_AHEAD = 120;   // weit genug, damit auch der seltene mobile Recyclinghof drin ist
// Mobiler Recyclinghof: OpenERZ liefert für 8049 mehrere Standorte (Wartau, Hardturm, Waidhalde …).
// Nur diese Standorte anzeigen (Teilstring im Stationsnamen); leer = alle.
const MOBILE_STATIONS = ['Lachenzelg'];

date_default_timezone_set('Europe/Zurich');
$cacheFile = sys_get_temp_dir() . '/magic-mirror-entsorgung-' . ZIP . '.json';
$today = date('Y-m-d');

function out($data) { echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }

$cached = is_file($cacheFile) ? json_decode((string)@file_get_contents($cacheFile), true) : null;
// Cache gilt nur am selben Tag und innerhalb der TTL (damit "start" immer heute ist)
if ($cached && ($cached['fetched_day'] ?? '') === $today && time() - filemtime($cacheFile) < CACHE_TTL) {
    out($cached);
}

$query = http_build_query([
    'zip'   => ZIP,
    'start' => $today,
    'end'   => date('Y-m-d', strtotime('+' . DAYS_AHEAD . ' days')),
    'sort'  => 'date',
    'limit' => 500,
    'lang'  => 'de',
]);
$ctx = stream_context_create(['http' => [
    'timeout' => 15,
    'user_agent' => 'MagicMirrorEntsorgung/1.0',
    'header' => "Accept: application/json\r\n",
]]);
$raw = @file_get_contents(API . '?' . $query, false, $ctx);
$json = $raw !== false ? json_decode($raw, true) : null;

if (!is_array($json) || !isset($json['result']) || !is_array($json['result'])) {
    if ($cached) {                      // alter Stand ist besser als nichts
        $cached['stale'] = true;
        out($cached);
    }
    http_response_code(502);
    out(['error' => 'Entsorgungskalender (OpenERZ) momentan nicht erreichbar']);
}

$items = [];
$seen = [];
foreach ($json['result'] as $r) {
    $date = substr((string)($r['date'] ?? ''), 0, 10);
    $type = (string)($r['waste_type'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $type === '' || $date < $today) continue;
    $station = trim((string)($r['station'] ?? ''));
    if ($type === 'mobile' && MOBILE_STATIONS) {
        $match = false;
        foreach (MOBILE_STATIONS as $m) if (stripos($station, $m) !== false) $match = true;
        if (!$match) continue;
    }
    // "8049, Höngg: Schule Lachenzelg" → "Schule Lachenzelg"
    if (strpos($station, ':') !== false) $station = trim(substr($station, strpos($station, ':') + 1));
    $key = $date . '|' . $type . '|' . $station;
    if (isset($seen[$key])) continue;
    $seen[$key] = true;
    $items[] = [
        'date' => $date,
        'type' => $type,
        'station' => $station,
        'description' => trim((string)($r['description'] ?? '')),
    ];
}
usort($items, fn($a, $b) => strcmp($a['date'] . $a['type'], $b['date'] . $b['type']));

$data = [
    'zip' => ZIP,
    'fetched_day' => $today,
    'fetched_at' => date('c'),
    'until' => $items ? end($items)['date'] : null,
    'items' => $items,
];
@file_put_contents($cacheFile, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
out($data);
