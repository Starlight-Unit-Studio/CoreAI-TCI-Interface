<?php
declare(strict_types=1);
// CoreAI 0.8.45 (issue #274): the lasting work environment as the tab Dateien and Mara see it.
//   php scripts/project-env-store-selftest.php
// Settings and their defaults, the mode per role, the status (none, active, paused, resetting) with size and
// the day it is removed, the reset request, only the own workspace, and Mara's hint: in root mode she
// installs system packages with apt and starts services, in user mode she knows apt does not work; both
// know installs stay, commands and processes share localhost, and when the environment pauses. Without
// migration 059 everything stays as before. Wiring of endpoint, page, migration and preflights.
// 0.8.46: in the lasting environment a command or process also starts in a workspace without saved files
// (apt-get update in a fresh chat); without it a workspace without files still says no_files.
// SQLite in memory, no worker, no Docker.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
require_once $root . '/api/console_compaction.php';
require_once $root . '/api/console_agent_loop.php';
require_once $root . '/api/project_file_tools.php';
$chatSource = (string)file_get_contents($root . '/api/chat.php');
foreach (['ember_without_inline_code', 'ember_extract_web_marker', 'ember_strip_stray_tool_markers'] as $fn) {
  if (preg_match('~^function ' . $fn . '\(.*?^}~ms', $chatSource, $m) !== 1) { fwrite(STDERR, "missing {$fn}\n"); exit(1); }
  eval($m[0]);
}
function coreui_work_record(PDO $pdo, string $kind, string $state, string $title, array $meta = []): ?array { return null; }
function ember_py_enabled(): bool { return true; }
function pe_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Project env store FAIL: {$why}\n"); exit(1); }
}

// --- Pure ---------------------------------------------------------------------------------------------
pe_test(coreui_penv_settings() === ['enabled' => true, 'pause_minutes' => 30, 'delete_days' => 7, 'max_mb' => 8192], 'defaults like the worker');
pe_test(coreui_penv_mode_for(0, false) === 'root' && coreui_penv_mode_for(1, false) === 'root' && coreui_penv_mode_for(4, false) === 'user'
  && coreui_penv_mode_for(0, true) === 'user', 'root for Inhaber and Admin, never for a guest');
$rootHint = coreui_penv_hint(['enabled' => true, 'mode' => 'root', 'pause_minutes' => 30, 'delete_days' => 7], false);
$userHint = coreui_penv_hint(['enabled' => true, 'mode' => 'user', 'pause_minutes' => 30, 'delete_days' => 7], false);
foreach ([$rootHint, $userHint] as $hint) {
  pe_test(str_starts_with($hint, 'DAUERHAFTE UMGEBUNG: ') && str_contains($hint, 'installiere also nicht vor jedem Test neu')
    && str_contains($hint, 'ein Test erreicht einen laufenden Server unter http://127.0.0.1:PORT')
    && str_contains($hint, 'Nach 30 Minuten ohne Nutzung pausiert sie') && str_contains($hint, 'nach 7 Tagen ohne Nutzung wird sie geloescht')
    && str_contains($hint, 'was ein Befehl erzeugt, ist nicht im Projekt gespeichert'), 'both modes know the lasting environment: ' . $hint);
}
pe_test(str_contains($rootHint, 'Du arbeitest dort als root') && str_contains($rootHint, '[AUSFUEHREN: apt-get update && apt-get install -y paket]')
  && str_contains($rootHint, 'mariadb-server, postgresql, redis-server') && str_contains($rootHint, '[AUSFUEHREN: service mariadb start]')
  && !str_contains($rootHint, 'apt) gehen hier nicht'), 'root: apt and services');
pe_test(str_contains($userHint, 'Systempakete (apt) gehen hier nicht') && str_contains($userHint, 'als Datenbank nimm SQLite')
  && !str_contains($userHint, 'apt-get install'), 'user: no apt, SQLite');
pe_test(coreui_penv_hint(['enabled' => false], false) === '' && coreui_penv_hint(['enabled' => true, 'mode' => 'root', 'pause_minutes' => 30,
  'delete_days' => 0], true) === ' Die Umgebung bleibt bestehen: Installiertes (npm, pip, .venv, apt als root) bleibt fuer spaetere Befehle; '
  . 'Befehle und Prozesse teilen localhost. Nach 30 Minuten ohne Nutzung pausiert sie (alles bleibt erhalten, laufende Dienste enden).'
  . ' [PY] laeuft getrennt in einer frischen Sandbox; was hier installiert ist oder laeuft, pruefst du mit [AUSFUEHREN: befehl].',
  'off: nothing; compact and never removed');
