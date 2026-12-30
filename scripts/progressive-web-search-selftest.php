<?php
declare(strict_types=1);
// Offline SearXNG regression: progressive batches must not skip or repeat
// results when SearXNG's own page size exceeds CoreAI's configured limit.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
$chat = (string)file_get_contents($root . '/api/chat.php');
require_once $root . '/api/console_web_research.php';

// This test scripts SearXNG answer by answer; the 0.8.59 cache, pacing and Wikipedia
// fallback have their own test (scripts/web-search-fallback-selftest.php).
function ember_cfg(string $key, $fallback = null) {
  return ['STU_EMBER_WEB_CACHE_TTL'=>0, 'STU_EMBER_WEB_MIN_INTERVAL_MS'=>0, 'STU_EMBER_WEB_WIKIPEDIA'=>false][$key] ?? $fallback;
}
function ember_web_enabled(): bool { return true; }
function ember_weather_live_sources(string $query): array { return []; }
$calls = [];
$answers = [];
function ember_http_get_json(string $url, int $timeout = 6): ?array {
  global $calls, $answers;
  parse_str((string)parse_url($url, PHP_URL_QUERY), $args);
  $calls[] = ['q'=>$args['q'] ?? '', 'page'=>(int)($args['pageno'] ?? 0),
    'safe'=>(string)($args['safesearch'] ?? '')];
  $query = (string)($args['q'] ?? '');
  $page = (int)($args['pageno'] ?? 0);
  return array_key_exists($page, $answers[$query] ?? []) ? $answers[$query][$page] : ['results'=>[]];
}
foreach (['ember_web_url','ember_web_limit','ember_web_timeout','ember_web_max_chars',
  'ember_web_snippet_chars','ember_web_query_variants','ember_web_url_key',
  'ember_web_clean_rows','ember_web_search','ember_web_results_block',
  // 0.9.69: the hint for the personal TCI's weather search without a place ('' in Mara's chats, as here).
  'ember_weather_miss_hint'] as $fn) {
  if (preg_match('~^function ' . $fn . '\\(.*?^}~ms', $chat, $m) !== 1) {
    fwrite(STDERR, "missing {$fn}\n"); exit(1);
  }
  eval($m[0]);
}
function test(bool $ok, string $reason): void {
  if (!$ok) { fwrite(STDERR, "Progressive Websuche FAIL: {$reason}\n"); exit(1); }
}
function hit(int $n): array {
  return ['title'=>"Quelle {$n}", 'url'=>"https://example.org/a{$n}",
    'content'=>"Belegbarer Auszug {$n}"];
}
$answers['Gemma 4 Vergleich'][1] = ['results'=>array_map('hit',range(1,10))];
$answers['Gemma 4 Vergleich'][2] = ['results'=>array_merge([hit(1)],
  array_map('hit',range(11,16)))];
$answers['Gemma 4 Vergleich'][3] = ['results'=>[]];
$state = [];
$a = coreui_web_research_next('Gemma 4 Vergleich',$state,4,12);
test(array_column($a,'title') === ['Quelle 1','Quelle 2','Quelle 3','Quelle 4'],
  'first chunk delivers four actual sources');
test($calls === [['q'=>'Gemma 4 Vergleich','page'=>1,'safe'=>'1']],
  'first chunk fetches one SearXNG page');
$b = coreui_web_research_next('WEITER',$state,4,12);
test(array_column($b,'title') === ['Quelle 5','Quelle 6','Quelle 7','Quelle 8'],
  'WEITER drains existing page without a new HTTP call');
test(count($calls) === 1, 'buffered sources cost no network call');
$c = coreui_web_research_next('Gemma 4 Vergleich',$state,4,12);
test(array_column($c,'title') === ['Quelle 9','Quelle 10'],
  'end of first SearXNG page is not skipped or padded');
test(count($calls) === 1, 'no premature fetch of page two');
$d = coreui_web_research_next('WEITER',$state,4,12);
test(array_column($d,'title') === ['Quelle 11','Quelle 12','Quelle 13','Quelle 14'],
  'page two starts at eleven, duplicate source is filtered');
test(count($calls) === 2 && $calls[1]['page'] === 2,
  'pageno increments only after the buffered page is consumed');
$e = coreui_web_research_next('WEITER',$state,4,12);
test(array_column($e,'title') === ['Quelle 15','Quelle 16'],
  'second page remainder is delivered, without another fetch');
$f = coreui_web_research_next('WEITER',$state,4,12);
test($f === [] && count($calls) === 3 && $calls[2]['page'] === 3,
  'empty last page stops further requests');
coreui_web_research_next('WEITER',$state,4,12);
test(count($calls) === 3, 'exhausted query stays exhausted');
$answers['andere Suche'][1] = ['results'=>[hit(2),hit(30)]];
$other = coreui_web_research_next('andere Suche',$state,4,12);
test(array_column($other,'title') === ['Quelle 30'],
  'other queries reuse the source ledger, no duplicates');
