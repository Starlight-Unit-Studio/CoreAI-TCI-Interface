<?php
declare(strict_types=1);
// CoreAI 0.8.59: the search layer under Mara's web search (api/console_web_search.php), offline.
// Blocked engines are named instead of "no hits", Wikipedia answers directly when SearXNG finds
// nothing or is down, repeated requests come from the cache, and requests keep their distance.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
$chat = (string)file_get_contents($root . '/api/chat.php');
$tmp = sys_get_temp_dir() . '/coreai-websearch-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
register_shutdown_function(static function () use ($tmp): void {
  foreach (glob($tmp . '/websearch/{,.}*', GLOB_BRACE) ?: [] as $f) if (is_file($f)) @unlink($f);
  @rmdir($tmp . '/websearch');
  @rmdir($tmp);
});

$cfg = ['STU_EMBER_CACHE_DIR'=>$tmp, 'STU_EMBER_WEB_CACHE_TTL'=>0, 'STU_EMBER_WEB_MIN_INTERVAL_MS'=>0,
  'STU_EMBER_WEB_WIKIPEDIA'=>true];
function ember_cfg(string $key, $fallback = null) { global $cfg; return $cfg[$key] ?? $fallback; }
function ember_web_enabled(): bool { return true; }
function ember_weather_live_sources(string $query): array { return []; }

$calls = [];
$searx = [];   // query => response (null: not reachable)
$wiki = [];    // "lang:words" => response
function ember_http_get_json(string $url, int $timeout = 6, string $userAgent = ''): ?array {
  global $calls, $searx, $wiki;
  $host = (string)parse_url($url, PHP_URL_HOST);
  parse_str((string)parse_url($url, PHP_URL_QUERY), $args);
  if (str_ends_with($host, '.wikipedia.org')) {
    $lang = explode('.', $host)[0];
    $calls[] = ['wiki', $lang, (string)($args['gsrsearch'] ?? ''), $userAgent, microtime(true)];
    return $wiki[$lang . ':' . ($args['gsrsearch'] ?? '')] ?? ['batchcomplete'=>true];
  }
  $calls[] = ['searx', (int)($args['pageno'] ?? 0), (string)($args['q'] ?? ''), $userAgent, microtime(true), $args];
  $q = (string)($args['q'] ?? '');
  return array_key_exists($q, $searx) ? $searx[$q] : ['results'=>[]];
}
foreach (['ember_web_url', 'ember_web_limit', 'ember_web_timeout', 'ember_web_max_chars', 'ember_web_snippet_chars',
  'ember_web_query_variants', 'ember_web_url_key', 'ember_web_clean_rows', 'ember_web_search', 'ember_web_results_block'] as $fn) {
  if (preg_match('~^function ' . $fn . '\(.*?^}~ms', $chat, $m) !== 1) { fwrite(STDERR, "missing {$fn}\n"); exit(1); }
  eval($m[0]);
}
require_once $root . '/api/console_web_research.php';
require_once $root . '/api/console_work_store.php';

function t(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Web search fallback FAIL: {$why}\n"); exit(1); }
}
function kinds(): array { global $calls; return array_map(static fn(array $c): string => $c[0] . ':' . $c[2], $calls); }

// The operator's measurement of 04.12.2026 (port 8888): every engine refused, zero hits.
$probe = ['query'=>'stargate sg1 daniel jackson', 'number_of_results'=>0, 'results'=>[],
  'unresponsive_engines'=>[['brave','too many requests'], ['duckduckgo','CAPTCHA'],
    ['google cse','too many requests'], ['startpage','Suspended: CAPTCHA']]];