// 0.8.47: "Pruef es mit mariadb --version" went to [PY] (a fresh sandbox) or stayed an announcement without a marker.
foreach ([$rootHint, $userHint] as $hint) {
  pe_test(str_contains($hint, '[PY] laeuft getrennt davon in einer frischen Sandbox ohne diese Umgebung: ob hier etwas installiert ist '
    . 'oder laeuft, pruefst du nur mit [AUSFUEHREN: befehl], zum Beispiel [AUSFUEHREN: mariadb --version].')
    && str_contains($hint, 'Kuendige einen Befehl nicht nur an: setze den Marker, das Ergebnis kommt von der Umgebung.')
    && str_ends_with($hint, "\n"), 'both modes: [PY] is no check of this environment, a command is run with its marker');
}

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
  echo "CoreAI Arbeitsumgebung (Seite und Mara): Einstellungen, Modus, Hinweis OK; SQLite not installed, store tests skipped\n";
  exit(0);
}

// --- Against SQLite -------------------------------------------------------------------------------------
function pe_schema(PDO $pdo, bool $envs): void {
  $pdo->sqliteCreateFunction('NOW', static fn(): string => gmdate('Y-m-d H:i:s'), 0);
  $pdo->exec('CREATE TABLE stu_users (id INTEGER PRIMARY KEY, permission_level INTEGER, is_guest INTEGER DEFAULT 0)');
  $pdo->exec('CREATE TABLE stu_console_media (user_id INTEGER, kind TEXT, file_size INTEGER)');
  $pdo->exec('CREATE TABLE stu_console_projects (id TEXT PRIMARY KEY, user_id INTEGER, name TEXT, context_mode TEXT, instructions_md TEXT, pinned_at TEXT, created_at TEXT, description TEXT)');
  $pdo->exec('CREATE TABLE stu_console_sessions (id TEXT PRIMARY KEY, user_id INTEGER, project_id TEXT, title TEXT, archived_at TEXT, created_at TEXT, updated_at TEXT)');
  $pdo->exec('CREATE TABLE stu_console_project_files (id TEXT PRIMARY KEY, project_id TEXT NOT NULL, user_id INTEGER NOT NULL, path TEXT NOT NULL,
    content TEXT NOT NULL, size_bytes INTEGER NOT NULL, sha256 TEXT NOT NULL, revision INTEGER NOT NULL DEFAULT 1, created_at TEXT, updated_at TEXT, UNIQUE (project_id, path))');
  $pdo->exec('CREATE TABLE stu_console_project_file_revisions (id INTEGER PRIMARY KEY AUTOINCREMENT, file_id TEXT NOT NULL, project_id TEXT NOT NULL,
    user_id INTEGER NOT NULL, revision INTEGER NOT NULL, path TEXT NOT NULL, content TEXT NOT NULL, size_bytes INTEGER NOT NULL, sha256 TEXT NOT NULL,
    source TEXT NOT NULL, session_id TEXT, message_id INTEGER, created_at TEXT, UNIQUE (file_id, revision))');
  $pdo->exec('CREATE TABLE stu_console_project_runs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, project_id TEXT NOT NULL, session_id TEXT,
    command TEXT NOT NULL, status TEXT NOT NULL DEFAULT \'queued\', exit_code INTEGER, stdout TEXT, stderr TEXT, error TEXT, duration_ms INTEGER,
    files_count INTEGER, files_sha256 TEXT, worker_pid INTEGER, cancel_requested_at TEXT, created_at TEXT, started_at TEXT, finished_at TEXT)');
  $pdo->exec('CREATE TABLE stu_console_project_procs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, project_id TEXT NOT NULL,
    command TEXT NOT NULL, port INTEGER, status TEXT NOT NULL DEFAULT \'queued\', exit_code INTEGER, error TEXT, output TEXT, output_end INTEGER NOT NULL DEFAULT 0,
    files_count INTEGER, files_sha256 TEXT, synced_at TEXT, worker_pid INTEGER, beat_at TEXT, seen_at TEXT, stop_requested_at TEXT, created_at TEXT,
    started_at TEXT, finished_at TEXT)');
  $pdo->exec('CREATE TABLE stu_console_project_proc_input (id INTEGER PRIMARY KEY AUTOINCREMENT, proc_id INTEGER NOT NULL, line TEXT NOT NULL, created_at TEXT, sent_at TEXT)');
  $pdo->exec('CREATE TABLE stu_console_project_proc_fetch (id INTEGER PRIMARY KEY AUTOINCREMENT, proc_id INTEGER NOT NULL, path TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT \'queued\', response_status INTEGER, response_path TEXT, response_body TEXT, error TEXT, created_at TEXT, finished_at TEXT)');
  if ($envs) {
    $pdo->exec('CREATE TABLE stu_console_project_envs (project_id TEXT PRIMARY KEY, user_id INTEGER NOT NULL, mode TEXT NOT NULL DEFAULT \'user\',
      state TEXT NOT NULL DEFAULT \'active\', created_at TEXT, last_used_at TEXT NOT NULL, paused_at TEXT, size_bytes INTEGER NOT NULL DEFAULT 0, reset_requested_at TEXT)');
  }
  $pdo->exec('INSERT INTO stu_users (id, permission_level, is_guest) VALUES (7, 0, 0), (8, 4, 0), (9, 4, 1)');
  $ins = $pdo->prepare('INSERT INTO stu_console_projects (id,user_id,name,context_mode,instructions_md,pinned_at,created_at) VALUES (?,?,?,?,?,?,?)');
  foreach ([[str_repeat('a', 32), 7], [str_repeat('b', 32), 8], [str_repeat('c', 32), 9], [str_repeat('d', 32), 7]] as [$id, $uid]) {
    $ins->execute([$id, $uid, 'P', 'open', '', null, '2026-12-02']);
  }
  $st = $pdo->prepare('INSERT INTO stu_console_sessions VALUES (?,?,?,?,?,?,?)');
  foreach ([['cs_a', 7, str_repeat('a', 32)], ['cs_b', 8, str_repeat('b', 32)], ['cs_d', 7, str_repeat('d', 32)]] as $row) {
    $st->execute([$row[0], $row[1], $row[2], 'Chat', null, '2026-12-02', '2026-12-02']);
  }
}
$a = str_repeat('a', 32); $b = str_repeat('b', 32); $c = str_repeat('c', 32); $d = str_repeat('d', 32);
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
pe_schema($pdo, true);
coreui_pfiles_write($pdo, 7, $a, 'app.py', "print(1)\n", 'build');
coreui_pfiles_write($pdo, 8, $b, 'app.py', "print(1)\n", 'build');

