<?php
declare(strict_types=1);

/**
 * 0.8.59: the layer under Mara's web search (chat web tool, [WEB:] marker, news check).
 *
 * - SearXNG names the engines that refused a query in "unresponsive_engines" (CAPTCHA,
 *   too many requests, suspended). An empty page with such engines is a blocked search,
 *   not "nothing found", and Mara says so instead of guessing.
 * - The same request within a few minutes is answered from a small file cache
 *   (var/cache/websearch, only pages with hits, STU_EMBER_WEB_CACHE_TTL seconds), and
 *   requests to SearXNG keep a minimum distance (STU_EMBER_WEB_MIN_INTERVAL_MS), so a
 *   run of web steps does not trip the engines' rate limits.
 * - When SearXNG finds nothing or cannot be reached, Wikipedia is asked directly through
 *   its public API (free, no key, no account): German first, then English.
 *
 * Nothing here sends user data anywhere except the search words themselves; the cache
 * stores result pages under a hash of the request, never the question text.
 */

require_once __DIR__ . '/web_search_providers.php';

const COREUI_WEB_BLOCK_CODES = ['captcha', 'too_many_requests', 'access_denied', 'timeout', 'suspended', 'error'];

/** SearXNG's reason for an unresponsive engine as a short code (pure). */
function coreui_web_block_code(string $reason): string {
  $r = strtolower(trim($reason));
  // "Suspended: CAPTCHA": SearXNG paused the engine after it refused earlier queries.
  if (str_starts_with($r, 'suspended')) return 'suspended';
  if (str_contains($r, 'captcha')) return 'captcha';
  if (str_contains($r, 'too many requests') || preg_match('~\b429\b~', $r) === 1) return 'too_many_requests';
  if (str_contains($r, 'access denied') || preg_match('~\b403\b~', $r) === 1) return 'access_denied';
  if (str_contains($r, 'timeout') || str_contains($r, 'timed out')) return 'timeout';
  return 'error';
}

/**
 * The engines SearXNG lists as unresponsive, as [['engine'=>..., 'code'=>...], ...] (pure).
 * Engine names are lower case with "_" for anything else ("google cse" -> "google_cse").
 */
function coreui_web_blocked_engines($response): array {
  if (!is_array($response) || !is_array($response['unresponsive_engines'] ?? null)) return [];
  $out = [];
  foreach ($response['unresponsive_engines'] as $item) {
    if (is_array($item) && isset($item['engine'])) $item = [$item['engine'], $item['error'] ?? ($item['reason'] ?? '')];
    if (!is_array($item)) continue;
    $item = array_values($item);
    if (!is_string($item[0] ?? null)) continue;
    $name = trim((string)preg_replace('~[^a-z0-9]+~', '_', strtolower($item[0])), '_');
    if ($name === '' || strlen($name) > 30) continue;
    $out[$name] = ['engine' => $name, 'code' => coreui_web_block_code(is_string($item[1] ?? null) ? $item[1] : '')];
    if (count($out) >= 12) break;
  }
  return array_values($out);
}

/** Two lists of blocked engines as one, the later code wins per engine (pure). */
function coreui_web_blocked_merge(array $known, array $more): array {
  $byName = [];
  foreach (array_merge($known, $more) as $row) {
    if (is_array($row) && is_string($row['engine'] ?? null)) $byName[$row['engine']] = $row;
  }
  return array_values(array_slice($byName, 0, 12));
}

/** "brave:too_many_requests/duckduckgo:captcha" for a work event, at most 110 characters (pure). */
function coreui_web_blocked_meta(array $blocked): string {
  $parts = [];
  $length = 0;
  foreach ($blocked as $row) {
    $part = (string)($row['engine'] ?? '') . ':' . (string)($row['code'] ?? '');
    if (preg_match('~^[a-z0-9_]{1,30}:[a-z_]{1,20}$~D', $part) !== 1) continue;
    $add = strlen($part) + ($parts !== [] ? 1 : 0);
    if ($length + $add > 110) break;
    $parts[] = $part;
    $length += $add;
  }
  return implode('/', $parts);
}

function coreui_web_engine_label(string $engine): string {
  static $names = ['brave' => 'Brave', 'duckduckgo' => 'DuckDuckGo', 'google' => 'Google', 'google_cse' => 'Google CSE',
    'startpage' => 'Startpage', 'bing' => 'Bing', 'qwant' => 'Qwant', 'mojeek' => 'Mojeek', 'yahoo' => 'Yahoo',
    'presearch' => 'Presearch', 'wikipedia' => 'Wikipedia', 'wikidata' => 'Wikidata', 'yandex' => 'Yandex',
    'seznam' => 'Seznam', 'yep' => 'Yep', 'mwmbl' => 'Mwmbl', 'wiby' => 'Wiby', 'ecosia' => 'Ecosia'];
  return $names[$engine] ?? ucfirst(str_replace('_', ' ', $engine));
}

