<?php
declare(strict_types=1);

/*
 * CoreAI 0.9.15: the Deep Research settings in Admin Core > Betrieb > Deep Research.
 * 0.9.16: with the search and the browser of a run (results per search, free fallbacks, the
 * DuckDuckGo backup search, browser pages, the image analysis and its screenshots per page).
 *
 * Checks api/deep_research_settings.php offline: the bounds, defaults and rules are the browser
 * worker's own (read from its Python source), what the Inhaber enters is checked before anything
 * is stored, only values other than the default are stored, a setting in api/config.local.php
 * wins and is never stored, a role Core must be a local Core this server's Ollama has, and the
 * MCP search needs an https:// address outside this installation's network and a read-only tool.
 * The endpoint in api/admin.php is Inhaber only, behind CSRF, and its audit names no values.
 * SQLite in memory stands in for the database; no request leaves this test.
 */

if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
require_once $root . '/api/deep_research_settings.php';

function dr_test(bool $ok, string $why): void {
  if (!$ok) {
    fwrite(STDERR, "Deep Research settings FAIL: {$why}\n");
    exit(1);
  }
}

$spec = COREUI_DEEP_RESEARCH_SETTINGS;
$read = static fn(string $rel): string => (string)file_get_contents($root . '/' . $rel);

// --- 1. The worker's own bounds, defaults and rules ------------------------------------------
dr_test(count($spec) === 25, 'the card has 25 settings');
$budget = $read('tools/coreai_deep_research.py');
$from = substr($budget, (int)strpos($budget, 'def budget_from(cfg):'));
$from = substr($from, 0, (int)strpos($from, "\n\n\n"));
preg_match_all('~num\("(STU_DEEP_RESEARCH_[A-Z_]+)", (\d+), (\d+), (\d+)\)~', $from, $nums, PREG_SET_ORDER);
dr_test(count($nums) >= 10, 'budget_from() is found in tools/coreai_deep_research.py');
$bounds = [];
foreach ($nums as [, $key, $default, $min, $max]) $bounds[$key] = [(int)$default, (int)$min, (int)$max];
$worker = $read('tools/ember_browse_worker.py');
dr_test(preg_match('~cfg_int\(self\.cfg, "STU_DEEP_RESEARCH_PYTHON_WAIT", (\d+), (\d+), (\d+)\)~', $worker, $wait) === 1,
  'the worker reads STU_DEEP_RESEARCH_PYTHON_WAIT with cfg_int()');
$bounds['STU_DEEP_RESEARCH_PYTHON_WAIT'] = [(int)$wait[1], (int)$wait[2], (int)$wait[3]];
// 0.9.16: the search and browser settings read with cfg_int() in the worker and the research browser.
$browser = $read('tools/coreai_research_browser.py');
foreach (['STU_DEEP_RESEARCH_FREE_FALLBACKS' => [$worker, 2], 'STU_DEEP_RESEARCH_BACKUP_SEARCHES' => [$worker, 1],
          'STU_DEEP_RESEARCH_BROWSER_ACTIONS' => [$browser, 1]] as $key => [$source, $times]) {
  preg_match_all('~cfg_int\(\s*(?:self\.)?cfg, "' . $key . '", (\d+), (\d+), (\d+)\)~', $source, $reads, PREG_SET_ORDER);
  $found = array_unique(array_map(static fn(array $m): string => "{$m[1]},{$m[2]},{$m[3]}", $reads));
  dr_test(count($reads) === $times && count($found) === 1, "{$key}: read {$times} time(s) with one default and bounds (" . json_encode($found) . ')');
  [$d, $lo, $hi] = array_map('intval', explode(',', $found[0]));
  $bounds[$key] = [$d, $lo, $hi];
}
foreach ($spec as $key => $row) {
  if ($row['type'] !== 'int') continue;
  dr_test(isset($bounds[$key]) && $bounds[$key] === [$row['default'], $row['min'], $row['max']],
    "{$key}: default and bounds are the worker's (" . json_encode($bounds[$key] ?? null) . ')');
}
dr_test(($bounds['STU_DEEP_RESEARCH_HYBRID'] ?? null) === [1, 0, 1] && $spec['STU_DEEP_RESEARCH_HYBRID']['default'] === true
  && ($spec['STU_DEEP_RESEARCH_HYBRID']['file'] ?? '') === 'int', 'the Lead/Worker mode is the worker\'s number from 0 to 1, on by default');
foreach (['STU_DEEP_RESEARCH_PYTHON_ENABLED' => 'True', 'STU_DEEP_RESEARCH_MCP_ENABLED' => 'False',
          'STU_DEEP_RESEARCH_BACKUP_SEARCH' => 'True', 'STU_DEEP_RESEARCH_VISUAL_ENABLED' => 'True'] as $key => $default) {
  dr_test(str_contains($worker, "cfg_bool(self.cfg, \"{$key}\", {$default})")
    && $spec[$key]['default'] === ($default === 'True'), "{$key}: the worker's switch and default");
}
$mcp = $read('tools/coreai_research_mcp.py');
dr_test(str_contains($mcp, 'method not in ("' . implode('", "', COREUI_DEEP_RESEARCH_MCP_FIELDS) . '")')
  && str_contains($mcp, 'cfg.get("STU_DEEP_RESEARCH_MCP_QUERY_FIELD") or "query"')
  && $spec['STU_DEEP_RESEARCH_MCP_QUERY_FIELD']['default'] === 'query', 'the MCP field names and default are the adapter\'s');
