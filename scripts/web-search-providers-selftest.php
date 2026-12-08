<?php
declare(strict_types=1);
// CoreAI 0.8.79: the free web search fallbacks (api/web_search_providers.php), offline.
//   php scripts/web-search-providers-selftest.php
// Tavily and Ollama's web search after SearXNG and before Wikipedia: only what the Inhaber
// switched on in Admin Core, Tavily only at one credit per request, a hard limit over a rolling
// 31 days that is counted before a request and never exceeded (also with two writers), pauses for
// 401/403/429/432/433, keys sealed and never sent back, a Tavily account with pay-as-you-go
// refused, the same rows and sealed keys as the Python workers, and the wiring into the chat.
if (PHP_SAPI !== 'cli') exit(1);
// Match the fixed Python ciphertext even when an installed config.local.php
// supplies the real server password before environment defaults are applied.
define('STU_DB_PASS', 'websearch-selftest-pass');
putenv('COREUI_DB_PASS=websearch-selftest-pass');
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/coreai-websearch-providers-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
register_shutdown_function(static function () use ($tmp): void {
  foreach (glob($tmp . '/websearch/{,.}*', GLOB_BRACE) ?: [] as $f) if (is_file($f)) @unlink($f);
  @rmdir($tmp . '/websearch');
  @rmdir($tmp);
});
$cfg = ['STU_EMBER_CACHE_DIR' => $tmp, 'STU_EMBER_WEB_CACHE_TTL' => 0];
function ember_cfg(string $key, $fallback = null) { global $cfg; return $cfg[$key] ?? $fallback; }
require_once $root . '/api/console_web_search.php';

function p_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Web search providers FAIL: {$why}\n"); exit(1); }
}
function p_code(callable $fn): string {
  try { $fn(); return ''; } catch (Throwable $e) { return $e->getMessage(); }
}

const TAVILY_KEY = 'tvly-selftest0123456789abcdef';
const OLLAMA_KEY = 'ollama-selftest-key-0123456789abcdef';
// Sealed by the Python worker (tools/coreai_browse_sessions.seal) with the same server password.
const OLLAMA_SEALED_BY_PYTHON = 's1:+UB88tITfpicw5jWRRuYKetAWzXI2mQYNAV4UQiu25Pd4QOX8Ms2I84Tb2FVKdRUorMOEaC7n87WhG4dHJOb7Mh+oGEJmNXg3FNucPNc56U=';

// --- Pure rules -------------------------------------------------------------------------------
p_test(coreui_websearch_key_valid('tavily', ' ' . TAVILY_KEY . ' ') === TAVILY_KEY, 'Tavily key trimmed');
foreach (['tvly-short', 'sk-0123456789abcdef', 'tvly-0123456789 abcdef', "tvly-01234\n56789abcdef", 'tvly-0123456789<abcdef>', ''] as $bad) {
  p_test(coreui_websearch_key_valid('tavily', $bad) === '', 'bad Tavily key refused: ' . json_encode($bad));
}
p_test(coreui_websearch_key_valid('tavily', "tvly-0123456789abcdef\n") === 'tvly-0123456789abcdef', 'a pasted line break at the end is fine');
p_test(coreui_websearch_key_valid('ollama', OLLAMA_KEY) === OLLAMA_KEY && coreui_websearch_key_valid('ollama', 'short') === ''
  && coreui_websearch_key_valid('ollama', 'with space 0123456789') === '' && coreui_websearch_key_valid('bing', OLLAMA_KEY) === '',
  'Ollama key rules, unknown providers have none');
p_test(coreui_websearch_cap(null, 'tavily') === 900 && coreui_websearch_cap(null, 'ollama') === 300, 'default limits 900 and 300');
p_test(coreui_websearch_cap(5000, 'tavily') === 1000 && coreui_websearch_cap('1000', 'tavily') === 1000
  && coreui_websearch_cap(0, 'tavily') === 1 && coreui_websearch_cap('9e9', 'tavily') === 900 && coreui_websearch_cap(true, 'tavily') === 900,
  'Tavily never above 1000, the free plan of a month');

