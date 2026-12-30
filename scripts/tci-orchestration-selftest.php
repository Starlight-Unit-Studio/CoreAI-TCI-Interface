<?php
declare(strict_types=1);
// CoreAI 0.9.69: the personal TCI finishes a request with the tools it may use (operator's work order of 30.12.2026,
// acceptance cases TCI-ORCH-01 to TCI-ORCH-10).
//   php scripts/tci-orchestration-selftest.php
// Offline and deterministic: the real work loop (api/console_agent_loop.php), the real web step of api/chat.php
// (ember_web_results_block, the weather route, the hint for a weather search without a place), the real live weather
// (api/weather_live.php) and the TCI's work rules, partial results and activity states (api/personal_tci_rights.php,
// api/personal_tci_activities.php). Only the Core, the search engine and Open-Meteo are fakes:
// - The fake Core decides from the prompt it gets, like a small real Core: after the general "is that enough" line it
//   answers at once with what it has (what the TCI did before 0.9.69); after the TCI's check against the request it
//   looks for each requested part in the results, fetches what is missing (a sharper search, then a page) and never
//   invents a value. It knows nothing about weather; a place is just a part with a proof text.
// - Open-Meteo answers with times from now on (the place's current hour, then the next twelve), so no case depends on
//   a fixed date.
// Mutations (run by this test itself, each must make it fail): --mutate=second-call (the loop gets no second step),
// --mutate=partial-done (a partial answer is not recorded as partial). Synthetic places and texts only; no network.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
$mutation = '';
foreach ($argv as $arg) if (str_starts_with($arg, '--mutate=')) $mutation = substr($arg, 9);

require_once $root . '/api/console_compaction.php';
require_once $root . '/api/console_work_store.php';
require_once $root . '/api/console_agent_loop.php';
require_once $root . '/api/console_native_tools.php';
require_once $root . '/api/project_file_tools.php';
require_once $root . '/api/weather_live.php';
require_once $root . '/api/pets_store.php';
require_once $root . '/api/personal_tci_store.php';
require_once $root . '/api/personal_tci_activities.php';

function orch_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "TCI orchestration FAIL: {$why}\n"); exit(1); }
}

// --- the fakes the web step of api/chat.php reaches -----------------------------------------------------------------
$GLOBALS['ORCH_ASKED'] = [];      // every Open-Meteo request
$GLOBALS['ORCH_SEARCHES'] = [];   // every search engine request
$GLOBALS['ORCH_OPEN_METEO_DOWN'] = false;
$GLOBALS['ORCH_SEARCH_ROWS'] = static fn(string $q): array => [];