// 0.9.32: one pattern for a read-only tool name, the adapter's READ_TOOL_PATTERN (raw string pieces) and PHP's
// COREUI_MCP_READ_TOOL, used by the settings and by the + menu's data-flow line.
$pyPattern = preg_match('~READ_TOOL_PATTERN = \((.*?)\)\nREAD_NAMES = re\.compile\(READ_TOOL_PATTERN, re\.I\)~s', $mcp, $m) === 1
  && preg_match_all('~r"([^"]*)"~', $m[1], $parts) > 0 ? implode('', $parts[1]) : '';
dr_test($pyPattern !== '' && str_ends_with($pyPattern, '$') && COREUI_MCP_READ_TOOL === '~' . substr($pyPattern, 0, -1) . '\z~i'
  && str_contains($mcp, 'not READ_NAMES.fullmatch(tool)')
  && str_contains($read('api/deep_research_settings.php'), 'return coreui_mcp_read_tool($tool);')
  && str_contains($read('api/console_composer_intent.php'), "|| !coreui_mcp_read_tool(\$tool)"),
  'a read-only MCP tool is the adapter\'s rule');
foreach (['web_search_exa' => true, 'microsoft_docs_search' => true, 'aws___search_documentation' => true, 'query-docs' => true,
          'search' => true, 'Find_Docs' => true, 'search_articles' => true, 'search_' . str_repeat('a', 73) => true,
          'search_' . str_repeat('a', 74) => false, 'delete_user' => false, 'get_and_delete' => false, 'execute_query' => false,
          'deep_researcher_start' => false, 'web_search-send' => false, '_search' => false, '1search' => false, 'searchengine' => false,
          'search x' => false, "search_x\nread_y" => false, '' => false] as $name => $ok) {
  dr_test(coreui_deep_research_mcp_tool((string)$name) === $ok, 'MCP tool name ' . json_encode((string)$name) . ($ok ? ' is read-only' : ' is refused'));
}
dr_test(str_contains($worker, 'LOCAL_CORE_NAME = re.compile(r"[A-Za-z0-9][A-Za-z0-9._:/-]{0,159}")')
  && str_contains($read('tools/coreai_context.py'), '(?:^|[:._-])cloud(?:$|[:._-])'), 'a local Core name is the worker\'s rule');

// --- 2. Names, tools and addresses ---------------------------------------------------------------
foreach (['qwen3:32b' => true, 'library/qwen3:8b' => true, 'cloudy:1b' => true, 'qwen3-coder:480b-cloud' => false,
          'gpt-oss:120b-cloud' => false, 'cloud' => false, 'extern:provider-core' => false, 'bad name' => false,
          '' => false, '-x' => false, str_repeat('a', 160) => true, str_repeat('a', 161) => false] as $name => $ok) {
  dr_test(coreui_deep_research_local_core((string)$name) === $ok, "local Core rule for '{$name}'");
}
foreach (['search_web' => true, 'SEARCH_WEB' => true, 'read_page_2' => true, 'search_' => false, 'delete_all' => false,
          'search web' => false, 'search-' => false, 'search_' . str_repeat('a', 74) => false] as $tool => $ok) {
  dr_test(coreui_deep_research_mcp_tool((string)$tool) === $ok, "read-only tool rule for '{$tool}'");
}
foreach ([['https://mcp.example.com/mcp', false, ''], ['http://mcp.example.com/mcp', false, 'https'],
          ['https://', false, 'https'], ['ftp://mcp.example.com', false, 'https'], ['https://u:p@mcp.example.com/', false, 'invalid'],
          ['https://u@mcp.example.com/', false, 'invalid'], ['https://mcp.example.com/a b', false, 'invalid'],
          ["https://mcp.example.com/\n", false, 'invalid'], ['https://mcp.example.com/' . str_repeat('a', 480), false, 'invalid'],
          ['https://127.0.0.1/mcp', false, 'private'], ['https://localhost:8443/', false, 'private'],
          ['https://[::1]/mcp', false, 'private'], ['https://10.0.0.5/', false, 'private'], ['https://192.168.1.2/', false, 'private'],
          ['https://127.0.0.1/mcp', true, ''], ['https://10.0.0.5/', true, '']] as [$url, $private, $problem]) {
  dr_test(coreui_deep_research_mcp_url_problem($url, $private) === $problem,
    'MCP address ' . json_encode($url) . " gives '{$problem}', got '" . coreui_deep_research_mcp_url_problem($url, $private) . "'");
}

