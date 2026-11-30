<?php
/**
 * Abfahrten ab Zürich, Winzerstrasse – nur Kurse, die Richtung Hauptbahnhof fahren.
 *
 * Quelle 1 (bevorzugt): OJP 2.0 von opentransportdata.swiss – Echtzeit inkl. Ausfälle,
 *   Teilausfälle und Störungsmeldungen. Braucht einen (kostenlosen) API-Schlüssel in
 *   /etc/magic-mirror/ojp-api-key.
 * Quelle 2 (Rückfall): transport.opendata.ch – Fahrplan + Verspätungen, keine Ausfälle.
 *
 * Ausgabe: JSON { source, realtime, generated, departures[], notices[], error? }
 * Serverseitig 30 s gecacht, damit mehrere Clients/Reloads die APIs nicht belasten.
 */

const STOP_ID      = '8591435';                 // Zürich, Winzerstrasse (DIDOK)
const STOP_NAME    = 'Zürich, Winzerstrasse';
const KEY_FILE     = '/etc/magic-mirror/ojp-api-key';
const OJP_URL      = 'https://api.opentransportdata.swiss/ojp20';
const OPENDATA_URL = 'https://transport.opendata.ch/v1/stationboard';
const CACHE_TTL    = 30;                        // Sekunden
const MAX_RESULTS  = 12;                        // angezeigte Abfahrten
// Ein Kurs zählt als "Richtung HB", wenn eine der folgenden Haltestellen danach angefahren wird.
const HB_PATTERN   = '~(/HB\b|Zürich HB|Hauptbahnhof|Bahnhofquai|Bahnhofplatz)~iu';