$now = gmmktime(12, 0, 0, 12, 7, 2026);
$days = ['2026-11-06' => 50, '2026-11-07' => 7, '2026-12-01' => 3, '2026-12-07' => 2, 'kaputt' => 9];
$usage = coreui_websearch_usage_decode(json_encode(['rev' => 4, 'days' => $days, 'pause' => 'nonsense', 'paused_until' => 5]));
p_test($usage['rev'] === 4 && !isset($usage['days']['kaputt']) && $usage['pause'] === '' && $usage['paused_until'] === 0,
  'usage row cleaned, unknown pauses dropped');
p_test(coreui_websearch_used($usage, $now) === 12, '31 days with today: 07.11. to 07.12., 06.11. no longer counts');
p_test(array_keys(coreui_websearch_prune($usage, $now)['days']) === ['2026-11-07', '2026-12-01', '2026-12-07'], 'old days pruned');
p_test(coreui_websearch_usage_decode('{"days":[]}')['days'] === [] && coreui_websearch_usage_decode(null)['rev'] === 0
  && coreui_websearch_usage_decode('{"days":{},"rev":"x"}')['rev'] === 0, 'empty rows from PHP ([]) and Python ({})');
p_test(coreui_websearch_blocked_reason($usage, 12, $now) === 'cap' && coreui_websearch_blocked_reason($usage, 13, $now) === '',
  'at the limit: no further request');
p_test(coreui_websearch_blocked_reason(['pause' => 'key', 'paused_until' => 0] + $usage, 900, $now) === 'paused_key'
  && coreui_websearch_blocked_reason(['pause' => 'paygo', 'paused_until' => 0] + $usage, 900, $now) === 'paused_paygo'
  && coreui_websearch_blocked_reason(['pause' => 'limit', 'paused_until' => $now + 10] + $usage, 900, $now) === 'paused_limit'
  && coreui_websearch_blocked_reason(['pause' => 'rate', 'paused_until' => $now] + $usage, 900, $now) === '',
  'pauses: key and pay-as-you-go until a new key, limit and rate until they end');
p_test(coreui_websearch_pause_until('limit', $now) === $now + 86400 && coreui_websearch_pause_until('rate', $now, 7) === $now + 30
  && coreui_websearch_pause_until('rate', $now, 120) === $now + 120 && coreui_websearch_pause_until('rate', $now, 99999) === $now + 3600
  && coreui_websearch_pause_until('rate', $now) === $now + 300, 'pause lengths');
p_test(coreui_websearch_pause_for_status('tavily', 401) === 'key' && coreui_websearch_pause_for_status('ollama', 403) === 'key'
  && coreui_websearch_pause_for_status('tavily', 429) === 'rate' && coreui_websearch_pause_for_status('tavily', 432) === 'limit'
  && coreui_websearch_pause_for_status('tavily', 433) === 'paygo' && coreui_websearch_pause_for_status('ollama', 432) === ''
  && coreui_websearch_pause_for_status('tavily', 500) === '' && coreui_websearch_pause_for_status('ollama', 402) === 'limit'
  && coreui_websearch_pause_for_status('tavily', 402) === 'limit', 'HTTP status to pause (402 Payment Required: a day)');

$body = coreui_websearch_request_body('tavily', "  Gemma   4\nModelle  ", 50);
p_test($body === ['query' => 'Gemma 4 Modelle', 'search_depth' => 'basic', 'topic' => 'general', 'max_results' => 10,
  'auto_parameters' => false, 'include_answer' => false, 'include_raw_content' => false, 'include_images' => false,
  'include_image_descriptions' => false, 'include_favicon' => false], 'Tavily: basic depth (1 credit), nothing that costs more');
p_test(!isset($body['max_age_hours']) && !isset($body['chunks_per_source']), 'no live fetch, default chunks');
p_test(coreui_websearch_request_body('ollama', 'Gemma 4', 0) === ['query' => 'Gemma 4', 'max_results' => 1]
  && mb_strlen(coreui_websearch_request_body('ollama', str_repeat('ä', 900), 5)['query'], 'UTF-8') === 400, 'Ollama body, bounded query');