// --- 3. A file value as the worker reads it ------------------------------------------------------
foreach ([['STU_DEEP_RESEARCH_MAX_MINUTES', '500', 120], ['STU_DEEP_RESEARCH_MAX_MINUTES', '0', 3], ['STU_DEEP_RESEARCH_MAX_MINUTES', 'abc', 30],
          ['STU_DEEP_RESEARCH_MAX_MINUTES', ' 45 ', 45], ['STU_DEEP_RESEARCH_MAX_MINUTES', 45, 45], ['STU_DEEP_RESEARCH_EXTRA_WORKERS', '-3', 0],
          ['STU_DEEP_RESEARCH_HYBRID', '0', false], ['STU_DEEP_RESEARCH_HYBRID', '1', true], ['STU_DEEP_RESEARCH_HYBRID', 'off', true],
          ['STU_DEEP_RESEARCH_HYBRID', false, false], ['STU_DEEP_RESEARCH_HYBRID', '7', true],
          ['STU_DEEP_RESEARCH_PYTHON_ENABLED', 'off', false], ['STU_DEEP_RESEARCH_PYTHON_ENABLED', 'nein', false],
          ['STU_DEEP_RESEARCH_PYTHON_ENABLED', 'maybe', true], ['STU_DEEP_RESEARCH_MCP_ENABLED', 'yes', true],
          ['STU_DEEP_RESEARCH_MCP_ENABLED', 'maybe', false], ['STU_DEEP_RESEARCH_LEAD_MODEL', ' qwen3:32b ', 'qwen3:32b'],
          ['STU_DEEP_RESEARCH_MCP_URL', ['x'], ''], ['STU_DEEP_RESEARCH_FREE_FALLBACKS', '99', 50],
          ['STU_DEEP_RESEARCH_FREE_FALLBACKS', 0, 0], ['STU_DEEP_RESEARCH_BROWSER_PAGES_PER_STEP', '0', 0],
          ['STU_DEEP_RESEARCH_BROWSER_ACTIONS', '0', 1], ['STU_DEEP_RESEARCH_RESULTS_PER_QUERY', '25', 10],
          ['STU_DEEP_RESEARCH_BACKUP_SEARCH', false, false], ['STU_DEEP_RESEARCH_BACKUP_SEARCH', 'off', false],
          ['STU_DEEP_RESEARCH_VISUAL_ENABLED', '0', false], ['STU_DEEP_RESEARCH_VISUAL_ENABLED', 'maybe', true]] as [$key, $raw, $want]) {
  dr_test(coreui_deep_research_file_value($key, $raw) === $want, "{$key} = " . json_encode($raw) . ' reads as ' . json_encode($want));
}

// --- 4. The stored row ---------------------------------------------------------------------------
$decoded = coreui_deep_research_decode(json_encode(['values' => [
  'STU_DEEP_RESEARCH_MAX_MINUTES' => 45, 'STU_DEEP_RESEARCH_PAGES_PER_STEP' => '7', 'STU_DEEP_RESEARCH_HYBRID' => 0,
  'STU_DEEP_RESEARCH_PYTHON_ENABLED' => false, 'STU_DEEP_RESEARCH_LEAD_MODEL' => ' qwen3:32b ', 'STU_DEEP_RESEARCH_WORKER_MODEL' => 7,
  'STU_DEEP_RESEARCH_MCP_URL' => "https://x\n", 'STU_DEEP_RESEARCH_MCP_READ_TOOL' => str_repeat('a', 501), 'STU_NOT_A_CARD_SETTING' => 1,
], 'updated_at' => '2026-12-18T09:15:00Z']));
dr_test($decoded === ['values' => ['STU_DEEP_RESEARCH_MAX_MINUTES' => 45, 'STU_DEEP_RESEARCH_PYTHON_ENABLED' => false,
  'STU_DEEP_RESEARCH_LEAD_MODEL' => 'qwen3:32b'], 'updated_at' => '2026-12-18T09:15:00Z'],
  'a tampered row keeps only known settings of the right type (' . json_encode($decoded) . ')');
foreach ([null, '', '{not json', '[]', '{"values":"x"}', '{"values":[],"updated_at":"yesterday"}'] as $raw) {
  dr_test(coreui_deep_research_decode($raw) === ['values' => [], 'updated_at' => ''], 'an empty or broken row is nothing saved: ' . json_encode($raw));
}

// --- 5. What a run uses ----------------------------------------------------------------------------
$effective = coreui_deep_research_effective_from(['STU_DEEP_RESEARCH_MAX_MINUTES' => '60', 'STU_DEEP_RESEARCH_MCP_ENABLED' => 'on'],
  ['STU_DEEP_RESEARCH_MAX_MINUTES' => 45, 'STU_DEEP_RESEARCH_PAGES_PER_STEP' => 7]);
dr_test(count($effective) === 25 && $effective['STU_DEEP_RESEARCH_MAX_MINUTES'] === '60' && $effective['STU_DEEP_RESEARCH_MCP_ENABLED'] === 'on'
  && $effective['STU_DEEP_RESEARCH_PAGES_PER_STEP'] === 7 && $effective['STU_DEEP_RESEARCH_QUERIES_PER_STEP'] === 4
  && $effective['STU_DEEP_RESEARCH_MCP_QUERY_FIELD'] === 'query', 'api/config.local.php first, as written there, then Admin Core, then the default');
$disclosed = coreui_deep_research_effective_from([], ['STU_DEEP_RESEARCH_MCP_ENABLED' => true,
  'STU_DEEP_RESEARCH_MCP_URL' => 'https://mcp.example.com/mcp', 'STU_DEEP_RESEARCH_MCP_READ_TOOL' => 'search_web']);
