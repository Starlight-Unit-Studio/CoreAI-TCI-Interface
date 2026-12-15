<?php
declare(strict_types=1);
// CoreAI 0.8.98 (issue #457): deleting a workspace hands the erasure of its lasting environment to the worker.
//   php scripts/env-erasure-selftest.php
// Offline (SQLite in memory): the request (ids checked and normalised, reasons limited, duplicates harmless),
// a project deletion writes it in the same transaction, a failed deletion leaves no request, a deletion inside
// a caller's transaction commits or rolls back with it, a chat's hidden workspace cannot be deleted as a project,
// without migration 067 a deletion still works and only a count is logged. PHP never touches the disk or docker
// here. Wiring of the chat and the account deletion, migration and worker.
// With a database (api/config.local.php, or COREUI_SELFTEST_DB=1 with COREUI_DB_* set), inside a transaction that
// is rolled back: the real deletion of a project, of an archived chat with its hidden workspace and of a whole
// account each leave exactly their requests, other accounts' workspaces get none, a rolled back deletion none.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
// 0.9.9 (#453): the restore ledger of this test lives in a temporary folder.
require_once $root . '/scripts/lib/erasure-ledger-test-dir.php';
$GLOBALS['erasure_log'] = [];
function stu__log_error(array $entry): void { $GLOBALS['erasure_log'][] = $entry; }
function erasure_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Env erasure FAIL: {$why}\n"); exit(1); }
}
$read = static fn(string $f): string => (string)file_get_contents($root . '/' . $f);
$body = static function (string $source, string $fn): string {
  if (preg_match('~^function ' . preg_quote($fn, '~') . '\(.*?^}~ms', $source, $m) !== 1) return '';
  return $m[0];
};

// --- Wiring and what PHP must never do ----------------------------------------------------------------
$projectStore = $read('api/console_project_store.php');
$sessionStore = $read('api/console_session_store.php');
$accountDelete = $read('api/account_delete.php');
$request = $body($projectStore, 'coreui_env_erasure_request');
$projectDelete = $body($projectStore, 'coreui_project_delete');
$sessionDelete = $body($sessionStore, 'coreui_console_session_delete_tx');
$accountTx = $body($accountDelete, 'coreui_account_delete_tx');
// 0.9.8 (#453): the contents of an account are removed by their own function, shared with the leftover clean-up.
$accountContents = $body($accountDelete, 'coreui_account_delete_contents_tx');
erasure_test($request !== '' && $projectDelete !== '' && $sessionDelete !== '' && $accountTx !== '' && $accountContents !== '', 'all deletion functions found');
foreach (['request' => $request, 'project delete' => $projectDelete] as $name => $code) {
  erasure_test(preg_match('~\b(unlink|rmdir|exec|shell_exec|system|passthru|proc_open|popen|file_put_contents)\s*\(|docker|ember-env~i', $code) !== 1,
    "{$name}: no filesystem or docker side effects in PHP");
}
erasure_test(str_contains($request, "if (!in_array(\$reason, ['project', 'chat', 'account'], true)) throw new InvalidArgumentException('invalid_erasure_reason');")
  && str_contains($request, '$id = coreui_project_id($value);'), 'the request takes only checked ids and the three deletion reasons');
erasure_test(strpos($projectDelete, "coreui_env_erasure_request(\$pdo,[\$projectId],'project');") < strpos($projectDelete, "DELETE FROM stu_console_projects WHERE id=? AND user_id=?")
  && strpos($projectDelete, '$own=!$pdo->inTransaction();') < strpos($projectDelete, "coreui_env_erasure_request(")
  && str_contains($projectDelete, 'if ($own) $pdo->commit();') && str_contains($projectDelete, 'if ($own && $pdo->inTransaction()) $pdo->rollBack();'),
  'project: request and deletion in one transaction');
erasure_test(str_contains($sessionDelete, "if (!\$pdo->inTransaction()) throw new LogicException('delete_transaction_required');")
  && strpos($sessionDelete, "SELECT id FROM stu_console_projects WHERE user_id=? AND workspace_session_id=?") < strpos($sessionDelete, "DELETE FROM stu_console_sessions WHERE id=?")
  && str_contains($sessionDelete, "coreui_env_erasure_request(\$pdo, \$stWorkspace->fetchAll(PDO::FETCH_COLUMN) ?: [], 'chat');")
  && strpos($sessionDelete, "throw new RuntimeException('session_busy')") < strpos($sessionDelete, 'coreui_env_erasure_request('),
  'chat: the hidden workspace is requested inside the deleting transaction, after the busy check, before the deletion');
