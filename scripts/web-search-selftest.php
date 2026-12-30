<?php
declare(strict_types=1);
// CoreAI 0.5.77: Maras Websuche gehaertet. Offline with a scripted SearXNG:
// a question that finds nothing is searched again with its key words, the
// same page with tracking parameters counts once, snippets lose HTML and
// entities, only http(s) links survive, and Mara sees the date of a hit.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
$chat = (string)file_get_contents($root . '/api/chat.php');

$calls = [];
$answers = [];
// This test scripts SearXNG answer by answer; the 0.8.59 cache, pacing and Wikipedia
// fallback have their own test (scripts/web-search-fallback-selftest.php).
function ember_cfg(string $key, $default = null) {
  return ['STU_EMBER_WEB_CACHE_TTL'=>0, 'STU_EMBER_WEB_MIN_INTERVAL_MS'=>0, 'STU_EMBER_WEB_WIKIPEDIA'=>false][$key] ?? $default;
}
require_once $root . '/api/console_web_search.php';
function ember_web_enabled(): bool { return true; }
function ember_http_get_json(string $url, int $timeout = 6): ?array {
  global $calls, $answers;
  parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
  $calls[] = $q['q'] ?? '';
  return array_shift($answers);
}
foreach (['ember_web_url', 'ember_web_limit', 'ember_web_timeout', 'ember_web_max_chars', 'ember_web_snippet_chars',
  'ember_web_query_variants', 'ember_web_url_key', 'ember_web_clean_rows', 'ember_web_search', 'ember_web_results_block',
  // 0.9.69: the hint for the personal TCI's weather search without a place ('' in Mara's chats, as here).
  'ember_weather_miss_hint'] as $fn) {
  if (preg_match('~^function ' . $fn . '\(.*?^}~ms', $chat, $m) !== 1) { fwrite(STDERR, "missing {$fn}\n"); exit(1); }
  eval($m[0]);
}

// 0.6.22: live weather (api/weather_live.php); the sources are scripted here.
require_once $root . '/api/weather_live.php';
$weather = [];
$weatherAsked = [];
function ember_weather_live_sources(string $query): array {
  global $weather, $weatherAsked;
  $weatherAsked[] = $query;
  return coreui_weather_is_query($query) ? $weather : [];
}

function web_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Web search FAIL: {$why}\n"); exit(1); }
}

// Key words of a question.
web_test(ember_web_query_variants('Wie ist das Wetter morgen in Mönchengladbach?')
  === ['Wie ist das Wetter morgen in Mönchengladbach?', 'Wetter morgen Mönchengladbach'], 'question to key words');
web_test(ember_web_query_variants('gemma4 12b') === ['gemma4 12b'], 'key words stay as they are');
web_test(ember_web_query_variants('"Gemma 4" Größe') === ['"Gemma 4" Größe', 'Gemma 4 Größe'], 'numbers stay');
web_test(ember_web_query_variants('  ') === [], 'empty');
web_test(count(explode(' ', ember_web_query_variants(str_repeat('Wort ', 3) . 'eins zwei drei vier fuenf sechs sieben acht neun')[1])) === 8,
  'at most eight key words');

// The same page counts once.
web_test(ember_web_url_key('https://www.Example.org/a/?utm_source=x&b=2&a=1#top') === 'example.org/a?a=1&b=2', 'url key');
$rows = ember_web_clean_rows([
  ['title'=>'Gemma &amp; Co', 'url'=>'https://ollama.com/library/gemma4?utm_source=searx', 'content'=>'<b>12b</b>  braucht&nbsp;8 GB',
   'publishedDate'=>'2026-10-20T08:00:00'],
  ['title'=>'Doppelt', 'url'=>'https://www.ollama.com/library/gemma4/', 'content'=>'gleiches Ziel'],
  ['title'=>'Skript', 'url'=>'javascript:alert(1)', 'content'=>'x'],
  ['title'=>'', 'url'=>'https://leer.example/', 'content'=>''],
  'kaputt',
  ['title'=>'Zweite Seite', 'url'=>'https://blog.example/gemma', 'content'=>'Test', 'publishedDate'=>'kein Datum'],
], 5);
web_test(count($rows) === 2, 'duplicates, scripts and empty rows removed');
web_test($rows[0] === ['title'=>'Gemma & Co', 'url'=>'https://ollama.com/library/gemma4?utm_source=searx', 'content'=>'12b braucht 8 GB',
  'date'=>'2026-10-20'], 'snippet without HTML, with date');