dr_test(coreui_composer_mcp_endpoint($disclosed['STU_DEEP_RESEARCH_MCP_ENABLED'], $disclosed['STU_DEEP_RESEARCH_MCP_URL'],
  $disclosed['STU_DEEP_RESEARCH_MCP_READ_TOOL'], $disclosed['STU_DEEP_RESEARCH_MCP_QUERY_FIELD'], false) === 'https://mcp.example.com/mcp',
  'an MCP search switched on in Admin Core is named in the + menu');
$composer = $read('api/composer_tools.php');
dr_test(str_contains($composer, "require_once __DIR__ . '/deep_research_settings.php';")
  && str_contains($composer, '$research = coreui_deep_research_effective($pdo);')
  && !preg_match("~ember_cfg\('STU_DEEP_RESEARCH_MCP_~", $composer), 'the + menu takes the MCP values a run uses');
// 0.9.16: and the DuckDuckGo backup search a run uses.
dr_test(str_contains($composer, "coreui_composer_config_switch(\$research['STU_DEEP_RESEARCH_BACKUP_SEARCH'], true), \$mcp);")
  && !str_contains($composer, "ember_cfg('STU_DEEP_RESEARCH_BACKUP_SEARCH'"), 'the + menu takes the backup search a run uses');
foreach ([[[], [], true], [[], ['STU_DEEP_RESEARCH_BACKUP_SEARCH' => false], false], [['STU_DEEP_RESEARCH_BACKUP_SEARCH' => 'on'],
          ['STU_DEEP_RESEARCH_BACKUP_SEARCH' => false], true], [['STU_DEEP_RESEARCH_BACKUP_SEARCH' => false], [], false]] as [$file, $saved, $want]) {
  $flow = coreui_composer_data_flow('http://127.0.0.1:18889/search', [], false,
    coreui_composer_config_switch(coreui_deep_research_effective_from($file, $saved)['STU_DEEP_RESEARCH_BACKUP_SEARCH'], true));
  dr_test(in_array('DuckDuckGo', $flow['deep_fallback'], true) === $want,
    'the + menu names DuckDuckGo for Deep Research by the file, then Admin Core (' . json_encode([$file, $saved]) . ')');
}
dr_test(coreui_deep_research_local_cores([['name' => 'qwen3:8b'], ['name' => 'gpt-oss:120b-cloud'], 'gemma3:12b', ['name' => 'qwen3:8b'],
  ['name' => 'bad name'], ['name' => 'Qwen3:32b'], ['size' => 1], 'extern:x']) === ['gemma3:12b', 'qwen3:8b', 'Qwen3:32b'],
  'a role Core is chosen from the local Cores Ollama lists, without cloud Cores, each once and in natural order');

// --- 6. What the Inhaber enters ----------------------------------------------------------------------
$v = static fn(array $in, array $file = [], array $saved = [], ?array $installed = [], bool $private = false): array
  => coreui_deep_research_validate($in, $file, $saved, $installed, $private);
dr_test($v([]) === ['values' => [], 'errors' => []], 'nothing entered: nothing stored');
dr_test($v(['STU_DEEP_RESEARCH_MAX_MINUTES' => '45', 'STU_DEEP_RESEARCH_PAGES_PER_STEP' => 7, 'STU_DEEP_RESEARCH_QUERIES_PER_STEP' => 4,
  'STU_DEEP_RESEARCH_HYBRID' => false, 'STU_DEEP_RESEARCH_PYTHON_ENABLED' => true])
  === ['values' => ['STU_DEEP_RESEARCH_MAX_MINUTES' => 45, 'STU_DEEP_RESEARCH_PAGES_PER_STEP' => 7, 'STU_DEEP_RESEARCH_HYBRID' => false], 'errors' => []],
  'only values other than the default are stored, a whole number as a number');
foreach ([[121, 'range'], [2, 'range'], ['-1', 'invalid'], [4.5, 'invalid'], [true, 'invalid'], ['', 'invalid'], ['1e3', 'invalid'], [null, 'invalid']] as [$value, $code]) {
  dr_test($v(['STU_DEEP_RESEARCH_MAX_MINUTES' => $value])['errors'] === ['STU_DEEP_RESEARCH_MAX_MINUTES' => $code],
    'Laufzeit ' . json_encode($value) . " is refused as {$code}");
}
dr_test($v(['STU_DEEP_RESEARCH_EXTRA_WORKERS' => 0])['values'] === ['STU_DEEP_RESEARCH_EXTRA_WORKERS' => 0], 'the lowest bound is allowed');
// 0.9.16: the search and browser settings, by the same rules.
dr_test($v(['STU_DEEP_RESEARCH_FREE_FALLBACKS' => 0, 'STU_DEEP_RESEARCH_BROWSER_PAGES_PER_STEP' => '0', 'STU_DEEP_RESEARCH_BACKUP_SEARCHES' => 12,
  'STU_DEEP_RESEARCH_RESULTS_PER_QUERY' => 10, 'STU_DEEP_RESEARCH_BROWSER_ACTIONS' => 4, 'STU_DEEP_RESEARCH_BACKUP_SEARCH' => false,
  'STU_DEEP_RESEARCH_VISUAL_ENABLED' => true]) === ['values' => ['STU_DEEP_RESEARCH_FREE_FALLBACKS' => 0,
  'STU_DEEP_RESEARCH_BACKUP_SEARCH' => false, 'STU_DEEP_RESEARCH_BACKUP_SEARCHES' => 12, 'STU_DEEP_RESEARCH_BROWSER_PAGES_PER_STEP' => 0,
  'STU_DEEP_RESEARCH_BROWSER_ACTIONS' => 4], 'errors' => []],
  'no free fallbacks, no browser, the most backup searches and screenshots, the backup search off: stored; the defaults not');
