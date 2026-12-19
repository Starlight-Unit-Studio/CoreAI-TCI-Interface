<?php
declare(strict_types=1);

/*
 * CoreAI 0.9.17: the browser task settings in Admin Core > Betrieb > Browser-Aufgaben.
 *
 * Checks api/browser_task_settings.php offline: the two waiting times (per pause and per task) have
 * the browser worker's own defaults and bounds (read from its Python source), what the Inhaber
 * enters is checked before anything is stored, only values other than the default are stored, a
 * setting in api/config.local.php wins and is never stored, and the worker reads the same settings
 * from the same row. The endpoint in api/admin.php is Inhaber only, behind CSRF, and its audit
 * names no values. SQLite in memory stands in for the database; no request leaves this test.
 */

if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
require_once $root . '/api/browser_task_settings.php';

function bt_test(bool $ok, string $why): void {
  if (!$ok) {
    fwrite(STDERR, "Browser task settings FAIL: {$why}\n");
    exit(1);
  }
}

$spec = COREUI_BROWSER_TASK_SETTINGS;
$read = static fn(string $rel): string => (string)file_get_contents($root . '/' . $rel);
$T = 'STU_EMBER_BROWSE_TAKEOVER_TIMEOUT';
$A = 'STU_EMBER_BROWSE_TAKEOVER_TOTAL';

// --- 1. The worker's own bounds, defaults, settings and row ---------------------------------------
bt_test(array_keys($spec) === [$T, $A], 'the card has the two waiting times');
$worker = $read('tools/ember_browse_worker.py');
foreach ($spec as $key => $row) {
  preg_match_all('~cfg_int\(\s*cfg, "' . $key . '", (\d+), (\d+), (\d+)\)~', $worker, $reads, PREG_SET_ORDER);
  bt_test(count($reads) === 1, "{$key}: the worker reads it once with cfg_int() (" . count($reads) . ')');
  bt_test([(int)$reads[0][1], (int)$reads[0][2], (int)$reads[0][3]] === [$row['default'], $row['min'], $row['max']] && $row['type'] === 'int',
    "{$key}: default and bounds are the worker's");
}
bt_test(preg_match('~ADMIN_CORE_BROWSER_TASK_SETTINGS = \{\s*"' . $T . '": "int",\s*"' . $A . '": "int",\s*\}~', $worker) === 1,
  'the worker takes exactly these settings as whole numbers');
bt_test(str_contains($worker, 'ADMIN_CORE_BROWSER_TASK_ROW = "' . COREUI_BROWSER_TASK_ROW . '"'), 'the worker reads the row the card writes');
$job = substr($worker, (int)strpos($worker, "\ndef process_job(conn, cfg, job, log):"));
$job = substr($job, 0, (int)strpos($job, "\n\n\n"));
$at = strpos($job, 'cfg = browser_task_settings_for_job(conn, cfg, log)');
bt_test($at !== false && $at < (int)strpos($job, 'job_cfg = config_for_job(cfg, job)'),
  'every browser task reads the saved values when it starts, before its configuration is made');
$set = substr($worker, (int)strpos($worker, 'READ_WHEN_SET = ('));
$set = substr($set, 0, (int)strpos($set, "\n)"));
$defaults = substr($worker, (int)strpos($worker, 'DEFAULTS = {'));
$defaults = substr($defaults, 0, (int)strpos($defaults, "\n}"));
bt_test(str_contains($set, "\"{$T}\"") && str_contains($set, "\"{$A}\"") && !str_contains($defaults, $T) && !str_contains($defaults, $A),
  'both are read from api/config.local.php only when set there, so a file value can win');

// --- 2. A value from api/config.local.php, as the worker reads it -----------------------------------
foreach ([['300', 300], [' 45 ', 45], ['+120', 120], ['9999', 900], ['-5', 10], ['abc', 600], ['1.5', 600], ['', 600], [true, 10], [null, 600], [700, 700]] as [$raw, $want]) {
  bt_test(coreui_browser_task_file_value($T, $raw) === $want, 'file value ' . json_encode($raw) . " reads as {$want}");
}
bt_test(coreui_browser_task_file_value($A, '2000') === 1500 && coreui_browser_task_file_value($A, '5') === 10, 'a file value outside the bounds reads as the nearest bound');

// --- 3. The saved row -------------------------------------------------------------------------------
bt_test(coreui_browser_task_decode(null) === ['values' => [], 'updated_at' => ''] && coreui_browser_task_decode('{not json')['values'] === [],
  'no row or a broken row: nothing saved');
$decoded = coreui_browser_task_decode(json_encode(['values' => [$T => 120, $A => '600', 'STU_DEEP_RESEARCH_MAX_MINUTES' => 9, 'X' => 1],
  'updated_at' => '2026-12-18T10:00:00Z']));