/** Open-Meteo for the synthetic places, with the hours from the place's current hour on. */
function ember_weather_get_json(string $url): ?array {
  $GLOBALS['ORCH_ASKED'][] = $url;
  parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
  $geo = [
    'Erfurt' => ['name' => 'Erfurt', 'admin1' => 'Thüringen', 'country' => 'Deutschland', 'country_code' => 'DE',
      'latitude' => 50.98, 'longitude' => 11.03, 'timezone' => 'Europe/Berlin'],
    'Düsseldorf' => ['name' => 'Düsseldorf', 'admin1' => 'Nordrhein-Westfalen', 'country' => 'Deutschland', 'country_code' => 'DE',
      'latitude' => 51.22, 'longitude' => 6.78, 'timezone' => 'Europe/Berlin'],
    'Neustadt' => ['name' => 'Neustadt in Holstein', 'admin1' => 'Schleswig-Holstein', 'country' => 'Deutschland', 'country_code' => 'DE',
      'latitude' => 54.11, 'longitude' => 10.81, 'timezone' => 'Europe/Berlin'],
    'Neustadt an der Weinstraße' => ['name' => 'Neustadt an der Weinstraße', 'admin1' => 'Rheinland-Pfalz', 'country' => 'Deutschland',
      'country_code' => 'DE', 'latitude' => 49.35, 'longitude' => 8.14, 'timezone' => 'Europe/Berlin'],
  ];
  if (str_contains($url, 'geocoding-api')) {
    $hit = $geo[(string)($q['name'] ?? '')] ?? null;
    return $hit !== null ? ['results' => [$hit]] : ['generationtime_ms' => 0.1];
  }
  if ($GLOBALS['ORCH_OPEN_METEO_DOWN']) return null;
  $zone = new DateTimeZone((string)($q['timezone'] ?? 'UTC'));
  $now = new DateTimeImmutable('now', $zone);
  $hour = $now->setTime((int)$now->format('H'), 0);
  $times = $temps = $codes = $probs = $rain = [];
  for ($i = 0; $i < COREUI_WEATHER_HOURS; $i++) {
    $at = $hour->modify('+' . $i . ' hour');
    $times[] = $at->format('Y-m-d\TH:i');
    $temps[] = 4 + ($i % 5);
    $codes[] = $i % 3 === 0 ? 61 : 3;
    $probs[] = 10 + 5 * $i;
    $rain[] = $i % 3 === 0 ? 0.3 : 0;
  }
  $days = [$now->format('Y-m-d'), $now->modify('+1 day')->format('Y-m-d'), $now->modify('+2 day')->format('Y-m-d')];
  return ['timezone' => $zone->getName(),
    'current' => ['time' => $now->format('Y-m-d\TH:i'), 'temperature_2m' => 5.4, 'apparent_temperature' => 2.1, 'precipitation' => 0,
      'weather_code' => 3, 'wind_speed_10m' => 12],
    'hourly' => ['time' => $times, 'temperature_2m' => $temps, 'weather_code' => $codes, 'precipitation_probability' => $probs,
      'precipitation' => $rain],
    'daily' => ['time' => $days, 'weather_code' => [3, 61, 3], 'temperature_2m_max' => [7, 8, 6], 'temperature_2m_min' => [1, 2, 0],
      'precipitation_sum' => [0.4, 2.0, 0], 'precipitation_probability_max' => [40, 70, 10], 'wind_speed_10m_max' => [20, 25, 15]]];
}
function ember_weather_live_sources(string $query): array {
  return coreui_weather_sources($query, 'ember_weather_get_json', static fn(): string => '', (new DateTimeImmutable('now'))->format('Y-m-d'));
}
function ember_web_search(string $query, int $limit, int $timeout): array {
  $GLOBALS['ORCH_SEARCHES'][] = $query;
  return ($GLOBALS['ORCH_SEARCH_ROWS'])($query);
}
function ember_web_enabled(): bool { return true; }
function ember_web_limit(): int { return 5; }
function ember_web_timeout(): int { return 5; }
function ember_web_snippet_chars(): int { return 600; }
function ember_web_max_chars(): int { return 12000; }
function ember_cfg(string $key, $default = null) { return $default; }

/** The functions of api/chat.php this test runs for real, loaded without starting the endpoint. */
function orch_chat_load(string $root, array $wanted): void {
  $tokens = token_get_all((string)file_get_contents($root . '/api/chat.php'));
  $found = [];
  for ($i = 0; $i < count($tokens); $i++) {
    if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) continue;
    $j = $i + 1;
    while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
    if (!is_array($tokens[$j]) || !in_array($tokens[$j][1], $wanted, true)) continue;
    $name = $tokens[$j][1];
    $code = ''; $depth = 0; $opened = false;
    for (; $i < count($tokens); $i++) {
      $token = $tokens[$i];
      $code .= is_array($token) ? $token[1] : $token;
      if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $depth++; $opened = true; }
      if ($token === '}') $depth--;
      if ($opened && $depth === 0) break;
    }
    eval($code);
    $found[] = $name;
  }
  $missing = array_diff($wanted, $found);
  orch_test($missing === [], 'api/chat.php functions missing: ' . implode(', ', $missing));
}
orch_chat_load($root, ['ember_without_inline_code', 'ember_extract_web_marker', 'ember_extract_browse_marker',
  'ember_strip_stray_tool_markers', 'ember_web_results_block', 'ember_weather_route_tool', 'ember_weather_miss_hint']);

// --- the TCI of a synthetic account, and the run harness -------------------------------------------------------------
$tciA = ['id' => 'tci-orch-a', 'user_id' => 9101, 'name' => 'Nova', 'person_name' => 'Test Person', 'role' => '', 'instructions' => '',
  'memory_mode' => 'own', 'personality' => null];
$tciB = ['id' => 'tci-orch-b', 'user_id' => 9102, 'name' => 'Lumen', 'person_name' => 'Zweite Person', 'role' => '', 'instructions' => '',
  'memory_mode' => 'own', 'personality' => null];

/** The web step as api/chat.php runs it (ember_agent_run_tool): the real result block, or the miss with its hint. */
function orch_web_step(array $tool): array|string {
  $block = ember_web_results_block((string)$tool['input']);
  if ($block !== '') return $block;
  return ['text' => ember_weather_miss_hint((string)$tool['input']) . 'Die Websuche hat dafuer keine Treffer gebracht.',
    'state' => 'error', 'reason' => 'research_no_search_results'];
}

