<?php
declare(strict_types=1);

/*
 * CoreAI 0.9.15: the Deep Research settings in Admin Core > Betrieb > Deep Research, Inhaber only.
 *
 * Until 0.9.15 the limits, the role Cores and the MCP search of Deep Research could only be set in
 * api/config.local.php (0.9.13 made the browser worker read them). Now the Inhaber sets them in the
 * card, and the browser worker reads the saved values at the start of every run, so a change needs
 * no restart. A running run keeps the values it started with. 0.9.16: also the search and the
 * browser of a run (results per search, the free fallbacks, the DuckDuckGo backup search, browser
 * pages per step, the image analysis in the browser and its screenshots per page); until 0.9.16
 * they too could only be set in api/config.local.php.
 *
 * A setting defined in api/config.local.php wins: the card shows its value locked, a save never
 * stores it, and the browser worker (research_settings_overlay() in tools/ember_browse_worker.py)
 * skips a saved value for it. Only values that differ from the default are stored, so "Standard
 * wiederherstellen" deletes the row.
 *
 * Bounds and defaults are the worker's own (budget_from() in tools/coreai_deep_research.py,
 * cfg_int()/cfg_bool() in the worker and in tools/coreai_research_browser.py);
 * scripts/deep-research-settings-selftest.php compares them.
 * A role Core must be installed in this server's Ollama: never a cloud Core or an extern:
 * provider, so a role setting never sends research content to a service the + menu does not name.
 *
 * Storage (stu_app_settings, no migration):
 *   deep_research_settings  {"values":{"STU_DEEP_RESEARCH_...": value, ...},"updated_at":"..."}
 */

require_once __DIR__ . '/model_catalog.php';
require_once __DIR__ . '/console_composer_intent.php';

const COREUI_DEEP_RESEARCH_ROW = 'deep_research_settings';
const COREUI_DEEP_RESEARCH_MCP_FIELDS = ['query', 'q', 'text', 'search_query'];
const COREUI_DEEP_RESEARCH_SETTINGS = [
  'STU_DEEP_RESEARCH_MAX_MINUTES' => ['type' => 'int', 'default' => 30, 'min' => 3, 'max' => 120],
  'STU_DEEP_RESEARCH_QUERIES_PER_STEP' => ['type' => 'int', 'default' => 4, 'min' => 1, 'max' => 8],
  'STU_DEEP_RESEARCH_PAGES_PER_STEP' => ['type' => 'int', 'default' => 4, 'min' => 1, 'max' => 10],
  'STU_DEEP_RESEARCH_CORE_TIMEOUT' => ['type' => 'int', 'default' => 420, 'min' => 60, 'max' => 1800],
  'STU_DEEP_RESEARCH_REPORT_CHARS' => ['type' => 'int', 'default' => 14000, 'min' => 5000, 'max' => 30000],
  // budget_from() reads it as a number from 0 to 1, not as a switch word.
  'STU_DEEP_RESEARCH_HYBRID' => ['type' => 'bool', 'default' => true, 'file' => 'int'],
  'STU_DEEP_RESEARCH_IO_WORKERS' => ['type' => 'int', 'default' => 3, 'min' => 1, 'max' => 8],
  'STU_DEEP_RESEARCH_DEPTH_ROUNDS' => ['type' => 'int', 'default' => 2, 'min' => 1, 'max' => 5],
  'STU_DEEP_RESEARCH_EXTRA_WORKERS' => ['type' => 'int', 'default' => 2, 'min' => 0, 'max' => 8],
  'STU_DEEP_RESEARCH_PYTHON_ENABLED' => ['type' => 'bool', 'default' => true],
  'STU_DEEP_RESEARCH_PYTHON_WAIT' => ['type' => 'int', 'default' => 35, 'min' => 5, 'max' => 90],
  'STU_DEEP_RESEARCH_LEAD_MODEL' => ['type' => 'core', 'default' => ''],
  'STU_DEEP_RESEARCH_WORKER_MODEL' => ['type' => 'core', 'default' => ''],
  'STU_DEEP_RESEARCH_CITATION_MODEL' => ['type' => 'core', 'default' => ''],
  'STU_DEEP_RESEARCH_MCP_ENABLED' => ['type' => 'bool', 'default' => false],
  'STU_DEEP_RESEARCH_MCP_URL' => ['type' => 'url', 'default' => ''],
  'STU_DEEP_RESEARCH_MCP_READ_TOOL' => ['type' => 'tool', 'default' => ''],
  'STU_DEEP_RESEARCH_MCP_QUERY_FIELD' => ['type' => 'field', 'default' => 'query'],
  // 0.9.16: the search and the browser of a run.
  'STU_DEEP_RESEARCH_RESULTS_PER_QUERY' => ['type' => 'int', 'default' => 10, 'min' => 1, 'max' => 10],
  'STU_DEEP_RESEARCH_FREE_FALLBACKS' => ['type' => 'int', 'default' => 6, 'min' => 0, 'max' => 50],
  'STU_DEEP_RESEARCH_BACKUP_SEARCH' => ['type' => 'bool', 'default' => true],
  'STU_DEEP_RESEARCH_BACKUP_SEARCHES' => ['type' => 'int', 'default' => 4, 'min' => 0, 'max' => 12],
  'STU_DEEP_RESEARCH_BROWSER_PAGES_PER_STEP' => ['type' => 'int', 'default' => 2, 'min' => 0, 'max' => 6],
  'STU_DEEP_RESEARCH_VISUAL_ENABLED' => ['type' => 'bool', 'default' => true],
  'STU_DEEP_RESEARCH_BROWSER_ACTIONS' => ['type' => 'int', 'default' => 2, 'min' => 1, 'max' => 4],
];

