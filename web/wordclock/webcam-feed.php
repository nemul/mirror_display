<?php
/**
 * Live-Cams für den Spiegel (Pin 3, doppelt tippen).
 *
 * Der Pi holt das aktuelle Panorama jeder Kamera höchstens alle REFRESH_S Sekunden,
 * verkleinert es (falls PHP-GD vorhanden) und legt es in cache/webcam/ ab.
 * Der Browser lädt nur noch die lokale, kleine Datei – kein Hotlinking, kein 66-MP-Bild im Chromium.
 *
 *   webcam-feed.php            → {"cams":[{"id","name","img","w","h","fetched","stale","error"}]}
 *   webcam-feed.php?debug=1    → alle Quellen durchprobieren und Status/Grösse je URL zeigen (nur localhost)
 *   webcam-feed.php?refresh=1  → Cache ignorieren
 *
 * Weitere Kamera: Eintrag in CAMS ergänzen. Die Bildquellen werden der Reihe nach probiert;
 * genommen wird das erste Bild mit mindestens MIN_WIDTH px Breite, sonst das grösste gefundene.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
date_default_timezone_set('Europe/Zurich');

const CACHE_DIR  = __DIR__ . '/cache/webcam';
const CACHE_URL  = 'cache/webcam';
const REFRESH_S  = 600;        // Roundshot liefert alle 10 min ein neues Panorama
const RETRY_S    = 120;        // nach einem Fehler frühestens so lange warten
const MIN_WIDTH  = 3000;       // darunter ist der Schwenk zu unscharf
const TARGET_H   = 900;        // Zielhöhe nach dem Verkleinern (Pixel)
const MAX_PIXELS = 40000000;   // grössere Bilder nicht dekodieren (Speicher Pi 4 / 2 GB)
const UA = 'Mozilla/5.0 (X11; Linux aarch64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36 MirrorWebcam/1.0';

/*
 * 'roundshot' = Subdomains auf roundshot.com, in dieser Reihenfolge probiert.
 * Die Kamera-ID wird aus og:image (/cams/<id>) der Seite gelesen und 7 Tage gemerkt;
 * 'camid' überspringt die Suche. Kamera 1 = oben, Kamera 2 = darunter.
 */
const CAMS = [
    [
        'id'        => 'uetliberg',
        'name'      => 'Uetliberg · Uto Kulm',
        'roundshot' => ['uetliberg'],
        'camid'     => 78,
    ],
    [
        'id'        => 'scuol',
        'name'      => 'Scuol · Engadin',
        'roundshot' => ['belvedere'],      // Hotel Belvédère Scuol, Blick auf Dorf und Piz Lischana
        'camid'     => 123,
    ],
];

if (!is_dir(CACHE_DIR)) @mkdir(CACHE_DIR, 0775, true);

$isLocal = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
$debug   = isset($_GET['debug']) && $isLocal;
$force   = isset($_GET['refresh']) || $debug;