// 1. SearXNG's reasons as short codes.
foreach (['too many requests'=>'too_many_requests', 'CAPTCHA'=>'captcha', 'Suspended: CAPTCHA'=>'suspended',
  'Suspended: too many requests'=>'suspended', 'timeout'=>'timeout', 'HTTP error'=>'error', 'access denied'=>'access_denied',
  'HTTP error 403'=>'access_denied', 'HTTP error 429'=>'too_many_requests', ''=>'error'] as $reason => $code) {
  t(coreui_web_block_code($reason) === $code, "reason '{$reason}' is {$code}");
}
$blocked = coreui_web_blocked_engines($probe);
t($blocked === [['engine'=>'brave','code'=>'too_many_requests'], ['engine'=>'duckduckgo','code'=>'captcha'],
  ['engine'=>'google_cse','code'=>'too_many_requests'], ['engine'=>'startpage','code'=>'suspended']], 'blocked engines parsed');
t(coreui_web_blocked_engines(['results'=>[]]) === [] && coreui_web_blocked_engines(null) === []
  && coreui_web_blocked_engines(['unresponsive_engines'=>'brave']) === [], 'no list, no blocked engines');
t(coreui_web_blocked_engines(['unresponsive_engines'=>[[str_repeat('x', 40), 'CAPTCHA'], [7, 'CAPTCHA'], ['', 'x'],
  ['<script>', 'CAPTCHA'], ['qwant', ['nested']]]]) === [['engine'=>'script','code'=>'captcha'], ['engine'=>'qwant','code'=>'error']],
  'odd names are cleaned or dropped, odd reasons are errors');
$meta = coreui_web_blocked_meta($blocked);
t($meta === 'brave:too_many_requests/duckduckgo:captcha/google_cse:too_many_requests/startpage:suspended', 'meta string: ' . $meta);
$many = array_map(static fn(int $i): array => ['engine'=>'engine' . $i, 'code'=>'too_many_requests'], range(1, 12));
t(strlen(coreui_web_blocked_meta($many)) <= 110 && str_ends_with(coreui_web_blocked_meta($many), ':too_many_requests'),
  'meta string fits 110 characters with whole entries only');
t(coreui_web_blocked_text($blocked)
  === 'Brave (zu viele Anfragen), DuckDuckGo (CAPTCHA), Google CSE (zu viele Anfragen), Startpage (nach CAPTCHA pausiert)',
  'German text names the engines and the reason');
t(coreui_web_blocked_merge([['engine'=>'brave','code'=>'captcha']], [['engine'=>'brave','code'=>'too_many_requests'],
  ['engine'=>'qwant','code'=>'timeout']]) === [['engine'=>'brave','code'=>'too_many_requests'], ['engine'=>'qwant','code'=>'timeout']],
  'merge keeps one entry per engine');

// 2. Work events keep only well-formed values.
$safe = coreui_work_safe_meta(['blocked_engines'=>$meta, 'search_provider'=>'wikipedia', 'knowledge_hits'=>0]);
t(($safe['blocked_engines'] ?? '') === $meta && ($safe['search_provider'] ?? '') === 'wikipedia', 'valid meta kept');
foreach (['Brave:captcha', 'brave:captcha/', 'brave:password', 'brave captcha', 'brave:captcha/x:y', '../etc:captcha'] as $bad) {
  t(!isset(coreui_work_safe_meta(['blocked_engines'=>$bad])['blocked_engines']), "invalid blocked_engines '{$bad}' dropped");
}
t(!isset(coreui_work_safe_meta(['search_provider'=>'google'])['search_provider']), 'unknown search provider dropped');

// 3. Wikipedia rows: search order, plain text, links only to the article on Wikipedia itself.
$pages = ['query'=>['pages'=>[
  ['pageid'=>2, 'index'=>2, 'title'=>'Stargate – Kommando SG-1', 'extract'=>'Eine <b>Fernsehserie</b> &amp; mehr.',
    'fullurl'=>'https://de.wikipedia.org/wiki/Stargate_%E2%80%93_Kommando_SG-1'],
  ['pageid'=>1, 'index'=>1, 'title'=>'Daniel Jackson (Stargate)', 'extract'=>"Dr. Daniel Jackson ist\neine Figur.",
    'fullurl'=>'https://evil.example/wiki/Daniel'],
  ['index'=>3, 'title'=>'Fehlt', 'missing'=>true],
  ['index'=>4, 'extract'=>'ohne Titel'],
]]];
$rows = coreui_wikipedia_rows($pages, 'de', 5);
t(array_column($rows, 'title') === ['Daniel Jackson (Stargate) (Wikipedia)', 'Stargate – Kommando SG-1 (Wikipedia)'],
  'rows in search order, missing and untitled pages skipped');