/**
 * A small careful Core: $parts are the parts of the person's request, each [label, proof regex, sharper search,
 * page goal or '']. It reads only the prompt: the results of the steps so far and the instructions after them.
 */
function orch_core(array $parts): callable {
  return static function (string $prompt) use ($parts): string {
    $results = (string)strstr($prompt, '--- DEINE ARBEITSSCHRITTE');
    $proven = $missing = [];
    foreach ($parts as $part) {
      if (preg_match($part[1], $results) === 1) $proven[] = $part; else $missing[] = $part;
    }
    $answer = static function (array $proven, array $missing) use ($results): string {
      $lines = [];
      foreach ($proven as $p) $lines[] = $p[0] . ': laut den Ergebnissen belegt.';
      if (preg_match('~Datenstand: [^\n]+~u', $results, $m) === 1) $lines[] = 'Quelle: Open-Meteo, ' . $m[0] . '.';
      if ($missing !== []) {
        $lines[] = 'Versucht habe ich die Suche und die Seiten aus den Treffern; nicht belegt ist: '
          . implode(', ', array_column($missing, 0)) . '.';
        $lines[] = '[OFFEN: ' . implode(', ', array_column($missing, 0)) . ']';
      }
      return implode("\n", $lines);
    };
    // The general line of the loop (Mara's chats, and the TCI before 0.9.69): a small Core takes it as "finish now".
    if (str_contains($prompt, 'Reicht das fuer eine gute Antwort')) {
      return implode("\n", array_map(static fn(array $p): string => $p[0] . ': laut den Ergebnissen belegt.', $proven))
        . ($missing !== [] ? "\nFür den Rest schau am besten in einer Wetter-App nach." : '');
    }
    if (str_contains($prompt, 'Das war dein letzter Arbeitsschritt')) return $answer($proven, $missing);
    if (!str_contains($prompt, 'Deckt es jeden Teil davon ab')) return $answer($proven, $missing);
    if ($missing === []) return $answer($proven, []);
    $next = $missing[0];
    $query = implode(', ', array_column($missing, 2));
    $searched = str_contains($results, '„' . $query . '“');
    if (!$searched) return '[WEB: ' . $query . ']';
    if ($next[3] !== '' && str_contains($prompt, '[BROWSE:')) return '[BROWSE: ' . $next[3] . ']';
    // Nothing else may fetch it: the same search once more (the TCI's runner refuses it), then the honest answer.
    if (!str_contains($results, 'schon gemacht')) return '[WEB: ' . $query . ']';
    return $answer($proven, $missing);
  };
}

/**
 * One request of the TCI: the first reply of the Core (the stream's first call), then the real work loop. Returns
 * [loop result, tool calls, events, prompts, saved reply, partial recorded].
 */
function orch_run(string $first, array $parts, array $allowed, ?callable $cancel = null, ?callable $runTool = null): array {
  global $mutation;
  $events = [];
  $tools = [];
  $prompts = [];
  $core = orch_core($parts);
  $runner = $runTool ?? static fn(array $t): array|string => $t['tool'] === 'web' ? orch_web_step($t) : 'Ergebnis fuer ' . $t['input'];
  $tool = coreui_agent_next_tool($first, $allowed);
  $result = coreui_agent_loop_run($first, $tool, 'NEUE NACHRICHT DER PERSON: (synthetisch)', $allowed, 0,
    static function (string $p) use (&$prompts, $core, $mutation): ?string {
      $prompts[] = $p;
      // Mutation: the loop gets no second step (the Core is told to finish after the first result).
      if ($mutation === 'second-call') return $core(str_replace('Deckt es jeden Teil davon ab', 'Reicht das fuer eine gute Antwort', $p));
      return $core($p);
    },
    static function (array $t) use (&$tools, $runner) { $tools[] = $t; return $runner($t); },
    static function (string $k, string $s, string $t, array $m) use (&$events): void { $events[] = [$k, $s, $t, $m]; },
    $cancel ?? static fn(): bool => false,
    static fn(array $t): array => ember_weather_route_tool($t, $allowed));
  $reply = $tool === null ? ember_strip_stray_tool_markers($first) : (string)($result['out'] ?? '');
  // What api/console_stream.php does before it saves the reply: a partial answer is recorded as one.
  $partial = false;
  $GLOBALS['COREUI_WORK_CONTEXT'] = ['user_id' => 9101, 'session_id' => 'orch', 'turn_id' => 1, 'run_key' => 'base'];
  $saved = $reply;
  if ($mutation !== 'partial-done') {
    $saved = orch_settle($reply, $partial);
  } else {
    $saved = coreui_tci_strip_open($reply);
  }
  unset($GLOBALS['COREUI_WORK_CONTEXT']);
  return [$result, $tools, $events, $prompts, $saved, $partial];
}