$busyAt = strpos($accountTx, "if (coreui_account_delete_busy(\$pdo, \$uid)) throw new RuntimeException('account_busy');");
$contentsAt = strpos($accountTx, '$parts = coreui_account_delete_contents_tx($pdo, $uid);');
$userAt = strpos($accountTx, 'DELETE FROM stu_users WHERE id = ? AND permission_level <> 0');
$requestAt = strpos($accountContents, 'coreui_env_erasure_request(');
erasure_test($busyAt !== false && $contentsAt !== false && $userAt !== false && $busyAt < $contentsAt && $contentsAt < $userAt
  && substr_count($accountTx, 'coreui_account_delete_contents_tx(') === 1,
  'account: the busy check, then the contents, then the account row');
erasure_test($requestAt !== false && $requestAt < strpos($accountContents, '$counts = [')
  && str_contains($accountContents, "if (!\$pdo->inTransaction()) throw new LogicException('delete_transaction_required');")
  && str_contains($accountContents, "'SELECT id FROM stu_console_projects WHERE user_id = ?'")
  && str_contains($accountContents, "'SELECT project_id FROM stu_console_project_envs WHERE user_id = ?'")
  && str_contains($accountContents, "), 'account');"), 'account: every workspace and environment of the account, first in the contents, inside the transaction');
erasure_test(preg_match('~\b(unlink|rmdir|docker)\b~', $accountContents) !== 1 && preg_match('~\b(unlink|rmdir|docker)\b~', $accountTx) !== 1,
  'account: the erasure itself is left to the worker');
$migration = $read('database/migrations/067_env_erasures.sql');
$migrationSql = implode("\n", array_filter(explode("\n", $migration), static fn(string $l): bool => !str_starts_with(ltrim($l), '--')));
erasure_test(str_contains($migrationSql, 'CREATE TABLE IF NOT EXISTS stu_console_env_erasures (') && !str_contains(strtoupper($migrationSql), 'FOREIGN KEY')
  && str_contains($migrationSql, "reason ENUM('project','chat','account','orphan')") && str_contains($migrationSql, "VALUES ('067_env_erasures')"),
  'migration 067: request table without a foreign key, recorded');
$worker = $read('tools/ember_py_worker.py');
erasure_test(str_contains($worker, 'ember_project_env.process_erasures(conn, work_base(cfg)') && str_contains($worker, '"--env-orphans"'),
  'the worker carries out the requests and offers the reviewed leftover clean-up');
$pageJs = $read('js/coreui-project-files.js');
erasure_test(substr_count($pageJs, "env_reset_failed: 'Die alte Arbeitsumgebung ließ sich nicht vollständig entfernen. Versuche es gleich noch einmal.'") === 2
  && str_contains($read('js/coreui-ui-lang-en.js'), "'The old environment could not be removed completely. Please try again in a moment.'"),
  'a failed reset is explained in the page (German and English)');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
  echo "CoreAI environment erasure (PHP): wiring, no disk or docker access in PHP OK; SQLite not installed, store tests skipped\n";
  exit(0);
}

// --- Offline: SQLite in memory ----------------------------------------------------------------------------
require_once $root . '/api/console_project_store.php';
$schema = static function (bool $with067): PDO {
  $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $pdo->sqliteCreateFunction('NOW', static fn(): string => gmdate('Y-m-d H:i:s'), 0);
  $pdo->exec('CREATE TABLE stu_console_projects (id TEXT PRIMARY KEY, user_id INTEGER, name TEXT, description TEXT, context_mode TEXT,
    instructions_md TEXT, pinned_at TEXT, created_at TEXT, workspace_session_id TEXT UNIQUE)');
  $pdo->exec('CREATE TABLE stu_console_sessions (id TEXT PRIMARY KEY, user_id INTEGER, project_id TEXT, archived_at TEXT)');
  if ($with067) {
    $pdo->exec("CREATE TABLE stu_console_env_erasures (project_id TEXT PRIMARY KEY,
      reason TEXT NOT NULL DEFAULT 'project' CHECK (reason IN ('project','chat','account','orphan')),
      requested_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, attempts INTEGER NOT NULL DEFAULT 0,
      next_attempt_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, last_error TEXT)");
  }
  return $pdo;
};
$requests = static function (PDO $pdo): array {
  $out = [];
  foreach ($pdo->query('SELECT project_id, reason, attempts FROM stu_console_env_erasures ORDER BY project_id')->fetchAll(PDO::FETCH_ASSOC) as $r)
    $out[$r['project_id']] = $r['reason'];
  return $out;
};
$pdo = $schema(true);
$uid = 7; $other = 8;
$p1 = str_repeat('a', 32); $p2 = str_repeat('b', 32); $p3 = str_repeat('c', 32); $w1 = str_repeat('d', 32);
$addProject = $pdo->prepare("INSERT INTO stu_console_projects (id, user_id, name, context_mode, created_at, workspace_session_id) VALUES (?, ?, 'P', 'open', NOW(), ?)");
foreach ([[$p1, $uid, null], [$p2, $uid, null], [$p3, $other, null], [$w1, $uid, 'cs_chat_1']] as $row) $addProject->execute($row);
$pdo->prepare('INSERT INTO stu_console_sessions (id, user_id, project_id) VALUES (?, ?, ?)')->execute(['cs_in_p1', $uid, $p1]);