dr_test($v(['STU_DEEP_RESEARCH_FREE_FALLBACKS' => 51, 'STU_DEEP_RESEARCH_RESULTS_PER_QUERY' => 0, 'STU_DEEP_RESEARCH_BROWSER_PAGES_PER_STEP' => 7,
  'STU_DEEP_RESEARCH_BACKUP_SEARCHES' => 13, 'STU_DEEP_RESEARCH_BROWSER_ACTIONS' => 0, 'STU_DEEP_RESEARCH_VISUAL_ENABLED' => 'off',
  'STU_DEEP_RESEARCH_BACKUP_SEARCH' => 0])['errors'] === ['STU_DEEP_RESEARCH_RESULTS_PER_QUERY' => 'range', 'STU_DEEP_RESEARCH_FREE_FALLBACKS' => 'range',
  'STU_DEEP_RESEARCH_BACKUP_SEARCH' => 'invalid', 'STU_DEEP_RESEARCH_BACKUP_SEARCHES' => 'range', 'STU_DEEP_RESEARCH_BROWSER_PAGES_PER_STEP' => 'range',
  'STU_DEEP_RESEARCH_VISUAL_ENABLED' => 'invalid', 'STU_DEEP_RESEARCH_BROWSER_ACTIONS' => 'range'],
  'a search or browser value out of bounds and a switch that is not true or false are refused');
dr_test($v(['STU_DEEP_RESEARCH_HYBRID' => 'no', 'STU_DEEP_RESEARCH_PYTHON_ENABLED' => 1])['errors']
  === ['STU_DEEP_RESEARCH_HYBRID' => 'invalid', 'STU_DEEP_RESEARCH_PYTHON_ENABLED' => 'invalid'], 'a switch is true or false only');
dr_test($v(['STU_NOT_A_CARD_SETTING' => 1, 0 => 'x'])['errors'] === ['STU_NOT_A_CARD_SETTING' => 'unknown', '0' => 'unknown'], 'an unknown setting is refused');
$checked = $v(['STU_DEEP_RESEARCH_MAX_MINUTES' => 999, 'STU_DEEP_RESEARCH_PAGES_PER_STEP' => 8],
  ['STU_DEEP_RESEARCH_MAX_MINUTES' => '60'], ['STU_DEEP_RESEARCH_MAX_MINUTES' => 45, 'STU_DEEP_RESEARCH_DEPTH_ROUNDS' => 4]);
dr_test($checked === ['values' => ['STU_DEEP_RESEARCH_PAGES_PER_STEP' => 8, 'STU_DEEP_RESEARCH_DEPTH_ROUNDS' => 4], 'errors' => []],
  'a setting in api/config.local.php is never checked or stored, an old saved value for it goes, a setting not sent keeps its saved value');
// Role Cores
foreach ([['qwen3-coder:480b-cloud', 'not_local'], ['extern:provider-core', 'not_local'], ['bad name', 'not_local'],
          [str_repeat('a', 161), 'invalid'], [7, 'invalid']] as [$core, $code]) {
  dr_test($v(['STU_DEEP_RESEARCH_LEAD_MODEL' => $core], [], [], ['qwen3:32b'])['errors'] === ['STU_DEEP_RESEARCH_LEAD_MODEL' => $code],
    'role Core ' . json_encode($core) . " is refused as {$code}");
}
dr_test($v(['STU_DEEP_RESEARCH_LEAD_MODEL' => 'gemma3:12b'], [], [], null)['errors'] === ['STU_DEEP_RESEARCH_LEAD_MODEL' => 'cores_unavailable'],
  'a new role Core needs Ollama to answer');
dr_test($v(['STU_DEEP_RESEARCH_LEAD_MODEL' => 'gemma3:12b'], [], [], ['qwen3:32b'])['errors'] === ['STU_DEEP_RESEARCH_LEAD_MODEL' => 'not_installed'],
  'a role Core Ollama does not have is refused');
dr_test($v(['STU_DEEP_RESEARCH_LEAD_MODEL' => ' gemma3:12b ', 'STU_DEEP_RESEARCH_CITATION_MODEL' => ''], [], [], ['gemma3:12b'])
  === ['values' => ['STU_DEEP_RESEARCH_LEAD_MODEL' => 'gemma3:12b'], 'errors' => []], 'an installed role Core is stored trimmed; empty means the run\'s own Core');
foreach ([null, []] as $installed) {
  dr_test($v(['STU_DEEP_RESEARCH_WORKER_MODEL' => 'old:1b'], [], ['STU_DEEP_RESEARCH_WORKER_MODEL' => 'old:1b'], $installed)
    === ['values' => ['STU_DEEP_RESEARCH_WORKER_MODEL' => 'old:1b'], 'errors' => []],
    'a role Core saved before keeps its place while Ollama does not list it (' . json_encode($installed) . ')');
}
dr_test($v(['STU_DEEP_RESEARCH_WORKER_MODEL' => ''], [], ['STU_DEEP_RESEARCH_WORKER_MODEL' => 'old:1b'], null) === ['values' => [], 'errors' => []],
  'a saved role Core can be cleared without Ollama');