bt_test($decoded === ['values' => [$T => 120], 'updated_at' => '2026-12-18T10:00:00Z'], 'unknown keys and wrong types are dropped (' . json_encode($decoded) . ')');
bt_test(coreui_browser_task_decode('{"values":{},"updated_at":"gestern"}')['updated_at'] === '', 'a broken date is dropped');

// --- 4. What the Inhaber enters -----------------------------------------------------------------------
$v = coreui_browser_task_validate([$T => '120', $A => 900], [], []);
bt_test($v === ['values' => [$T => 120], 'errors' => []], 'a whole number is taken, a default is not stored (' . json_encode($v) . ')');
foreach ([[9, 'range'], [901, 'range'], [10, null], [900, null], ['abc', 'invalid'], [1.5, 'invalid'], [true, 'invalid'], ['', 'invalid'], [null, 'invalid'], ['-20', 'invalid']] as [$value, $code]) {
  $v = coreui_browser_task_validate([$T => $value], [], []);
  bt_test(($v['errors'][$T] ?? null) === $code, 'per pause ' . json_encode($value) . ': ' . json_encode($code));
}
bt_test(coreui_browser_task_validate([$A => 1501], [], [])['errors'] === [$A => 'range'] && coreui_browser_task_validate([$A => 1500], [], [])['values'] === [$A => 1500],
  'per task: 10 to 1500');
bt_test(coreui_browser_task_validate([$T => 900, $A => 10], [], [])['errors'] === [],
  'a pause longer than the time per task is not an error: the worker caps every pause at what is left');
bt_test(coreui_browser_task_validate(['STU_EMBER_BROWSE_TAKEOVER_FRAME_MS' => 500], [], [])['errors'] === ['STU_EMBER_BROWSE_TAKEOVER_FRAME_MS' => 'unknown'],
  'a setting the card does not have is refused');
bt_test(coreui_browser_task_validate([], [], [$A => 1200])['values'] === [$A => 1200], 'a setting not sent keeps its saved value');
bt_test(coreui_browser_task_validate([$T => 60], [$T => '300'], [$T => 120])['values'] === [], 'a setting in api/config.local.php is never taken or kept');

// --- 5. The card ---------------------------------------------------------------------------------------
$f = coreui_browser_task_state_from([$T => '9999'], ['values' => [$A => 1200], 'updated_at' => '2026-12-18T10:00:00Z'])['fields'];
bt_test($f[$T] === ['type' => 'int', 'value' => 900, 'default' => 600, 'source' => 'file', 'locked' => true, 'min' => 10, 'max' => 900],
  'a file value is shown locked, as the worker reads it');
bt_test($f[$A] === ['type' => 'int', 'value' => 1200, 'default' => 900, 'source' => 'saved', 'locked' => false, 'min' => 10, 'max' => 1500],
  'a saved value is named as such');
$plain = coreui_browser_task_state_from([], ['values' => [], 'updated_at' => '']);
bt_test($plain['fields'][$T]['source'] === 'default' && $plain['fields'][$T]['value'] === 600 && $plain['updated_at'] === '', 'nothing saved: the defaults');

// --- 6. Stored in stu_app_settings --------------------------------------------------------------------
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE stu_app_settings(k TEXT PRIMARY KEY, value TEXT)');
$count = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM stu_app_settings WHERE k='browser_task_settings'")->fetchColumn();
bt_test(coreui_browser_task_saved($pdo) === ['values' => [], 'updated_at' => ''] && $count() === 0, 'no row: nothing saved');
$changed = coreui_browser_task_admin_save($pdo, [$T => '300', $A => 900]);
$saved = coreui_browser_task_saved($pdo);
bt_test($changed === [$T] && $saved['values'] === [$T => 300] && preg_match('~^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$~', $saved['updated_at']) === 1 && $count() === 1,
  'a save stores the values other than the default and names the changed settings (' . json_encode($changed) . ')');
$row = json_decode((string)$pdo->query("SELECT value FROM stu_app_settings WHERE k='browser_task_settings'")->fetchColumn(), true);
bt_test(array_keys($row) === ['values', 'updated_at'] && $row['values'] === [$T => 300], 'the row the worker reads: {"values":{...},"updated_at":...}');
$changed = coreui_browser_task_admin_save($pdo, [$A => 1200]);
bt_test($changed === [$A] && coreui_browser_task_saved($pdo)['values'] === [$T => 300, $A => 1200] && $count() === 1, 'a second save changes one row and keeps the rest');
$errors = null;
try {
  coreui_browser_task_admin_save($pdo, [$T => 120, $A => 5], $errors);
  bt_test(false, 'an invalid save is refused');
} catch (InvalidArgumentException $e) {
  bt_test($e->getMessage() === 'browser_task_invalid' && $errors === [$A => 'range'], 'the refusal names the field');
}
bt_test(coreui_browser_task_saved($pdo)['values'] === [$T => 300, $A => 1200], 'a refused save stores nothing, not even its valid values');
$changed = coreui_browser_task_admin_save($pdo, [$T => 600, $A => 900]);
bt_test($changed === [$T, $A] && $count() === 0, 'every value back at its default deletes the row');
coreui_browser_task_put($pdo, [$A => 1000]);
coreui_browser_task_put($pdo, null);
bt_test($count() === 0, 'restoring the defaults deletes the row');

