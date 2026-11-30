<?php
/**
 * Gemeinsame Helfer für die Fahrplan-Feeds (OJP 2.0 / transport.opendata.ch).
 * Wird von tram-hb-feed.php und milchbuck-feed.php eingebunden.
 */

const OJP_KEY_FILE = '/etc/magic-mirror/ojp-api-key';
const OJP_URL      = 'https://api.opentransportdata.swiss/ojp20';

function ojp_key() {
    return is_readable(OJP_KEY_FILE) ? trim((string)file_get_contents(OJP_KEY_FILE)) : '';
}

function http_request($url, $method = 'GET', $body = null, $headers = [], $timeout = 12) {
    $ctx = stream_context_create(['http' => [
        'method'        => $method,
        'timeout'       => $timeout,
        'user_agent'    => 'MirrorDisplayTransit/1.0',
        'header'        => implode("\r\n", $headers),
        'content'       => $body ?? '',
        'ignore_errors' => true,
    ]]);
    $res = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) $status = (int)$m[1];
    }
    return [$status, $res === false ? null : $res];
}

/** OJP-Anfrage (XML-Body des inneren Requests) senden, rohe XML-Antwort zurückgeben. */
function ojp_post($innerXml, $key) {
    $ts = gmdate('Y-m-d\TH:i:s\Z');
    $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<OJP xmlns="http://www.vdv.de/ojp" xmlns:siri="http://www.siri.org.uk/siri" version="2.0">
  <OJPRequest>
    <siri:ServiceRequest>
      <siri:RequestTimestamp>{$ts}</siri:RequestTimestamp>
      <siri:RequestorRef>mirror_display</siri:RequestorRef>
{$innerXml}
    </siri:ServiceRequest>
  </OJPRequest>
</OJP>
XML;
    [$status, $body] = http_request(OJP_URL, 'POST', $xml, [
        'Content-Type: application/xml; charset=utf-8',
        'Accept: application/xml',
        'Authorization: Bearer ' . $key,
    ]);
    if ($status !== 200 || $body === null) throw new RuntimeException("OJP HTTP $status");
    return $body;
}

/** "a/b/c" -> XPath mit local-name(), damit Namespaces (ojp/siri) egal sind. */
function lx($path) {
    return implode('/', array_map(function ($p) {
        if ($p === '' || $p === '.' || $p === '..' || $p[0] === '*') return $p;   // schon übersetzt
        return "*[local-name()='{$p}']";
    }, explode('/', $path)));
}
function xv(DOMXPath $xp, $path, $ctx = null) {
    $n = $xp->query(lx($path), $ctx)->item(0);
    return $n ? trim($n->textContent) : '';
}
function xbool(DOMXPath $xp, $path, $ctx) {
    return strtolower(xv($xp, $path, $ctx)) === 'true';
}
/** Deutschsprachigen Text bevorzugen (SIRI liefert oft de/fr/it/en). */
function xtext_de(DOMXPath $xp, $path, $ctx) {
    $first = '';
    foreach ($xp->query(lx($path), $ctx) as $n) {
        $lang = $n->getAttributeNS('http://www.w3.org/XML/1998/namespace', 'lang') ?: $n->getAttribute('xml:lang');
        $t = trim($n->textContent);
        if ($t === '') continue;
        if ($first === '') $first = $t;
        if ($lang === '' || stripos($lang, 'de') === 0) return $t;
    }
    return $first;
}

function ojp_xpath($xml) {
    $doc = new DOMDocument();
    if (!@$doc->loadXML($xml)) throw new RuntimeException('OJP-Antwort ist kein gültiges XML');
    return new DOMXPath($doc);
}

/** Störungsmeldungen: SituationNumber => deutscher Kurztext */
function ojp_situations(DOMXPath $xp) {
    $situations = [];
    foreach ($xp->query('//' . lx('PtSituation')) as $s) {
        $num = xv($xp, 'SituationNumber', $s);
        if ($num === '') continue;
        $summary = xtext_de($xp, './/' . lx('SummaryText'), $s) ?: xtext_de($xp, 'Summary', $s);
        $reason  = xtext_de($xp, './/' . lx('ReasonContent') . '/' . lx('ReasonText'), $s);
        $text = $summary ?: $reason;
        if ($text !== '') $situations[$num] = $text;
    }
    return $situations;
}

/** Meldungstexte zu allen SituationFullRefs unterhalb von $ctx */
function ojp_notes(DOMXPath $xp, $ctx, array $situations) {
    $notes = [];
    foreach ($xp->query('.//' . lx('SituationFullRef') . '/' . lx('SituationNumber'), $ctx) as $n) {
        $r = trim($n->textContent);
        if (isset($situations[$r])) $notes[$situations[$r]] = true;
    }
    return array_keys($notes);
}

function ojp_error(DOMXPath $xp) {
    $err = xv($xp, '//' . lx('ErrorCondition'));
    if ($err === '' || stripos($err, 'NO_RESULTS') !== false || stripos($err, 'NORESULTS') !== false) return '';
    return mb_substr($err, 0, 200);
}

function pt_mode($m) {
    $m = strtolower($m);
    return in_array($m, ['tram', 'bus', 'rail', 'metro', 'funicular', 'telecabin', 'water'], true) ? $m : ($m ?: '');
}

/** JSON ausgeben und (bei Erfolg) cachen. */
function emit_json(array $out, $cacheFile = null) {
    $json = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($cacheFile && empty($out['error'])) @file_put_contents($cacheFile, $json, LOCK_EX);
    echo $json;
}

function serve_cache($cacheFile, $ttl) {
    if (!empty($_GET['nocache'])) return false;
    if (is_file($cacheFile) && time() - filemtime($cacheFile) < $ttl) { readfile($cacheFile); return true; }
    return false;
}

/** ?raw=1 (nur von localhost): rohe OJP-Antwort zur Diagnose */
function want_raw() {
    return !empty($_GET['raw']) && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
}