t($rows[0]['url'] === 'https://de.wikipedia.org/wiki/Daniel_Jackson_(Stargate)', 'a foreign link is replaced by the article URL');
t($rows[0]['content'] === 'Dr. Daniel Jackson ist eine Figur.' && $rows[1]['content'] === 'Eine Fernsehserie & mehr.'
  && $rows[0]['date'] === '', 'plain text without HTML and entities, no invented date');
t(coreui_wikipedia_rows($pages, 'fr', 5) === [] && coreui_wikipedia_rows(['error'=>'x'], 'de', 5) === []
  && count(coreui_wikipedia_rows($pages, 'de', 1)) === 1, 'only de/en, bad answers give nothing, limit holds');

// 4. A blocked search: the step names the engines, then Wikipedia answers directly.
$searx['stargate sg1 daniel jackson'] = $probe;
$wiki['de:stargate sg1 daniel jackson'] = $pages;
$state = [];
$calls = [];
$found = coreui_web_research_next('stargate sg1 daniel jackson', $state, 4, 12);
t(kinds() === ['searx:stargate sg1 daniel jackson', 'wiki:stargate sg1 daniel jackson'], 'SearXNG first, then Wikipedia: ' . json_encode(kinds()));
t(array_column($found, 'url') === ['https://de.wikipedia.org/wiki/Daniel_Jackson_(Stargate)',
  'https://de.wikipedia.org/wiki/Stargate_%E2%80%93_Kommando_SG-1'], 'Wikipedia rows reach the step');
t(($state['search_provider'] ?? '') === 'wikipedia' && count($state['blocked']) === 4
  && $state['backend_available'] === true, 'state names Wikipedia and the four blocked engines');
t(str_starts_with((string)$calls[1][3], 'CoreAI-TCI-Interface/')
  && str_contains((string)$calls[1][3], 'github.com/Starlight-Unit-Studio/CoreAI-TCI-Interface'), 'Wikipedia sees a named client');
t(coreui_web_research_reason($state, true) === '', 'hits from Wikipedia are an ordinary step');
$calls = [];
t(coreui_web_research_next('WEITER', $state, 4, 12) === [] && $calls === [], 'the query is done: no request loops');

// Blocked and Wikipedia without an article: an honest reason and text for the Core.
$searx['Nebelfalke Quartier'] = $probe;
$state = [];
$calls = [];
t(coreui_web_research_next('Nebelfalke Quartier', $state, 4, 12) === [], 'nothing anywhere');
t(kinds() === ['searx:Nebelfalke Quartier', 'wiki:Nebelfalke Quartier', 'wiki:Nebelfalke Quartier']
  && $calls[1][1] === 'de' && $calls[2][1] === 'en', 'Wikipedia in German, then English');
t(coreui_web_research_reason($state, false) === 'research_search_engines_blocked', 'blocked, not "no hits"');
$text = coreui_web_research_miss_text($state);
t(str_contains($text, 'Die Suchmaschinen haben diese Suche abgewiesen: Brave (zu viele Anfragen), DuckDuckGo (CAPTCHA)')
  && str_contains($text, 'Auch Wikipedia hatte keinen passenden Artikel.') && str_contains($text, 'statt Fakten zu raten'),
  'the Core reads what happened: ' . $text);