/** The worker's LOCAL_CORE_NAME and research_role_model() (pure): a name it sends to this server's Ollama. */
function coreui_deep_research_local_core(string $name): bool {
  return preg_match('~^[A-Za-z0-9][A-Za-z0-9._:/-]{0,159}$~D', $name) === 1
    && !str_starts_with($name, 'extern:')
    && preg_match('~(?:^|[:._-])cloud(?:$|[:._-])~i', $name) !== 1;
}

/** A read-only MCP tool name, as tools/coreai_research_mcp.py accepts it (pure). */
function coreui_deep_research_mcp_tool(string $tool): bool {
  return preg_match('~^(?:search|find|list|get|read)_[a-z0-9_]{1,70}\z~i', $tool) === 1;
}

/**
 * Why an MCP address is refused (pure): '' when it is fine, 'https' without https:// and a host,
 * 'invalid' with spaces, control characters, a user name or password, or more than 500 characters,
 * 'private' for a host inside this installation's network without STU_EMBER_BROWSE_ALLOW_PRIVATE.
 */
function coreui_deep_research_mcp_url_problem(string $url, bool $allowPrivate): string {
  if (strlen($url) > 500 || preg_match('~[\x00-\x20\x7f]~', $url) === 1) return 'invalid';
  if (!str_starts_with($url, 'https://')) return 'https';
  $parts = parse_url($url);
  if (!is_array($parts) || trim((string)($parts['host'] ?? ''), '[]') === '') return 'https';
  if (isset($parts['user']) || isset($parts['pass'])) return 'invalid';
  if (!$allowPrivate && coreui_composer_host_surely_local((string)$parts['host'])) return 'private';
  return '';
}

/**
 * A value from api/config.local.php as the browser worker reads it (pure), for the card: whole
 * numbers within their bounds (outside: the nearest bound, unreadable: the default), switches by
 * the worker's words, names and addresses trimmed.
 */
function coreui_deep_research_file_value(string $key, mixed $raw): mixed {
  $spec = COREUI_DEEP_RESEARCH_SETTINGS[$key];
  if ($spec['type'] === 'int' || ($spec['file'] ?? '') === 'int') {
    $text = is_bool($raw) ? ($raw ? '1' : '0') : trim((string)(is_scalar($raw) ? $raw : ''));
    $min = $spec['type'] === 'int' ? $spec['min'] : 0;
    $max = $spec['type'] === 'int' ? $spec['max'] : 1;
    $default = $spec['type'] === 'int' ? $spec['default'] : ($spec['default'] ? 1 : 0);
    $number = preg_match('~^[+-]?\d{1,9}$~D', $text) === 1 ? (int)$text : $default;
    $number = max($min, min($max, $number));
    return $spec['type'] === 'int' ? $number : $number === 1;
  }
  if ($spec['type'] === 'bool') return coreui_composer_config_switch($raw, (bool)$spec['default']);
  return trim((string)(is_scalar($raw) ? $raw : ''));
}