erasure_test(coreui_env_erasure_ready($pdo) && !coreui_env_erasure_ready($schema(false)), 'readiness follows migration 067');
foreach (['orphan', '', 'Project', 'x'] as $bad) {
  try { coreui_env_erasure_request($pdo, [$p1], $bad); erasure_test(false, "reason '{$bad}' accepted"); }
  catch (InvalidArgumentException $e) { erasure_test($e->getMessage() === 'invalid_erasure_reason', 'reason refused: ' . $e->getMessage()); }
}
erasure_test($requests($pdo) === [], 'refused reasons write nothing');
erasure_test(coreui_env_erasure_request($pdo, [], 'project') === 0 && coreui_env_erasure_request($pdo, ['', '../x', str_repeat('g', 32), 42, null], 'chat') === 0
  && $requests($pdo) === [], 'ids that are no workspace id are ignored');
$probe = str_repeat('e', 32);
erasure_test(coreui_env_erasure_request($pdo, [' ' . strtoupper($probe) . ' ', $probe, $probe], 'chat') === 1 && $requests($pdo) === [$probe => 'chat'],
  'ids are normalised and counted once');
erasure_test(coreui_env_erasure_request($pdo, [$probe], 'account') === 1 && $requests($pdo) === [$probe => 'chat'], 'a second request for the same id is harmless');
$pdo->exec('DELETE FROM stu_console_env_erasures');

// A project deletion writes its request in the same transaction.
$result = coreui_project_delete($pdo, $uid, $p1);
erasure_test($result['deleted'] === true && $result['chats_kept'] === 1 && !$pdo->inTransaction(), 'the project is deleted, its chat kept, no open transaction');
erasure_test($requests($pdo) === [$p1 => 'project'], 'exactly one request for the deleted project: ' . json_encode($requests($pdo)));
erasure_test((int)$pdo->query("SELECT COUNT(*) FROM stu_console_projects WHERE id='{$p1}'")->fetchColumn() === 0, 'the project row is gone');

// Someone else's project: refused, nothing requested.
try { coreui_project_delete($pdo, $uid, $p3); erasure_test(false, 'another account deleted a foreign project'); }
catch (RuntimeException $e) { erasure_test($e->getMessage() === 'project_not_found', 'foreign project: ' . $e->getMessage()); }
erasure_test($requests($pdo) === [$p1 => 'project'], 'no request for a foreign project');

// A chat's hidden workspace is no project: it goes with its chat, never through the project deletion.
try { coreui_project_delete($pdo, $uid, $w1); erasure_test(false, 'a hidden workspace was deleted as a project'); }
catch (RuntimeException $e) { erasure_test(in_array($e->getMessage(), ['workspace_not_a_project', 'session_unavailable'], true), 'workspace: ' . $e->getMessage()); }
erasure_test(!isset($requests($pdo)[$w1]), 'no request for a refused workspace deletion');

// The deletion fails in the database: the request is rolled back with it.
$pdo->exec("CREATE TRIGGER refuse_delete BEFORE DELETE ON stu_console_projects WHEN OLD.id='{$p2}' BEGIN SELECT RAISE(ABORT, 'refused by test'); END");
try { coreui_project_delete($pdo, $uid, $p2); erasure_test(false, 'the refused deletion succeeded'); }
catch (PDOException $e) { erasure_test(str_contains($e->getMessage(), 'refused by test'), 'the database error is passed on: ' . $e->getMessage()); }
erasure_test(!$pdo->inTransaction() && !isset($requests($pdo)[$p2])
  && (int)$pdo->query("SELECT COUNT(*) FROM stu_console_projects WHERE id='{$p2}'")->fetchColumn() === 1,
  'a failed deletion keeps the project and leaves no request (the worker never erases a living workspace)');