$none = coreui_penv_status($pdo, 7, $a);
pe_test($none['enabled'] === true && $none['state'] === 'none' && $none['mode'] === 'root' && $none['size_bytes'] === 0 && $none['delete_at'] === null,
  'no environment yet: created with the first command, root for the Inhaber: ' . json_encode($none));
pe_test(coreui_penv_status($pdo, 8, $b)['mode'] === 'user' && coreui_penv_status($pdo, 9, $c)['mode'] === 'user', 'Nutzer and guest: user mode');
$pdo->prepare('INSERT INTO stu_console_project_envs (project_id, user_id, mode, state, created_at, last_used_at, size_bytes) VALUES (?,?,?,?,?,?,?)')
  ->execute([$a, 7, 'root', 'active', '2026-12-02 10:00:00', '2026-12-02 10:00:00', 314572800]);
$active = coreui_penv_status($pdo, 7, $a);
pe_test($active['state'] === 'active' && $active['mode'] === 'root' && $active['size_bytes'] === 314572800 && $active['delete_at'] === '2026-12-09 10:00:00',
  'an active environment with its size and the day it goes: ' . json_encode($active));
$pdo->exec('UPDATE stu_users SET permission_level=4 WHERE id=7');
$demoted = coreui_penv_status($pdo, 7, $a);
pe_test($demoted['state'] === 'resetting' && $demoted['mode'] === 'user', 'a demoted account: the root environment is reset, user mode shown');
$pdo->exec('UPDATE stu_users SET permission_level=0 WHERE id=7');
$pdo->exec("UPDATE stu_console_project_envs SET state='paused'");
pe_test(coreui_penv_status($pdo, 7, $a)['state'] === 'paused', 'a paused environment');
$reset = coreui_penv_reset($pdo, 7, $a);
$at = $pdo->query('SELECT reset_requested_at FROM stu_console_project_envs')->fetchColumn();
pe_test($reset['state'] === 'resetting' && $at !== null, 'a reset asks the worker');
$pdo->exec("UPDATE stu_console_project_envs SET reset_requested_at='2000-01-01 00:00:00'");
coreui_penv_reset($pdo, 7, $a);
pe_test($pdo->query('SELECT reset_requested_at FROM stu_console_project_envs')->fetchColumn() === '2000-01-01 00:00:00', 'a second reset keeps the first request');
pe_test(coreui_penv_reset($pdo, 8, $b)['state'] === 'none', 'resetting a workspace without environment changes nothing');
foreach (['coreui_penv_status', 'coreui_penv_reset'] as $fn) {
  try {
    $fn($pdo, 8, $a);
    pe_test(false, $fn . ': another account cannot see or reset the environment');
  } catch (RuntimeException $e) {
    pe_test($e->getMessage() === 'project_not_found', $fn . ': project_not_found for another account');
  }
}

