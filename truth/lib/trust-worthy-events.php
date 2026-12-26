<?php
declare(strict_types=1);

/** Optional structured leads from the same web passes that produced the evidence. */
const TW_EVENT_ACTIONS = [
    'registered', 'filed', 'proposed', 'amended', 'approved', 'rejected', 'issued',
    'published', 'corrected', 'withdrawn', 'retracted', 'effective', 'expired', 'revoked',
];

function tw_event_instruction(): string {
    return "\n\nLook for connections between separate events, including corrections, through an exact public record identifier "
        . "(a docket, bill, trial registration or filing ID containing letters and digits). Use only identifiers visible in "
        . "a search source title or URL path. Never use personal identifiers, a name or date alone. Keep all findings in "
        . "the narrative. Optionally append up to four lines in the following plain format with no Markdown. "
        . "Use the precise event date and one action from " . implode(', ', TW_EVENT_ACTIONS)
        . ". Omit uncertain dates and records without a matching source.\nEVENT | YYYY-MM-DD | record ID | action | exact raw source URL";
}

/**
 * Remove metadata from prose even when malformed. Keep only model extractions
 * with an exact ID match in that pass's source metadata. This does not verify
 * page contents, the action or the date.
 */
function tw_extract_events(string &$text, array $sources): array {
    $byUrl = array_column($sources, null, 'url');
    $events = [];
    $narrative = [];
    foreach (preg_split('/\R/u', $text) as $line) {
        if (!preg_match('/^\s*EVENT\s*\|/i', $line)) {
            $narrative[] = $line;
            continue;
        }
        if (count($events) >= 4 || strlen($line) > 2200) continue;
        $parts = array_map('trim', explode('|', $line));
        if (count($parts) !== 5) continue;
        [, $date, $id, $action, $rawUrl] = $parts;
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $d)
            || !checkdate((int)$d[2], (int)$d[3], (int)$d[1])
            || !preg_match('/^[a-z0-9][a-z0-9.\/-]{4,46}[a-z0-9]$/iD', $id)
            || !preg_match('/[a-z]/i', $id) || !preg_match('/\d/', $id)
            || !in_array($action, TW_EVENT_ACTIONS, true)) continue;
        $url = tw_deep_normalize_url($rawUrl);
        if (!isset($byUrl[$url])) continue;
        $title = $byUrl[$url]['title'];
        $path = rawurldecode((string)parse_url($url, PHP_URL_PATH));
        $exact = '~(?<![a-zA-Z0-9_-])' . preg_quote($id, '~') . '(?![a-zA-Z0-9_-])~';
        if (preg_match($exact, $title)) $anchor = 'title';
        elseif (preg_match($exact, $path)) $anchor = 'path';
        else continue;
        $events[] = compact('id', 'date', 'action', 'url', 'anchor');
    }
    $text = trim(implode("\n", $narrative));
    return $events;
}

/**
 * Premises P1..Pn are sorted by date. Every step references earlier facts by
 * number. Conflicting dates for one action suspend chronology for this record.
 */