/** coreui_tci_settle_reply() on a database that only takes the partial work event (SQLite, NOW() as a function). */
function orch_settle(string $reply, bool &$partial): string {
  $pdo = new PDO('sqlite::memory:');
  $pdo->sqliteCreateFunction('NOW', static fn($p = null): string => gmdate('Y-m-d H:i:s'), -1);
  $pdo->exec('CREATE TABLE stu_console_work_events (id INTEGER PRIMARY KEY, user_id INT, session_id TEXT, turn_id INT, run_key TEXT,'
    . ' response_message_id INT, kind TEXT, state TEXT, title TEXT, details_json TEXT, created_at TEXT)');
  $saved = coreui_tci_settle_reply($pdo, $reply);
  $row = $pdo->query('SELECT kind, state, title FROM stu_console_work_events')->fetch(PDO::FETCH_ASSOC);
  $partial = is_array($row) && $row['kind'] === 'run' && $row['title'] === COREUI_TCI_PARTIAL_TITLE;
  return $saved;
}

/** The activity state of a finished request as its list shows it after a reload (the stored run and its partial flag). */
function orch_state(bool $partial): string {
  return coreui_tci_activity_state(['status' => 'completed', 'partial' => $partial ? 1 : 0])[0];
}

$weatherPart = static fn(string $label, string $region): array => [$label,
  '~Live-Wetterdaten fuer ' . preg_quote($label, '~') . ', ' . preg_quote($region, '~') . '.*?\n.*?Nächste Stunden: ~su',
  'Wetter ' . $label . ' naechste Stunden', ''];
$allowed = ['web', 'browse'];

coreui_tci_bind($tciA);
orch_test(coreui_tci_speaks(), 'the TCI is bound for its request');

// --- the TCI's work rules: general, and only for the tools it may use ------------------------------------------------
$work = coreui_tci_work_prompt(true, true);
orch_test(str_contains($work, 'jeden davon ab') && str_contains($work, 'mit Komma getrennt') && str_contains($work, '[BROWSE: ...]')
  && str_contains($work, 'ursprünglichen Auftrag fort') && str_contains($work, 'Small Talk') && str_contains($work, 'nie den Rat'),
  'the work rules: every part, places comma separated, read a page itself, continue after a nudge, small talk without tools');
orch_test(coreui_tci_work_prompt(false, false) === '' && !str_contains(coreui_tci_work_prompt(true, false), '[BROWSE'),
  'no rule names a tool the TCI may not use');
$review = coreui_tci_step_review(false);
orch_test(str_contains($review, 'jeden genannten Ort') && str_contains($review, 'kein ähnlich klingender')
  && str_contains($review, 'Wiederhole keinen Schritt') && str_contains($review, '[OFFEN: was noch fehlt]')
  && str_contains($review, 'Quelle und Datenstand') && str_contains($review, 'Erfinde keine Werte'),
  'after each result: every part, the right place and period, no repeated step, partial marked, source and data timestamp');
$loopSrc = (string)file_get_contents($root . '/api/console_agent_loop.php');
orch_test(str_contains($loopSrc, "coreui_tci_speaks() ? coreui_tci_step_review(\$last) : ''")
  && str_contains($loopSrc, 'if ($tciLoop) $runTool = coreui_tci_no_repeat_runner($runTool);'),
  'the work loop asks the TCI for its check and runs its steps through the no-repeat runner');
foreach (['web', 'browse', 'research', 'image', 'python'] as $name) {
  orch_test(!preg_match('~\b(?:wetter|weather)\b~i', coreui_tci_step_review(false) . $work . coreui_tci_step_review(true))
    || str_contains($work, 'für Wetter bekommst du so'), 'the check names no weather rule apart from the comma hint');
}