// MCP
foreach ([['STU_DEEP_RESEARCH_MCP_URL', 'http://mcp.example.com', 'https'], ['STU_DEEP_RESEARCH_MCP_URL', 'https://u:p@mcp.example.com', 'invalid'],
          ['STU_DEEP_RESEARCH_MCP_URL', 'https://192.168.1.2/mcp', 'private'], ['STU_DEEP_RESEARCH_MCP_URL', 5, 'invalid'],
          ['STU_DEEP_RESEARCH_MCP_READ_TOOL', 'delete_all', 'tool'], ['STU_DEEP_RESEARCH_MCP_READ_TOOL', false, 'invalid'],
          ['STU_DEEP_RESEARCH_MCP_QUERY_FIELD', 'body', 'field'], ['STU_DEEP_RESEARCH_MCP_QUERY_FIELD', 5, 'field']] as [$key, $value, $code]) {
  dr_test($v([$key => $value])['errors'] === [$key => $code], "{$key} " . json_encode($value) . " is refused as {$code}");
}
dr_test($v(['STU_DEEP_RESEARCH_MCP_URL' => 'https://192.168.1.2/mcp'], [], [], [], true)['errors'] === [],
  'an address inside this network is allowed with STU_EMBER_BROWSE_ALLOW_PRIVATE');
dr_test($v(['STU_DEEP_RESEARCH_MCP_ENABLED' => true])['errors']
  === ['STU_DEEP_RESEARCH_MCP_URL' => 'required', 'STU_DEEP_RESEARCH_MCP_READ_TOOL' => 'required'], 'the MCP search switched on needs an address and a tool');
$on = ['STU_DEEP_RESEARCH_MCP_ENABLED' => true, 'STU_DEEP_RESEARCH_MCP_URL' => ' https://mcp.example.com/mcp ',
       'STU_DEEP_RESEARCH_MCP_READ_TOOL' => 'search_web', 'STU_DEEP_RESEARCH_MCP_QUERY_FIELD' => 'q'];
dr_test($v($on) === ['values' => ['STU_DEEP_RESEARCH_MCP_ENABLED' => true, 'STU_DEEP_RESEARCH_MCP_URL' => 'https://mcp.example.com/mcp',
  'STU_DEEP_RESEARCH_MCP_READ_TOOL' => 'search_web', 'STU_DEEP_RESEARCH_MCP_QUERY_FIELD' => 'q'], 'errors' => []], 'a complete MCP search is stored');
dr_test($v(['STU_DEEP_RESEARCH_MCP_ENABLED' => true, 'STU_DEEP_RESEARCH_MCP_READ_TOOL' => 'search_web'], ['STU_DEEP_RESEARCH_MCP_URL' => ''])['errors']
  === ['STU_DEEP_RESEARCH_MCP_ENABLED' => 'required'], 'an empty address locked in the file: the switch here says why it cannot go on');
dr_test($v(['STU_DEEP_RESEARCH_MCP_READ_TOOL' => 'search_web'], ['STU_DEEP_RESEARCH_MCP_ENABLED' => '1'])['errors']
  === ['STU_DEEP_RESEARCH_MCP_URL' => 'required'], 'the switch locked on in the file: the address here is needed');
dr_test($v(['STU_DEEP_RESEARCH_MCP_READ_TOOL' => 'search_web', 'STU_DEEP_RESEARCH_MAX_MINUTES' => 40],
  ['STU_DEEP_RESEARCH_MCP_ENABLED' => '1', 'STU_DEEP_RESEARCH_MCP_URL' => ''])['errors'] === [],
  'switch and empty address both in the file: nothing here can change it, so the other settings still save');
dr_test($v(['STU_DEEP_RESEARCH_MCP_ENABLED' => 'yes'])['errors'] === ['STU_DEEP_RESEARCH_MCP_ENABLED' => 'invalid'], 'an invalid switch is not checked further');
dr_test($v([], [], ['STU_DEEP_RESEARCH_MCP_ENABLED' => true, 'STU_DEEP_RESEARCH_MCP_URL' => 'https://mcp.example.com/mcp',
  'STU_DEEP_RESEARCH_MCP_READ_TOOL' => 'search_web'])['errors'] === [], 'a saved complete MCP search stays valid');

// --- 7. The card ---------------------------------------------------------------------------------------
$state = coreui_deep_research_state_from(['STU_DEEP_RESEARCH_MAX_MINUTES' => '500', 'STU_DEEP_RESEARCH_LEAD_MODEL' => 'qwen3-coder:480b-cloud'],
  ['values' => ['STU_DEEP_RESEARCH_PAGES_PER_STEP' => 7, 'STU_DEEP_RESEARCH_WORKER_MODEL' => 'gemma3:12b'], 'updated_at' => '2026-12-18T09:15:00Z'],
  ['qwen3:32b']);
