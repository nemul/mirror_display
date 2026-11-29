<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const FEED_URL = 'https://www.srf.ch/news/bnf/rss/19032223';
$cacheFile = sys_get_temp_dir() . '/magic-mirror-srf-news.json';
$cacheTtl = 300;

if (is_file($cacheFile) && (time() - filemtime($cacheFile) < $cacheTtl)) {
    readfile($cacheFile);
    exit;
}

$context = stream_context_create([
    'http' => [
        'timeout' => 15,
        'user_agent' => 'MagicMirrorNews/1.0',
        'header' => "Accept: application/rss+xml, application/xml, text/xml\r\n",
    ],
]);
$xmlText = @file_get_contents(FEED_URL, false, $context);
if ($xmlText === false) {
    http_response_code(502);
    echo json_encode(['error' => 'SRF-News-Feed momentan nicht erreichbar'], JSON_UNESCAPED_UNICODE);
    exit;
}

function xml_value($xml, $name) {
    $tag = preg_quote($name, '~');
    $pattern = '~<(?:[A-Za-z0-9_.-]+:)?' . $tag . '\b[^>]*>(.*?)</(?:[A-Za-z0-9_.-]+:)?' . $tag . '\s*>~is';
    if (!preg_match($pattern, $xml, $match)) {
        return '';
    }
    $value = trim($match[1]);
    if (preg_match('~^<!\[CDATA\[(.*)\]\]>$~is', $value, $cdata)) {
        return $cdata[1];
    }
    return html_entity_decode($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

if (!preg_match_all('~<(?:[A-Za-z0-9_.-]+:)?item\b[^>]*>(.*?)</(?:[A-Za-z0-9_.-]+:)?item\s*>~is', $xmlText, $matches)) {
    preg_match_all('~<(?:[A-Za-z0-9_.-]+:)?entry\b[^>]*>(.*?)</(?:[A-Za-z0-9_.-]+:)?entry\s*>~is', $xmlText, $matches);
}

$items = [];
foreach ($matches[1] ?? [] as $entry) {
    $title = trim(xml_value($entry, 'title'));
    if ($title === '') {
        continue;
    }

    $description = xml_value($entry, 'description');
    $encodedDescription = xml_value($entry, 'encoded');
    if (strlen($encodedDescription) > strlen($description)) {
        $description = $encodedDescription;
    }
    if ($description === '') {
        $description = xml_value($entry, 'summary');
    }
    $description = html_entity_decode($description, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    $image = '';
    if (preg_match('~<img\b[^>]*\bsrc="([^"]+)"~i', $description, $imageMatch)) {
        $image = $imageMatch[1];
    } elseif (preg_match("~<img\\b[^>]*\\bsrc='([^']+)'~i", $description, $imageMatch)) {
        $image = $imageMatch[1];
    }
    if ($image === '' && preg_match('~<(?:[A-Za-z0-9_.-]+:)?(?:content|thumbnail)\b[^>]*\burl="([^"]+)"~i', $entry, $imageMatch)) {
        $image = $imageMatch[1];
    }

    $summary = trim(preg_replace('/\s+/', ' ', strip_tags($description)));
    $link = trim(xml_value($entry, 'link'));
    if ($link === '' && preg_match('~<(?:[A-Za-z0-9_.-]+:)?link\b[^>]*\bhref="([^"]+)"~i', $entry, $linkMatch)) {
        $link = html_entity_decode($linkMatch[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    $published = xml_value($entry, 'pubDate');
    if ($published === '') {
        $published = xml_value($entry, 'published');
    }
    if ($published === '') {
        $published = xml_value($entry, 'updated');
    }
    $timestamp = $published !== '' ? strtotime($published) : false;

    $items[] = [
        'title' => $title,
        'summary' => $summary,
        'image' => $image,
        'link' => $link,
        'published' => $timestamp !== false ? gmdate(DATE_ATOM, $timestamp) : '',
    ];
    if (count($items) >= 30) {
        break;
    }
}

if (!$items) {
    http_response_code(502);
    echo json_encode(['error' => 'Im SRF-Feed wurden keine Meldungen gefunden'], JSON_UNESCAPED_UNICODE);
    exit;
}

$json = json_encode(['items' => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ($json === false) {
    http_response_code(500);
    echo json_encode(['error' => 'News konnten nicht ausgegeben werden'], JSON_UNESCAPED_UNICODE);
    exit;
}
@file_put_contents($cacheFile, $json, LOCK_EX);
echo $json;
?>