// --- TCI-ORCH-01: two places, the next hours: the second fetch happens, both places with hours, source and timestamp ---
$GLOBALS['ORCH_ASKED'] = [];
$parts01 = [$weatherPart('Erfurt', 'Thüringen'), $weatherPart('Düsseldorf', 'Nordrhein-Westfalen')];
[$r, $tools, $events, $prompts, $saved, $partial] = orch_run('[WEB: Wetter Erfurt naechste Stunden]', $parts01, $allowed);
$hourRe = '~Nächste Stunden: ' . (int)(new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))->format('H') . ' Uhr ~u';
orch_test(count($tools) === 2 && $tools[0]['input'] === 'Wetter Erfurt naechste Stunden'
  && $tools[1]['input'] === 'Wetter Düsseldorf naechste Stunden' && $tools[1]['tool'] === 'web',
  'ORCH-01: after the first place the TCI fetches the second itself: ' . json_encode(array_column($tools, 'input'), JSON_UNESCAPED_UNICODE));
orch_test(preg_match($hourRe, $prompts[1]) === 1 && str_contains($prompts[1], 'Datenstand: ')
  && str_contains($prompts[1], 'Uhr Ortszeit (Europe/Berlin)'),
  'ORCH-01: the live data start at the current hour of the place and name their timestamp and time zone');
orch_test(str_contains($saved, 'Erfurt: laut') && str_contains($saved, 'Düsseldorf: laut') && str_contains($saved, 'Quelle: Open-Meteo')
  && !$partial && orch_state($partial) === 'done' && !str_contains($saved, 'App'),
  'ORCH-01: both places in the answer with source and timestamp, the request done: ' . $saved);
orch_test(($r['outcome'] ?? 'completed') !== 'waiting_tool' && $r['browse'] === null,
  'ORCH-01: a place in NRW stays the web step with its hours (no route to the browser for the TCI)');

// --- TCI-ORCH-02: a sentence the place search cannot split: the TCI learns why and names the places one by one ------
$GLOBALS['ORCH_SEARCH_ROWS'] = static fn(string $q): array => [
  ['title' => 'Wetter Deutschland - Vorhersage für alle Orte', 'url' => 'https://wetterportal.example/', 'content' => 'Wetter für jeden Ort in Deutschland.', 'date' => ''],
  ['title' => 'Unwetterwarnungen aktuell', 'url' => 'https://warnportal.example/', 'content' => 'Karte mit Warnungen.', 'date' => '']];
$GLOBALS['ORCH_SEARCHES'] = [];
[$r, $tools, $events, $prompts, $saved, $partial] = orch_run('[WEB: wetter erfurt düsseldorf hbf nächste stunden]', $parts01, $allowed);
orch_test(str_contains($prompts[0], 'weil die Ortssuche keinen Ort darin erkannt hat') && str_contains($prompts[0], 'mit Komma getrennt'),
  'ORCH-02: general hits for a weather search without a place carry the hint how to name the places');
orch_test(count($tools) === 2 && $tools[1]['input'] === 'Wetter Erfurt naechste Stunden, Wetter Düsseldorf naechste Stunden'
  && !$partial && str_contains($saved, 'Düsseldorf: laut'),
  'ORCH-02: the TCI takes the next step instead of finishing with portal links: ' . json_encode(array_column($tools, 'input'), JSON_UNESCAPED_UNICODE));
$rows = coreui_weather_sources('Wetter Erfurt, Nirgendwo naechste Stunden', 'ember_weather_get_json', static fn(): string => '');
orch_test(count($rows) === 2 && str_contains($rows[1]['content'], '"Nirgendwo"') && str_contains($rows[1]['title'], 'kein Ort gefunden'),
  'ORCH-02: a place the search does not find is named, not left out without a word');

// --- TCI-ORCH-03: a similar-sounding place and a temporary error are recognized --------------------------------------
$GLOBALS['ORCH_SEARCH_ROWS'] = static fn(string $q): array => [];
$parts03 = [$weatherPart('Neustadt an der Weinstraße', 'Rheinland-Pfalz')];
[$r, $tools, $events, $prompts, $saved, $partial] = orch_run('[WEB: Wetter Neustadt naechste Stunden]', $parts03, $allowed);
orch_test(str_contains($prompts[0], 'Live-Wetterdaten fuer Neustadt in Holstein, Schleswig-Holstein')
  && count($tools) === 2 && $tools[1]['input'] === 'Wetter Neustadt an der Weinstraße naechste Stunden' && !$partial,
  'ORCH-03: the result names the found place with its region, so a similar-sounding place is recognized and corrected');