$pdo->exec('DROP TRIGGER refuse_delete');

// Inside a caller's transaction the request follows that transaction.
$pdo->beginTransaction();
coreui_project_delete($pdo, $uid, $p2);
erasure_test($pdo->inTransaction() && isset($requests($pdo)[$p2]), 'inside a caller transaction nothing is committed early');
$pdo->rollBack();
erasure_test(!isset($requests($pdo)[$p2]) && (int)$pdo->query("SELECT COUNT(*) FROM stu_console_projects WHERE id='{$p2}'")->fetchColumn() === 1,
  'the caller rolls back: project and no request');
$pdo->beginTransaction();
coreui_project_delete($pdo, $uid, $p2);
$pdo->commit();
erasure_test($requests($pdo) === [$p1 => 'project', $p2 => 'project'], 'the caller commits: the request stays');

// Without migration 067 the deletion still works; only a count is logged, never an id.
$old = $schema(false);
$addOld = $old->prepare("INSERT INTO stu_console_projects (id, user_id, name, context_mode, created_at) VALUES (?, ?, 'P', 'open', NOW())");
$addOld->execute([$p1, $uid]);
$GLOBALS['erasure_log'] = [];
$result = coreui_project_delete($old, $uid, $p1);
erasure_test($result['deleted'] === true && !$old->inTransaction(), 'without migration 067 a project can still be deleted');
erasure_test($GLOBALS['erasure_log'] === [['type' => 'env_erasure_migration_missing', 'count' => 1]],
  'and the missing request is logged with a count only: ' . json_encode($GLOBALS['erasure_log']));

// --- With a database (rolled back) ---------------------------------------------------------------------
$dbWanted = is_file($root . '/api/config.local.php') || getenv('COREUI_SELFTEST_DB') === '1';
if (!$dbWanted) {
  echo "CoreAI environment erasure (PHP): request, project deletion in one transaction, rollback, foreign and hidden workspaces, "
    . "without migration 067, wiring, no disk or docker access in PHP OK (SQLite; no database here)\n";
  exit(0);
}