// Mara's hint in a project chat, with the environment on.
$pdo->exec('DELETE FROM stu_console_project_envs');
$hint = coreui_pftools_hint($pdo, 7, 'cs_a', false, true);
pe_test(str_contains($hint, 'UMGEBUNG: Zum Arbeitsbereich gehoert ein Sandbox-Container mit Python 3.12 und Node.js 24 (npm, npx) und Internetzugang, Arbeitsordner /work.')
  && str_contains($hint, 'DAUERHAFTE UMGEBUNG: ') && str_contains($hint, 'Du arbeitest dort als root')
  && !str_contains($hint, 'Was ein Befehl an Dateien aendert, bleibt nicht erhalten') && str_contains($hint, '[SERVER_STARTEN: 8000 python -m http.server 8000]'),
  'the Inhaber\'s Mara knows her lasting root environment: ' . $hint);
$userChat = coreui_pftools_hint($pdo, 8, 'cs_b', false, true);
pe_test(str_contains($userChat, 'Systempakete (apt) gehen hier nicht') && !str_contains($userChat, 'apt-get install'), 'a Nutzer\'s Mara knows apt is not there');
pe_test(str_contains($hint, 'Nach einer Aenderung fuehrst du die Tests erneut aus. Was der Befehl anlegt oder installiert, bleibt in der Umgebung (siehe DAUERHAFTE UMGEBUNG).'),
  'the run line says installs stay');
pe_test(str_contains(coreui_pftools_hint($pdo, 7, 'cs_a', true, true), 'Die Umgebung bleibt bestehen'), 'the compact hint too');
pe_test(!str_contains(coreui_pftools_hint($pdo, 7, 'cs_a', false, false), 'DAUERHAFTE UMGEBUNG')
  && coreui_pftools_lasting($pdo, 7, $a, false) === ['enabled' => false], 'without the Python tool no environment is promised');
