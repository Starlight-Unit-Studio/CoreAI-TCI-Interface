<?php
declare(strict_types=1);

/*
 * CoreAI 0.8.79: free fallbacks for Mara's web search (chat web tool, [WEB:] marker, the web
 * step of the agent loop, Browser Research and Deep Research through the Python twin
 * tools/coreai_web_providers.py).
 *
 * Order: SearXNG (local, unlimited) first. Only when it finds nothing, is blocked or cannot be
 * reached: Tavily, then Ollama's web search, then Wikipedia (free, no key). A provider is asked
 * only when the Inhaber switched it on in Admin Core > Betrieb and entered its key there.
 *
 * Never paid:
 *   - Tavily: only search_depth "basic" (1 credit), auto_parameters off (it may switch to the
 *     2-credit depth), no answer, no raw content, no images, no live fetch. Saving a key asks
 *     Tavily's /usage first and refuses a key whose account has pay-as-you-go switched on.
 *     HTTP 433 (pay-as-you-go limit) pauses Tavily until a key is saved again.
 *   - A hard limit per provider over a rolling 31 days (Tavily at most 1000, the free plan's
 *     monthly credits; default 900). The counter counts a request before it is sent and never
 *     gives it back, so a lost answer cannot lead to more requests than the limit. Any 31 days
 *     cover a whole billing month, so CoreAI never uses more than the free credits of a month.
 *   - 432 (plan limit) pauses for a day, 429 for the time Tavily or Ollama asks (at most an
 *     hour), 401 and 403 until a new key is saved.
 *
 * The keys are sealed with api/secret_box.php (AES-256-GCM, key derived from the server
 * configuration), never sent back to the page and never logged. Only the search words leave
 * the server; the answers are cached like SearXNG pages, so the same question within the cache
 * time costs nothing.
 *
 * Storage (stu_app_settings, no migration):
 *   websearch_<p>_key     sealed key ('' or no row: none)
 *   websearch_<p>_config  {"enabled":bool,"cap":int,"account":{...},"updated_at":"..."}
 *   websearch_<p>_usage   {"rev":int,"days":{"YYYY-MM-DD":n},"pause":"","paused_until":int}
 * The usage row is changed only by compare-and-swap on its whole value (with a revision that
 * always grows), so PHP and the Python workers share one counter without a lock.
 */

require_once __DIR__ . '/secret_box.php';

const COREUI_WEBSEARCH_WINDOW_DAYS = 31;
const COREUI_WEBSEARCH_ORDER = ['tavily', 'ollama'];
const COREUI_WEBSEARCH_PROVIDERS = [
  'tavily' => ['label' => 'Tavily', 'cap_default' => 900, 'cap_max' => 1000,
    'search_url' => 'https://api.tavily.com/search', 'usage_url' => 'https://api.tavily.com/usage'],
  'ollama' => ['label' => 'Ollama-Websuche', 'cap_default' => 300, 'cap_max' => 1000,
    'search_url' => 'https://ollama.com/api/web_search', 'usage_url' => ''],
];
const COREUI_WEBSEARCH_PAUSES = ['key', 'limit', 'paygo', 'rate'];
const COREUI_WEBSEARCH_MAX_RESULTS = 10;
const COREUI_WEBSEARCH_CONTENT_CHARS = 2000;

function coreui_websearch_provider_valid(string $provider): bool {
  return isset(COREUI_WEBSEARCH_PROVIDERS[$provider]);
}

function coreui_websearch_setting(string $provider, string $part): string {
  return 'websearch_' . $provider . '_' . $part;
}

function coreui_websearch_purpose(string $provider): string {
  return 'websearch-' . $provider;
}

/** A key as pasted (pure): Tavily "tvly-...", Ollama printable without spaces; '' when not. */
function coreui_websearch_key_valid(string $provider, string $value): string {
  $key = trim($value);
  if ($provider === 'tavily') return preg_match('~^tvly-[A-Za-z0-9_-]{8,200}$~D', $key) === 1 ? $key : '';
  if ($provider === 'ollama') return preg_match('~^[\x21-\x7e]{16,400}$~D', $key) === 1 ? $key : '';
  return '';
}

