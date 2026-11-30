<?php
/**
 * Verbindungen nach Zürich, Milchbuck – ab Segantinistrasse und ab Winzerstrasse.
 *
 * Quelle 1: OJP 2.0 TripRequest (Echtzeit, Ausfälle, Störungsmeldungen),
 *           Schlüssel in /etc/magic-mirror/ojp-api-key.
 * Quelle 2: transport.opendata.ch /connections (Fahrplan + Verspätungen, keine Ausfälle).
 *
 * Nur Verbindungen, die direkt an der Starthaltestelle mit einem Fahrzeug beginnen
 * (keine langen Fusswege zu einer anderen Haltestelle).
 *
 * Ausgabe: { source, realtime, generated, routes:[{key,from,to,trips:[…]}], notices[], warning? }
 * Diagnose: ?nocache=1   ·   ?raw=1&from=seg|win (rohes OJP-XML, nur localhost)
 */

require_once __DIR__ . '/ojp-lib.php';

const DEST = ['id' => '8591276', 'name' => 'Zürich, Milchbuck'];
const ORIGINS = [
    'seg' => ['id' => '8591358', 'name' => 'Zürich, Segantinistrasse'],
    'win' => ['id' => '8591435', 'name' => 'Zürich, Winzerstrasse'],
];
const OPENDATA_CONN = 'https://transport.opendata.ch/v1/connections';
const TRIPS_PER_ROUTE = 4;
const CACHE_TTL = 30;

function short_name($n) { return preg_replace('~^Zürich,\s*~u', '', $n); }

/* ---------------- OJP 2.0 TripRequest ---------------- */

function ojp_trip_xml(array $from, $now) {
    $ts  = gmdate('Y-m-d\TH:i:s\Z', $now);
    $dep = gmdate('Y-m-d\TH:i:s\Z', $now - 60);
    $f = htmlspecialchars($from['name'], ENT_XML1);
    $t = htmlspecialchars(DEST['name'], ENT_XML1);
    $destId = DEST['id'];
    return <<<XML
      <OJPTripRequest>
        <siri:RequestTimestamp>{$ts}</siri:RequestTimestamp>
        <Origin>
          <PlaceRef><siri:StopPointRef>{$from['id']}</siri:StopPointRef><Name><Text>{$f}</Text></Name></PlaceRef>
          <DepArrTime>{$dep}</DepArrTime>
        </Origin>
        <Destination>
          <PlaceRef><siri:StopPointRef>{$destId}</siri:StopPointRef><Name><Text>{$t}</Text></Name></PlaceRef>
        </Destination>
        <Params>
          <NumberOfResults>10</NumberOfResults>
          <IncludeTrackSections>false</IncludeTrackSections>
          <IncludeLegProjection>false</IncludeLegProjection>
          <IncludeIntermediateStops>false</IncludeIntermediateStops>
          <UseRealtimeData>full</UseRealtimeData>
        </Params>
      </OJPTripRequest>
XML;
}

/** ISO-Dauer (PT9M, PT1H2M30S) in Minuten */
function iso_minutes($d) {
    if (!preg_match('~^P(?:\d+D)?T?(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$~', $d, $m)) return null;
    return (int)($m[1] ?? 0) * 60 + (int)($m[2] ?? 0) + ((int)($m[3] ?? 0) >= 30 ? 1 : 0);
}