// An ordinary empty page stays "no hits".
$state = [];
coreui_web_research_next('qqqzzz', $state, 4, 12);
t(coreui_web_research_reason($state, false) === 'research_no_search_results'
  && str_contains(coreui_web_research_miss_text($state), 'keine weiteren neuen, verwertbaren Treffer'), 'empty without blocks');

// 5. SearXNG not reachable: Wikipedia answers, and the outage is still reported.
$searx['Daniel Jackson'] = null;
$wiki['de:Daniel Jackson'] = $pages;
$state = [];
$calls = [];
$found = coreui_web_research_next('Daniel Jackson', $state, 4, 12);
t(count($found) === 2 && $state['backend_available'] === false && $state['search_provider'] === 'wikipedia',
  'outage: Wikipedia rows, outage kept');
t(coreui_web_research_reason($state, true) === 'research_search_backend_unavailable', 'the outage note stays');
$searx['Daniel Jackson'] = ['results'=>[['title'=>'Wieder da', 'url'=>'https://example.org/back', 'content'=>'x']]];
$calls = [];
t(array_column(coreui_web_research_next('WEITER', $state, 4, 12), 'title') === ['Wieder da'] && kinds() === ['searx:Daniel Jackson'],
  'after an outage the next step asks SearXNG again, Wikipedia only once');

// 6. Wikipedia can be switched off.
$cfg['STU_EMBER_WEB_WIKIPEDIA'] = false;
$state = [];
$calls = [];
coreui_web_research_next('Nebelfalke Quartier', $state, 4, 12);
t(kinds() === ['searx:Nebelfalke Quartier'] && $state['search_provider'] === 'searxng', 'switched off: no Wikipedia request');
$cfg['STU_EMBER_WEB_WIKIPEDIA'] = true;

// 7. The single search ([WEB:] in the global channel, news) reports the same.
$calls = [];
$rows = ember_web_search('stargate sg1 daniel jackson', 4, 5, $info);
t(count($rows) === 2 && $info['search_provider'] === 'wikipedia' && count($info['blocked']) === 4
  && $info['backend_available'] === true, 'single search: blocked engines and Wikipedia rows');
$calls = [];
t(ember_web_search('stargate sg1 daniel jackson', 4, 5, $info, false) === [] && kinds() === ['searx:stargate sg1 daniel jackson']
  && count($info['blocked']) === 4, 'without Wikipedia (the news check): SearXNG alone');
// 0.8.79: and never spends the free fallbacks' requests (sixth argument false).
t(str_contains($chat, '$rows = ember_web_search($query, 5, 12, $newsSearch, false, false);'),
  'the news check never takes Wikipedia articles as news and never asks the free fallbacks');
$searx['Gemma 4'] = ['results'=>[['title'=>'Gemma', 'url'=>'https://ollama.com/library/gemma4', 'content'=>'Core']]];
$calls = [];
t(array_column(ember_web_search('Gemma 4', 4, 5, $info), 'title') === ['Gemma'] && $info['search_provider'] === 'searxng'
  && kinds() === ['searx:Gemma 4'], 'hits from SearXNG need no Wikipedia');

// 8. Cache: the same request within the TTL costs no request; empty pages are never cached.
$cfg['STU_EMBER_WEB_CACHE_TTL'] = 600;
$calls = [];
$a = coreui_web_searxng_fetch('Gemma 4', 1, 5);
$b = coreui_web_searxng_fetch('Gemma 4', 1, 5);
t(count($calls) === 1 && $a['results'] === $b['results'], 'second request from the cache');
$files = glob($tmp . '/websearch/*.json') ?: [];
t(count($files) === 1 && preg_match('~/[a-f0-9]{40}\.json$~', $files[0]) === 1, 'one cache file named by a hash');
t(!str_contains((string)file_get_contents($files[0]), 'Gemma 4'), 'the cache holds results, not the question');
touch($files[0], time() - 700);
coreui_web_searxng_fetch('Gemma 4', 1, 5);
t(count($calls) === 2, 'an old page is fetched again');
$calls = [];
$before = count(glob($tmp . '/websearch/*.json') ?: []);
coreui_web_searxng_fetch('stargate sg1 daniel jackson', 1, 5);
coreui_web_searxng_fetch('stargate sg1 daniel jackson', 1, 5);
t(count($calls) === 2 && count(glob($tmp . '/websearch/*.json') ?: []) === $before,
  'a blocked, empty page is never written to the cache');