/** The limit the Inhaber chose, within 1 and the provider's maximum (pure). */
function coreui_websearch_cap($value, string $provider): int {
  $spec = COREUI_WEBSEARCH_PROVIDERS[$provider];
  if (!is_int($value) && !(is_string($value) && preg_match('~^\s*\d{1,6}\s*$~D', $value) === 1)) return (int)$spec['cap_default'];
  return max(1, min((int)$spec['cap_max'], (int)$value));
}

// ----------------------------------------------------------------------------- usage (pure)

function coreui_websearch_day(int $ts): string {
  return gmdate('Y-m-d', $ts);
}

/** The usage row as stored, cleaned (pure). */
function coreui_websearch_usage_decode(?string $raw): array {
  $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
  $out = ['rev' => 0, 'days' => [], 'pause' => '', 'paused_until' => 0];
  if (!is_array($data)) return $out;
  $out['rev'] = max(0, (int)($data['rev'] ?? 0));
  if (is_array($data['days'] ?? null)) {
    foreach ($data['days'] as $day => $count) {
      if (is_string($day) && preg_match('~^\d{4}-\d{2}-\d{2}$~D', $day) === 1 && is_numeric($count)) {
        $out['days'][$day] = max(0, (int)$count);
      }
    }
  }
  $pause = (string)($data['pause'] ?? '');
  if (in_array($pause, COREUI_WEBSEARCH_PAUSES, true)) {
    $out['pause'] = $pause;
    $out['paused_until'] = max(0, (int)($data['paused_until'] ?? 0));
  }
  return $out;
}

/** Requests in the last 31 days, today included (pure). */
function coreui_websearch_used(array $usage, int $now): int {
  $from = coreui_websearch_day($now - (COREUI_WEBSEARCH_WINDOW_DAYS - 1) * 86400);
  $to = coreui_websearch_day($now);
  $sum = 0;
  foreach ((array)($usage['days'] ?? []) as $day => $count) {
    if ((string)$day >= $from && (string)$day <= $to) $sum += max(0, (int)$count);
  }
  return $sum;
}

/** Only the days inside the window stay (pure). */
function coreui_websearch_prune(array $usage, int $now): array {
  $from = coreui_websearch_day($now - (COREUI_WEBSEARCH_WINDOW_DAYS - 1) * 86400);
  $days = [];
  foreach ((array)($usage['days'] ?? []) as $day => $count) {
    if ((string)$day >= $from) $days[(string)$day] = (int)$count;
  }
  ksort($days);
  $usage['days'] = $days;
  return $usage;
}

/**
 * Why a provider must not be asked now (pure): '' when it may, 'cap' at the limit,
 * 'paused_key' / 'paused_paygo' until a key is saved, 'paused_limit' / 'paused_rate' until the
 * pause ends.
 */
function coreui_websearch_blocked_reason(array $usage, int $cap, int $now): string {
  $pause = (string)($usage['pause'] ?? '');
  if ($pause === 'key' || $pause === 'paygo') return 'paused_' . $pause;
  if (($pause === 'limit' || $pause === 'rate') && (int)($usage['paused_until'] ?? 0) > $now) return 'paused_' . $pause;
  return coreui_websearch_used($usage, $now) >= $cap ? 'cap' : '';
}

/** How long a pause lasts (pure): a day for the plan limit, Retry-After (30 s to 1 h) for 429. */
function coreui_websearch_pause_until(string $pause, int $now, int $retryAfter = 0): int {
  if ($pause === 'limit') return $now + 86400;
  if ($pause === 'rate') return $now + max(30, min(3600, $retryAfter > 0 ? $retryAfter : 300));
  return 0;
}

/** The pause an HTTP answer asks for (pure): '' for none. */
function coreui_websearch_pause_for_status(string $provider, int $status): string {
  if ($status === 401 || $status === 403) return 'key';
  if ($status === 429) return 'rate';
  // 402 Payment Required (Ollama: the account has no free web search allowance left): never pay, wait a day.
  if ($status === 402) return 'limit';
  if ($provider === 'tavily' && $status === 432) return 'limit';
  if ($provider === 'tavily' && $status === 433) return 'paygo';
  return '';
}

// ----------------------------------------------------------------------------- results (pure)