web_test(!str_contains($rows[0]['content'], '<') && !str_contains($rows[0]['title'], '&amp;'), 'no tags or entities');
web_test($rows[1]['date'] === '', 'unknown date stays empty');
web_test(count(ember_web_clean_rows(array_fill(0, 9, ['title'=>'x', 'url'=>'', 'content'=>'y']), 5)) === 1, 'same title without link once');

// A question that finds nothing is searched again with its key words.
$answers = [['results'=>[]], ['results'=>[['title'=>'Wetter Mönchengladbach', 'url'=>'https://wetter.example/mg', 'content'=>'12 Grad']]]];
$calls = [];
$found = ember_web_search('Wie ist das Wetter morgen in Mönchengladbach?', 4, 5);
web_test($calls === ['Wie ist das Wetter morgen in Mönchengladbach?', 'Wetter morgen Mönchengladbach'] && count($found) === 1,
  'second try with key words');
$answers = [['results'=>[['title'=>'T', 'url'=>'https://a.example/', 'content'=>'c']]]];
$calls = [];
ember_web_search('Wie ist das Wetter?', 4, 5);
web_test(count($calls) === 1, 'no second search when the first finds something');
$answers = [null, null];
$calls = [];
web_test(ember_web_search('Was ist Nebelfalke?', 4, 5) === [] && count($calls) === 2, 'nothing anywhere: empty');

// Mara sees the date of a hit.
$answers = [['results'=>[['title'=>'Ollama 0.13', 'url'=>'https://ollama.com/blog', 'content'=>'neu', 'publishedDate'=>'2026-10-27']]]];
$block = ember_web_results_block('ollama neu');
web_test(str_starts_with($block, '1. Ollama 0.13 (vom 2026-10-27) [https://ollama.com/blog]'), 'date in the results block: ' . $block);

echo "CoreAI web search: key words retry, no duplicates, clean snippets, dates OK\n";

$answers = [['results'=>[['title'=>'Quelle', 'url'=>'https://example.org/page', 'content'=>'Text']]]];
$seenRows = null;
ember_web_results_block('Quelle', static function(array $rows) use (&$seenRows): void { $seenRows = $rows; });
web_test(is_array($seenRows) && count($seenRows) === 1 && $seenRows[0]['url'] === 'https://example.org/page', 'real result callback for activity cards');
$answers = [null];
ember_web_results_block('leer', static function(array $rows) use (&$seenRows): void { $seenRows = $rows; });
web_test($seenRows === [], 'no invented cards for empty results');

// 0.6.22: a weather question gets live data, old search snippets are not asked.
$weather = [['title' => 'WDR Wetter, Vorhersage fuer Nordrhein-Westfalen', 'url' => COREUI_WEATHER_WDR_URL,
  'content' => "Heute: Regen, 9 Grad", 'date' => '2026-11-06']];
$calls = [];
$answers = [['results'=>[['title'=>'Wetter alt', 'url'=>'https://wetter.example/alt', 'content'=>'28 Grad im Juli']]]];
$seenRows = null;
$block = ember_web_results_block('Wetter Bergisch Gladbach heute', static function(array $rows) use (&$seenRows): void { $seenRows = $rows; });
web_test($calls === [] && str_starts_with($block, 'LIVE-WETTER') && str_contains($block, '9 Grad') && !str_contains($block, '28 Grad')
  && $seenRows === $weather, 'weather: live sources instead of the search, shown as sources in the work path');
$weather = [];
$block = ember_web_results_block('Wetter Atlantis heute');
web_test(count($calls) === 1 && str_contains($block, '28 Grad'), 'no live source answered: the normal search');
web_test(end($weatherAsked) === 'Wetter Atlantis heute', 'every web step asks for live weather first');
echo "CoreAI web search: live weather before old snippets OK\n";