function tw_event_inference(array $premises): array {
    $seen = [];
    foreach ($premises as $i => $p) {
        if (isset($seen[$p['action']])) {
            $left = $seen[$p['action']] + 1;
            $right = $i + 1;
            return [
                'rule'=>'One occurrence on the same calendar has one event date.',
                'steps'=>["P$left and P$right report different dates for “{$p['action']}”."],
                'conclusion'=>'Either the dates refer to different occurrences or at least one date is wrong. The sequence is unresolved.',
                'test'=>'Check for separate versions, repeated actions, time zones or a publication date substituted for an event date.',
            ];
        }
        $seen[$p['action']] = $i;
    }

    $steps = [];
    $lastDay = 1;
    $chain = null;
    for ($i = 1; $i < count($premises); $i++) {
        $next = $i + 1;
        if ($premises[$i]['date'] === $premises[$lastDay - 1]['date']) {
            $steps[] = "P$lastDay and P$next have the same date. Their order is unknown.";
            continue;
        }
        $steps[] = "P$lastDay precedes P$next by date.";
        $current = count($steps);
        if ($chain !== null) {
            $steps[] = "Steps $chain and $current imply P1 precedes P$next by transitivity.";
        }
        $chain = count($steps);
        $lastDay = $next;
    }
    if ($chain === null) {
        return [
            'rule'=>'A calendar date alone gives no order within the day.',
            'steps'=>$steps,
            'conclusion'=>'The reported dates leave the sequence unresolved.',
            'test'=>'Look for original timestamps with time zones or an explicit sequence in the record.',
        ];
    }
    $first = $premises[0]['action'];
    $last = $premises[$lastDay - 1]['action'];
    return [
        'rule'=>'Compare event dates on a common calendar. If A precedes B and B precedes C, then A precedes C.',
        'steps'=>$steps,
        'conclusion'=>"If the events and dates are correct, “{$first}” preceded “{$last}”.",
        'test'=>'Check original effective dates against publication dates. A corrected date could reverse the order.',
    ];
}

function tw_event_connections(array $passes): array {
    $records = [];
    foreach (['origin','primary','corroboration','dependency','counter','context'] as $stage) {
        $pass = $passes[$stage] ?? [];
        if (($pass['ok'] ?? false) !== true) continue;
        $sources = array_column($pass['sources'] ?? [], null, 'url');
        foreach ($pass['events'] ?? [] as $event) {
            ['id'=>$id, 'date'=>$date, 'action'=>$action, 'url'=>$url, 'anchor'=>$anchor] = $event;
            if (!isset($sources[$url])) continue;
            $family = tw_deep_source_family($url);
            if ($family === '') continue;
            $key = $date . ' ' . $action;
            $records[$id][$key] ??= ['date'=>$date, 'action'=>$action, 'references'=>[]];
            $refs = &$records[$id][$key]['references'];
            $refs[$url] ??= ['url'=>$url, 'family'=>$family, 'anchor'=>$anchor, 'stages'=>[]];
            $refs[$url]['stages'][$stage] = true;
            unset($refs);
        }
    }

    $links = [];
    foreach ($records as $id => $group) {
        if (count($group) < 2) continue;
        ksort($group, SORT_STRING);
        $families = [];
        $premises = [];
        foreach ($group as $event) {
            $references = [];
            foreach ($event['references'] as $reference) {
                $families[$reference['family']] = true;
                $reference['stages'] = array_keys($reference['stages']);
                $references[] = $reference;
            }
            $premises[] = ['date'=>$event['date'], 'action'=>$event['action'], 'references'=>$references];
        }
        if (count($families) < 2) continue;
        $links[] = [
            'record_id'=>$id, 'status'=>'unresolved', 'premises'=>$premises,
            'limits'=>'AI-extracted dates and actions require verification. Check for reused IDs and shared upstream reporting. Chronology alone establishes neither causation nor intent.',
            'inference'=>tw_event_inference($premises),
        ];
    }
    return $links;
}

/** No new search, URLs, score, or source credit. */
function tw_event_review(array $links): string {
    if (!$links) return '';
    $lines = [];
    foreach ($links as $link) {
        foreach ($link['premises'] as $p) {
            $lines[] = $link['record_id'] . ' ' . $p['date'] . ' ' . $p['action'];
        }
    }
    return "\n\nUNVERIFIED EVENT LEADS FROM EXISTING RECEIPTS\n" . implode("\n", $lines)
        . "\nTest these links against the evidence. Check for reused identifiers, a shared upstream story, "
        . "conflicting dates and alternative explanations. Name what would disprove each material inference. "
        . "Treat all leads as unresolved. Never infer causation, intent or independent corroboration from these matches "
        . "or increase confidence because of them.";
}