/** The settings defined in api/config.local.php: key => the constant as it is. */
function coreui_deep_research_file(): array {
  $out = [];
  foreach (array_keys(COREUI_DEEP_RESEARCH_SETTINGS) as $key) {
    if (defined($key)) $out[$key] = constant($key);
  }
  return $out;
}

/** A stored value of the right type (pure), or null: what the worker would also accept. */
function coreui_deep_research_stored_value(string $key, mixed $value): mixed {
  $type = COREUI_DEEP_RESEARCH_SETTINGS[$key]['type'];
  if ($type === 'int') return is_int($value) ? $value : null;
  if ($type === 'bool') return is_bool($value) ? $value : null;
  if (!is_string($value) || strlen($value) > 500 || preg_match('~[\x00-\x1f\x7f]~', $value) === 1) return null;
  return trim($value);
}

/** The saved row (pure): ['values' => [...], 'updated_at' => '']; unknown keys and wrong types dropped. */
function coreui_deep_research_decode(?string $raw): array {
  $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
  $out = ['values' => [], 'updated_at' => ''];
  if (!is_array($data)) return $out;
  foreach ((array)($data['values'] ?? []) as $key => $value) {
    if (!is_string($key) || !isset(COREUI_DEEP_RESEARCH_SETTINGS[$key])) continue;
    $value = coreui_deep_research_stored_value($key, $value);
    if ($value !== null) $out['values'][$key] = $value;
  }
  $at = (string)($data['updated_at'] ?? '');
  if (preg_match('~^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:[+-]\d{2}:\d{2}|Z)$~D', $at) === 1) $out['updated_at'] = $at;
  return $out;
}

function coreui_deep_research_saved(PDO $pdo): array {
  $st = $pdo->prepare('SELECT `value` FROM stu_app_settings WHERE `k` = ? LIMIT 1');
  $st->execute([COREUI_DEEP_RESEARCH_ROW]);
  $raw = $st->fetchColumn();
  return coreui_deep_research_decode($raw === false ? null : (string)$raw);
}

/** The saved values, or none when the table cannot be read (the card then says so). */
function coreui_deep_research_saved_or_none(?PDO $pdo): array {
  if (!$pdo) return ['values' => [], 'updated_at' => ''];
  try {
    return coreui_deep_research_saved($pdo);
  } catch (Throwable $e) {
    return ['values' => [], 'updated_at' => ''];
  }
}

/**
 * What a run uses (pure): key => value. api/config.local.php first (as written there, so the
 * switches keep the worker's reading), then the saved value, then the default.
 */
function coreui_deep_research_effective_from(array $file, array $saved): array {
  $out = [];
  foreach (COREUI_DEEP_RESEARCH_SETTINGS as $key => $spec) {
    $out[$key] = array_key_exists($key, $file) ? $file[$key]
      : (array_key_exists($key, $saved) ? $saved[$key] : $spec['default']);
  }
  return $out;
}

function coreui_deep_research_effective(?PDO $pdo): array {
  return coreui_deep_research_effective_from(coreui_deep_research_file(), coreui_deep_research_saved_or_none($pdo)['values']);
}

/**
 * The installed Cores a role may use (pure): names from Ollama's /api/tags without cloud Cores,
 * in natural order.
 */
function coreui_deep_research_local_cores(array $models): array {
  $names = [];
  foreach ($models as $model) {
    $name = trim((string)(is_array($model) ? ($model['name'] ?? '') : $model));
    if (coreui_model_name_valid($name) && coreui_deep_research_local_core($name)) $names[$name] = true;
  }
  $names = array_keys($names);
  sort($names, SORT_NATURAL | SORT_FLAG_CASE);
  return $names;
}