$f = $state['fields'];
dr_test(count($f) === 25 && $state['cores'] === ['qwen3:32b'] && $state['updated_at'] === '2026-12-18T09:15:00Z', 'the card gets every setting, the local Cores and the date');
dr_test($f['STU_DEEP_RESEARCH_MAX_MINUTES'] === ['type' => 'int', 'value' => 120, 'default' => 30, 'source' => 'file', 'locked' => true, 'min' => 3, 'max' => 120],
  'a file value is shown locked, as the worker reads it');
dr_test($f['STU_DEEP_RESEARCH_PAGES_PER_STEP']['source'] === 'saved' && $f['STU_DEEP_RESEARCH_PAGES_PER_STEP']['value'] === 7
  && !$f['STU_DEEP_RESEARCH_PAGES_PER_STEP']['locked'] && $f['STU_DEEP_RESEARCH_QUERIES_PER_STEP']['source'] === 'default'
  && $f['STU_DEEP_RESEARCH_QUERIES_PER_STEP']['value'] === 4, 'saved and default values are named as such');
dr_test($f['STU_DEEP_RESEARCH_LEAD_MODEL']['ignored'] === true && $f['STU_DEEP_RESEARCH_WORKER_MODEL']['ignored'] === false
  && $f['STU_DEEP_RESEARCH_CITATION_MODEL']['ignored'] === false, 'a role Core the worker ignores is marked');
dr_test($f['STU_DEEP_RESEARCH_MCP_QUERY_FIELD']['choices'] === COREUI_DEEP_RESEARCH_MCP_FIELDS && !isset($f['STU_DEEP_RESEARCH_HYBRID']['min']),
  'the field names are offered, switches have no bounds');
dr_test(coreui_deep_research_state_from([], ['values' => [], 'updated_at' => ''], null)['cores'] === null, 'Ollama not reachable: no Core list');

// --- 8. Stored in stu_app_settings ---------------------------------------------------------------------
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
dr_test(coreui_deep_research_saved_or_none($pdo) === ['values' => [], 'updated_at' => ''] && coreui_deep_research_saved_or_none(null)['values'] === [],
  'a missing table or no database: nothing saved, no error for the + menu');
$pdo->exec('CREATE TABLE stu_app_settings(k TEXT PRIMARY KEY, value TEXT)');
$count = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM stu_app_settings WHERE k='deep_research_settings'")->fetchColumn();
dr_test(coreui_deep_research_saved($pdo) === ['values' => [], 'updated_at' => ''] && coreui_deep_research_admin_state($pdo, null)['updated_at'] === '',
  'no row: nothing saved');
$changed = coreui_deep_research_admin_save($pdo, ['STU_DEEP_RESEARCH_MAX_MINUTES' => '45', 'STU_DEEP_RESEARCH_QUERIES_PER_STEP' => 4,
  'STU_DEEP_RESEARCH_LEAD_MODEL' => 'qwen3:32b'], ['qwen3:32b']);
$saved = coreui_deep_research_saved($pdo);
dr_test($changed === ['STU_DEEP_RESEARCH_MAX_MINUTES', 'STU_DEEP_RESEARCH_LEAD_MODEL']
  && $saved['values'] === ['STU_DEEP_RESEARCH_MAX_MINUTES' => 45, 'STU_DEEP_RESEARCH_LEAD_MODEL' => 'qwen3:32b']
  && preg_match('~^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$~', $saved['updated_at']) === 1 && $count() === 1,
  'a save stores the values other than the default and names the changed settings (' . json_encode($changed) . ')');
$row = json_decode((string)$pdo->query("SELECT value FROM stu_app_settings WHERE k='deep_research_settings'")->fetchColumn(), true);
dr_test(array_keys($row) === ['values', 'updated_at'] && $row['values']['STU_DEEP_RESEARCH_MAX_MINUTES'] === 45, 'the row the worker reads: {"values":{...},"updated_at":...}');
$changed = coreui_deep_research_admin_save($pdo, ['STU_DEEP_RESEARCH_PAGES_PER_STEP' => 6], null);
dr_test($changed === ['STU_DEEP_RESEARCH_PAGES_PER_STEP'] && coreui_deep_research_saved($pdo)['values']
  === ['STU_DEEP_RESEARCH_MAX_MINUTES' => 45, 'STU_DEEP_RESEARCH_PAGES_PER_STEP' => 6, 'STU_DEEP_RESEARCH_LEAD_MODEL' => 'qwen3:32b'] && $count() === 1,
  'a second save changes one row and keeps the rest, without asking Ollama for an unchanged Core');
$errors = null;
try {
  coreui_deep_research_admin_save($pdo, ['STU_DEEP_RESEARCH_PAGES_PER_STEP' => 3, 'STU_DEEP_RESEARCH_DEPTH_ROUNDS' => 9], null, $errors);
  dr_test(false, 'an invalid save is refused');
} catch (InvalidArgumentException $e) {
  dr_test($e->getMessage() === 'deep_research_invalid' && $errors === ['STU_DEEP_RESEARCH_DEPTH_ROUNDS' => 'range'], 'the refusal names the field');
}
dr_test(coreui_deep_research_saved($pdo)['values']['STU_DEEP_RESEARCH_PAGES_PER_STEP'] === 6, 'a refused save stores nothing, not even its valid values');
dr_test(coreui_deep_research_effective($pdo)['STU_DEEP_RESEARCH_MAX_MINUTES'] === 45, 'a run uses the saved value where the file sets nothing');
$changed = coreui_deep_research_admin_save($pdo, ['STU_DEEP_RESEARCH_MAX_MINUTES' => 30, 'STU_DEEP_RESEARCH_PAGES_PER_STEP' => 4,
  'STU_DEEP_RESEARCH_LEAD_MODEL' => ''], null);