$run = ['command' => 'npm test', 'status' => 'done', 'exit_code' => 0, 'stdout' => 'ok', 'stderr' => '', 'error' => null, 'duration_ms' => 120];
// The run tool itself: a trigger stands in for the worker and finishes the run at once.
$pdo->exec("CREATE TRIGGER pe_done AFTER INSERT ON stu_console_project_runs BEGIN
  UPDATE stu_console_project_runs SET status='done', exit_code=0, stdout='ok', stderr='', duration_ms=50 WHERE id=NEW.id; END");
$told = coreui_pftools_run($pdo, 7, 'cs_a', ['tool' => 'prun', 'input' => 'npm test']);
pe_test(str_contains($told, 'Beendet mit Exitcode 0') && str_contains($told, '(Lauf in der dauerhaften Umgebung des Arbeitsbereichs'), 'the run tool tells Mara the environment stays: ' . $told);
// 0.8.46: a chat without saved files (the workspace d): commands and processes start anyway.
pe_test(coreui_penv_enabled($pdo) === true, 'on with migration 059');
$first = coreui_pftools_run($pdo, 7, 'cs_d', ['tool' => 'prun', 'input' => 'apt-get update']);
pe_test(str_starts_with($first, 'Befehl: apt-get update') && str_contains($first, 'Beendet mit Exitcode 0') && !str_contains($first, 'keine Dateien'),
  'Mara runs apt-get update in a chat without files: ' . $first);
$queued = $pdo->query("SELECT project_id, command FROM stu_console_project_runs WHERE project_id='" . $d . "'")->fetchAll(PDO::FETCH_ASSOC);
pe_test(count($queued) === 1 && $queued[0]['command'] === 'apt-get update', 'the run is queued for the empty workspace');
$proc = coreui_pprocs_start($pdo, 7, $d, 'service mariadb start && sleep infinity', null);
pe_test($proc['status'] === 'queued' && $proc['command'] === 'service mariadb start && sleep infinity', 'a process in the empty workspace');
pe_test(coreui_pfiles_list($pdo, 7, $d)['count'] === 0, 'nothing was saved on the way');
pe_test(str_ends_with(coreui_pftools_run_result($run, true), "(Lauf in der dauerhaften Umgebung des Arbeitsbereichs mit den gespeicherten Projektdateien; "
  . "was der Befehl anlegt oder installiert, bleibt dort fuer spaetere Befehle, ist aber nicht im Projekt gespeichert.)")
  && str_ends_with(coreui_pftools_run_result($run), '; was der Befehl an Dateien aendert, bleibt nicht erhalten.)'), 'the note after a run, lasting or not');

// Without migration 059: exactly as before.
$old = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
pe_schema($old, false);
coreui_pfiles_write($old, 7, $a, 'app.py', "print(1)\n", 'build');
pe_test(coreui_penv_ready($pdo) === true && coreui_penv_ready($old) === false, 'ready per connection, only with the table');
$oldStatus = coreui_penv_status($old, 7, $a);
pe_test($oldStatus['enabled'] === false && $oldStatus['state'] === 'none' && coreui_penv_reset($old, 7, $a)['state'] === 'none',
  'without migration 059: off, and a reset changes nothing');
$oldHint = coreui_pftools_hint($old, 7, 'cs_a', false, true);
pe_test(!str_contains($oldHint, 'DAUERHAFTE UMGEBUNG') && str_contains($oldHint, 'Was der Befehl an Dateien aendert, bleibt nicht erhalten.')
  && str_contains($oldHint, 'Was ein Befehl an Dateien aendert, bleibt nicht erhalten;') && str_contains($oldHint, 'du arbeitest dort als einfacher Nutzer'),
  'without migration 059 Mara reads exactly the old environment text');
pe_test(!str_contains(coreui_pftools_hint($old, 7, 'cs_a', true, true), 'Die Umgebung bleibt bestehen'), 'compact as before too');
$old->exec("CREATE TRIGGER pe_done AFTER INSERT ON stu_console_project_runs BEGIN
  UPDATE stu_console_project_runs SET status='done', exit_code=0, stdout='ok', stderr='', duration_ms=50 WHERE id=NEW.id; END");
$told = coreui_pftools_run($old, 7, 'cs_a', ['tool' => 'prun', 'input' => 'npm test']);
pe_test(str_contains($told, 'Beendet mit Exitcode 0') && str_contains($told, 'was der Befehl an Dateien aendert, bleibt nicht erhalten.)'), 'the old run note: ' . $told);
// Without migration 059 a workspace without files still has nothing to run.
pe_test(coreui_penv_enabled($old) === false, 'off without migration 059');
$empty = coreui_pftools_run($old, 7, 'cs_d', ['tool' => 'prun', 'input' => 'apt-get update']);
pe_test(str_contains($empty, 'das Projekt hat noch keine Dateien'), 'without migration 059: no files, no run: ' . $empty);
foreach ([static fn() => coreui_pruns_enqueue($old, 7, $d, 'apt-get update'), static fn() => coreui_pprocs_start($old, 7, $d, 'sleep 60', null)] as $i => $fn) {
  try {
    $fn();
    pe_test(false, 'without migration 059 an empty workspace is refused (' . $i . ')');
  } catch (RuntimeException $e) {
    pe_test($e->getMessage() === 'no_files', 'no_files without migration 059 (' . $i . '): ' . $e->getMessage());
  }
}
pe_test((int)$old->query('SELECT COUNT(*) FROM stu_console_project_procs')->fetchColumn() === 0, 'and nothing was queued');

// Configured constants (a separate PHP process, constants cannot change here).
$code = 'define("STU_EMBER_ENV_ENABLED", "off"); define("STU_EMBER_ENV_PAUSE_MINUTES", 45); define("STU_EMBER_ENV_DELETE_DAYS", 0); '
  . 'define("STU_EMBER_ENV_MAX_MB", 10); require ' . var_export($root . '/api/project_env_store.php', true) . '; echo json_encode(coreui_penv_settings());';
$out = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code));
pe_test($out === '{"enabled":false,"pause_minutes":45,"delete_days":0,"max_mb":256}', 'configured: off, 45 minutes, never removed, size at least 256 MB: ' . $out);
// Switched off, even with migration 059: an empty workspace is refused as before.
$code = 'define("STU_EMBER_ENV_ENABLED", "off"); require ' . var_export($root . '/api/project_runs_store.php', true) . '; '
  . '$pdo = new PDO("sqlite::memory:"); $pdo->exec("CREATE TABLE stu_console_project_envs (project_id TEXT, mode TEXT, state TEXT, reset_requested_at TEXT)"); '
  . 'echo json_encode([coreui_penv_ready($pdo), coreui_penv_enabled($pdo)]);';