$rows = coreui_websearch_rows(['results' => [
  ['title' => '<b>Gemma</b> &amp; Co', 'url' => 'https://example.com/a', 'content' => " Text\n mit  <i>Tags</i> ", 'published_date' => '2026-12-01T10:00:00Z'],
  ['title' => 'Doppelt', 'url' => 'https://example.com/a', 'content' => 'x'],
  ['title' => 'Skript', 'url' => 'javascript:alert(1)', 'content' => 'x'],
  ['title' => 'Datei', 'url' => 'file:///etc/passwd', 'content' => 'x'],
  ['title' => 'Login', 'url' => 'https://user:pass@example.com/', 'content' => 'x'],
  ['title' => '', 'url' => 'https://example.com/leer', 'content' => ''],
  'kein Treffer',
  ['title' => 'Lang', 'url' => 'https://example.org/lang', 'content' => str_repeat('a', 5000)],
]], 10);
p_test(count($rows) === 2 && $rows[0] === ['title' => 'Gemma & Co', 'url' => 'https://example.com/a', 'content' => 'Text mit Tags', 'date' => '2026-12-01']
  && mb_strlen($rows[1]['content'], 'UTF-8') === 2000 && str_ends_with($rows[1]['content'], '…'),
  'rows: http(s) only, no login in links, no duplicates, text without tags, bounded');
p_test(coreui_websearch_rows(null, 5) === [] && coreui_websearch_rows(['results' => 'x'], 5) === [], 'no list, no rows');