function http_get($url, $accept = 'image/avif,image/webp,image/jpeg,image/*;q=0.8') {
    $ctx = stream_context_create(['http' => [
        'timeout' => 30, 'follow_location' => 1, 'max_redirects' => 5, 'ignore_errors' => true,
        'header' => "User-Agent: " . UA . "\r\nAccept: $accept\r\nReferer: " . ($GLOBALS['referer'] ?? 'https://www.roundshot.com/') . "\r\n",
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    $status = 0; $type = '';
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('~^HTTP/\S+\s+(\d+)~', $h, $m)) $status = (int)$m[1];   // letzter Status nach Redirects
        elseif (stripos($h, 'Content-Type:') === 0) $type = strtolower(trim(substr($h, 13)));
    }
    return [$body === false ? '' : $body, $status, $type];
}

/** Bild auf TARGET_H verkleinern und als JPEG speichern; ohne GD unverändert speichern. */
function store_image($bin, $w, $h, $file) {
    if (function_exists('imagecreatefromstring') && $h > TARGET_H && $w * $h <= MAX_PIXELS) {
        @ini_set('memory_limit', '512M');
        $src = @imagecreatefromstring($bin);
        if ($src) {
            $nh = TARGET_H; $nw = (int)round($w * $nh / $h);
            $dst = imagecreatetruecolor($nw, $nh);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagedestroy($src);
            $ok = imagejpeg($dst, $file . '.tmp', 82);
            imagedestroy($dst);
            if ($ok) { rename($file . '.tmp', $file); return [$nw, $nh]; }
        }
    }
    file_put_contents($file . '.tmp', $bin);
    rename($file . '.tmp', $file);
    return [$w, $h];
}

/** Roundshot-Kamera-ID ermitteln: [subdomain, id] oder null. */
function discover_cam($cam, &$log) {
    $file = CACHE_DIR . '/' . $cam['id'] . '.camid';
    if (!empty($cam['camid'])) return [$cam['roundshot'][0], (int)$cam['camid']];
    if (is_file($file) && time() - filemtime($file) < 7 * 86400) {
        $c = json_decode(file_get_contents($file), true);
        if ($c) return [$c['sub'], (int)$c['camid']];
    }
    foreach ($cam['roundshot'] as $sub) {
        [$html, $status] = http_get("https://$sub.roundshot.com/", 'text/html');
        $found = preg_match('~/cams/(\d+)~', $html, $m) ? (int)$m[1] : 0;
        $log[] = ['discover' => "$sub.roundshot.com", 'status' => $status, 'camid' => $found];
        if ($status < 400 && $found) {
            file_put_contents($file, json_encode(['sub' => $sub, 'camid' => $found]));
            return [$sub, $found];
        }
    }
    return null;
}

function cam_sources($sub, $id) {
    return [
        "https://backend.roundshot.com/cams/$id/half",
        "https://backend.roundshot.com/cams/$id/default",
        "https://$sub.roundshot.com/cams/$id",
        "https://backend.roundshot.com/cams/$id/quarter",
        "https://backend.roundshot.com/cams/$id/thumbnail",
    ];
}

function refresh_cam($cam, $debug, &$log) {
    $best = null;
    $found = discover_cam($cam, $log);
    if (!$found) return null;
    [$sub, $camid] = $found;
    $GLOBALS['referer'] = "https://$sub.roundshot.com/";
    foreach (cam_sources($sub, $camid) as $url) {
        [$bin, $status, $type] = http_get($url);
        $info = strlen($bin) > 1000 ? @getimagesizefromstring($bin) : false;
        $entry = ['url' => $url, 'status' => $status, 'type' => $type, 'bytes' => strlen($bin),
                  'w' => $info[0] ?? 0, 'h' => $info[1] ?? 0];
        $log[] = $entry;
        if (!$info || $status >= 400) continue;
        if ($info[0] * $info[1] > MAX_PIXELS && !function_exists('imagecreatefromstring')) continue;
        if ($info[0] * $info[1] > MAX_PIXELS) continue;       // zu gross zum Dekodieren → kleinere Quelle nehmen
        if (!$best || $info[0] > $best[1]) $best = [$bin, $info[0], $info[1], $url];
        if ($info[0] >= MIN_WIDTH && !$debug) break;
    }
    if (!$best) return null;
    $file = CACHE_DIR . '/' . $cam['id'] . '.jpg';
    [$w, $h] = store_image($best[0], $best[1], $best[2], $file);
    $meta = ['w' => $w, 'h' => $h, 'fetched' => time(), 'source' => $best[3], 'link' => "https://$sub.roundshot.com/"];
    file_put_contents(CACHE_DIR . '/' . $cam['id'] . '.json', json_encode($meta));
    return $meta;
}

$out = ['cams' => []];
foreach (CAMS as $cam) {
    $metaFile = CACHE_DIR . '/' . $cam['id'] . '.json';
    $errFile  = CACHE_DIR . '/' . $cam['id'] . '.err';
    $meta = is_file($metaFile) ? json_decode(file_get_contents($metaFile), true) : null;
    $age  = $meta ? time() - $meta['fetched'] : PHP_INT_MAX;
    $recentErr = is_file($errFile) && time() - filemtime($errFile) < RETRY_S;
    $error = null; $log = [];

    if ($force || ($age >= REFRESH_S && !$recentErr)) {
        // Nur ein Prozess pro Kamera lädt nach; andere liefern solange den alten Stand
        $lock = fopen(CACHE_DIR . '/' . $cam['id'] . '.lock', 'c');
        if ($lock && flock($lock, LOCK_EX | LOCK_NB)) {
            $new = refresh_cam($cam, $debug, $log);
            if ($new) { $meta = $new; @unlink($errFile); }
            else { $error = 'Kamera momentan nicht erreichbar'; touch($errFile); }
            flock($lock, LOCK_UN);
        }
        if ($lock) fclose($lock);
    }

    $item = ['id' => $cam['id'], 'name' => $cam['name']];
    if ($meta) {
        $item += [
            'img' => CACHE_URL . '/' . $cam['id'] . '.jpg?v=' . $meta['fetched'],
            'w' => $meta['w'], 'h' => $meta['h'],
            'fetched' => date('c', $meta['fetched']),
            'stale' => time() - $meta['fetched'] > 3 * REFRESH_S,
        ];
    }
    if ($error) $item['error'] = $error;
    if ($debug) { $item['tried'] = $log; $item['gd'] = function_exists('imagecreatefromstring'); }
    $out['cams'][] = $item;
}

echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | ($debug ? JSON_PRETTY_PRINT : 0));
