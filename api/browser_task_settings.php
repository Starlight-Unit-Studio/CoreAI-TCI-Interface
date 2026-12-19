<?php
declare(strict_types=1);

/*
 * CoreAI 0.9.17: the browser task settings in Admin Core > Betrieb > Browser-Aufgaben, Inhaber only.
 *
 * A browser task (Recherche or Im Browser erledigen in the + menu) pauses when a page asks for a
 * sign-in, a code or a check, and Mara waits for the person in the private chat. Until 0.9.17 the two
 * waiting times could only be set in api/config.local.php (read when the browser worker starts). Now
 * the Inhaber sets them in the card, and the browser worker reads the saved values at the start of
 * every browser task, so a change needs no restart. A running task keeps the values it started with.
 * Deep Research runs never pause for the person, so these times do not apply to them.
 *
 * A setting defined in api/config.local.php wins: the card shows its value locked, a save never
 * stores it, and the browser worker (browser_task_settings_overlay() in tools/ember_browse_worker.py)
 * skips a saved value for it. Only values that differ from the default are stored, so "Standard
 * wiederherstellen" deletes the row.
 *
 * Bounds and defaults are the worker's own (cfg_int() in run_browse());
 * scripts/browser-task-settings-selftest.php compares them. The worker caps every pause at what is
 * left of the waiting time per task, so a pause longer than the task's time is not an error.
 *
 * Storage (stu_app_settings, no migration):
 *   browser_task_settings  {"values":{"STU_EMBER_BROWSE_TAKEOVER_...": seconds, ...},"updated_at":"..."}
 */

const COREUI_BROWSER_TASK_ROW = 'browser_task_settings';
const COREUI_BROWSER_TASK_SETTINGS = [
  // Seconds Mara waits for the person in one pause.
  'STU_EMBER_BROWSE_TAKEOVER_TIMEOUT' => ['type' => 'int', 'default' => 600, 'min' => 10, 'max' => 900],
  // Seconds Mara waits for the person in one task, over all its pauses.
  'STU_EMBER_BROWSE_TAKEOVER_TOTAL' => ['type' => 'int', 'default' => 900, 'min' => 10, 'max' => 1500],
];

/**
 * A value from api/config.local.php as the browser worker's cfg_int() reads it (pure), for the
 * card: within its bounds (outside: the nearest bound, unreadable: the default).
 */
function coreui_browser_task_file_value(string $key, mixed $raw): int {
  $spec = COREUI_BROWSER_TASK_SETTINGS[$key];
  $text = is_bool($raw) ? ($raw ? '1' : '0') : trim((string)(is_scalar($raw) ? $raw : ''));
  $number = preg_match('~^[+-]?\d{1,9}$~D', $text) === 1 ? (int)$text : $spec['default'];
  return max($spec['min'], min($spec['max'], $number));
}

/** The settings defined in api/config.local.php: key => the constant as it is. */
function coreui_browser_task_file(): array {
  $out = [];
  foreach (array_keys(COREUI_BROWSER_TASK_SETTINGS) as $key) {
    if (defined($key)) $out[$key] = constant($key);
  }
  return $out;
}

/** The saved row (pure): ['values' => [...], 'updated_at' => '']; unknown keys and wrong types dropped. */
function coreui_browser_task_decode(?string $raw): array {
  $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
  $out = ['values' => [], 'updated_at' => ''];
  if (!is_array($data)) return $out;
  foreach ((array)($data['values'] ?? []) as $key => $value) {
    if (is_string($key) && isset(COREUI_BROWSER_TASK_SETTINGS[$key]) && is_int($value)) $out['values'][$key] = $value;
  }
  $at = (string)($data['updated_at'] ?? '');
  if (preg_match('~^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:[+-]\d{2}:\d{2}|Z)$~D', $at) === 1) $out['updated_at'] = $at;
  return $out;
}

function coreui_browser_task_saved(PDO $pdo): array {
  $st = $pdo->prepare('SELECT `value` FROM stu_app_settings WHERE `k` = ? LIMIT 1');
  $st->execute([COREUI_BROWSER_TASK_ROW]);
  $raw = $st->fetchColumn();
  return coreui_browser_task_decode($raw === false ? null : (string)$raw);
}

