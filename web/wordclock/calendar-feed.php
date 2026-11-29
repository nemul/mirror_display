<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$urlFile = '/etc/magic-mirror/google-calendar-url';
$url = is_readable($urlFile) ? trim(file_get_contents($urlFile)) : '';
if ($url === '') {
    echo json_encode(['events' => [], 'message' => 'Google Kalender noch nicht verbunden'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['https'], true)) {
    http_response_code(500);
    echo json_encode(['error' => 'Die gespeicherte Kalenderadresse ist ungültig'], JSON_UNESCAPED_UNICODE);
    exit;
}

$context = stream_context_create(['http' => [
    'timeout' => 15,
    'follow_location' => 1,
    'max_redirects' => 5,
    'header' => "User-Agent: MagicMirrorCalendar/1.0\r\nAccept: text/calendar\r\n",
]]);
$ics = @file_get_contents($url, false, $context);
if ($ics === false) {
    http_response_code(502);
    echo json_encode(['error' => 'Google Kalender konnte nicht geladen werden'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Unfold RFC 5545 continuation lines, then inspect individual VEVENT records.
$ics = preg_replace("/\r?\n[ \t]/", '', $ics);
preg_match_all('/BEGIN:VEVENT\s*(.*?)\s*END:VEVENT/s', $ics, $matches);
$zone = new DateTimeZone('Europe/Zurich');
$now = new DateTimeImmutable('now', $zone);
$until = $now->modify('+31 days')->setTime(23, 59, 59);
$events = [];

function parseIcsDate($line, $zone) {
    if (!preg_match('/^[^:]*:(.+)$/', $line, $m)) return null;
    $value = trim($m[1]);
    $tz = $zone;
    if (preg_match('/TZID=([^;:]+)/', $line, $tzMatch)) {
        try { $tz = new DateTimeZone(trim($tzMatch[1], '"')); } catch (Exception $e) { $tz = $zone; }
    }
    $allDay = strpos($line, 'VALUE=DATE') !== false || preg_match('/:\d{8}$/', $line);
    $formats = $allDay ? ['!Ymd'] : ['Ymd\THis\Z', 'Ymd\THis', 'Ymd\THi\Z', 'Ymd\THi'];
    foreach ($formats as $format) {
        $date = DateTimeImmutable::createFromFormat($format, $value, $format === 'Ymd\THis\Z' || $format === 'Ymd\THi\Z' ? new DateTimeZone('UTC') : $tz);
        if ($date instanceof DateTimeImmutable) return [$date->setTimezone($zone), $allDay];
    }
    return null;
}

foreach ($matches[1] as $record) {
    $lines = preg_split('/\r?\n/', trim($record));
    $fields = [];
    foreach ($lines as $line) {
        if (preg_match('/^(DTSTART|DTEND|SUMMARY|RRULE)([^:]*):(.*)$/', $line, $m)) $fields[$m[1]][] = [$m[2], $m[3], $line];
    }
    if (empty($fields['DTSTART'][0])) continue;
    $start = parseIcsDate($fields['DTSTART'][0][2], $zone);
    if (!$start) continue;
    list($startDate, $allDay) = $start;
    $endDate = null;
    if (!empty($fields['DTEND'][0])) {
        $end = parseIcsDate($fields['DTEND'][0][2], $zone);
        if ($end) $endDate = $end[0];
    }
    $title = !empty($fields['SUMMARY'][0][1]) ? $fields['SUMMARY'][0][1] : '(ohne Titel)';
    $title = str_replace(['\\n', '\\N', '\\,', '\\;'], ["\n", "\n", ',', ';'], $title);
    $duration = $endDate ? max(0, $endDate->getTimestamp() - $startDate->getTimestamp()) : 0;
    $occurrences = [$startDate];

    // Expand common daily/weekly/monthly/yearly Google Calendar recurrence rules over the display horizon.
    if (!empty($fields['RRULE'][0][1])) {
        $rule = [];
        foreach (explode(';', $fields['RRULE'][0][1]) as $part) { $pair = explode('=', $part, 2); if (count($pair) === 2) $rule[$pair[0]] = $pair[1]; }
        $freq = $rule['FREQ'] ?? '';
        $interval = max(1, (int)($rule['INTERVAL'] ?? 1));
        $limit = $until;
        if (!empty($rule['UNTIL'])) {
            $parsedUntil = parseIcsDate('UNTIL:'.$rule['UNTIL'], $zone);
            if ($parsedUntil && $parsedUntil[0] < $limit) $limit = $parsedUntil[0];
        }
        $occurrences = [];
        if (in_array($freq, ['DAILY','WEEKLY','MONTHLY','YEARLY'], true)) {
            $candidate = $startDate;
            $maxIterations = 400;
            for ($n=0; $n<$maxIterations && $candidate <= $limit; $n++) {
                $match = false;
                if ($freq === 'DAILY') $match = ($n % $interval === 0);
                elseif ($freq === 'WEEKLY') {
                    $days = isset($rule['BYDAY']) ? explode(',', $rule['BYDAY']) : [strtoupper(substr($startDate->format('D'),0,2))];
                    $map = ['MO'=>'Mon','TU'=>'Tue','WE'=>'Wed','TH'=>'Thu','FR'=>'Fri','SA'=>'Sat','SU'=>'Sun'];
                    $weeks = (int)floor(($candidate->getTimestamp() - $startDate->getTimestamp()) / 604800);
                    $match = ($weeks % $interval === 0) && in_array(strtoupper($candidate->format('D')), array_map(function($x) use ($map) { return strtoupper($map[substr($x,-2)] ?? ''); }, $days), true);
                } elseif ($freq === 'MONTHLY') $match = ((int)$candidate->format('j') === (int)$startDate->format('j') && (((int)$candidate->format('Y')*12+(int)$candidate->format('n'))-((int)$startDate->format('Y')*12+(int)$startDate->format('n'))) % $interval === 0);
                elseif ($freq === 'YEARLY') $match = ($candidate->format('md') === $startDate->format('md') && ((int)$candidate->format('Y')-(int)$startDate->format('Y')) % $interval === 0);
                if ($match) $occurrences[] = $candidate;
                $candidate = $candidate->modify('+1 day');
            }
        }
    }

    foreach ($occurrences as $occurrence) {
        $occurrenceEnd = $occurrence->modify('+'.$duration.' seconds');
        if ($occurrenceEnd < $now || $occurrence > $until) continue;
        $events[] = ['date'=>$occurrence->format('Y-m-d'),'time'=>$allDay?'':$occurrence->format('H:i'),'allDay'=>$allDay,'title'=>$title,'sort'=>$occurrence->getTimestamp()];
    }
}

usort($events, function($a,$b){ return $a['sort'] <=> $b['sort']; });
$events = array_values(array_filter($events, function($event) use ($now,$until) {
    $d = DateTimeImmutable::createFromFormat('Y-m-d', $event['date'], new DateTimeZone('Europe/Zurich'));
    return $d && $d <= $until && $d->modify('+1 day') >= $now;
}));
foreach ($events as &$event) unset($event['sort']);
unset($event);
echo json_encode(['events'=>$events], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