$calls = [];
coreui_wikipedia_search('Daniel Jackson', 4, 5);
coreui_wikipedia_search('Daniel Jackson', 4, 5);
t(count($calls) === 1, 'Wikipedia answers are cached too');
file_put_contents($tmp . '/websearch/' . sha1('x') . '.json', '{"results":[{"title":"t","url":"https://evil.example/","content":"c"}]}');
file_put_contents($tmp . '/x.json', '{"results":[{"title":"t","url":"https://evil.example/","content":"c"}]}');
t(coreui_web_cache_read(sha1('x'), 600) !== null && coreui_web_cache_read('../x', 600) === null,
  'cache keys are hashes only, never a path out of the folder');
@unlink($tmp . '/x.json');
$cfg['STU_EMBER_WEB_CACHE_TTL'] = 0;

// News searches request a recent news category and have a separate cache key.
$cfg['STU_EMBER_WEB_CACHE_TTL'] = 600;
$calls = [];
coreui_web_searxng_fetch('Gemma 4', 1, 5, true);
coreui_web_searxng_fetch('Gemma 4', 1, 5, true);
t(count($calls) === 1 && ($calls[0][5]['categories'] ?? '') === 'news'
  && ($calls[0][5]['time_range'] ?? '') === 'month', 'news search has a dedicated fresh category and cache entry');
$cfg['STU_EMBER_WEB_CACHE_TTL'] = 0;

// 9. Pacing: two requests keep the minimum distance; the lock file holds a time, nothing else.
$cfg['STU_EMBER_WEB_MIN_INTERVAL_MS'] = 300;
$calls = [];
coreui_web_searxng_fetch('eins', 1, 5);
coreui_web_searxng_fetch('zwei', 1, 5);
$gap = $calls[1][4] - $calls[0][4];
t($gap >= 0.28, 'requests 300 ms apart, measured ' . round($gap * 1000) . ' ms');
t(preg_match('~^[0-9]+\.[0-9]{3}$~', (string)file_get_contents($tmp . '/websearch/pace')) === 1, 'pace file holds a time');
$start = microtime(true);
coreui_wikipedia_search('Pause', 4, 5);
t(microtime(true) - $start < 0.25, 'Wikipedia is not held back by the SearXNG distance');
$cfg['STU_EMBER_WEB_MIN_INTERVAL_MS'] = 0;

// 10. Mara's web step records what happened and tells the Core.
// 0.9.35: the whole tool function up to the next one, not a fixed slice (the goals step in front of the web step grew).
$toolStart = (int)strpos($chat, 'function ember_agent_run_tool(');
$toolEnd = strpos($chat, "\nfunction ", $toolStart + 10);
$tool = substr($chat, $toolStart, $toolEnd === false ? null : $toolEnd - $toolStart);
t(str_contains($tool, "'blocked_engines'=>\$blocked") && str_contains($tool, "'search_provider'=>")
  && str_contains($tool, 'coreui_web_research_reason(') && str_contains($tool, 'coreui_web_research_miss_text('),
  'the web step uses the new reasons and text');
t(str_contains($chat, "require_once __DIR__ . '/console_web_research.php'")
  && str_contains((string)file_get_contents($root . '/api/console_web_research.php'), "require_once __DIR__ . '/console_web_search.php'"),
  'the search layer is loaded with the chat');

echo "CoreAI web search 0.8.59: blocked engines named, Wikipedia directly, cache and pacing OK\n";