function http_request($url, $method = 'GET', $body = null, $headers = [], $timeout = 12) {
    $ctx = stream_context_create(['http' => [
        'method'        => $method,
        'timeout'       => $timeout,
        'user_agent'    => 'MirrorDisplayTram/1.0',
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

function goes_to_hb(array $stopNames) {
    foreach ($stopNames as $n) if (preg_match(HB_PATTERN, $n)) return true;
    return false;
}

/* ---------------- OJP 2.0 ---------------- */

function ojp_request_xml($now) {
    $ts = gmdate('Y-m-d\TH:i:s\Z', $now);
    $dep = gmdate('Y-m-d\TH:i:s\Z', $now - 60);   // leicht zurück, damit "jetzt" nicht fehlt
    return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<OJP xmlns="http://www.vdv.de/ojp" xmlns:siri="http://www.siri.org.uk/siri" version="2.0">
  <OJPRequest>
    <siri:ServiceRequest>
      <siri:RequestTimestamp>{$ts}</siri:RequestTimestamp>
      <siri:RequestorRef>mirror_display</siri:RequestorRef>
      <OJPStopEventRequest>
        <siri:RequestTimestamp>{$ts}</siri:RequestTimestamp>
        <Location>
          <PlaceRef>
            <siri:StopPointRef>8591435</siri:StopPointRef>
            <Name><Text>Zürich, Winzerstrasse</Text></Name>
          </PlaceRef>
          <DepArrTime>{$dep}</DepArrTime>
        </Location>
        <Params>
          <NumberOfResults>40</NumberOfResults>
          <StopEventType>departure</StopEventType>
          <IncludePreviousCalls>false</IncludePreviousCalls>
          <IncludeOnwardCalls>true</IncludeOnwardCalls>
          <UseRealtimeData>full</UseRealtimeData>
        </Params>
      </OJPStopEventRequest>
    </siri:ServiceRequest>
  </OJPRequest>
</OJP>
XML;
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

function parse_ojp($xml) {
    $doc = new DOMDocument();
    if (!@$doc->loadXML($xml)) throw new RuntimeException('OJP-Antwort ist kein gültiges XML');
    $xp = new DOMXPath($doc);

    $err = xv($xp, '/' . lx('OJP') . '//' . lx('ErrorCondition'));
    // ErrorCondition kann auch nur "keine Resultate" heissen – erst nach Resultaten urteilen.

    // Störungsmeldungen (Situations) einsammeln
    $situations = [];
    foreach ($xp->query('//' . lx('PtSituation')) as $s) {
        $num = xv($xp, 'SituationNumber', $s);
        if ($num === '') continue;
        $summary = xtext_de($xp, './/' . lx('SummaryText'), $s) ?: xtext_de($xp, 'Summary', $s);
        $reason  = xtext_de($xp, './/' . lx('ReasonContent') . '/' . lx('ReasonText'), $s);
        $text = $summary ?: $reason;
        if ($text !== '') $situations[$num] = $text;
    }

    $deps = [];
    foreach ($xp->query('//' . lx('StopEventResult') . '/' . lx('StopEvent')) as $ev) {
        $call = $xp->query(lx('ThisCall/CallAtStop'), $ev)->item(0);
        if (!$call) continue;

        $onward = [];
        foreach ($xp->query(lx('OnwardCall/CallAtStop/StopPointName/Text'), $ev) as $n) $onward[] = trim($n->textContent);
        if (!goes_to_hb($onward)) continue;

        $svc = $xp->query(lx('Service'), $ev)->item(0);
        $planned  = xv($xp, 'ServiceDeparture/TimetabledTime', $call);
        $expected = xv($xp, 'ServiceDeparture/EstimatedTime', $call);
        if ($planned === '') continue;

        $refs = [];
        foreach ($xp->query('.//' . lx('SituationFullRef') . '/' . lx('SituationNumber'), $ev) as $n) $refs[] = trim($n->textContent);
        $notes = [];
        foreach (array_unique($refs) as $r) if (isset($situations[$r])) $notes[] = $situations[$r];

        $cancelled     = $svc && xbool($xp, 'Cancelled', $svc);
        $notServiced   = xbool($xp, 'NotServicedStop', $call);
        // Teilausfall: Halt am HB fällt weg
        $hbSkipped = false;
        foreach ($xp->query(lx('OnwardCall/CallAtStop'), $ev) as $oc) {
            if (preg_match(HB_PATTERN, xv($xp, 'StopPointName/Text', $oc)) && xbool($xp, 'NotServicedStop', $oc)) $hbSkipped = true;
        }

        $pt = $svc ? xv($xp, 'Mode/PtMode', $svc) : '';
        $deps[] = [
            'line'        => $svc ? (xv($xp, 'PublishedServiceName/Text', $svc) ?: xv($xp, 'PublicCode', $svc)) : '',
            'mode'        => $pt === 'tram' ? 'tram' : ($pt === 'bus' ? 'bus' : ($pt ?: '')),
            'destination' => $svc ? xv($xp, 'DestinationText/Text', $svc) : '',
            'planned'     => $planned,
            'expected'    => $expected ?: null,
            'cancelled'   => $cancelled || $notServiced,
            'hbSkipped'   => $hbSkipped,
            'deviation'   => $svc && (xbool($xp, 'Deviation', $svc) || xbool($xp, 'Unplanned', $svc)),
            'notes'       => $notes,
        ];
    }
    if (!$deps && $err !== '' && stripos($err, 'NO_RESULTS') === false && stripos($err, 'NORESULTS') === false) {
        throw new RuntimeException('OJP-Fehler: ' . mb_substr($err, 0, 200));
    }
    return $deps;
}

function fetch_ojp($key, $now) {
    [$status, $body] = http_request(OJP_URL, 'POST', ojp_request_xml($now), [
        'Content-Type: application/xml; charset=utf-8',
        'Accept: application/xml',
        'Authorization: Bearer ' . $key,
    ]);
    if ($status !== 200 || $body === null) throw new RuntimeException("OJP HTTP $status");
    return parse_ojp($body);
}

/* ---------------- transport.opendata.ch (Rückfall) ---------------- */

function parse_opendata($json) {
    $data = json_decode($json, true);
    if (!is_array($data) || !isset($data['stationboard'])) throw new RuntimeException('transport.opendata.ch: unerwartete Antwort');
    $deps = [];
    foreach ($data['stationboard'] as $e) {
        $names = [];
        foreach (array_slice($e['passList'] ?? [], 1) as $p) {
            $names[] = is_array($p) ? ($p['station']['name'] ?? '') : (string)$p;
        }
        if (!goes_to_hb($names)) continue;
        $stop = $e['stop'] ?? [];
        $planned = $stop['departure'] ?? null;
        if (!$planned) continue;
        $expected = $stop['prognosis']['departure'] ?? null;
        if (!$expected && isset($stop['delay']) && $stop['delay'] !== null) {
            $expected = date(DATE_ATOM, strtotime($planned) + 60 * (int)$stop['delay']);
        }
        $cat = $e['category'] ?? '';
        $deps[] = [
            'line'        => (string)($e['number'] ?? ''),
            'mode'        => $cat === 'T' ? 'tram' : ($cat === 'B' ? 'bus' : strtolower($cat)),
            'destination' => $e['to'] ?? '',
            'planned'     => date(DATE_ATOM, strtotime($planned)),
            'expected'    => $expected ? date(DATE_ATOM, strtotime($expected)) : null,
            'cancelled'   => false,
            'hbSkipped'   => false,
            'deviation'   => false,
            'notes'       => [],
        ];
    }
    return $deps;
}

function fetch_opendata() {
    $url = OPENDATA_URL . '?' . http_build_query(['id' => STOP_ID, 'limit' => 40]);
    [$status, $body] = http_request($url, 'GET', null, ['Accept: application/json']);
    if ($status !== 200 || $body === null) throw new RuntimeException("transport.opendata.ch HTTP $status");
    return parse_opendata($body);
}

/* ---------------- Zusammenführen ---------------- */

function finalize(array $deps, $now) {
    usort($deps, fn($a, $b) => strtotime($a['expected'] ?? $a['planned']) <=> strtotime($b['expected'] ?? $b['planned']));
    // bereits abgefahrene entfernen (30 s Toleranz), Ausfälle bleiben bis zur Plan-Zeit sichtbar
    $deps = array_values(array_filter($deps, fn($d) => strtotime($d['expected'] ?? $d['planned']) >= $now - 30));
    $deps = array_slice($deps, 0, MAX_RESULTS);
    $notices = [];
    foreach ($deps as $d) foreach ($d['notes'] as $n) $notices[$n] = true;
    return [$deps, array_keys($notices)];
}

function main() {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $cacheFile = sys_get_temp_dir() . '/mirror-tram-hb.json';
    if (empty($_GET['nocache']) && is_file($cacheFile) && time() - filemtime($cacheFile) < CACHE_TTL) {
        readfile($cacheFile);
        return;
    }

    $now = time();
    $key = is_readable(KEY_FILE) ? trim((string)file_get_contents(KEY_FILE)) : '';
    $out = ['stop' => STOP_NAME, 'source' => null, 'realtime' => false, 'generated' => date(DATE_ATOM, $now), 'departures' => [], 'notices' => []];
    $errors = [];

    if ($key !== '') {
        try {
            [$out['departures'], $out['notices']] = finalize(fetch_ojp($key, $now), $now);
            $out['source'] = 'ojp';
            $out['realtime'] = true;
        } catch (Throwable $e) { $errors[] = $e->getMessage(); }
    } else {
        $errors[] = 'Kein OJP-Schlüssel – nur Fahrplan/Verspätungen, keine Ausfälle';
    }
    if ($out['source'] === null) {
        try {
            [$out['departures'], $out['notices']] = finalize(fetch_opendata(), $now);
            $out['source'] = 'opendata';
        } catch (Throwable $e) { $errors[] = $e->getMessage(); }
    }
    if ($errors) $out['warning'] = implode(' · ', $errors);

    if ($out['source'] === null) {
        http_response_code(502);
        $out['error'] = 'Fahrplandaten momentan nicht erreichbar';
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return;
    }
    $json = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    @file_put_contents($cacheFile, $json, LOCK_EX);
    echo $json;
}

// Nur ausführen, wenn direkt aufgerufen (Tests können die Datei einbinden).
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) main();