function parse_ojp_trips($xml) {
    $xp = ojp_xpath($xml);
    $err = ojp_error($xp);
    $situations = ojp_situations($xp);
    $trips = [];

    foreach ($xp->query('//' . lx('TripResult') . '/' . lx('Trip')) as $trip) {
        $legs = $xp->query(lx('Leg'), $trip);
        $rides = []; $walkBefore = 0; $walkAfter = 0; $seenRide = false;
        $cancelled = xbool($xp, 'Cancelled', $trip) || xbool($xp, 'Infeasible', $trip);
        $deviation = xbool($xp, 'Deviation', $trip) || xbool($xp, 'Unplanned', $trip);

        foreach ($legs as $leg) {
            $tl = $xp->query(lx('TimedLeg'), $leg)->item(0);
            if (!$tl) {
                $mins = iso_minutes(xv($xp, 'Duration', $leg)) ?? 0;
                if (!$seenRide) $walkBefore += $mins; else $walkAfter += $mins;
                continue;
            }
            if ($seenRide) $walkAfter = 0;     // Fussweg zwischen zwei Fahrten ist ein Umstieg, kein Schluss-Fussweg
            $seenRide = true;
            $board = $xp->query(lx('LegBoard'), $tl)->item(0);
            $alight = $xp->query(lx('LegAlight'), $tl)->item(0);
            $svc = $xp->query(lx('Service'), $tl)->item(0);
            $rides[] = [
                'line'     => $svc ? (xv($xp, 'PublishedServiceName/Text', $svc) ?: xv($xp, 'PublicCode', $svc)) : '',
                'mode'     => $svc ? pt_mode(xv($xp, 'Mode/PtMode', $svc)) : '',
                'from'     => $board ? short_name(xv($xp, 'StopPointName/Text', $board)) : '',
                'to'       => $alight ? short_name(xv($xp, 'StopPointName/Text', $alight)) : '',
                'dep'      => $board ? xv($xp, 'ServiceDeparture/TimetabledTime', $board) : '',
                'depRt'    => ($board ? xv($xp, 'ServiceDeparture/EstimatedTime', $board) : '') ?: null,
                'arr'      => $alight ? xv($xp, 'ServiceArrival/TimetabledTime', $alight) : '',
                'arrRt'    => ($alight ? xv($xp, 'ServiceArrival/EstimatedTime', $alight) : '') ?: null,
                'cancelled'=> ($svc && xbool($xp, 'Cancelled', $svc))
                              || ($board && xbool($xp, 'NotServicedStop', $board))
                              || ($alight && xbool($xp, 'NotServicedStop', $alight)),
                'deviation'=> $svc && (xbool($xp, 'Deviation', $svc) || xbool($xp, 'Unplanned', $svc)),
            ];
        }
        if (!$rides || $rides[0]['dep'] === '') continue;
        $trips[] = finish_trip($rides, $walkBefore, $walkAfter, $cancelled, $deviation, ojp_notes($xp, $trip, $situations));
    }
    if (!$trips && $err !== '') throw new RuntimeException('OJP-Fehler: ' . $err);
    return $trips;
}

/** Gemeinsames Ergebnisformat für beide Quellen */
function finish_trip(array $rides, $walkBefore, $walkAfter, $cancelled, $deviation, array $notes) {
    $first = $rides[0]; $last = end($rides);
    $arrPlan = $last['arr'] ?: $last['dep'];
    $arrRt = $last['arrRt'];
    if ($walkAfter > 0) {             // Ankunft am Ziel inkl. Schluss-Fussweg
        $arrPlan = date(DATE_ATOM, strtotime($arrPlan) + 60 * $walkAfter);
        if ($arrRt) $arrRt = date(DATE_ATOM, strtotime($arrRt) + 60 * $walkAfter);
    }
    $anyCancelled = $cancelled;
    $anyDeviation = $deviation;
    foreach ($rides as $r) { $anyCancelled = $anyCancelled || $r['cancelled']; $anyDeviation = $anyDeviation || $r['deviation']; }
    return [
        'dep'        => date(DATE_ATOM, strtotime($first['dep'])),
        'depRt'      => $first['depRt'] ? date(DATE_ATOM, strtotime($first['depRt'])) : null,
        'arr'        => date(DATE_ATOM, strtotime($arrPlan)),
        'arrRt'      => $arrRt ? date(DATE_ATOM, strtotime($arrRt)) : null,
        'transfers'  => count($rides) - 1,
        'walkBefore' => $walkBefore,
        'walkAfter'  => $walkAfter,
        'lines'      => array_map(fn($r) => ['line' => $r['line'], 'mode' => $r['mode'], 'from' => $r['from'], 'to' => $r['to']], $rides),
        'cancelled'  => $anyCancelled,
        'deviation'  => $anyDeviation,
        'notes'      => $notes,
    ];
}

/* ---------------- transport.opendata.ch ---------------- */

function parse_opendata_conn($json) {
    $data = json_decode($json, true);
    if (!is_array($data) || !isset($data['connections'])) throw new RuntimeException('transport.opendata.ch: unerwartete Antwort');
    $trips = [];
    foreach ($data['connections'] as $c) {
        $rides = []; $walkBefore = 0; $walkAfter = 0;
        foreach ($c['sections'] ?? [] as $s) {
            if (empty($s['journey'])) {
                $mins = (int)round(($s['walk']['duration'] ?? 0) / 60);
                if (!$rides) $walkBefore += $mins; else $walkAfter += $mins;
                continue;
            }
            $walkAfter = 0;
            $d = $s['departure'] ?? []; $a = $s['arrival'] ?? [];
            $depRt = $d['prognosis']['departure'] ?? null;
            if (!$depRt && isset($d['delay']) && $d['delay'] !== null && !empty($d['departure'])) $depRt = date(DATE_ATOM, strtotime($d['departure']) + 60 * (int)$d['delay']);
            $arrRt = $a['prognosis']['arrival'] ?? null;
            if (!$arrRt && isset($a['delay']) && $a['delay'] !== null && !empty($a['arrival'])) $arrRt = date(DATE_ATOM, strtotime($a['arrival']) + 60 * (int)$a['delay']);
            $cat = $s['journey']['category'] ?? '';
            $rides[] = [
                'line' => (string)($s['journey']['number'] ?? ''), 'mode' => $cat === 'T' ? 'tram' : ($cat === 'B' ? 'bus' : strtolower($cat)),
                'from' => short_name($d['station']['name'] ?? ''), 'to' => short_name($a['station']['name'] ?? ''),
                'dep' => $d['departure'] ?? '', 'depRt' => $depRt, 'arr' => $a['arrival'] ?? '', 'arrRt' => $arrRt,
                'cancelled' => false, 'deviation' => false,
            ];
        }
        if (!$rides || $rides[0]['dep'] === '') continue;
        $trips[] = finish_trip($rides, $walkBefore, $walkAfter, false, false, []);
    }
    return $trips;
}

