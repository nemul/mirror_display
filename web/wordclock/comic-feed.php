<?php
/**
 * Comic des Tages für den Spiegel.
 *
 * Quelle 1: The Far Side "Daily Dose" (https://www.thefarside.com/) – Seite einmal pro Tag
 *           auslesen, Bilder lokal zwischenspeichern (kein Hotlinking, läuft auch offline weiter).
 * Quelle 2 (Ausweich): xkcd über die offizielle JSON-Schnittstelle – ein zufälliger,
 *           pro Tag fester Comic aus dem Archiv, bevorzugt hochformatig.
 *
 * Ausgabe: {"source":"farside|xkcd","date":"YYYY-MM-DD","stale":bool,"items":[{"img","w","h","caption"}]}
 * Cache:   cache/comic/ (muss für www-data schreibbar sein, siehe deploy.sh)
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

date_default_timezone_set('Europe/Zurich');
const CACHE_DIR = __DIR__ . '/cache/comic';
const CACHE_URL = 'cache/comic';
const KEEP_DAYS = 7;
const UA = 'Mozilla/5.0 (X11; Linux aarch64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36 MirrorComic/1.0';

$today = date('Y-m-d');
$index = CACHE_DIR . "/$today.json";
$force = isset($_GET['refresh']);

if (!is_dir(CACHE_DIR)) @mkdir(CACHE_DIR, 0775, true);

if (!$force && is_file($index)) { readfile($index); exit; }

function http_get($url, $accept = '*/*') {
    $ctx = stream_context_create(['http' => [
        'timeout' => 20, 'follow_location' => 1, 'max_redirects' => 5,
        'header' => "User-Agent: " . UA . "\r\nAccept: $accept\r\nAccept-Language: de-CH,de;q=0.9,en;q=0.8\r\n",
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    $type = '';
    foreach ($http_response_header ?? [] as $h) {
        if (stripos($h, 'Content-Type:') === 0) $type = strtolower(trim(substr($h, 13)));
    }
    return [$body, $type];
}

function save_image($url, $name) {
    [$data, $type] = http_get($url, 'image/*');
    if ($data === false || strlen($data) < 500) return null;
    $ext = 'jpg';
    if (strpos($type, 'png') !== false) $ext = 'png';
    elseif (strpos($type, 'gif') !== false) $ext = 'gif';
    elseif (strpos($type, 'webp') !== false) $ext = 'webp';
    $file = "$name.$ext";
    if (@file_put_contents(CACHE_DIR . "/$file", $data) === false) return null;
    return CACHE_URL . "/$file";
}

function clean_text($html) {
    $t = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('/\s+/u', ' ', $t));
}

function fetch_farside($today) {
    [$html] = http_get('https://www.thefarside.com/', 'text/html');
    if (!$html) return null;
    // Nur den "Daily Dose"-Bereich auswerten
    $start = strpos($html, 'js-daily-dose');
    if ($start === false) return null;
    $section = substr($html, $start);
    $end = strpos($section, 'Comic Collections');
    if ($end !== false) $section = substr($section, 0, $end);

    $items = [];
    $chunks = preg_split('/class="card tfs-comic\b/', $section);
    array_shift($chunks);
    foreach ($chunks as $i => $chunk) {
        if (!preg_match('/data-src="(https:\/\/[^"]+)"/', $chunk, $m)) continue;
        $w = preg_match('/data-width="(\d+)"/', $chunk, $mw) ? (int)$mw[1] : 0;
        $h = preg_match('/data-height="(\d+)"/', $chunk, $mh) ? (int)$mh[1] : 0;
        $cap = preg_match('/<figcaption[^>]*>(.*?)<\/figcaption>/s', $chunk, $mc) ? clean_text($mc[1]) : '';
        $img = save_image(html_entity_decode($m[1]), "farside-$today-$i");
        if (!$img) continue;
        $items[] = ['img' => $img, 'w' => $w, 'h' => $h, 'caption' => $cap];
        if (count($items) >= 6) break;
    }
    return $items ? ['source' => 'farside', 'credit' => 'The Far Side® by Gary Larson', 'items' => $items] : null;
}

function fetch_xkcd($today) {
    [$json] = http_get('https://xkcd.com/info.0.json', 'application/json');
    $latest = $json ? json_decode($json, true) : null;
    if (!$latest || empty($latest['num'])) return null;
    // Pro Tag reproduzierbar zufällig; bis zu 8 Versuche für ein hochformatiges Bild
    mt_srand(crc32($today));
    $fallback = null;
    for ($try = 0; $try < 8; $try++) {
        $num = mt_rand(1, (int)$latest['num']);
        if ($num === 404) continue;
        [$cj] = http_get("https://xkcd.com/$num/info.0.json", 'application/json');
        $c = $cj ? json_decode($cj, true) : null;
        if (!$c || empty($c['img'])) continue;
        $img = save_image($c['img'], "xkcd-$today-$try");
        if (!$img) continue;
        $size = @getimagesize(__DIR__ . '/' . $img) ?: [0, 0];
        $item = ['img' => $img, 'w' => $size[0], 'h' => $size[1],
                 'caption' => trim(($c['safe_title'] ?? '') . ' – ' . ($c['alt'] ?? ''), ' –'), 'num' => $num];
        if ($size[1] >= $size[0] * 0.9) return ['source' => 'xkcd', 'credit' => 'xkcd.com (CC BY-NC 2.5)', 'items' => [$item]];
        $fallback = $fallback ?: $item;
    }
    return $fallback ? ['source' => 'xkcd', 'credit' => 'xkcd.com (CC BY-NC 2.5)', 'items' => [$fallback]] : null;
}

function cleanup() {
    foreach (glob(CACHE_DIR . '/*') as $f) {
        if (is_file($f) && filemtime($f) < time() - KEEP_DAYS * 86400) @unlink($f);
    }
}

$result = fetch_farside($today) ?: fetch_xkcd($today);

if ($result) {
    $result = ['date' => $today, 'stale' => false] + $result;
    $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    @file_put_contents($index, $json, LOCK_EX);
    cleanup();
    echo $json;
    exit;
}

// Alles fehlgeschlagen: letzten Stand aus dem Cache zeigen
$old = glob(CACHE_DIR . '/????-??-??.json');
if ($old) {
    rsort($old);
    $data = json_decode(file_get_contents($old[0]), true);
    $data['stale'] = true;
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

http_response_code(502);
echo json_encode(['error' => 'Kein Comic verfügbar'], JSON_UNESCAPED_UNICODE);