// --- Storage with SQLite ----------------------------------------------------------------------
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE stu_app_settings (k TEXT NOT NULL PRIMARY KEY, value TEXT NULL, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
$GLOBALS['COREUI_WEBSEARCH_NOW'] = $now;
$http = [];
$answers = [];
$GLOBALS['COREUI_WEBSEARCH_TRANSPORT'] = static function (string $method, string $url, string $key, ?array $body, int $timeout) {
  global $http, $answers;
  $http[] = ['method' => $method, 'url' => $url, 'key' => $key, 'body' => $body, 'timeout' => $timeout];
  $answer = array_shift($answers[$url]);
  return $answer ?? ['status' => 0, 'json' => null, 'retry_after' => 0, 'error' => 'no answer scripted'];
};
$TAVILY = 'https://api.tavily.com/search';
$USAGE = 'https://api.tavily.com/usage';
$OLLAMA = 'https://ollama.com/api/web_search';
$hits = static fn(string $title): array => ['status' => 200, 'retry_after' => 0, 'error' => '',
  'json' => ['results' => [['title' => $title, 'url' => 'https://example.com/' . rawurlencode($title), 'content' => 'Inhalt ' . $title]]]];
$account = static fn(int $paygo): array => ['status' => 200, 'retry_after' => 0, 'error' => '',
  'json' => ['key' => ['usage' => 12, 'limit' => null], 'account' => ['current_plan' => 'Researcher', 'plan_usage' => 12,
    'plan_limit' => 1000, 'paygo_usage' => 0, 'paygo_limit' => $paygo]]];

// Nothing switched on: nothing asked.
$found = coreui_websearch_fallback('Gemma 4', 5, 10, $pdo);
p_test($found['rows'] === [] && $found['provider'] === '' && $http === [], 'nothing set up: no request leaves the server');

// Saving: checks first, never stores a key in the clear.
p_test(p_code(fn() => coreui_websearch_admin_save($pdo, 'tavily', ['enabled' => true, 'cap' => 900])) === 'websearch_key_required',
  'switching on without a key is refused');
p_test(p_code(fn() => coreui_websearch_admin_save($pdo, 'tavily', ['enabled' => true, 'cap' => 900, 'key' => 'sk-falsch-0123456789'])) === 'websearch_key_invalid',
  'a key in the wrong form is refused without a request');
foreach ([0, 1001, '12x', -5, 2.5] as $cap) {
  p_test(p_code(fn() => coreui_websearch_admin_save($pdo, 'tavily', ['enabled' => false, 'cap' => $cap])) === 'websearch_cap_invalid',
    'limit outside 1 to 1000 refused: ' . var_export($cap, true));
}
p_test($http === [], 'no request for refused input');
$answers[$USAGE] = [['status' => 401, 'json' => ['detail' => ['error' => 'Unauthorized']], 'retry_after' => 0, 'error' => '']];
p_test(p_code(fn() => coreui_websearch_admin_save($pdo, 'tavily', ['enabled' => true, 'cap' => 900, 'key' => TAVILY_KEY])) === 'websearch_key_rejected',
  'a key Tavily rejects is not stored');
$answers[$USAGE] = [$account(100)];
p_test(p_code(fn() => coreui_websearch_admin_save($pdo, 'tavily', ['enabled' => true, 'cap' => 900, 'key' => TAVILY_KEY])) === 'websearch_paygo_enabled',
  'an account with pay-as-you-go switched on is refused');
$answers[$USAGE] = [['status' => 0, 'json' => null, 'retry_after' => 0, 'error' => 'curl_28']];
p_test(p_code(fn() => coreui_websearch_admin_save($pdo, 'tavily', ['enabled' => true, 'cap' => 900, 'key' => TAVILY_KEY])) === 'websearch_check_failed',
  'without a check (Tavily not reachable) nothing is stored');
p_test(coreui_websearch_db_get($pdo, 'websearch_tavily_key') === null, 'no key stored after refusals');
p_test(count($http) === 3 && array_unique(array_column($http, 'url')) === [$USAGE] && $http[0]['method'] === 'GET'
  && $http[0]['key'] === TAVILY_KEY, 'the check is /usage only, never a search');
$http = [];
$answers[$USAGE] = [$account(0)];
coreui_websearch_admin_save($pdo, 'tavily', ['enabled' => true, 'cap' => 2, 'key' => TAVILY_KEY]);
$sealed = (string)coreui_websearch_db_get($pdo, 'websearch_tavily_key');
p_test(str_starts_with($sealed, 's1:') && !str_contains($sealed, 'selftest') && coreui_secret_open($sealed, 'websearch-tavily') === TAVILY_KEY
  && coreui_secret_open($sealed, 'websearch-ollama') === null, 'key sealed for its purpose only');
$all = '';
foreach ($pdo->query('SELECT k, value FROM stu_app_settings')->fetchAll(PDO::FETCH_ASSOC) as $row) $all .= $row['k'] . '=' . $row['value'] . "\n";
p_test(!str_contains($all, TAVILY_KEY) && !str_contains($all, 'selftest0123'), 'the key appears nowhere in the clear');
$state = coreui_websearch_admin_state($pdo);
$stateJson = (string)json_encode($state);
p_test(!str_contains($stateJson, TAVILY_KEY) && !str_contains($stateJson, $sealed) && $state['tavily']['has_key'] === true
  && $state['tavily']['active'] === true && $state['tavily']['cap'] === 2 && $state['tavily']['used'] === 0
  && $state['tavily']['account']['plan'] === 'Researcher' && $state['tavily']['account']['paygo'] === false
  && $state['ollama']['has_key'] === false && $state['ollama']['active'] === false, 'Admin Core state without any key');

// Searching: Tavily first, counted before the request, within the hard limit.
$http = [];
$answers[$TAVILY] = [$hits('Eins'), ['status' => 0, 'json' => null, 'retry_after' => 0, 'error' => 'curl_28']];
$found = coreui_websearch_fallback('Gemma 4', 4, 10, $pdo);
p_test($found['provider'] === 'tavily' && $found['rows'][0]['title'] === 'Eins' && $found['tried'] === ['tavily' => 'ok'],
  'Tavily answers when switched on');
p_test($http[0]['url'] === $TAVILY && $http[0]['method'] === 'POST' && $http[0]['key'] === TAVILY_KEY
  && $http[0]['body']['search_depth'] === 'basic' && $http[0]['body']['auto_parameters'] === false && $http[0]['body']['max_results'] === 4
  && $http[0]['body']['query'] === 'Gemma 4', 'request: the search words, basic depth, the key only as Bearer');
p_test(coreui_websearch_used(coreui_websearch_usage($pdo, 'tavily'), $now) === 1, 'counted: 1');
$found = coreui_websearch_fallback('Timeout', 4, 10, $pdo);
p_test($found['rows'] === [] && $found['tried'] === ['tavily' => 'error']
  && coreui_websearch_used(coreui_websearch_usage($pdo, 'tavily'), $now) === 2, 'a lost answer still counts (never more than the limit)');
$before = count($http);
$found = coreui_websearch_fallback('Drei', 4, 10, $pdo);
p_test($found['rows'] === [] && $found['tried'] === ['tavily' => 'cap'] && count($http) === $before, 'at the limit: Tavily is not asked');

// Ollama behind Tavily: a key sealed by the Python worker opens here as well.
coreui_websearch_db_put($pdo, 'websearch_ollama_key', OLLAMA_SEALED_BY_PYTHON);
p_test(coreui_websearch_key($pdo, 'ollama') === ['key' => OLLAMA_KEY, 'unreadable' => false], 'Python-sealed key opens in PHP');
coreui_websearch_admin_save($pdo, 'ollama', ['enabled' => true, 'cap' => 300]);
$answers[$OLLAMA] = [$hits('Ollama-Treffer')];
$found = coreui_websearch_fallback('Drei', 4, 10, $pdo);
p_test($found['provider'] === 'ollama' && $found['tried'] === ['tavily' => 'cap', 'ollama' => 'ok']
  && end($http)['body'] === ['query' => 'Drei', 'max_results' => 4] && end($http)['key'] === OLLAMA_KEY, 'Ollama after Tavily');

// The window moves: a day 31 days back no longer counts.
$GLOBALS['COREUI_WEBSEARCH_NOW'] = $now + 31 * 86400;
$answers[$TAVILY] = [$hits('Neuer Monat')];
$found = coreui_websearch_fallback('Vier', 4, 10, $pdo);
p_test($found['provider'] === 'tavily' && coreui_websearch_used(coreui_websearch_usage($pdo, 'tavily'), $now + 31 * 86400) === 1
  && array_keys(coreui_websearch_usage($pdo, 'tavily')['days']) === [coreui_websearch_day($now + 31 * 86400)],
  'after 31 days the old requests are out of the window');
$GLOBALS['COREUI_WEBSEARCH_NOW'] = $now;
$pdo->exec("DELETE FROM stu_app_settings WHERE k = 'websearch_tavily_usage'");

// Pauses.
coreui_websearch_admin_save($pdo, 'tavily', ['enabled' => true, 'cap' => 900]);
$answers[$TAVILY] = [['status' => 432, 'json' => ['detail' => ['error' => 'plan limit']], 'retry_after' => 0, 'error' => '']];
$answers[$OLLAMA] = [$hits('Ersatz')];
$found = coreui_websearch_fallback('Pause', 4, 10, $pdo);
p_test($found['provider'] === 'ollama' && $found['tried']['tavily'] === 'http_432'
  && coreui_websearch_admin_state($pdo)['tavily']['blocked'] === 'paused_limit', '432: Tavily pauses for a day');
$before = count($http);
$answers[$OLLAMA] = [$hits('Ersatz 2')];
coreui_websearch_fallback('Pause 2', 4, 10, $pdo);
p_test(count($http) === $before + 1 && end($http)['url'] === $OLLAMA, 'while paused Tavily is not asked');
$GLOBALS['COREUI_WEBSEARCH_NOW'] = $now + 86401;
$answers[$TAVILY] = [['status' => 429, 'json' => null, 'retry_after' => 120, 'error' => '']];
$answers[$OLLAMA] = [$hits('Ersatz 3')];
coreui_websearch_fallback('Pause 3', 4, 10, $pdo);
$u = coreui_websearch_usage($pdo, 'tavily');
p_test($u['pause'] === 'rate' && $u['paused_until'] === $now + 86401 + 120, '429: pause for Retry-After');
$GLOBALS['COREUI_WEBSEARCH_NOW'] = $now + 86401 + 121;
$answers[$TAVILY] = [['status' => 433, 'json' => null, 'retry_after' => 0, 'error' => '']];
$answers[$OLLAMA] = [$hits('Ersatz 4')];
coreui_websearch_fallback('Pause 4', 4, 10, $pdo);
p_test(coreui_websearch_admin_state($pdo)['tavily']['blocked'] === 'paused_paygo', '433: pay-as-you-go limit pauses Tavily');
$GLOBALS['COREUI_WEBSEARCH_NOW'] = $now + 90 * 86400;
$answers[$OLLAMA] = [['status' => 401, 'json' => null, 'retry_after' => 0, 'error' => '']];
$before = count($http);
$found = coreui_websearch_fallback('Pause 5', 4, 10, $pdo);
p_test(count($http) === $before + 1 && end($http)['url'] === $OLLAMA && $found['tried']['tavily'] === 'paused_paygo'
  && coreui_websearch_admin_state($pdo)['ollama']['blocked'] === 'paused_key', 'pay-as-you-go stays paused; 401 pauses Ollama');
$answers[$USAGE] = [$account(0)];
coreui_websearch_admin_save($pdo, 'tavily', ['enabled' => true, 'cap' => 900, 'key' => TAVILY_KEY]);
p_test(coreui_websearch_admin_state($pdo)['tavily']['blocked'] === '', 'a saved key ends the pay-as-you-go pause');
$GLOBALS['COREUI_WEBSEARCH_NOW'] = $now;
$pdo->exec("DELETE FROM stu_app_settings WHERE k IN ('websearch_tavily_usage', 'websearch_ollama_usage')");

// Two writers on one counter: compare-and-swap, the limit holds.
coreui_websearch_admin_save($pdo, 'tavily', ['enabled' => true, 'cap' => 1000]);
$granted = 0;
for ($i = 0; $i < 1005; $i++) {
  if (coreui_websearch_reserve($pdo, 'tavily', 1000, $now) === '') $granted++;
}
p_test($granted === 1000 && coreui_websearch_used(coreui_websearch_usage($pdo, 'tavily'), $now) === 1000, 'exactly 1000 of 1005 granted');
$pdo->exec("DELETE FROM stu_app_settings WHERE k = 'websearch_tavily_usage'");
coreui_websearch_reserve($pdo, 'tavily', 1000, $now);
$interfered = false;
$result = coreui_websearch_usage_update($pdo, 'tavily', static function (array $usage) use ($pdo, $now, &$interfered): array {
  if (!$interfered) {
    $interfered = true;
    // Another process (a Python worker) counts in between.
    $pdo->exec("UPDATE stu_app_settings SET value = '" . json_encode(['rev' => 99, 'days' => [coreui_websearch_day($now) => 7]])
      . "' WHERE k = 'websearch_tavily_usage'");
  }
  $usage['days'][coreui_websearch_day($now)] = (int)($usage['days'][coreui_websearch_day($now)] ?? 0) + 1;
  return $usage;
});
p_test($result['days'][coreui_websearch_day($now)] === 8 && $result['rev'] === 100
  && coreui_websearch_used(coreui_websearch_usage($pdo, 'tavily'), $now) === 8, 'a changed row is read again, no count is lost');
// A row written by the Python worker.
$pdo->exec("UPDATE stu_app_settings SET value = '{\"rev\":5,\"days\":{\"" . coreui_websearch_day($now) . "\":3},\"pause\":\"\",\"paused_until\":0}' WHERE k = 'websearch_tavily_usage'");
p_test(coreui_websearch_reserve($pdo, 'tavily', 4, $now) === '' && coreui_websearch_reserve($pdo, 'tavily', 4, $now) === 'cap',
  'the Python row format counts the same');
$pdo->exec("DELETE FROM stu_app_settings WHERE k = 'websearch_tavily_usage'");

// Cache: the same question again costs nothing.
$cfg['STU_EMBER_WEB_CACHE_TTL'] = 600;
$answers[$TAVILY] = [$hits('Gecacht')];
$before = count($http);
$first = coreui_websearch_fallback('Gleiche Frage', 4, 10, $pdo);
$second = coreui_websearch_fallback('gleiche   frage', 4, 10, $pdo);
p_test($first['rows'] === $second['rows'] && $second['tried'] === ['tavily' => 'cache'] && count($http) === $before + 1
  && coreui_websearch_used(coreui_websearch_usage($pdo, 'tavily'), $now) === 1, 'cached answer: no request, no count');
$cfg['STU_EMBER_WEB_CACHE_TTL'] = 0;

// Admin Core: test, unreadable key, removing.
$http = [];
$answers[$USAGE] = [$account(0)];
$test = coreui_websearch_admin_test($pdo, 'tavily');
p_test($test['ok'] === true && $test['account']['plan_limit'] === 1000 && count($http) === 1 && $http[0]['url'] === $USAGE
  && coreui_websearch_used(coreui_websearch_usage($pdo, 'tavily'), $now) === 1, 'Tavily test: /usage only, no credit, no count');
$answers[$USAGE] = [$account(50)];
$test = coreui_websearch_admin_test($pdo, 'tavily');
p_test($test['ok'] === false && $test['error'] === 'websearch_paygo_enabled' && coreui_websearch_admin_state($pdo)['tavily']['active'] === false
  && coreui_websearch_active($pdo) !== [] && !isset(coreui_websearch_active($pdo)['tavily']), 'test finds pay-as-you-go: Tavily stops');
$answers[$USAGE] = [$account(0)];
p_test(coreui_websearch_admin_test($pdo, 'tavily')['ok'] === true && isset(coreui_websearch_active($pdo)['tavily']),
  'pay-as-you-go switched off again: Tavily is used again');
$pdo->exec("DELETE FROM stu_app_settings WHERE k = 'websearch_ollama_usage'");
$answers[$OLLAMA] = [$hits('Test')];
$test = coreui_websearch_admin_test($pdo, 'ollama');
p_test($test === ['ok' => true, 'results' => 1] && coreui_websearch_used(coreui_websearch_usage($pdo, 'ollama'), $now) === 1,
  'Ollama test: one counted search');
p_test(end($http)['timeout'] === 20, 'Ollama test waits the longest allowed time (20 s)');
// 0.8.80: a failed check names its reason (HTTP status or transport error), says it counted, never carries the key.
$answers[$OLLAMA] = [['status' => 502, 'json' => null, 'retry_after' => 0, 'error' => '']];
$test = coreui_websearch_admin_test($pdo, 'ollama');
p_test($test === ['ok' => false, 'error' => 'websearch_check_failed', 'counted' => true, 'detail' => 'http_502']
  && coreui_websearch_used(coreui_websearch_usage($pdo, 'ollama'), $now) === 2, 'Ollama test HTTP 502: reason, counted');
$answers[$OLLAMA] = [['status' => 0, 'json' => null, 'retry_after' => 0, 'error' => 'curl_28']];
$test = coreui_websearch_admin_test($pdo, 'ollama');
p_test($test['detail'] === 'curl_28' && $test['counted'] === true && !str_contains((string)json_encode($test), OLLAMA_KEY),
  'Ollama test timeout: curl_28, no key in the answer');
$answers[$OLLAMA] = [['status' => 0, 'json' => null, 'retry_after' => 0, 'error' => "odd <b>text</b>\n"]];
p_test(coreui_websearch_admin_test($pdo, 'ollama')['detail'] === 'error', 'an unknown transport error is reported as a plain code');
coreui_websearch_pause($pdo, 'ollama', 'rate', $now, 60);
$before = count($http);
$test = coreui_websearch_admin_test($pdo, 'ollama');
p_test($test['error'] === 'websearch_paused_rate' && $test['counted'] === false && $test['detail'] === '' && count($http) === $before,
  'a paused Ollama check sends nothing and does not claim a counted request');
coreui_websearch_clear_pause($pdo, 'ollama');
// 402 Payment Required (Ollama account without a free web search allowance): named, a day's pause, never asked meanwhile.
$answers[$OLLAMA] = [['status' => 402, 'json' => ['error' => 'payment required'], 'retry_after' => 0, 'error' => '']];
$test = coreui_websearch_admin_test($pdo, 'ollama');
$u = coreui_websearch_usage($pdo, 'ollama');
p_test($test === ['ok' => false, 'error' => 'websearch_payment_required', 'counted' => true, 'detail' => 'http_402']
  && $u['pause'] === 'limit' && (int)$u['paused_until'] === $now + 86400, 'Ollama 402: payment required, a day\'s pause');
$before = count($http);
p_test(coreui_websearch_admin_test($pdo, 'ollama')['error'] === 'websearch_paused_limit' && count($http) === $before
  && coreui_websearch_blocked_reason(coreui_websearch_usage($pdo, 'ollama'), 300, $now + 86399) === 'paused_limit'
  && coreui_websearch_blocked_reason(coreui_websearch_usage($pdo, 'ollama'), 300, $now + 86400) === '',
  'during the 402 pause Ollama is not asked; after a day it may be asked once more');
coreui_websearch_clear_pause($pdo, 'ollama');
$answers[$USAGE] = [['status' => 503, 'json' => null, 'retry_after' => 0, 'error' => '']];
$test = coreui_websearch_admin_test($pdo, 'tavily');
p_test($test === ['ok' => false, 'error' => 'websearch_check_failed', 'detail' => 'http_503']
  && coreui_websearch_used(coreui_websearch_usage($pdo, 'tavily'), $now) === 1, 'Tavily /usage HTTP 503: reason, no count');
coreui_websearch_db_put($pdo, 'websearch_ollama_key', 's1:' . base64_encode(random_bytes(60)));
p_test(coreui_websearch_admin_state($pdo)['ollama']['key_unreadable'] === true && !isset(coreui_websearch_active($pdo)['ollama']),
  'unreadable key: not used, Admin Core says so');
p_test(p_code(fn() => coreui_websearch_admin_test($pdo, 'ollama')) === 'websearch_key_unreadable', 'test of an unreadable key');
coreui_websearch_admin_delete_key($pdo, 'tavily');
p_test(coreui_websearch_db_get($pdo, 'websearch_tavily_key') === null && coreui_websearch_config($pdo, 'tavily')['enabled'] === false
  && coreui_websearch_used(coreui_websearch_usage($pdo, 'tavily'), $now) === 1, 'removing: key gone, switched off, counter stays');
p_test(p_code(fn() => coreui_websearch_admin_save($pdo, 'bing', ['enabled' => true])) === 'websearch_provider_invalid', 'unknown provider');

// --- Wiring -----------------------------------------------------------------------------------
$chat = (string)file_get_contents($root . '/api/chat.php');
$search = substr($chat, (int)strpos($chat, 'function ember_web_search('), 2400);
p_test(strpos($search, 'coreui_websearch_fallback(') !== false && strpos($search, 'coreui_websearch_fallback(') < strpos($search, 'coreui_wikipedia_search(')
  && strpos($search, 'coreui_websearch_fallback(') > strpos($search, 'coreui_web_searxng_fetch('), 'chat search: SearXNG, then the fallbacks, then Wikipedia');
p_test(str_contains($chat, 'ember_web_search($query, 5, 12, $newsSearch, false, false);'), 'news check never spends the free requests');
$research = (string)file_get_contents($root . '/api/console_web_research.php');
p_test(strpos($research, 'coreui_websearch_fallback(') < strpos($research, 'coreui_wikipedia_search(') && str_contains($research, "\$cursor['fallback'] = true;"),
  'research cursor: once per query, before Wikipedia');
p_test(str_contains((string)file_get_contents($root . '/api/console_web_search.php'), "require_once __DIR__ . '/web_search_providers.php';"),
  'loaded with the search layer');
$admin = (string)file_get_contents($root . '/api/admin.php');
$block = substr($admin, (int)strpos($admin, "if (\$action === 'websearch_save' ||"), 2600);
p_test(str_contains($block, "if (\$actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);")
  && strpos($admin, "if (\$action === 'websearch_save' ||") > strpos($admin, 'stu_require_csrf();')
  && !preg_match("~coreui_admin_audit\([^;]*'key'\s*=>~", $block), 'Admin Core: Inhaber only, CSRF, no key in the audit');
$get = substr($admin, (int)strpos($admin, "if (\$action === 'websearch_settings')"), 300);
p_test(str_contains($get, "\$actorLevel !== 0"), 'reading the settings: Inhaber only');
$store = (string)file_get_contents($root . '/api/console_work_store.php');
p_test(str_contains($store, "['searxng','wikipedia','tavily','ollama']"), 'work events keep tavily and ollama as search sources');

echo "CoreAI web search providers 0.8.79: Tavily and Ollama as free fallbacks, hard 31-day limits, pauses, sealed keys OK\n";