/**
 * Checks what the Inhaber entered (pure). $in: key => value for the settings the card may change;
 * settings in api/config.local.php ($file) are never taken. Returns ['values' => what to store
 * (only values other than the default), 'errors' => key => code]. Codes: range, invalid, unknown.
 */
function coreui_browser_task_validate(array $in, array $file, array $saved): array {
  $values = [];
  $errors = [];
  foreach ($in as $key => $value) {
    if (!is_string($key) || !isset(COREUI_BROWSER_TASK_SETTINGS[$key])) $errors[(string)$key] = 'unknown';
  }
  foreach (COREUI_BROWSER_TASK_SETTINGS as $key => $spec) {
    if (array_key_exists($key, $file)) continue;
    if (!array_key_exists($key, $in)) {
      if (array_key_exists($key, $saved)) $values[$key] = $saved[$key];
      continue;
    }
    $value = $in[$key];
    if (is_string($value) && preg_match('~^\s*\d{1,9}\s*$~D', $value) === 1) $value = (int)$value;
    if (!is_int($value)) { $errors[$key] = 'invalid'; continue; }
    if ($value < $spec['min'] || $value > $spec['max']) { $errors[$key] = 'range'; continue; }
    if ($value !== $spec['default']) $values[$key] = $value;
  }
  return ['values' => $values, 'errors' => $errors];
}

function coreui_browser_task_put(PDO $pdo, ?array $values): void {
  if ($values === null || $values === []) {
    $pdo->prepare('DELETE FROM stu_app_settings WHERE `k` = ?')->execute([COREUI_BROWSER_TASK_ROW]);
    return;
  }
  $json = json_encode(['values' => $values, 'updated_at' => gmdate('Y-m-d\TH:i:s\Z')], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
    ? 'INSERT INTO stu_app_settings (`k`, `value`) VALUES (?, ?) ON CONFLICT(`k`) DO UPDATE SET `value` = excluded.`value`'
    : 'INSERT INTO stu_app_settings (`k`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)';
  $pdo->prepare($sql)->execute([COREUI_BROWSER_TASK_ROW, (string)$json]);
}

/**
 * The card (pure): per setting its value, where it comes from (file, saved, default), whether it is
 * locked and its bounds, and when the Inhaber last saved.
 */
function coreui_browser_task_state_from(array $file, array $saved): array {
  $fields = [];
  foreach (COREUI_BROWSER_TASK_SETTINGS as $key => $spec) {
    $locked = array_key_exists($key, $file);
    $source = $locked ? 'file' : (array_key_exists($key, $saved['values']) ? 'saved' : 'default');
    $value = $locked ? coreui_browser_task_file_value($key, $file[$key]) : ($saved['values'][$key] ?? $spec['default']);
    $fields[$key] = ['type' => 'int', 'value' => $value, 'default' => $spec['default'], 'source' => $source,
      'locked' => $locked, 'min' => $spec['min'], 'max' => $spec['max']];
  }
  return ['fields' => $fields, 'updated_at' => $saved['updated_at']];
}

function coreui_browser_task_admin_state(PDO $pdo): array {
  return coreui_browser_task_state_from(coreui_browser_task_file(), coreui_browser_task_saved($pdo));
}

/**
 * Saves what the Inhaber entered. Returns the keys whose saved value changed (for the audit, never
 * the values). Throws InvalidArgumentException('browser_task_invalid') with the field errors in
 * $errors.
 */
function coreui_browser_task_admin_save(PDO $pdo, array $in, ?array &$errors = null): array {
  $saved = coreui_browser_task_saved($pdo)['values'];
  $checked = coreui_browser_task_validate($in, coreui_browser_task_file(), $saved);
  $errors = $checked['errors'];
  if ($errors !== []) throw new InvalidArgumentException('browser_task_invalid');
  $changed = [];
  foreach (array_keys(COREUI_BROWSER_TASK_SETTINGS) as $key) {
    if (($saved[$key] ?? null) !== ($checked['values'][$key] ?? null)) $changed[] = $key;
  }
  coreui_browser_task_put($pdo, $checked['values']);
  return $changed;
}