/**
 * Checks what the Inhaber entered (pure). $in: key => value for the settings the card may change;
 * settings in api/config.local.php ($file) are never taken. $installed: the local Cores of
 * coreui_deep_research_local_cores(), or null when Ollama could not be asked. Returns
 * ['values' => what to store (only values other than the default), 'errors' => key => code].
 * Codes: range, invalid, unknown, not_local, not_installed, cores_unavailable, https, private,
 * tool, field, required.
 */
function coreui_deep_research_validate(array $in, array $file, array $saved, ?array $installed, bool $allowPrivate): array {
  $values = [];
  $errors = [];
  foreach ($in as $key => $value) {
    if (!is_string($key) || !isset(COREUI_DEEP_RESEARCH_SETTINGS[$key])) $errors[(string)$key] = 'unknown';
  }
  foreach (COREUI_DEEP_RESEARCH_SETTINGS as $key => $spec) {
    if (array_key_exists($key, $file)) continue;
    if (!array_key_exists($key, $in)) {
      if (array_key_exists($key, $saved)) $values[$key] = $saved[$key];
      continue;
    }
    $value = $in[$key];
    switch ($spec['type']) {
      case 'int':
        if (is_string($value) && preg_match('~^\s*\d{1,9}\s*$~D', $value) === 1) $value = (int)$value;
        if (!is_int($value)) { $errors[$key] = 'invalid'; continue 2; }
        if ($value < $spec['min'] || $value > $spec['max']) { $errors[$key] = 'range'; continue 2; }
        break;
      case 'bool':
        if (!is_bool($value)) { $errors[$key] = 'invalid'; continue 2; }
        break;
      case 'core':
        $value = is_string($value) ? trim($value) : null;
        if ($value === null || strlen($value) > 160) { $errors[$key] = 'invalid'; continue 2; }
        if ($value === '') break;
        if (!coreui_deep_research_local_core($value) || !coreui_model_name_valid($value)) { $errors[$key] = 'not_local'; continue 2; }
        // A Core saved before keeps its place even while Ollama does not list it (the worker then
        // lets the run's own Core answer); a new choice must be installed.
        if (($saved[$key] ?? '') === $value) break;
        if ($installed === null) { $errors[$key] = 'cores_unavailable'; continue 2; }
        if (!in_array($value, $installed, true)) { $errors[$key] = 'not_installed'; continue 2; }
        break;
      case 'url':
        $value = is_string($value) ? trim($value) : null;
        if ($value === null) { $errors[$key] = 'invalid'; continue 2; }
        if ($value !== '' && ($problem = coreui_deep_research_mcp_url_problem($value, $allowPrivate)) !== '') { $errors[$key] = $problem; continue 2; }
        break;
      case 'tool':
        $value = is_string($value) ? trim($value) : null;
        if ($value === null) { $errors[$key] = 'invalid'; continue 2; }
        if ($value !== '' && !coreui_deep_research_mcp_tool($value)) { $errors[$key] = 'tool'; continue 2; }
        break;
      case 'field':
        if (!is_string($value) || !in_array($value, COREUI_DEEP_RESEARCH_MCP_FIELDS, true)) { $errors[$key] = 'field'; continue 2; }
        break;
    }
    if ($value !== $spec['default']) $values[$key] = $value;
  }
  // The MCP search switched on needs an address and a tool the worker accepts, wherever they are set.
  $mcp = coreui_deep_research_effective_from($file, $values);
  if (!isset($errors['STU_DEEP_RESEARCH_MCP_ENABLED']) && coreui_composer_config_switch($mcp['STU_DEEP_RESEARCH_MCP_ENABLED'], false)) {
    foreach (['STU_DEEP_RESEARCH_MCP_URL', 'STU_DEEP_RESEARCH_MCP_READ_TOOL'] as $key) {
      if (!isset($errors[$key]) && trim((string)(is_scalar($mcp[$key]) ? $mcp[$key] : '')) === '') {
        $where = array_key_exists($key, $file) ? 'STU_DEEP_RESEARCH_MCP_ENABLED' : $key;
        // Both set in api/config.local.php: nothing in the card can change that, so the other
        // settings still save (the worker then leaves the MCP search off).
        if (!array_key_exists($where, $file)) $errors[$where] = 'required';
      }
    }
  }
  return ['values' => $values, 'errors' => $errors];
}