/** "Brave (zu viele Anfragen), DuckDuckGo (CAPTCHA)" for Mara's tool result (pure). */
function coreui_web_blocked_text(array $blocked): string {
  static $why = ['captcha' => 'CAPTCHA', 'too_many_requests' => 'zu viele Anfragen', 'access_denied' => 'Zugriff verweigert',
    'timeout' => 'keine Antwort', 'suspended' => 'nach CAPTCHA pausiert', 'error' => 'Fehler'];
  $parts = [];
  foreach ($blocked as $row) {
    $engine = (string)($row['engine'] ?? '');
    if ($engine === '') continue;
    $parts[] = coreui_web_engine_label($engine) . ' (' . ($why[(string)($row['code'] ?? '')] ?? 'Fehler') . ')';
  }
  return implode(', ', $parts);
}

function coreui_web_cache_ttl(): int {
  return max(0, min(3600, (int)ember_cfg('STU_EMBER_WEB_CACHE_TTL', 600)));
}
function coreui_web_pace_ms(): int {
  return max(0, min(10000, (int)ember_cfg('STU_EMBER_WEB_MIN_INTERVAL_MS', 1500)));
}
function coreui_web_wikipedia_enabled(): bool {
  return (bool)ember_cfg('STU_EMBER_WEB_WIKIPEDIA', true);
}
function coreui_web_cache_dir(): string {
  $base = (string)ember_cfg('STU_EMBER_CACHE_DIR', dirname(__DIR__) . '/var/cache');
  if ($base === '') $base = dirname(__DIR__) . '/var/cache';
  return rtrim($base, '/') . '/websearch';
}

function coreui_web_cache_read(string $key, int $ttl): ?array {
  if ($ttl <= 0 || preg_match('~^[a-f0-9]{40}$~D', $key) !== 1) return null;
  $file = coreui_web_cache_dir() . '/' . $key . '.json';
  clearstatcache(true, $file);
  $mtime = @filemtime($file);
  if (!$mtime || time() - $mtime > $ttl) return null;
  $data = json_decode((string)@file_get_contents($file), true);
  return is_array($data) && is_array($data['results'] ?? null) && $data['results'] !== [] ? $data : null;
}

function coreui_web_cache_write(string $key, array $data): void {
  if (preg_match('~^[a-f0-9]{40}$~D', $key) !== 1) return;
  $dir = coreui_web_cache_dir();
  if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) return;
  $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
  if (!is_string($json) || strlen($json) > 1048576) return;
  $tmp = $dir . '/.' . $key . '.' . bin2hex(random_bytes(4));
  if (@file_put_contents($tmp, $json) === strlen($json)) @rename($tmp, $dir . '/' . $key . '.json');
  else @unlink($tmp);
  // Old pages go away now and then; the folder never holds more than a few hours of searches.
  if (random_int(1, 25) === 1) {
    $ttl = max(60, coreui_web_cache_ttl());
    foreach (glob($dir . '/*.json') ?: [] as $old) {
      $mtime = @filemtime($old);
      if ($mtime && time() - $mtime > $ttl * 6) @unlink($old);
    }
  }
}

/**
 * Keep the minimum distance between two requests to SearXNG, across all PHP processes of
 * this installation (a lock file in the cache folder). Waits at most one interval.
 */
function coreui_web_pace(): void {
  $ms = coreui_web_pace_ms();
  if ($ms <= 0) return;
  $dir = coreui_web_cache_dir();
  if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) return;
  $fh = @fopen($dir . '/pace', 'c+');
  if ($fh === false) return;
  try {
    if (!flock($fh, LOCK_EX)) return;
    $last = (float)stream_get_contents($fh);
    $wait = min($ms / 1000, $last + $ms / 1000 - microtime(true));
    if ($wait > 0) usleep((int)round($wait * 1000000));
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, sprintf('%.3F', microtime(true)));
    fflush($fh);
    flock($fh, LOCK_UN);
  } finally {
    fclose($fh);
  }
}

/** One SearXNG request (page 0: without pageno), from the cache when it is fresh. */
function coreui_web_searxng_fetch(string $variant, int $page, int $timeout, bool $news = false): ?array {
  $base = ember_web_url();
  $url = $base . (str_contains($base, '?') ? '&' : '?')
    . 'q=' . rawurlencode($variant)
    . '&format=json&language=de&safesearch=1' . ($news ? '&categories=news&time_range=month' : '') . ($page > 0 ? '&pageno=' . $page : '');
  $ttl = coreui_web_cache_ttl();
  $key = sha1("searxng\n" . $url);
  $cached = coreui_web_cache_read($key, $ttl);
  if ($cached !== null) return $cached;
  coreui_web_pace();
  $response = ember_http_get_json($url, $timeout);
  if ($ttl > 0 && is_array($response) && is_array($response['results'] ?? null) && $response['results'] !== []) {
    coreui_web_cache_write($key, ['results' => array_slice(array_values($response['results']), 0, 50)]);
  }
  return $response;
}