dr_test($changed === ['STU_DEEP_RESEARCH_MAX_MINUTES', 'STU_DEEP_RESEARCH_PAGES_PER_STEP', 'STU_DEEP_RESEARCH_LEAD_MODEL'] && $count() === 0,
  'every value back at its default deletes the row');
coreui_deep_research_put($pdo, ['STU_DEEP_RESEARCH_DEPTH_ROUNDS' => 3]);
coreui_deep_research_put($pdo, null);
dr_test($count() === 0, 'restoring the defaults deletes the row');

// A setting in api/config.local.php (defined last: a constant stays for the rest of this test).
define('STU_DEEP_RESEARCH_IO_WORKERS', '5');
dr_test(coreui_deep_research_file() === ['STU_DEEP_RESEARCH_IO_WORKERS' => '5'], 'the settings in api/config.local.php are found');
coreui_deep_research_put($pdo, ['STU_DEEP_RESEARCH_IO_WORKERS' => 7, 'STU_DEEP_RESEARCH_DEPTH_ROUNDS' => 3]);
dr_test(coreui_deep_research_effective($pdo)['STU_DEEP_RESEARCH_IO_WORKERS'] === '5', 'the file wins over an older saved value');
$locked = coreui_deep_research_admin_state($pdo, [])['fields']['STU_DEEP_RESEARCH_IO_WORKERS'];
dr_test($locked['locked'] && $locked['source'] === 'file' && $locked['value'] === 5, 'the card shows the file value locked');
$changed = coreui_deep_research_admin_save($pdo, ['STU_DEEP_RESEARCH_IO_WORKERS' => 8], []);
dr_test($changed === ['STU_DEEP_RESEARCH_IO_WORKERS'] && coreui_deep_research_saved($pdo)['values'] === ['STU_DEEP_RESEARCH_DEPTH_ROUNDS' => 3],
  'a save never stores a setting from the file and drops the older saved value for it');

// --- 9. The endpoint in api/admin.php ------------------------------------------------------------------
$admin = $read('api/admin.php');
$csrfAt = strpos($admin, 'stu_require_csrf();');
$getAt = strpos($admin, "if (\$action === 'deep_research_settings') {");
$postAt = strpos($admin, "if (\$action === 'deep_research_save' || \$action === 'deep_research_reset') {");
dr_test(str_contains($admin, "require_once __DIR__ . '/deep_research_settings.php';") && $csrfAt !== false && $getAt !== false
  && $postAt !== false && $getAt < $csrfAt && $csrfAt < $postAt, 'reading comes before the CSRF check, saving after it');
$get = substr($admin, (int)$getAt, 420);
$post = substr($admin, (int)$postAt, (int)strpos($admin, "if (\$action === 'logs_clear')") - (int)$postAt);
dr_test(str_contains($get, "if (\$actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);")
  && str_contains($post, "if (\$actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);"), 'reading and saving are Inhaber only');
dr_test(substr_count($post, 'coreui_admin_audit(') === 2 && substr_count($post, "['changed' => \$changed]") === 2
  && !str_contains($post, "\$in]") && !str_contains($post, "'values' =>"), 'the audit names the changed settings, never their values');
dr_test(str_contains($post, "'fields' => (object)\$errors") && str_contains($post, "'deep_research_admin_failed'")
  && str_contains($post, "'error' => 'deep_research_failed'"), 'field errors go back to the card; anything else is logged with one error code');
$js = $read('js/coreui-admin-deep-research.js');
dr_test(str_contains($js, "'X-CoreUI-CSRF'") && str_contains($js, "'deep_research_settings'") && str_contains($js, "'deep_research_save'")
  && str_contains($js, "'deep_research_reset'"), 'the card uses these actions with the CSRF header');
// 0.9.32: the card names the rule it checks, takes a name of up to 80 characters and says why a name is refused.
$admin = $read('admin/index.html');
dr_test(preg_match('~<small>Nur lesend: ein Teil des Namens ist search, find, list, get, read, fetch, query, lookup oder retrieve, keiner ein '
    . 'schreibendes Wort wie delete, create oder send\.</small></span><input data-setting="STU_DEEP_RESEARCH_MCP_READ_TOOL" type="text" '
    . 'maxlength="80" ~', $admin) === 1
  && str_contains($js, "tool: 'Nur ein lesendes Werkzeug: ein Teil des Namens (getrennt mit _ oder -) ist search, find, list, get, read, fetch, "
    . "query, lookup oder retrieve, und keiner ist ein schreibendes Wort wie delete, create, update oder send.',")
  && !str_contains($admin . $js, 'beginnt mit search_'), 'the card states the read-only rule of 0.9.32 and takes 80 characters');

echo "CoreAI Deep Research settings 0.9.16: the worker's bounds and rules, local role Cores only, MCP checks (tool names as of 0.9.32), search and browser settings, "
  . "only values other than the default stored, api/config.local.php first and never stored, Inhaber only behind CSRF, "
  . "audit without values OK\n";