$out = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code));
pe_test($out === '[true,false]', 'switched off: the table is there, the environment is not used: ' . $out);
pe_test(coreui_penv_delete_at('2026-12-30 23:30:00', 7) === '2027-01-06 23:30:00' && coreui_penv_delete_at('2026-12-30 23:30:00', 0) === null
  && coreui_penv_delete_at(null, 7) === null && coreui_penv_delete_at('kaputt', 7) === null, 'the removal day');

// --- Wiring --------------------------------------------------------------------------------------------
$read = static fn(string $f): string => (string)file_get_contents($root . '/' . $f);
$endpoint = $read('api/project_files.php');
pe_test(str_contains($endpoint, "require_once __DIR__ . '/project_env_store.php';") && str_contains($endpoint, "if (isset(\$_GET['env'])) {")
  && str_contains($endpoint, "stu_json(['ok'=>true, 'env'=>coreui_penv_status(\$pdo, \$uid, \$projectId), 'csrf_token'=>stu_csrf_token()]);")
  && str_contains($endpoint, "case 'env_reset':") && strpos($endpoint, 'stu_require_csrf();') < strpos($endpoint, "case 'env_reset':")
  && str_contains($endpoint, "coreui_pfiles_list(\$pdo, \$uid, \$projectId) + ['env_enabled'=>coreui_penv_enabled(\$pdo),"),
  'endpoint: status by GET, reset by POST behind CSRF, the list says whether the environment is on');
$page = $read('js/coreui-project-files.js');
pe_test(str_contains($page, "getJson({ project_id: state.project, env: 1 })") && str_contains($page, "post({ action: 'env_reset' })")
  && str_contains($page, "'Umgebung zurücksetzen'") && str_contains($page, "if (env.mode === 'root') parts.push('mit Systempaketen (root)');")
  && str_contains($page, "env_full: 'Die Arbeitsumgebung ist voll.") && str_contains($page, "state.envOn = d.env_enabled === true;")
  && str_contains($page, "if (state.files.length || state.envOn) {"), 'the tab Dateien shows the environment and resets it, also without files');
$sql = $read('database/migrations/059_project_envs.sql');
pe_test(str_contains($sql, 'CREATE TABLE IF NOT EXISTS stu_console_project_envs') && str_contains($sql, "mode ENUM('user','root')")
  && str_contains($sql, 'REFERENCES stu_console_projects(id) ON DELETE CASCADE')
  && str_contains($sql, "INSERT INTO stu_schema_migrations (version) VALUES ('059_project_envs')"), 'migration 059');

echo "CoreAI Arbeitsumgebung (Seite und Mara): Einstellungen, Modus, Status, Groesse, Loeschdatum, Zuruecksetzen, fremde Konten, "
  . "Hinweis als root und als Nutzer, Befehl und Prozess ohne Dateien, Verdrahtung OK (SQLite)\n";