$GLOBALS['ORCH_OPEN_METEO_DOWN'] = true;
$parts03b = [$weatherPart('Erfurt', 'Thüringen')];
[$r, $tools, $events, $prompts, $saved, $partial] = orch_run('[WEB: Wetter Erfurt naechste Stunden]', $parts03b, ['web']);
$GLOBALS['ORCH_OPEN_METEO_DOWN'] = false;
$ran = array_filter($events, static fn(array $e): bool => $e[0] === 'tool' && $e[1] === 'error');
$refused = array_filter($events, static fn(array $e): bool => $e[0] === 'tool' && ($e[3]['reason'] ?? '') === 'repeated_failed_step');
orch_test(count($tools) === 1 && count($ran) === 1 && count($refused) === 1 && count($prompts) === 2,
  'ORCH-03: a step that failed is not run again, the TCI is told so: ' . count($tools) . ' runs, ' . count($ran) . ' errors, '
  . count($refused) . ' refused');
orch_test($partial && orch_state($partial) === 'partial' && str_contains($saved, 'nicht belegt ist: Erfurt')
  && !str_contains($saved, '[OFFEN') && !preg_match('~\d+ °C~u', $saved),
  'ORCH-03: no data: an honest partial answer without invented values, its activity "Teilweise erledigt": ' . $saved);

// --- TCI-ORCH-04: a tool the TCI may not use is neither run nor claimed ----------------------------------------------
$levels = coreui_tci_rights_levels(['web' => 'deny', 'browse' => 'deny', 'research' => 'deny', 'browse_write' => 'deny']);
$rightsText = coreui_tci_rights_prompt($levels);
orch_test(str_contains($rightsText, 'Nicht erlaubt:') && str_contains($rightsText, 'ehrlich')
  && coreui_tci_autonomy_prompt($levels, true, true) === '' && coreui_tci_work_prompt(false, false) === '',
  'ORCH-04: without web and browser rights the TCI is told so and offered no tool');
[$r, $tools, $events, $prompts, $saved, $partial] = orch_run('[WEB: Wetter Erfurt naechste Stunden]', $parts03b, []);
orch_test($tools === [] && $prompts === [] && !str_contains($saved, '[WEB') && !str_contains($saved, 'laut den Ergebnissen'),
  'ORCH-04: a marker for a tool it may not use runs nothing and claims no result');
[$r, $tools] = orch_run('[BROWSE: Wetterseite lesen]', $parts03b, ['web']);
orch_test(($tools[0] ?? null) === ['tool' => 'web', 'input' => 'Wetterseite lesen'] && !in_array('browse', array_column($tools, 'tool'), true)
  && $r['browse'] === null, 'ORCH-04: without the browser right a page goal can only become a web search');

// --- TCI-ORCH-05: opening hours of two places, by the same mechanism (no weather logic) ------------------------------
$GLOBALS['ORCH_ASKED'] = [];
$GLOBALS['ORCH_SEARCHES'] = [];
$GLOBALS['ORCH_SEARCH_ROWS'] = static function (string $q): array {
  if (str_contains($q, 'Stadtbibliothek')) return [['title' => 'Stadtbibliothek Musterstadt: Öffnungszeiten',
    'url' => 'https://bibliothek.example/zeiten', 'content' => 'Öffnungszeiten Stadtbibliothek: Mo bis Fr 10 bis 19 Uhr.', 'date' => '']];
  return [['title' => 'Museen in Musterstadt, Übersicht', 'url' => 'https://museen.example/', 'content' => 'Alle Museen der Stadt auf einen Blick.', 'date' => '']];
};
$parts05 = [['Stadtbibliothek', '~Öffnungszeiten Stadtbibliothek: Mo bis Fr~u', 'Oeffnungszeiten Stadtbibliothek Musterstadt', ''],
  ['Kunstmuseum', '~Öffnungszeiten Kunstmuseum: ~u', 'Oeffnungszeiten Kunstmuseum Musterstadt',
    'Öffnungszeiten des Kunstmuseums Musterstadt von seiner Website lesen']];
[$r, $tools, $events, $prompts, $saved, $partial] = orch_run('[WEB: Oeffnungszeiten Stadtbibliothek Musterstadt]', $parts05, $allowed);
orch_test(array_column($tools, 'input') === ['Oeffnungszeiten Stadtbibliothek Musterstadt', 'Oeffnungszeiten Kunstmuseum Musterstadt']
  && $r['browse'] === 'Öffnungszeiten des Kunstmuseums Musterstadt von seiner Website lesen' && ($r['outcome'] ?? '') === 'waiting_tool',
  'ORCH-05: the missing place is searched, and with only an overview page the TCI reads the page itself: '
  . json_encode([array_column($tools, 'input'), $r['browse']], JSON_UNESCAPED_UNICODE));