// A setting in api/config.local.php (defined last: a constant stays for the rest of this test).
define($T, '450');
bt_test(coreui_browser_task_file() === [$T => '450'], 'the settings in api/config.local.php are found');
coreui_browser_task_put($pdo, [$T => 120, $A => 1000]);
$locked = coreui_browser_task_admin_state($pdo)['fields'][$T];
bt_test($locked['locked'] && $locked['source'] === 'file' && $locked['value'] === 450, 'the card shows the file value locked');
$changed = coreui_browser_task_admin_save($pdo, [$T => 60]);
bt_test($changed === [$T] && coreui_browser_task_saved($pdo)['values'] === [$A => 1000],
  'a save never stores a setting from the file and drops the older saved value for it');

// --- 7. The endpoint in api/admin.php ------------------------------------------------------------------
$admin = $read('api/admin.php');
$csrfAt = strpos($admin, 'stu_require_csrf();');
$getAt = strpos($admin, "if (\$action === 'browser_task_settings') {");
$postAt = strpos($admin, "if (\$action === 'browser_task_save' || \$action === 'browser_task_reset') {");
bt_test(str_contains($admin, "require_once __DIR__ . '/browser_task_settings.php';") && $csrfAt !== false && $getAt !== false
  && $postAt !== false && $getAt < $csrfAt && $csrfAt < $postAt, 'reading comes before the CSRF check, saving after it');
$get = substr($admin, (int)$getAt, (int)strpos($admin, "\n  }\n", (int)$getAt) - (int)$getAt);
$post = substr($admin, (int)$postAt, (int)strpos($admin, "\n}\n", (int)$postAt) - (int)$postAt);
bt_test(str_contains($get, "if (\$actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);")
  && str_contains($get, "'browser_tasks' => coreui_browser_task_admin_state(\$pdo)")
  && str_contains($post, "if (\$actorLevel !== 0) stu_json(['ok' => false, 'error' => 'owner_only'], 403);"), 'reading and saving are Inhaber only');
bt_test(substr_count($post, 'coreui_admin_audit(') === 2 && substr_count($post, "['changed' => \$changed]") === 2
  && !str_contains($post, "\$in]") && !str_contains($post, "'values' =>"), 'the audit names the changed settings, never their values');
bt_test(str_contains($post, "'fields' => (object)\$errors") && str_contains($post, "'browser_task_admin_failed'")
  && str_contains($post, "'error' => 'browser_task_failed'"), 'field errors go back to the card; anything else is logged with one error code');

// --- 8. The card in Admin Core -------------------------------------------------------------------------
$js = $read('js/coreui-admin-browser-tasks.js');
bt_test(str_contains($js, "'X-CoreUI-CSRF'") && str_contains($js, "'browser_task_settings'") && str_contains($js, "'browser_task_save'")
  && str_contains($js, "'browser_task_reset'") && str_contains($js, 'data.browser_tasks'), 'the card uses these actions with the CSRF header');
$page = $read('admin/index.html');
$card = substr($page, (int)strpos($page, 'id="browserTaskCard"'));
$card = substr($card, 0, (int)strpos($card, '</section>'));
foreach ($spec as $key => $row) {
  bt_test(str_contains($card, 'data-setting="' . $key . '" type="number" min="' . $row['min'] . '" max="' . $row['max'] . '"')
    && str_contains($card, 'placeholder="' . $row['default'] . '"') && str_contains($card, "{$row['min']} bis {$row['max']}, Standard {$row['default']}."),
    "{$key}: the card's field has the worker's bounds and default");
}
bt_test(preg_match('~<script src="\.\./js/coreui-admin-browser-tasks\.js(?:\?v=\d+)?"></script>~', $page) === 1, 'the page loads the card');
$dr = $read('js/coreui-admin-deep-research.js') . $read('api/deep_research_settings.php');
bt_test(!str_contains($dr, 'TAKEOVER'), 'the Deep Research card does not hold the waiting times');

echo "CoreAI browser task settings 0.9.17: the worker's waiting times and bounds, only values other than the default stored, "
  . "api/config.local.php first and never stored, read when every browser task starts, Inhaber only behind CSRF, audit without values OK\n";
