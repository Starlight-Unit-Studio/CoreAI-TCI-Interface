<?php
declare(strict_types=1);

require_once __DIR__ . '/console_web_search.php';

/**
 * Per-answer, request-local SearXNG source cursor. The agent can request
 * [WEB: WEITER] to take the next unseen batch from the same query, or supply
 * different terms to start a fresh query. No account/global state is stored.
 *
 * A SearXNG page can contain more items than the operator's per-step limit.
 * Buffer the *whole* cleaned page before fetching pageno=2, so no results
 * are silently skipped when WEB_LIMIT=4 and SearXNG returns 10 per page.
 * At most one new populated search page is fetched per invocation.
 */
function coreui_web_research_resolve_query(string $input, array $state): string {
  $input = trim((string)preg_replace('~\\s+~u', ' ', $input));
  if (preg_match('~^WEITER$~iu', $input) === 1) {
    return trim((string)($state['last_query'] ?? ''));
  }
  return $input;
}

/** A single cited WEB row in the existing assistant result format. */
function coreui_web_research_row_text(array $row, int $index): string {
  $head = $index . '. ' . ((string)($row['title'] ?? '') !== ''
    ? (string)$row['title'] : '(ohne Titel)');
  if (!empty($row['date'])) $head .= ' (vom ' . $row['date'] . ')';
  if (!empty($row['url'])) $head .= ' [' . $row['url'] . ']';
  $snippet = (string)($row['content'] ?? '');
  return $head . ($snippet !== '' ? "\n   " . $snippet : '');
}

/**
 * Source URLs must fit inside what the Core actually receives. Keep rows
 * beyond that context budget in the request-local cursor for [WEB: WEITER].
 */
function coreui_web_research_fit_row(array &$row, int $index, int $remaining, int $snipMax): bool {
  $row['content'] = '';
  $head = coreui_web_research_row_text($row, $index);
  $length = function_exists('mb_strlen') ? mb_strlen($head, 'UTF-8') : strlen($head);
  if ($length > $remaining) return false;
  $raw = (string)($row['_raw_content'] ?? '');
  unset($row['_raw_content']);
  if ($raw === '' || $remaining - $length <= 4) return true;
  $usable = min($snipMax, $remaining - $length - 4);
  $rawLength = function_exists('mb_strlen') ? mb_strlen($raw, 'UTF-8') : strlen($raw);
  $clipped = $rawLength > $usable && $usable > 1;
  $take = $clipped ? $usable - 1 : $usable;
  $row['content'] = function_exists('mb_substr')
    ? mb_substr($raw, 0, $take, 'UTF-8') : substr($raw, 0, $take);
  if ($clipped) $row['content'] .= '…'; // Never suggest a cut-off excerpt was complete.
  return true;
}