orch_test($GLOBALS['ORCH_ASKED'] === [] && count($GLOBALS['ORCH_SEARCHES']) === 2, 'ORCH-05: no weather source was asked');

// --- TCI-ORCH-06: small talk without tools -------------------------------------------------------------------------
[$r, $tools, $events, $prompts, $saved, $partial] = orch_run('Hallo! Mir geht es gut, danke. Und wie war dein Tag?', [], $allowed);
orch_test($tools === [] && $prompts === [] && $saved === 'Hallo! Mir geht es gut, danke. Und wie war dein Tag?' && !$partial,
  'ORCH-06: small talk runs no tool and is no activity');

// --- TCI-ORCH-07: a nudge continues the original request, and only fetches what was missing ---------------------------
// The answer before the nudge had Erfurt with hours and said Düsseldorf was missing; the nudge's first step goes for it.
[$r, $tools, $events, $prompts, $saved, $partial] = orch_run('[WEB: Wetter Düsseldorf naechste Stunden]',
  [$weatherPart('Düsseldorf', 'Nordrhein-Westfalen')], $allowed);
orch_test(count($tools) === 1 && $tools[0]['input'] === 'Wetter Düsseldorf naechste Stunden' && !$partial
  && str_contains($saved, 'Düsseldorf: laut') && !str_contains($saved, 'und?'),
  'ORCH-07: after a nudge the missing part is fetched, the person\'s nudge is not echoed');
orch_test(str_contains($work, 'statt ihre Nachricht zu wiederholen'), 'ORCH-07: the rule against repeating the person\'s message');
$workerSrc = (string)file_get_contents($root . '/tools/ember_browse_worker.py');
orch_test(str_contains($workerSrc, 'def strip_echo('), 'ORCH-07: the browser report removes an echo of the request (tools/ember_browse_worker.py)');

// --- TCI-ORCH-08: separation: Mara's chats and another account keep their own way -----------------------------------
coreui_tci_bind(null);
orch_test(!coreui_tci_speaks() && str_contains(coreui_agent_step_prompt('B', [['label' => 'x', 'result' => 'y', 'state' => 'success', 'tool' => 'web', 'step' => 1]], 1, 6, $allowed),
  'Reicht das fuer eine gute Antwort'), 'ORCH-08: Mara\'s chats keep the general line of the loop');
$GLOBALS['ORCH_ASKED'] = [];
orch_test(ember_weather_route_tool(['tool' => 'web', 'input' => 'Wetter Düsseldorf heute'], $allowed)['tool'] === 'browse',
  'ORCH-08: in Mara\'s chats a place in NRW keeps the operator\'s route to the WDR page (0.6.22)');
orch_test(ember_weather_miss_hint('Wetter heute') === '' && coreui_tci_open_note('[OFFEN: x]') === null,
  'ORCH-08: the hint for the place search and the partial marker are the TCI\'s only');
coreui_tci_bind($tciB);
$calls = [];
$serial = static function (string $p) use (&$calls): ?string { $calls[] = 'core'; return 'Fertig.'; };
coreui_agent_loop_run('[WEB: Oeffnungszeiten Stadtbibliothek Musterstadt]', ['tool' => 'web', 'input' => 'Oeffnungszeiten Stadtbibliothek Musterstadt'],
  'B', $allowed, 0, $serial, static function (array $t) use (&$calls): string { $calls[] = 'tool'; return 'Treffer'; },
  static function (): void {}, static fn(): bool => false);
orch_test($calls === ['tool', 'core'] && coreui_tci_current()['user_id'] === 9102,
  'ORCH-08: another account\'s TCI runs one step after the other in the one queue, bound to its own account');
coreui_tci_bind($tciA);

// --- TCI-ORCH-09: cancel, error, approval and partial are real states ------------------------------------------------
[$r] = orch_run('[WEB: Wetter Erfurt naechste Stunden]', $parts01, $allowed, static fn(): bool => true);
orch_test(($r['outcome'] ?? '') === 'cancelled' || ($r['steps'] ?? 9) <= 1, 'ORCH-09: a cancel stops the run');
orch_test(coreui_tci_activity_state(['status' => 'cancelled'])[0] === 'cancelled' && coreui_tci_activity_state(['status' => 'failed'])[0] === 'failed'
  && coreui_tci_activity_state(['status' => 'interrupted'])[0] === 'paused'
  && coreui_tci_activity_state(['status' => 'waiting_tool'], ['status' => 'running', 'wait_kind' => 'write_site', 'wait_open' => 1]) === ['attention', 'write_site']
  && orch_state(true) === 'partial' && orch_state(false) === 'done',
  'ORCH-09: cancelled, failed, paused, waiting for a decision, partly done and done are told apart');
