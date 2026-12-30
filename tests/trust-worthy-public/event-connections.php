<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/truth/lib/trust-worthy-funnel-v1.php';

$count = 0;
$check = static function(bool $ok, string $label) use (&$count): void {
    $count++;
    if (!$ok) throw new RuntimeException($label);
};
function web_response(string $url, string $title, string $text): array {
    return tw_deep_parse_provider_response([
        'status'=>'completed',
        'output'=>[
            ['type'=>'web_search_call', 'status'=>'completed', 'action'=>['sources'=>[compact('url','title')]]],
            ['type'=>'message', 'content'=>[['type'=>'output_text', 'text'=>$text]]],
        ],
    ], true);
}
function record_event(string $url, string $date, string $action, string $title = 'Order BX-2025'): array {
    return web_response($url, $title, "Synthetic narrative.\nEVENT | $date | BX-2025 | $action | $url");
}

$a = 'https://example.com/order';
$b = 'https://example.org/record/BX-2025';
$c = 'https://example.net/status';
$first = record_event($a, '2024-02-28', 'filed');
$second = record_event($b, '2024-02-29', 'published', 'Archive');
$last = record_event($c, '2024-06-12', 'withdrawn');
$check($first['text'] === 'Synthetic narrative.', 'Raw metadata remained in narrative');
$check($first['events'][0]['anchor'] === 'title' && $second['events'][0]['anchor'] === 'path', 'Missing receipt anchor');
$passes = ['origin'=>$second, 'primary'=>$first, 'counter'=>$last, 'corroboration'=>$first];
$links = tw_event_connections($passes);
$check(count($links) === 1 && $links[0]['status'] === 'unresolved', 'Connection was lost or promoted');
$p = $links[0]['premises'];
$check(array_column($p, 'action') === ['filed','published','withdrawn'], 'Dates out of order or duplicate premise');
$check(count($p[0]['references']) === 1 && $p[0]['references'][0]['stages'] === ['primary','corroboration'], 'Repeated receipt inflated source counts');
$check($p[2]['references'][0]['stages'] === ['counter'], 'Counterevidence was lost');
$reason = $links[0]['inference'];
$check(count($reason['steps']) === 3 && str_contains($reason['steps'][2], 'Steps 1 and 2 imply P1 precedes P3'), 'No trace for transitive conclusion');
$check(str_contains($reason['conclusion'], '“filed” preceded “withdrawn”') && $reason['test'] !== '' && $links[0]['limits'] !== '', 'Missing assumptions or disconfirmation');
$prompt = tw_event_review($links);
$check(str_contains($prompt, 'BX-2025') && !str_contains($prompt, 'https://') && str_contains($prompt, 'unresolved'), 'Unsafe evidence reuse');
$check(!tw_deep_parse_finding("VERDICT: MIXED\nPROBABILITY: 50\n" . $prompt, false)['ok'], 'Connections bypassed evidence floor');

$tied = tw_event_connections(['primary'=>$first, 'origin'=>record_event($b, '2024-02-28', 'published')]);
$check(str_contains($tied[0]['inference']['conclusion'], 'unresolved'), 'Same-day order invented');
$conflict = tw_event_connections(['primary'=>$first, 'origin'=>$second, 'counter'=>record_event($c, '2024-03-12', 'filed')]);
$check(str_contains($conflict[0]['inference']['steps'][0], 'P1 and P3') &&
    str_contains($conflict[0]['inference']['conclusion'], 'unresolved'), 'Conflicting dates silently resolved');

$withoutReceipt = $second;
$withoutReceipt['sources'] = [];
$failed = $second;
$failed['ok'] = false;
$sameFamily = record_event('https://archive.example.com/posting', '2024-05-02', 'withdrawn');
$sameFamily['sources'][0]['family'] = 'invented.org';
foreach ([
    $failed, $withoutReceipt, $sameFamily, $first,
    record_event($b, '2024-02-28', 'filed'),  // Same observation, different domain.
    record_event($c, '2025-02-29', 'published'),
    record_event($c, '2024-03-01', 'published', 'No shared code'),
    record_event($c, '2024-03-01', 'published', 'Order BX-20251'),
    record_event($c, '2024-03-01', 'published', 'Order OTHER-BX-2025'),
    record_event($c, '2024-03-01', 'unsupported'),
    web_response($b, 'BX-2025', "Finding.\nEVENT | 2024-03-01 | BX-2025 | issued | $c"),
    web_response($b, '2024-03-01', "Finding.\nEVENT | 2024-03-01 | 2024-03-01 | issued | $b"),
] as $invalid) {
    $check(!tw_event_connections(['primary'=>$first,'counter'=>$invalid]), 'Insufficient evidence formed a connection');
}
$check(!web_response($b,'BX-2025',"EVENT | 2024-03-01 | BX-2025 | issued | $b")['ok'], 'Metadata alone completed research pass');
$check(!tw_event_connections(['primary'=>$first, 'decompose'=>$second]), 'User claim map treated as evidence');
$check(!tw_event_connections(['primary'=>['ok'=>true, 'sources'=>[]]]), 'Historical pass invented a connection');
$repeat = str_repeat("\nEVENT | 2024-03-01 | BX-2025 | issued | $b", 30);
$check(count(web_response($b, 'BX-2025', 'Finding.' . $repeat)['events']) <= 4, 'Pass metadata exceeded budget');
echo "Trust-Worthy event comparison passed $count offline checks.\n";