function coreui_wikipedia_user_agent(): string {
  $version = trim((string)@file_get_contents(dirname(__DIR__) . '/VERSION'));
  if (preg_match('~^[0-9]+(?:\.[0-9]+){1,3}$~D', $version) !== 1) $version = '1';
  return 'CoreAI-TCI-Interface/' . $version . ' (+https://github.com/Starlight-Unit-Studio/CoreAI-TCI-Interface)';
}

function coreui_wikipedia_page_url(string $lang, string $title): string {
  $path = str_replace(['%2F', '%3A', '%28', '%29', '%2C'], ['/', ':', '(', ')', ','],
    rawurlencode(str_replace(' ', '_', $title)));
  return 'https://' . $lang . '.wikipedia.org/wiki/' . $path;
}

/** Rows [title,url,content,date] from a Wikipedia search answer with extracts (pure). */
function coreui_wikipedia_rows($response, string $lang, int $limit): array {
  if (!in_array($lang, ['de', 'en'], true) || !is_array($response['query']['pages'] ?? null)) return [];
  $pages = array_values(array_filter($response['query']['pages'], 'is_array'));
  usort($pages, static fn(array $a, array $b): int => (int)($a['index'] ?? 0) <=> (int)($b['index'] ?? 0));
  $out = [];
  foreach ($pages as $page) {
    if (!empty($page['missing']) || !is_string($page['title'] ?? null)) continue;
    $title = trim((string)preg_replace('~[\x00-\x1f]+~u', ' ', $page['title']));
    if ($title === '' || preg_match('//u', $title) !== 1) continue;
    $content = html_entity_decode(strip_tags((string)($page['extract'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $content = trim((string)preg_replace('~[\s\x{00A0}]+~u', ' ', $content));
    $url = is_string($page['fullurl'] ?? null) && str_starts_with($page['fullurl'], 'https://' . $lang . '.wikipedia.org/wiki/')
      ? $page['fullurl'] : coreui_wikipedia_page_url($lang, $title);
    $out[] = ['title' => $title . ' (Wikipedia)', 'url' => $url, 'content' => $content, 'date' => ''];
    if (count($out) >= $limit) break;
  }
  return $out;
}

/**
 * Wikipedia's public search, German first, then English: the leading sentences of the
 * articles that fit. Free, no key, no account; answers are cached like SearXNG pages.
 */
function coreui_wikipedia_search(string $query, int $limit, int $timeout): array {
  if (!coreui_web_wikipedia_enabled()) return [];
  $variants = ember_web_query_variants($query);
  if ($variants === []) return [];
  // The key words find the article; a whole question rarely matches an article title.
  $words = (string)end($variants);
  $limit = max(1, min(10, $limit));
  $ttl = coreui_web_cache_ttl();
  foreach (['de', 'en'] as $lang) {
    $url = 'https://' . $lang . '.wikipedia.org/w/api.php?action=query&format=json&formatversion=2'
      . '&generator=search&gsrsearch=' . rawurlencode($words) . '&gsrlimit=' . $limit
      . '&prop=extracts%7Cinfo&inprop=url&exintro=1&explaintext=1&exsentences=4&exlimit=' . $limit . '&redirects=1';
    $key = sha1("wikipedia\n" . $url);
    $response = coreui_web_cache_read($key, $ttl);
    if ($response === null) {
      $response = ember_http_get_json($url, min($timeout, 10), coreui_wikipedia_user_agent());
      $rows = coreui_wikipedia_rows($response, $lang, $limit);
      if ($ttl > 0 && $rows !== []) coreui_web_cache_write($key, ['results' => $rows]);
    } else {
      $rows = array_values(array_filter($response['results'], static fn($row): bool => is_array($row)
        && is_string($row['title'] ?? null) && is_string($row['content'] ?? null)
        && is_string($row['url'] ?? null) && str_starts_with($row['url'], 'https://' . $lang . '.wikipedia.org/wiki/')));
      $rows = array_map(static fn(array $row): array => ['title' => $row['title'], 'url' => $row['url'],
        'content' => $row['content'], 'date' => ''], array_slice($rows, 0, $limit));
    }
    if ($rows !== []) return $rows;
  }
  return [];
}