orch_test(in_array('partial', COREUI_TCI_ACTIVITY_STATES, true)
  && array_search('partial', COREUI_TCI_ACTIVITY_STATES, true) < array_search('done', COREUI_TCI_ACTIVITY_STATES, true),
  'ORCH-09: a partly done request sorts before the done ones');
$repeat = coreui_tci_no_repeat_runner(static fn(array $t): array => ['text' => 'nichts', 'state' => 'error', 'reason' => 'x']);
$again = $repeat(['tool' => 'web', 'input' => 'A  b']);
$again = $repeat(['tool' => 'web', 'input' => 'a b']);
$more = coreui_tci_no_repeat_runner(static fn(array $t): string => 'Treffer');
orch_test(($again['reason'] ?? '') === 'repeated_failed_step' && $more(['tool' => 'web', 'input' => 'WEITER']) === 'Treffer'
  && $more(['tool' => 'web', 'input' => 'WEITER']) === 'Treffer',
  'ORCH-09: a retry of a failed step is refused, a request for further hits is not');
$jsSrc = (string)file_get_contents($root . '/js/coreui-personal-tci.js');
orch_test(str_contains($jsSrc, "partial: 'Teilweise erledigt'") && str_contains($jsSrc, "'paused', 'partial', 'failed'"),
  'ORCH-09: the page names the partial state');

// --- TCI-ORCH-10: after a reload the request keeps its state and its own steps ---------------------------------------
$actSrc = (string)file_get_contents($root . '/api/personal_tci_activities.php');
orch_test(str_contains($actSrc, "AND p.kind=\\'run\\' AND p.title=?) AS partial") && str_contains($actSrc, '[COREUI_TCI_PARTIAL_TITLE, $uid, $sessionId]'),
  'ORCH-10: the stored partial step of the request decides its state after a reload');
orch_test(coreui_tci_activity_step_title('commentary', 'Mara meldet ihren naechsten Schritt', '{"public_note":"Ich hole jetzt noch die Stunden für den zweiten Ort."}')
    === 'Ich hole jetzt noch die Stunden für den zweiten Ort.'
  && coreui_tci_activity_step_title('commentary', 'Mara meldet ihren naechsten Schritt', '{}') === ''
  && coreui_tci_activity_step_title('run', COREUI_TCI_PARTIAL_TITLE) === 'Teilergebnis: Es fehlt noch etwas'
  && coreui_tci_activity_step_title('tool', 'Mara hat ein natives Werkzeug angefordert') === 'Natives Werkzeug angefordert'
  && !str_contains(coreui_tci_activity_step_title('tool', 'Mara reagiert auf etwas Neues'), 'Mara'),
  'ORCH-10: its history shows its own progress words and never names Mara');
$streamSrc = (string)file_get_contents($root . '/api/console_stream.php');
$chatSrc = (string)file_get_contents($root . '/api/chat.php');
orch_test(str_contains($streamSrc, "if (\$reply !== '' && function_exists('coreui_tci_settle_reply')) \$reply = coreui_tci_settle_reply(\$pdo, \$reply);")
  && str_contains($chatSrc, "if (\$channel === 'console' && function_exists('coreui_tci_settle_reply')) \$reply = coreui_tci_settle_reply(\$pdo, (string)\$reply);")
  && str_contains((string)file_get_contents($root . '/js/console-app.js'), '|DEEP|ERLEDIGEN|OFFEN):'),
  'ORCH-10: the reply is settled before it is saved (live and in the background), the marker never shows');
orch_test(str_contains($chatSrc, 'if (function_exists(\'coreui_tci_speaks\') && coreui_tci_speaks()) return $tool;'),
  'ORCH-10: the TCI\'s weather step is never rerouted by keywords');

// --- the mutations of the work order: each must make this test fail ---------------------------------------------------
if ($mutation === '') {
  foreach (['second-call', 'partial-done'] as $m) {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --mutate=' . $m . ' 2>&1';
    $output = [];
    exec($cmd, $output, $code);
    orch_test($code !== 0 && str_contains(implode("\n", $output), 'TCI orchestration FAIL'),
      'the mutation "' . $m . '" must be detected, the test passed with it');
  }
}
echo "CoreAI TCI orchestration: every part fetched, partial results marked, no keyword route, mutations detected OK\n";