require_once $root . '/api/config.php';
require_once $root . '/api/helpers.php';
require_once $root . '/api/account_delete.php';
$db = stu_pdo();
erasure_test(coreui_env_erasure_ready($db), 'migration 067 is applied on this database (run the update first)');
$db->beginTransaction();
$ids = [];
try {
  $a = random_int(1500000000, 1900000000);
  $b = $a + 1;
  $s = bin2hex(random_bytes(4));
  $user = $db->prepare('INSERT INTO stu_users (id, username, password_hash, is_guest, permission_level, created_at) VALUES (?, ?, NULL, 0, 4, NOW())');
  $user->execute([$a, "erase-a-{$s}@coreui.invalid"]);
  $user->execute([$b, "erase-b-{$s}@coreui.invalid"]);
  $session = $db->prepare('INSERT INTO stu_console_sessions (id, user_id, title, since_id, created_at, updated_at, archived_at) VALUES (?, ?, ?, 0, NOW(), NOW(), ?)');
  $session->execute(["cs_era_{$s}", $a, 'Archiv', date('Y-m-d H:i:s')]);
  $session->execute(["cs_erb_{$s}", $b, 'Fremd', date('Y-m-d H:i:s')]);
  $session->execute(["cs_erc_{$s}", $a, 'Aktiv', null]);
  $project = $db->prepare("INSERT INTO stu_console_projects (id, user_id, name, context_mode, workspace_session_id) VALUES (?, ?, 'Erasure test', 'open', ?)");
  $envRow = $db->prepare("INSERT INTO stu_console_project_envs (project_id, user_id, mode, state) VALUES (?, ?, 'user', 'paused')");
  foreach (['pa' => [$a, null], 'pa2' => [$a, null], 'wa' => [$a, "cs_era_{$s}"], 'wc' => [$a, "cs_erc_{$s}"], 'pb' => [$b, null], 'wb' => [$b, "cs_erb_{$s}"]]
    as $key => [$owner, $ws]) {
    $ids[$key] = bin2hex(random_bytes(16));
    $project->execute([$ids[$key], $owner, $ws]);
    $envRow->execute([$ids[$key], $owner]);
  }
  $reqs = static function () use ($db, &$ids): array {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT project_id, reason FROM stu_console_env_erasures WHERE project_id IN ({$in}) ORDER BY project_id");
    $st->execute(array_values($ids));
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[array_search($r['project_id'], $ids, true)] = $r['reason'];
    ksort($out);
    return $out;
  };
  $count = static function (string $sql, array $args) use ($db): int { $st = $db->prepare($sql); $st->execute($args); return (int)$st->fetchColumn(); };

  // A deletion that is rolled back leaves no request.
  $db->exec('SAVEPOINT erasure_try');
  coreui_project_delete($db, $a, $ids['pa']);
  erasure_test($reqs() === ['pa' => 'project'], 'project request written: ' . json_encode($reqs()));
  $db->exec('ROLLBACK TO SAVEPOINT erasure_try');
  erasure_test($reqs() === [] && $count('SELECT COUNT(*) FROM stu_console_project_envs WHERE project_id = ?', [$ids['pa']]) === 1,
    'rolled back: project, environment row and no request');

  $result = coreui_project_delete($db, $a, $ids['pa']);
  erasure_test($result['deleted'] === true && $reqs() === ['pa' => 'project']
    && $count('SELECT COUNT(*) FROM stu_console_project_envs WHERE project_id = ?', [$ids['pa']]) === 0,
    'project: request written, environment row gone by cascade');

  $chat = coreui_console_session_delete_tx($db, $a, "cs_era_{$s}");
  erasure_test(is_array($chat) && $reqs() === ['pa' => 'project', 'wa' => 'chat']
    && $count('SELECT COUNT(*) FROM stu_console_projects WHERE id = ?', [$ids['wa']]) === 0
    && $count('SELECT COUNT(*) FROM stu_console_project_envs WHERE project_id = ?', [$ids['wa']]) === 0,
    'chat: its hidden workspace is requested and gone with it: ' . json_encode($reqs()));
  erasure_test($count('SELECT COUNT(*) FROM stu_console_projects WHERE id = ?', [$ids['wc']]) === 1, 'another chat of the account keeps its workspace');

  $account = coreui_account_delete_tx($db, $a);
  erasure_test(is_array($account) && $reqs() === ['pa' => 'project', 'pa2' => 'account', 'wa' => 'chat', 'wc' => 'account'],
    'account: every remaining workspace of the account is requested: ' . json_encode($reqs()));
  erasure_test($count('SELECT COUNT(*) FROM stu_console_projects WHERE user_id = ?', [$a]) === 0
    && $count('SELECT COUNT(*) FROM stu_console_project_envs WHERE user_id = ?', [$a]) === 0, 'all of them are gone in the database');
  erasure_test($count('SELECT COUNT(*) FROM stu_console_projects WHERE user_id = ?', [$b]) === 2
    && $count('SELECT COUNT(*) FROM stu_console_project_envs WHERE user_id = ?', [$b]) === 2, 'the other account keeps its workspaces and environments');
  $cols = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stu_console_env_erasures' ORDER BY ORDINAL_POSITION")
    ->fetchAll(PDO::FETCH_COLUMN);
  erasure_test($cols === ['project_id', 'reason', 'requested_at', 'attempts', 'next_attempt_at', 'last_error'],
    'a request holds only the random id, the reason and the attempt state: ' . json_encode($cols));
  erasure_test($count("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'stu_console_env_erasures'", []) === 0,
    'no foreign key: the requests outlive the deleted rows');
  erasure_test((int)$db->query('SELECT @@in_transaction')->fetchColumn() === 1, 'still inside the transaction (no implicit commit)');
} finally {
  if ($db->inTransaction()) $db->rollBack();
}
if ($ids !== []) {
  $in = implode(',', array_fill(0, count($ids), '?'));
  $st = $db->prepare("SELECT COUNT(*) FROM stu_console_env_erasures WHERE project_id IN ({$in})");
  $st->execute(array_values($ids));
  erasure_test((int)$st->fetchColumn() === 0, 'no test request stays behind');
}

echo "CoreAI environment erasure (PHP): request, project deletion in one transaction, rollback, foreign and hidden workspaces, "
  . "without migration 067, wiring, no disk or docker access in PHP OK; on the database (rolled back): project, chat and account "
  . "deletions request exactly their workspaces, other accounts untouched\n";