/* ---------------- Auswahl ---------------- */

/** Nur Verbindungen, die an der Haltestelle selbst beginnen; früheste zuerst, Duplikate raus. */
function select_trips(array $trips, $now) {
    $trips = array_filter($trips, fn($t) => $t['walkBefore'] <= 1
        && strtotime($t['depRt'] ?? $t['dep']) >= $now - 30);
    usort($trips, fn($a, $b) => [strtotime($a['depRt'] ?? $a['dep']), strtotime($a['arrRt'] ?? $a['arr'])]
                            <=> [strtotime($b['depRt'] ?? $b['dep']), strtotime($b['arrRt'] ?? $b['arr'])]);
    $seen = []; $out = [];
    foreach ($trips as $t) {
        $k = $t['dep'] . '|' . implode(',', array_column($t['lines'], 'line'));
        if (isset($seen[$k])) continue;
        $seen[$k] = true; $out[] = $t;
        if (count($out) >= TRIPS_PER_ROUTE) break;
    }
    return $out;
}

function main() {
    header('Cache-Control: no-store');
    $now = time();
    $key = ojp_key();

    if (want_raw()) {
        header('Content-Type: application/xml; charset=utf-8');
        $o = ORIGINS[$_GET['from'] ?? 'seg'] ?? ORIGINS['seg'];
        echo $key === '' ? '<error>kein Schlüssel</error>' : ojp_post(ojp_trip_xml($o, $now), $key);
        return;
    }
    header('Content-Type: application/json; charset=utf-8');
    $cacheFile = sys_get_temp_dir() . '/mirror-milchbuck.json';
    if (serve_cache($cacheFile, CACHE_TTL)) return;

    $out = ['source' => null, 'realtime' => false, 'generated' => date(DATE_ATOM, $now), 'routes' => [], 'notices' => []];
    $warnings = []; $sources = [];
    foreach (ORIGINS as $k => $o) {
        $trips = null;
        if ($key !== '') {
            try { $trips = parse_ojp_trips(ojp_post(ojp_trip_xml($o, $now), $key)); $sources[] = 'ojp'; }
            catch (Throwable $e) { $warnings[] = short_name($o['name']) . ': ' . $e->getMessage(); }
        }
        if ($trips === null) {
            try {
                $url = OPENDATA_CONN . '?' . http_build_query(['from' => $o['id'], 'to' => DEST['id'], 'limit' => 8]);
                [$st, $body] = http_request($url, 'GET', null, ['Accept: application/json']);
                if ($st !== 200 || $body === null) throw new RuntimeException("transport.opendata.ch HTTP $st");
                $trips = parse_opendata_conn($body); $sources[] = 'opendata';
            } catch (Throwable $e) { $warnings[] = short_name($o['name']) . ': ' . $e->getMessage(); $trips = []; }
        }
        $sel = select_trips($trips, $now);
        foreach ($sel as $t) foreach ($t['notes'] as $n) $out['notices'][$n] = true;
        $out['routes'][] = ['key' => $k, 'from' => short_name($o['name']), 'to' => short_name(DEST['name']), 'trips' => $sel];
    }
    $out['notices'] = array_keys($out['notices']);
    if ($key === '') $warnings[] = 'Kein OJP-Schlüssel – nur Fahrplan/Verspätungen, keine Ausfälle';
    $out['source'] = $sources ? (count(array_unique($sources)) === 1 ? $sources[0] : 'mixed') : null;
    $out['realtime'] = $sources && !in_array('opendata', $sources, true);
    if ($warnings) $out['warning'] = implode(' · ', $warnings);

    if (!$sources) {
        http_response_code(502);
        $out['error'] = 'Fahrplandaten momentan nicht erreichbar';
    }
    emit_json($out, $cacheFile);
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) main();