function coreui_web_research_next(string $input, array &$state, int $limit, int $timeout,
    ?int $maxChars = null, ?int $snippetChars = null): array {
  $state['backend_available'] = null;
  // 0.8.59: engines that refused this step's requests, and the source asked last
  // (searxng, or wikipedia when SearXNG found nothing or was not reachable; 0.8.79: tavily
  // or ollama when a free fallback answered).
  $state['blocked'] = [];
  $state['search_provider'] = '';
  $query = coreui_web_research_resolve_query($input, $state);
  if ($query === '') return [];
  $state['last_query'] = $query;
  $state['queries'] ??= [];
  $state['seen'] ??= [];
  $key = hash('sha256', function_exists('mb_strtolower') ? mb_strtolower($query, 'UTF-8') : strtolower($query));
  if (!isset($state['queries'][$key])) {
    $state['queries'][$key] = [
      'variants'=>ember_web_query_variants($query), 'variant'=>0,
      'page'=>1, 'buffer'=>[], 'exhausted'=>false, 'wikipedia'=>false, 'fallback'=>false,
    ];
  }
  $cursor =& $state['queries'][$key];
  $limit = max(1, $limit);
  $maxChars ??= ember_web_max_chars();
  $snippetChars ??= ember_web_snippet_chars();
  $usedChars = 0;
  $out = [];
  $requested = false;
  while (count($out) < $limit) {
    if ($cursor['buffer'] !== []) {
      $row = array_shift($cursor['buffer']);
      if (!is_array($row)) continue;
      $url = trim((string)($row['url'] ?? ''));
      // Only attributable, linkable results may enter a research source ledger.
      if ($url === '') continue;
      $urlKey = ember_web_url_key($url);
      if (isset($state['seen'][$urlKey])) continue;
      // Make the on-screen source count match the *complete* rows in the
      // model input, rather than announcing rows cut off by MAX_CHARS.
      $candidate = $row;
      $candidate['_raw_content'] = (string)($row['content'] ?? '');
      $remaining = $maxChars - $usedChars - ($out !== [] ? 1 : 0);
      if (!coreui_web_research_fit_row($candidate, count($out) + 1,
          $remaining, $snippetChars)) {
        if ($out !== []) {
          array_unshift($cursor['buffer'], $row);
          break; // Save this source for the next requested batch.
        }
        continue; // An excessively long header/URL cannot be cited safely.
      }
      $usedChars += ($out !== [] ? 1 : 0) + (function_exists('mb_strlen')
        ? mb_strlen(coreui_web_research_row_text($candidate, count($out) + 1), 'UTF-8')
        : strlen(coreui_web_research_row_text($candidate, count($out) + 1)));
      $state['seen'][$urlKey] = true;
      $out[] = $candidate;
      continue;
    }
    // A single tool step never crawls many pages. If its buffered page is
    // exhausted, another model decision is required before the next request.
    if ($requested || $cursor['exhausted'] || $out !== []) break;
    $requested = true;
    $variant = (string)($cursor['variants'][$cursor['variant']] ?? $query);
    $page = max(1, (int)$cursor['page']);
    $response = coreui_web_searxng_fetch($variant, $page, $timeout);
    $state['backend_available'] = is_array($response['results'] ?? null);
    $state['blocked'] = coreui_web_blocked_merge($state['blocked'], coreui_web_blocked_engines($response));
    $state['search_provider'] = 'searxng';
    $raw = $state['backend_available'] ? $response['results'] : [];
    if ($state['backend_available'] && $raw === []
        && $page === 1 && $cursor['variant'] + 1 < count($cursor['variants'])) {
      // Preserve the existing question -> keywords fallback only on page one.
      $cursor['variant']++;
      $cursor['page'] = 1;
      $variant = (string)$cursor['variants'][$cursor['variant']];
      $response = coreui_web_searxng_fetch($variant, 1, $timeout);
      $state['blocked'] = coreui_web_blocked_merge($state['blocked'], coreui_web_blocked_engines($response));
      if (is_array($response['results'] ?? null)) $raw = $response['results'];
    }
    if ($raw === []) {
      // A valid empty page ends this query; an outage does not, the next step may reach it.
      if ($state['backend_available']) $cursor['exhausted'] = true;
      // 0.8.79: nothing on the first page, or no SearXNG at all: the free fallbacks the Inhaber
      // switched on (Tavily, Ollama), once per query and within their hard limits.
      if ($page === 1 && !($cursor['fallback'] ?? false)) {
        $cursor['fallback'] = true;
        $found = coreui_websearch_fallback($query, 10, $timeout);
        if ($found['rows'] !== []) {
          $state['search_provider'] = $found['provider'];
          $cursor['buffer'] = $found['rows'];
          continue;
        }
      }
      // 0.8.59: nothing on the first page, or no SearXNG at all: Wikipedia directly, once per query.
      if ($page === 1 && !$cursor['wikipedia'] && coreui_web_wikipedia_enabled()) {
        $cursor['wikipedia'] = true;
        $state['search_provider'] = 'wikipedia';
        $cursor['buffer'] = coreui_wikipedia_search($query, 10, $timeout);
        if ($cursor['buffer'] !== []) continue;
      }
      break;
    }
    $cursor['page']++;
    $cursor['buffer'] = ember_web_clean_rows($raw, count($raw));
    if ($cursor['buffer'] === []) $cursor['exhausted'] = true;
  }
  return $out;
}

/**
 * 0.8.59: why a web step ended without hits (or, with hits, that SearXNG was not reachable).
 * '' for an ordinary step with hits.
 */
function coreui_web_research_reason(array $state, bool $hits): string {
  if (($state['backend_available'] ?? null) === false) return 'research_search_backend_unavailable';
  if ($hits) return '';
  return ($state['blocked'] ?? []) !== [] ? 'research_search_engines_blocked' : 'research_no_search_results';
}

/** What the Core reads after a web step without hits: honest, with the blocked engines by name. */
function coreui_web_research_miss_text(array $state): string {
  $wiki = ($state['search_provider'] ?? '') === 'wikipedia' ? ' Auch Wikipedia hatte keinen passenden Artikel.' : '';
  if (($state['backend_available'] ?? null) === false) {
    return 'Der Websuchdienst war gerade nicht erreichbar.' . $wiki
      . ' Sage offen, dass die Websuche gerade nicht funktioniert, statt Fakten zu raten.';
  }
  $blocked = coreui_web_blocked_text($state['blocked'] ?? []);
  if ($blocked !== '') {
    return 'Die Suchmaschinen haben diese Suche abgewiesen: ' . $blocked . '.' . $wiki
      . ' Weitere Suchen in den nächsten Minuten werden wahrscheinlich ebenso abgewiesen. Sage offen, dass die Websuche'
      . ' gerade blockiert ist, und antworte nur mit dem, was du sicher weißt, statt Fakten zu raten.';
  }
  return 'In dieser Suchrunde gab es keine weiteren neuen, verwertbaren Treffer.' . $wiki
    . ' Verfeinere die Suchbegriffe oder sage offen, was ungeklärt bleibt.';
}
