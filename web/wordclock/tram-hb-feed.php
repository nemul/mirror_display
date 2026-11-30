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

require_once __DIR__ . '/ojp-lib.php';

const STOP_ID      = '8591435';                 // Zürich, Winzerstrasse (DIDOK)
const STOP_NAME    = 'Zürich, Winzerstrasse';
const OPENDATA_URL = 'https://transport.opendata.ch/v1/stationboard';
const CACHE_TTL    = 30;                        // Sekunden
const MAX_RESULTS  = 12;                        // angezeigte Abfahrten
// Ein Kurs zählt als "Richtung HB", wenn eine der folgenden Haltestellen danach angefahren wird.
const HB_PATTERN   = '~(/HB\b|Zürich HB|Hauptbahnhof|Bahnhofquai|Bahnhofplatz)~iu';

function goes_to_hb(array $stopNames) {
    foreach ($stopNames as $n) if (preg_match(HB_PATTERN, $n)) return true;
    return false;
}

/* ---------------- OJP 2.0 ---------------- */

function ojp_stop_event_xml($now) {
    $ts = gmdate('Y-m-d\TH:i:s\Z', $now);
    $dep = gmdate('Y-m-d\TH:i:s\Z', $now - 60);   // leicht zurück, damit "jetzt" nicht fehlt
    $id = STOP_ID;
    return <<<XML
      <OJPStopEventRequest>
        <siri:RequestTimestamp>{$ts}</siri:RequestTimestamp>
        <Location>
          <PlaceRef>
            <siri:StopPointRef>{$id}</siri:StopPointRef>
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
XML;
}

function parse_ojp($xml) {
    $xp = ojp_xpath($xml);
    $err = ojp_error($xp);
    $situations = ojp_situations($xp);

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

        $notes = ojp_notes($xp, $ev, $situations);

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
            'mode'        => pt_mode($pt),
            'destination' => $svc ? xv($xp, 'DestinationText/Text', $svc) : '',
            'planned'     => $planned,
            'expected'    => $expected ?: null,
            'cancelled'   => $cancelled || $notServiced,
            'hbSkipped'   => $hbSkipped,
            'deviation'   => $svc && (xbool($xp, 'Deviation', $svc) || xbool($xp, 'Unplanned', $svc)),
            'notes'       => $notes,
        ];
    }
    if (!$deps && $err !== '') throw new RuntimeException('OJP-Fehler: ' . $err);
    return $deps;
}

function fetch_ojp($key, $now) {
    return parse_ojp(ojp_post(ojp_stop_event_xml($now), $key));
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
    $key = ojp_key();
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