function coreui_websearch_clean_text($value, int $max): string {
  $text = html_entity_decode(strip_tags((string)$value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
  $text = trim((string)preg_replace('~[\s\x{00A0}]+~u', ' ', $text));
  if (preg_match('//u', $text) !== 1) return '';
  return mb_strlen($text, 'UTF-8') > $max ? mb_substr($text, 0, $max - 1, 'UTF-8') . '…' : $text;
}

/** Rows [title,url,content,date] from a Tavily or Ollama answer (pure): http(s) links only, no duplicates. */
function coreui_websearch_rows($response, int $limit): array {
  if (!is_array($response) || !is_array($response['results'] ?? null)) return [];
  $limit = max(1, min(COREUI_WEBSEARCH_MAX_RESULTS, $limit));
  $out = [];
  $seen = [];
  foreach ($response['results'] as $item) {
    if (!is_array($item)) continue;
    $url = trim((string)($item['url'] ?? ''));
    if (preg_match('~^https?://[^\s]+$~iD', $url) !== 1 || strlen($url) > 2048) continue;
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) continue;
    $title = coreui_websearch_clean_text($item['title'] ?? '', 300);
    $content = coreui_websearch_clean_text($item['content'] ?? '', COREUI_WEBSEARCH_CONTENT_CHARS);
    if ($title === '' && $content === '') continue;
    $key = function_exists('ember_web_url_key') ? ember_web_url_key($url) : strtolower($url);
    if (isset($seen[$key])) continue;
    $seen[$key] = true;
    $date = '';
    $published = trim((string)($item['published_date'] ?? ''));
    if ($published !== '' && ($ts = strtotime($published)) !== false && $ts > 0) $date = gmdate('Y-m-d', $ts);
    $out[] = ['title' => $title, 'url' => $url, 'content' => $content, 'date' => $date];
    if (count($out) >= $limit) break;
  }
  return $out;
}

/** The request body (pure). Tavily: only what costs one credit. */
function coreui_websearch_request_body(string $provider, string $query, int $limit): array {
  $limit = max(1, min(COREUI_WEBSEARCH_MAX_RESULTS, $limit));
  $query = mb_substr(trim((string)preg_replace('~\s+~u', ' ', $query)), 0, 400, 'UTF-8');
  if ($provider === 'tavily') {
    return ['query' => $query, 'search_depth' => 'basic', 'topic' => 'general', 'max_results' => $limit,
      'auto_parameters' => false, 'include_answer' => false, 'include_raw_content' => false,
      'include_images' => false, 'include_image_descriptions' => false, 'include_favicon' => false];
  }
  return ['query' => $query, 'max_results' => $limit];
}

// ----------------------------------------------------------------------------- storage

function coreui_websearch_db_get(PDO $pdo, string $key): ?string {
  $st = $pdo->prepare('SELECT `value` FROM stu_app_settings WHERE `k` = ? LIMIT 1');
  $st->execute([$key]);
  $value = $st->fetchColumn();
  return $value === false || $value === null ? null : (string)$value;
}

function coreui_websearch_db_put(PDO $pdo, string $key, ?string $value): void {
  if ($value === null) {
    $pdo->prepare('DELETE FROM stu_app_settings WHERE `k` = ?')->execute([$key]);
    return;
  }
  $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
    ? 'INSERT INTO stu_app_settings (`k`, `value`) VALUES (?, ?) ON CONFLICT(`k`) DO UPDATE SET `value` = excluded.`value`'
    : 'INSERT INTO stu_app_settings (`k`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)';
  $pdo->prepare($sql)->execute([$key, $value]);
}

/** What the Inhaber chose for a provider. */
function coreui_websearch_config(PDO $pdo, string $provider): array {
  $data = json_decode((string)coreui_websearch_db_get($pdo, coreui_websearch_setting($provider, 'config')), true);
  $data = is_array($data) ? $data : [];
  return ['enabled' => ($data['enabled'] ?? false) === true, 'cap' => coreui_websearch_cap($data['cap'] ?? null, $provider),
    'account' => is_array($data['account'] ?? null) ? $data['account'] : [], 'updated_at' => (string)($data['updated_at'] ?? '')];
}

function coreui_websearch_config_put(PDO $pdo, string $provider, array $config): void {
  coreui_websearch_db_put($pdo, coreui_websearch_setting($provider, 'config'), (string)json_encode([
    'enabled' => (bool)$config['enabled'], 'cap' => coreui_websearch_cap($config['cap'] ?? null, $provider),
    'account' => (array)($config['account'] ?? []), 'updated_at' => gmdate('c'),
  ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/** The stored key: ['key'=>string, 'unreadable'=>bool]. */
function coreui_websearch_key(PDO $pdo, string $provider): array {
  $sealed = trim((string)coreui_websearch_db_get($pdo, coreui_websearch_setting($provider, 'key')));
  if ($sealed === '') return ['key' => '', 'unreadable' => false];
  $plain = coreui_secret_open($sealed, coreui_websearch_purpose($provider));
  return is_string($plain) && coreui_websearch_key_valid($provider, $plain) !== ''
    ? ['key' => $plain, 'unreadable' => false] : ['key' => '', 'unreadable' => true];
}

function coreui_websearch_usage(PDO $pdo, string $provider): array {
  return coreui_websearch_usage_decode(coreui_websearch_db_get($pdo, coreui_websearch_setting($provider, 'usage')));
}

/**
 * Changes the usage row by compare-and-swap. $change gets the current row and returns the new
 * one, or null to change nothing. Returns the stored row, or null when $change refused.
 */
function coreui_websearch_usage_update(PDO $pdo, string $provider, callable $change): ?array {
  $key = coreui_websearch_setting($provider, 'usage');
  $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
  for ($try = 0; $try < 12; $try++) {
    $raw = coreui_websearch_db_get($pdo, $key);
    $current = coreui_websearch_usage_decode($raw);
    $next = $change($current);
    if ($next === null) return null;
    $next['rev'] = $current['rev'] + 1;
    $json = (string)json_encode($next, JSON_UNESCAPED_SLASHES);
    if ($raw === null) {
      $st = $pdo->prepare($sqlite
        ? 'INSERT INTO stu_app_settings (`k`, `value`) VALUES (?, ?) ON CONFLICT(`k`) DO NOTHING'
        : 'INSERT IGNORE INTO stu_app_settings (`k`, `value`) VALUES (?, ?)');
      $st->execute([$key, $json]);
    } else {
      $st = $pdo->prepare('UPDATE stu_app_settings SET `value` = ? WHERE `k` = ? AND `value` = ?');
      $st->execute([$json, $key, $raw]);
    }
    if ($st->rowCount() === 1) return $next;
    usleep(random_int(2000, 20000));
  }
  throw new RuntimeException('websearch_usage_busy');
}

/** Counts one request if the provider may be asked now. Returns '' or the reason it may not. */
function coreui_websearch_reserve(PDO $pdo, string $provider, int $cap, int $now): string {
  $reason = '';
  $stored = coreui_websearch_usage_update($pdo, $provider, static function (array $usage) use ($cap, $now, &$reason): ?array {
    $reason = coreui_websearch_blocked_reason($usage, $cap, $now);
    if ($reason !== '') return null;
    $usage = coreui_websearch_prune($usage, $now);
    $day = coreui_websearch_day($now);
    $usage['days'][$day] = (int)($usage['days'][$day] ?? 0) + 1;
    if ($usage['pause'] !== '' && (int)$usage['paused_until'] <= $now) { $usage['pause'] = ''; $usage['paused_until'] = 0; }
    return $usage;
  });
  return $stored === null ? ($reason !== '' ? $reason : 'cap') : '';
}

function coreui_websearch_pause(PDO $pdo, string $provider, string $pause, int $now, int $retryAfter = 0): void {
  if (!in_array($pause, COREUI_WEBSEARCH_PAUSES, true)) return;
  coreui_websearch_usage_update($pdo, $provider, static function (array $usage) use ($pause, $now, $retryAfter): array {
    $usage['pause'] = $pause;
    $usage['paused_until'] = coreui_websearch_pause_until($pause, $now, $retryAfter);
    return $usage;
  });
}

/** A saved key ends the pauses that wait for one; the counter stays. */
function coreui_websearch_clear_pause(PDO $pdo, string $provider): void {
  coreui_websearch_usage_update($pdo, $provider, static function (array $usage): ?array {
    if ($usage['pause'] === '') return null;
    $usage['pause'] = '';
    $usage['paused_until'] = 0;
    return $usage;
  });
}

// ----------------------------------------------------------------------------- transport

/**
 * One HTTPS request with a JSON answer: ['status'=>int, 'json'=>?array, 'retry_after'=>int,
 * 'error'=>string]. No redirects (the key must not follow one). Tests replace it through
 * $GLOBALS['COREUI_WEBSEARCH_TRANSPORT'].
 */
function coreui_websearch_http(string $method, string $url, string $key, ?array $body, int $timeout): array {
  $transport = $GLOBALS['COREUI_WEBSEARCH_TRANSPORT'] ?? null;
  if (is_callable($transport)) return (array)$transport($method, $url, $key, $body, $timeout);
  if (!function_exists('curl_init') || !str_starts_with($url, 'https://')) return ['status' => 0, 'json' => null, 'retry_after' => 0, 'error' => 'transport'];
  $ch = curl_init($url);
  if (!$ch) return ['status' => 0, 'json' => null, 'retry_after' => 0, 'error' => 'transport'];
  $retryAfter = 0;
  $headers = ['Accept: application/json', 'Authorization: Bearer ' . $key,
    'User-Agent: CoreAI-TCI-Interface (+https://github.com/Starlight-Unit-Studio/CoreAI-TCI-Interface)'];
  $opts = [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    CURLOPT_CONNECTTIMEOUT => 4,
    CURLOPT_TIMEOUT => max(3, min(20, $timeout)),
    CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$retryAfter): int {
      if (preg_match('~^retry-after:\s*(\d{1,6})\s*$~i', trim($line), $m) === 1) $retryAfter = (int)$m[1];
      return strlen($line);
    },
  ];
  if ($method === 'POST') {
    $headers[] = 'Content-Type: application/json';
    $opts[CURLOPT_POST] = true;
    $opts[CURLOPT_POSTFIELDS] = (string)json_encode($body ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  }
  $opts[CURLOPT_HTTPHEADER] = $headers;
  curl_setopt_array($ch, $opts);
  $raw = curl_exec($ch);
  $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $errno = curl_errno($ch);
  curl_close($ch);
  if (!is_string($raw) || strlen($raw) > 4194304) {
    return ['status' => $status, 'json' => null, 'retry_after' => $retryAfter, 'error' => $errno ? 'curl_' . $errno : 'empty'];
  }
  $json = json_decode($raw, true);
  return ['status' => $status, 'json' => is_array($json) ? $json : null, 'retry_after' => $retryAfter, 'error' => ''];
}

// ----------------------------------------------------------------------------- search

function coreui_websearch_now(): int {
  $fixed = $GLOBALS['COREUI_WEBSEARCH_NOW'] ?? null;
  return is_int($fixed) ? $fixed : time();
}

function coreui_websearch_pdo(?PDO $pdo): ?PDO {
  if ($pdo instanceof PDO) return $pdo;
  try {
    return function_exists('stu_pdo') ? stu_pdo() : null;
  } catch (Throwable $e) {
    return null;
  }
}

/** The providers the Inhaber switched on and gave a readable key, in order. */
function coreui_websearch_active(PDO $pdo): array {
  $out = [];
  foreach (COREUI_WEBSEARCH_ORDER as $provider) {
    try {
      $config = coreui_websearch_config($pdo, $provider);
      if (!$config['enabled']) continue;
      $key = coreui_websearch_key($pdo, $provider);
      if ($key['key'] === '') continue;
      if ($provider === 'tavily' && ($config['account']['paygo'] ?? false) === true) continue;
      $out[$provider] = ['cap' => $config['cap'], 'key' => $key['key']];
    } catch (Throwable $e) {
      continue;
    }
  }
  return $out;
}

/**
 * One search at a provider, counted against its limit first. Returns ['rows'=>[], 'outcome'=>
 * 'ok'|'empty'|'cap'|'paused_*'|'http_<status>'|'error'].
 */
function coreui_websearch_ask(PDO $pdo, string $provider, string $key, int $cap, string $query, int $limit, int $timeout): array {
  $now = coreui_websearch_now();
  try {
    $refused = coreui_websearch_reserve($pdo, $provider, $cap, $now);
  } catch (Throwable $e) {
    return ['rows' => [], 'outcome' => 'error'];
  }
  if ($refused !== '') return ['rows' => [], 'outcome' => $refused];
  $answer = coreui_websearch_http('POST', COREUI_WEBSEARCH_PROVIDERS[$provider]['search_url'], $key,
    coreui_websearch_request_body($provider, $query, $limit), $timeout);
  $status = (int)($answer['status'] ?? 0);
  if ($status >= 200 && $status < 300) {
    $rows = coreui_websearch_rows($answer['json'] ?? null, $limit);
    return ['rows' => $rows, 'outcome' => $rows !== [] ? 'ok' : 'empty'];
  }
  $pause = coreui_websearch_pause_for_status($provider, $status);
  if ($pause !== '') {
    try { coreui_websearch_pause($pdo, $provider, $pause, $now, (int)($answer['retry_after'] ?? 0)); } catch (Throwable $e) {}
  }
  if (function_exists('stu__log_error')) {
    stu__log_error(['type' => 'websearch_fallback_failed', 'provider' => $provider, 'status' => $status,
      'error' => (string)($answer['error'] ?? ''), 'pause' => $pause]);
  }
  $detail = $status > 0 ? 'http_' . $status : (preg_match('~^(curl_\d{1,3}|empty|transport)$~D', (string)($answer['error'] ?? '')) === 1
    ? (string)$answer['error'] : 'error');
  return ['rows' => [], 'outcome' => $status > 0 ? 'http_' . $status : 'error', 'detail' => $detail];
}

/**
 * The free fallbacks after SearXNG, in order. Returns ['rows'=>[], 'provider'=>''|'tavily'|'ollama',
 * 'tried'=>[provider=>outcome]]. Answers come from the search cache when they are fresh.
 */
function coreui_websearch_fallback(string $query, int $limit, int $timeout, ?PDO $pdo = null): array {
  $result = ['rows' => [], 'provider' => '', 'tried' => []];
  $query = trim((string)preg_replace('~\s+~u', ' ', $query));
  if ($query === '') return $result;
  $pdo = coreui_websearch_pdo($pdo);
  if (!$pdo instanceof PDO) return $result;
  $limit = max(1, min(COREUI_WEBSEARCH_MAX_RESULTS, $limit));
  $ttl = function_exists('coreui_web_cache_ttl') ? coreui_web_cache_ttl() : 0;
  foreach (coreui_websearch_active($pdo) as $provider => $active) {
    $cacheKey = sha1($provider . "\n" . $limit . "\n" . (function_exists('mb_strtolower') ? mb_strtolower($query, 'UTF-8') : strtolower($query)));
    $cached = $ttl > 0 && function_exists('coreui_web_cache_read') ? coreui_web_cache_read($cacheKey, $ttl) : null;
    if ($cached !== null) {
      $rows = coreui_websearch_rows($cached, $limit);
      if ($rows !== []) {
        $result['tried'][$provider] = 'cache';
        return ['rows' => $rows, 'provider' => $provider] + $result;
      }
    }
    $asked = coreui_websearch_ask($pdo, $provider, $active['key'], $active['cap'], $query, $limit, $timeout);
    $result['tried'][$provider] = $asked['outcome'];
    if ($asked['rows'] !== []) {
      if ($ttl > 0 && function_exists('coreui_web_cache_write')) coreui_web_cache_write($cacheKey, ['results' => $asked['rows']]);
      return ['rows' => $asked['rows'], 'provider' => $provider] + $result;
    }
  }
  return $result;
}

// ----------------------------------------------------------------------------- Admin Core

/** Tavily's /usage (costs no search): the facts Admin Core shows, or an error code. */
function coreui_websearch_tavily_account(string $key, int $timeout = 10): array {
  $answer = coreui_websearch_http('GET', COREUI_WEBSEARCH_PROVIDERS['tavily']['usage_url'], $key, null, $timeout);
  $status = (int)($answer['status'] ?? 0);
  if ($status === 401 || $status === 403) return ['ok' => false, 'error' => 'websearch_key_rejected'];
  $json = $answer['json'] ?? null;
  if ($status < 200 || $status >= 300 || !is_array($json)) {
    $detail = $status >= 200 && $status < 300 ? 'unreadable' : ($status > 0 ? 'http_' . $status
      : (preg_match('~^(curl_\d{1,3}|empty|transport)$~D', (string)($answer['error'] ?? '')) === 1 ? (string)$answer['error'] : 'error'));
    return ['ok' => false, 'error' => 'websearch_check_failed', 'status' => $status, 'detail' => $detail];
  }
  $account = is_array($json['account'] ?? null) ? $json['account'] : [];
  $keyInfo = is_array($json['key'] ?? null) ? $json['key'] : [];
  $num = static fn($v): ?int => is_numeric($v) ? max(0, (int)$v) : null;
  $paygoLimit = $num($account['paygo_limit'] ?? null);
  $plan = is_string($account['current_plan'] ?? null) ? mb_substr(trim(strip_tags($account['current_plan'])), 0, 60, 'UTF-8') : '';
  return ['ok' => true, 'plan' => $plan, 'plan_usage' => $num($account['plan_usage'] ?? null),
    'plan_limit' => $num($account['plan_limit'] ?? null), 'key_usage' => $num($keyInfo['usage'] ?? null),
    'key_limit' => $num($keyInfo['limit'] ?? null), 'paygo' => $paygoLimit !== null && $paygoLimit > 0,
    'checked_at' => gmdate('c', coreui_websearch_now())];
}

/** What Admin Core shows: never a key. */
function coreui_websearch_admin_state(PDO $pdo): array {
  $now = coreui_websearch_now();
  $out = [];
  foreach (COREUI_WEBSEARCH_ORDER as $provider) {
    $spec = COREUI_WEBSEARCH_PROVIDERS[$provider];
    $config = coreui_websearch_config($pdo, $provider);
    $key = coreui_websearch_key($pdo, $provider);
    $usage = coreui_websearch_usage($pdo, $provider);
    $blocked = coreui_websearch_blocked_reason($usage, $config['cap'], $now);
    $account = $config['account'];
    $out[$provider] = [
      'label' => $spec['label'], 'enabled' => $config['enabled'], 'cap' => $config['cap'],
      'cap_default' => $spec['cap_default'], 'cap_max' => $spec['cap_max'], 'window_days' => COREUI_WEBSEARCH_WINDOW_DAYS,
      'has_key' => $key['key'] !== '', 'key_unreadable' => $key['unreadable'],
      'used' => coreui_websearch_used($usage, $now), 'blocked' => $blocked,
      'paused_until' => in_array($blocked, ['paused_limit', 'paused_rate'], true) ? gmdate('c', (int)$usage['paused_until']) : '',
      'active' => $config['enabled'] && $key['key'] !== '' && $blocked === '' && ($account['paygo'] ?? false) !== true,
      'account' => $provider === 'tavily' ? array_intersect_key($account,
        array_flip(['plan', 'plan_usage', 'plan_limit', 'key_usage', 'key_limit', 'paygo', 'checked_at'])) : (object)[],
      'updated_at' => $config['updated_at'],
    ];
  }
  return $out;
}

/**
 * Saves what the Inhaber entered for one provider: enabled, cap and, when given, a new key.
 * A new Tavily key is checked with /usage first (no search credit): rejected keys and accounts
 * with pay-as-you-go switched on are refused. Throws InvalidArgumentException(code).
 */
function coreui_websearch_admin_save(PDO $pdo, string $provider, array $in): void {
  if (!coreui_websearch_provider_valid($provider)) throw new InvalidArgumentException('websearch_provider_invalid');
  $config = coreui_websearch_config($pdo, $provider);
  $rawCap = $in['cap'] ?? $config['cap'];
  if (!is_int($rawCap) && !(is_string($rawCap) && preg_match('~^\s*\d{1,6}\s*$~D', $rawCap) === 1)) throw new InvalidArgumentException('websearch_cap_invalid');
  $cap = (int)$rawCap;
  if ($cap < 1 || $cap > COREUI_WEBSEARCH_PROVIDERS[$provider]['cap_max']) throw new InvalidArgumentException('websearch_cap_invalid');
  $enabled = ($in['enabled'] ?? false) === true;
  $newKey = trim((string)($in['key'] ?? ''));
  $account = $config['account'];
  if ($newKey !== '') {
    $newKey = coreui_websearch_key_valid($provider, $newKey);
    if ($newKey === '') throw new InvalidArgumentException('websearch_key_invalid');
    if ($provider === 'tavily') {
      $check = coreui_websearch_tavily_account($newKey);
      if (empty($check['ok'])) throw new InvalidArgumentException((string)$check['error']);
      if ($check['paygo']) throw new InvalidArgumentException('websearch_paygo_enabled');
      unset($check['ok']);
      $account = $check;
    }
  } elseif (coreui_websearch_key($pdo, $provider)['key'] === '' && $enabled) {
    throw new InvalidArgumentException('websearch_key_required');
  }
  if ($newKey !== '') {
    coreui_websearch_db_put($pdo, coreui_websearch_setting($provider, 'key'), coreui_secret_seal($newKey, coreui_websearch_purpose($provider)));
    coreui_websearch_clear_pause($pdo, $provider);
  }
  coreui_websearch_config_put($pdo, $provider, ['enabled' => $enabled, 'cap' => $cap, 'account' => $account]);
}

/** Forgets the key and switches the provider off; the counter stays. */
function coreui_websearch_admin_delete_key(PDO $pdo, string $provider): void {
  if (!coreui_websearch_provider_valid($provider)) throw new InvalidArgumentException('websearch_provider_invalid');
  $config = coreui_websearch_config($pdo, $provider);
  coreui_websearch_db_put($pdo, coreui_websearch_setting($provider, 'key'), null);
  coreui_websearch_config_put($pdo, $provider, ['enabled' => false, 'cap' => $config['cap'], 'account' => []]);
}

/**
 * VERBINDUNG PRÜFEN. Tavily: /usage, no search credit; a pay-as-you-go account pauses Tavily.
 * Ollama: one real search, counted against the limit like any other.
 */
function coreui_websearch_admin_test(PDO $pdo, string $provider): array {
  if (!coreui_websearch_provider_valid($provider)) throw new InvalidArgumentException('websearch_provider_invalid');
  $key = coreui_websearch_key($pdo, $provider);
  if ($key['key'] === '') throw new InvalidArgumentException($key['unreadable'] ? 'websearch_key_unreadable' : 'websearch_key_required');
  $config = coreui_websearch_config($pdo, $provider);
  if ($provider === 'tavily') {
    $check = coreui_websearch_tavily_account($key['key']);
    if (empty($check['ok'])) {
      if (($check['error'] ?? '') === 'websearch_key_rejected') coreui_websearch_pause($pdo, $provider, 'key', coreui_websearch_now());
      return ['ok' => false, 'error' => (string)$check['error'], 'detail' => (string)($check['detail'] ?? '')];
    }
    unset($check['ok']);
    coreui_websearch_config_put($pdo, $provider, ['enabled' => $config['enabled'], 'cap' => $config['cap'], 'account' => $check]);
    if ($check['paygo']) {
      coreui_websearch_pause($pdo, $provider, 'paygo', coreui_websearch_now());
      return ['ok' => false, 'error' => 'websearch_paygo_enabled', 'account' => $check];
    }
    // The key works and the account has no pay-as-you-go (any more): those pauses end.
    if (in_array(coreui_websearch_usage($pdo, $provider)['pause'], ['key', 'paygo'], true)) coreui_websearch_clear_pause($pdo, $provider);
    return ['ok' => true, 'account' => $check];
  }
  $asked = coreui_websearch_ask($pdo, $provider, $key['key'], $config['cap'], 'CoreAI TCI Interface', 3, 20);
  if ($asked['outcome'] === 'ok' || $asked['outcome'] === 'empty') {
    if (coreui_websearch_usage($pdo, $provider)['pause'] === 'key') coreui_websearch_clear_pause($pdo, $provider);
    return ['ok' => true, 'results' => count($asked['rows'])];
  }
  // 'counted': the request went out and counts against the limit; 'detail': HTTP status or transport error.
  $sent = isset($asked['detail']);
  return ['ok' => false, 'error' => $asked['outcome'] === 'http_401' || $asked['outcome'] === 'http_403'
    ? 'websearch_key_rejected' : ($asked['outcome'] === 'http_402' ? 'websearch_payment_required' : (str_starts_with($asked['outcome'], 'paused_') || $asked['outcome'] === 'cap'
      ? 'websearch_' . $asked['outcome'] : 'websearch_check_failed')), 'counted' => $sent, 'detail' => (string)($asked['detail'] ?? '')];
}