test(count($state['seen']) === 17, 'ledger records 16 pages plus one fresh source');
$fresh = [];
test(count(coreui_web_research_next('Gemma 4 Vergleich',$fresh,4,12)) === 4,
  'new chat response gets a fresh source ledger');
$noPrevious = [];
test(coreui_web_research_next('WEITER',$noPrevious,4,12) === [], 'WEITER without context does not invent a search');
$answers['Wer ist Nebelfalke?'][1] = ['results'=>[]];
$answers['Nebelfalke'][1] = ['results'=>[hit(99)]];
$retry = [];
$start = count($calls);
$found = coreui_web_research_next('Wer ist Nebelfalke?',$retry,4,12);
test(array_column($found,'title') === ['Quelle 99'], 'question has keywords fallback');
test(count($calls) === $start + 2 && $calls[$start]['q'] === 'Wer ist Nebelfalke?'
  && $calls[$start+1]['q'] === 'Nebelfalke',
  'only first page uses the established question fallback');

$outage = [];
$answers['Wikipedia'][1] = null;
test(coreui_web_research_next('Wikipedia', $outage, 4, 12) === []
  && $outage['backend_available'] === false, 'an unreachable search backend is not an empty result page');
$answers['Wikipedia'][1] = ['results'=>[]];
test(coreui_web_research_next('Wikipedia', $outage, 4, 12) === []
  && $outage['backend_available'] === true, 'a valid empty reply remains distinguishable after recovery');
$answers['Wieder da'][1] = null;
test(coreui_web_research_next('Wieder da', $outage, 4, 12) === [], 'failed request returns no sources');
$answers['Wieder da'][1] = ['results'=>[hit(101)]];
test(array_column(coreui_web_research_next('Wieder da', $outage, 4, 12), 'title') === ['Quelle 101'],
  'a temporary outage does not permanently exhaust the cursor');

$answers['Quellensuche'][1] = ['results'=>[
  ['title'=>'Wichtiger Treffer','url'=>'https://example.org/news?utm_source=test',
   'content'=>'<b>Untrusted</b> Text'],
  ['title'=>'Skript','url'=>'javascript:alert(1)','content'=>'x']
]];
$web = [];
$seen = null;
$text = ember_web_results_block('Quellensuche',
  static function(array $rows) use (&$seen): void { $seen = $rows; }, $web);
test(str_starts_with($text,'1. Wichtiger Treffer [https://example.org/news?utm_source=test]')
  && str_contains($text,'Untrusted Text') && !str_contains($text,'<b>'),
  'progressive results reuse the existing sanitized snippet formatting');
test(count($seen) === 1 && $seen[0]['title'] === 'Wichtiger Treffer'
  && $seen[0]['url'] === 'https://example.org/news?utm_source=test',
  'only real safe hits reach SSE source events');
$none = null;
ember_web_results_block('WEITER',static function(array $rows) use (&$none): void { $none = $rows; },$web);
test($none === [], 'no fabricated hits when next SearXNG page is empty');

// The visible source count must never exceed what fits in the model's
// configured WEB_MAX_CHARS budget, even when WEB_LIMIT is raised to ten.
$answers['lange Belege'][1] = ['results'=>array_map(static function(int $n): array {
  return ['title'=>"Detaillierter Eintrag {$n}",'url'=>"https://long.example/article-{$n}",
    'content'=>str_repeat("Beleg fuer Aussage {$n}. ",40)];
},range(1,10))];
$budgetSession = [];
$budgetRows = coreui_web_research_next('lange Belege',$budgetSession,10,12,430,260);
$budgetText = implode("\n",array_map(static function(array $row): string {
  static $i = 0;
  return coreui_web_research_row_text($row, ++$i);
},$budgetRows));
test(count($budgetRows) >= 1 && count($budgetRows) < 10
  && mb_strlen($budgetText,'UTF-8') <= 430,
  'adaptive batch includes full URL+snippet rows and never overflows context');
$budgetNext = coreui_web_research_next('WEITER',$budgetSession,10,12,430,260);
test(count($budgetNext) > 0
  && $budgetNext[0]['url'] === 'https://long.example/article-' . (count($budgetRows) + 1),
  'context overflow queues undelivered sources without skipping or duplication');
test(count(array_filter($calls,static fn(array $c): bool => $c['q'] === 'lange Belege')) === 1,
  'adaptive batches reuse the same provider page without another network call');

// The exact rows reported to the UI must be present in the actual model input.
// A long tenth source must remain buffered, never just be shown on screen.
$viaTool = [];
$reported = null;
$fullBlock = ember_web_results_block('lange Belege',
  static function(array $rows) use (&$reported): void { $reported = $rows; }, $viaTool);
test(is_array($reported) && count($reported) >= 1 && count($reported) < 10
  && mb_strlen($fullBlock,'UTF-8') <= ember_web_max_chars(),
  'real web tool never advertises more hits than complete model evidence');
foreach ($reported as $row) {
  test(str_contains($fullBlock, '[' . $row['url'] . ']'),
    'each UI source URL occurs completely in the model-visible block');
}


echo "CoreAI progressive Websuche: chunks, no skip, pagination, dedup, fallback and SSE OK\n";