function coreui_deep_research_put(PDO $pdo, ?array $values): void {
  if ($values === null || $values === []) {
    $pdo->prepare('DELETE FROM stu_app_settings WHERE `k` = ?')->execute([COREUI_DEEP_RESEARCH_ROW]);
    return;
  }
  $json = json_encode(['values' => $values, 'updated_at' => gmdate('Y-m-d\TH:i:s\Z')], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
    ? 'INSERT INTO stu_app_settings (`k`, `value`) VALUES (?, ?) ON CONFLICT(`k`) DO UPDATE SET `value` = excluded.`value`'
    : 'INSERT INTO stu_app_settings (`k`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)';
  $pdo->prepare($sql)->execute([COREUI_DEEP_RESEARCH_ROW, (string)$json]);
}

/**
 * The card (pure): per setting its value, where it comes from (file, saved, default) and whether
 * it is locked, the bounds, the local Cores (null when Ollama could not be asked) and when the
 * Inhaber last saved.
 */
function coreui_deep_research_state_from(array $file, array $saved, ?array $installed): array {
  $fields = [];
  foreach (COREUI_DEEP_RESEARCH_SETTINGS as $key => $spec) {
    $locked = array_key_exists($key, $file);
    $source = $locked ? 'file' : (array_key_exists($key, $saved['values']) ? 'saved' : 'default');
    $value = $locked ? coreui_deep_research_file_value($key, $file[$key]) : ($saved['values'][$key] ?? $spec['default']);
    $row = ['type' => $spec['type'], 'value' => $value, 'default' => $spec['default'], 'source' => $source, 'locked' => $locked];
    if ($spec['type'] === 'int') $row += ['min' => $spec['min'], 'max' => $spec['max']];
    if ($spec['type'] === 'field') $row['choices'] = COREUI_DEEP_RESEARCH_MCP_FIELDS;
    // A role Core the worker ignores (a cloud Core, extern: or an invalid name in the file).
    if ($spec['type'] === 'core') $row['ignored'] = $value !== '' && !coreui_deep_research_local_core((string)$value);
    $fields[$key] = $row;
  }
  return ['fields' => $fields, 'cores' => $installed, 'updated_at' => $saved['updated_at']];
}

/** The local Cores from Ollama, or null when it cannot be asked. */
function coreui_deep_research_installed(): ?array {
  try {
    return coreui_deep_research_local_cores(coreui_ollama_models());
  } catch (Throwable $e) {
    return null;
  }
}

function coreui_deep_research_admin_state(PDO $pdo, ?array $installed): array {
  return coreui_deep_research_state_from(coreui_deep_research_file(), coreui_deep_research_saved($pdo), $installed);
}

/**
 * Saves what the Inhaber entered. Returns the keys whose saved value changed (for the audit, never
 * the values). Throws InvalidArgumentException('deep_research_invalid') with the field errors in
 * $errors.
 */
function coreui_deep_research_admin_save(PDO $pdo, array $in, ?array $installed, ?array &$errors = null): array {
  $saved = coreui_deep_research_saved($pdo)['values'];
  $allowPrivate = coreui_composer_config_switch(defined('STU_EMBER_BROWSE_ALLOW_PRIVATE') ? constant('STU_EMBER_BROWSE_ALLOW_PRIVATE') : false, false);
  $checked = coreui_deep_research_validate($in, coreui_deep_research_file(), $saved, $installed, $allowPrivate);
  $errors = $checked['errors'];
  if ($errors !== []) throw new InvalidArgumentException('deep_research_invalid');
  $changed = [];
  foreach (array_keys(COREUI_DEEP_RESEARCH_SETTINGS) as $key) {
    if (($saved[$key] ?? null) !== ($checked['values'][$key] ?? null)) $changed[] = $key;
  }
  coreui_deep_research_put($pdo, $checked['values']);
  return $changed;
}
