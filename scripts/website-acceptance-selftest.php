<?php
declare(strict_types=1);
// CoreAI 0.9.30 (#374): the acceptance of a website task, end to end through the real chat.
//   php scripts/website-acceptance-selftest.php
// Offline (CI, no database): the wiring the scenarios below depend on.
// With an isolated database (COREUI_SELFTEST_DB=1, COREUI_SELFTEST_DB_NAME ending in _selftest,
// COREUI_SELFTEST_DB_USER and the password in COREUI_SELFTEST_DB_PASS, or on the first line of stdin with
// COREUI_SELFTEST_DB_PASS_STDIN=1), as scripts/task-journal-crash-selftest.php: the real endpoints api/chat.php,
// api/console_stream.php, api/console_messages.php and api/console_actions.php answer over HTTP on PHP's own server,
// signed in with a real sign-in, against a stand-in Core that answers every work call with the next reply of a
// script and every other call (a title, a memory step) with a short text. Commands and development servers go
// through the real sandbox worker (tools/ember_py_worker.py) when a Python with PyMySQL is there
// (COREUI_SELFTEST_WORKER_PYTHON, else python3). Its container runtime is a stand-in that runs the command in the
// folder the worker staged: the walls of the real container are not part of this test (the docker lines are checked
// in scripts/project-runs-worker-selftest.py and scripts/project-procs-worker-selftest.py). The lasting work
// environment is switched off here; the commands run in a fresh folder, as with STU_EMBER_ENV_ENABLED false.
//   1. A normal chat without a project: Mara sets the goals, writes a page, its stylesheet and its script, reads them
//      back, runs a check, starts the page on a development server and fetches it, then reports. One turn, no
//      "Continue": the run ends completed, every goal is verified by a server receipt, every file has one revision.
//   2. A project chat: the project's own files, written before by the person, and the files of another project stay
//      as they are; Mara adds a page and changes her link on the start page, the old state stays restorable.
//   3. Cancel while Mara waits for the Core: the stream ends within seconds, the saved files stay, no step follows.
//   4. The worker is lost while Mara waits for the Core: the reload offers the checkpoint once, the reconnect
//      resumes from it with the confirmed steps, no file is written twice and the turn ends with one answer.
//   5. The worker is lost while the sandbox runs the check (with the sandbox worker only): the check finishes, the
//      reload settles its step from the sandbox's run record, and the resumed turn does not run the check again.
//   6. (0.9.33) The worker is lost while the development server starts (with the sandbox worker only): the server
//      keeps running, the reload settles its start from the process record, and the resumed turn only fetches it.
// Nothing here reaches the CoreAI database, the host's Ollama or Docker: the production database is refused, the
// test's own database, Core, lock namespace and cache win over api/config.local.php in its servers.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);

// --- Stream client ------------------------------------------------------------------------------------------------
// Started by the test below: one EventSource-like GET of the stream, written to a file as it arrives, so the test can
// cancel or kill the server while the stream is open.
if (($argv[1] ?? '') === '--stream') {
  [, , $url, $cookies, $out] = $argv;
  $fh = fopen($out, 'ab');
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $cookies, CURLOPT_TIMEOUT => 600, CURLOPT_HTTPHEADER => ['Accept: text/event-stream'],
    CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($fh): int { fwrite($fh, $chunk); fflush($fh); return strlen($chunk); }]);
  curl_exec($ch);
  fwrite($fh, "\n: client-end " . (int)curl_errno($ch) . "\n");
  fclose($fh);
  exit(0);
}

function web_test(bool $ok, string $why): void {
  if (!$ok) {
    fwrite(STDERR, "Website acceptance FAIL: {$why}\n");
    $log = $GLOBALS['WEB_DIAG'] ?? '';
    if (is_string($log) && $log !== '' && is_file($log)) {
      fwrite(STDERR, "PHP log of the test servers (last lines):\n" . implode("\n", array_slice(file($log, FILE_IGNORE_NEW_LINES) ?: [], -12)) . "\n");
    }
    exit(1);
  }
}

// --- Wiring (always, also without a database) ---------------------------------------------------------------------
$read = static fn(string $f): string => (string)file_get_contents($root . '/' . $f);
$stream = $read('api/console_stream.php');
$chat = $read('api/chat.php');
$loop = $read('api/console_agent_loop.php');
$tools = $read('api/project_file_tools.php');
$runs = $read('api/console_agent_runs.php');
$runsPy = $read('tools/ember_project_runs.py');
$procsPy = $read('tools/ember_project_procs.py');
$workerPy = $read('tools/ember_py_worker.py');
web_test(str_contains($stream, "require __DIR__ . '/chat.php';") && str_contains($stream, "define('STU_CHAT_LIB', 1);"),
  'the stream runs the reply path of api/chat.php');
web_test(str_contains($stream, '$firstTool = ember_agent_loop_first_tool($reply, $firstAllowedTools());')
  && str_contains($stream, '$projectDecision,') && str_contains($stream, '$firstReply'),
  'a first reply that asks for a tool starts the work loop with it, without asking the Core again');
web_test(str_contains($chat, "if (coreui_pftools_project(stu_pdo(), \$uid, \$sessionId) !== '') {")
  && str_contains($tools, '// A normal chat can own source files too. It is not shown in Projects.')
  && str_contains($tools, '$workspace=coreui_chat_workspace_ensure($pdo,$uid,$sessionId);'),
  'a normal chat gets its own hidden workspace and the file tools on its first work turn');
web_test(str_contains($loop, "\$claim=\$journal('claim',\$tool,\$used + 1,null,null);")
  && str_contains($loop, "if (\$projectWorkflow && \$journal !== null && \$tool['tool'] !== 'browse') {"),
  'every project step is claimed in the journal before it runs');
web_test(str_contains($stream, "coreui_task_journal_reconcile_store(\$pdo,(int)\$uid,\$sessionId,\$agentRunId);")
  && str_contains($stream, "\$takeover=coreui_task_journal_resume_claim(\$pdo,(int)\$uid,\$sessionId,\$agentRunId);")
  && str_contains($runs, "'resume_checkpoint'=>(int)\$safe['checkpoint_version'],"),
  'a reconnect after a lost worker resumes from the checkpoint the reload offered');
web_test(str_contains($tools, '$fence = function_exists(\'coreui_task_journal_proc_fence\') ? coreui_task_journal_proc_fence($uid, $sessionId, $tool) : null;')
  && str_contains($tools, "coreui_pprocs_start(\$pdo, \$uid, \$projectId, \$spec['command'], \$spec['port'], \$fence);"),
  'a server start runs under the claim of its own step (0.9.33)');
web_test(str_contains($runsPy, '"docker", "run", "--rm", "--name", container,') && str_contains($runsPy, '"-v", "%s:/work:rw" % workdir,')
  && str_contains($runsPy, '"-w", "/work", "-e", "HOME=/tmp"') && str_contains($runsPy, '"sh", "-c", command,'),
  'the stand-in container runtime knows the run line of tools/ember_project_runs.py');
web_test(str_contains($procsPy, '"docker", "run", "--rm", "-i", "--init", "--name", container,')
  && str_contains($procsPy, 'return ["docker", "exec", "-i", "-u", "65534:65534", container, "python", "-I", "-c", FETCH_SCRIPT,')
  && str_contains($procsPy, 'subprocess.run(["docker", "stop", "-t", str(int(grace)), self.container],'),
  'the stand-in container runtime knows the process, fetch and stop lines of tools/ember_project_procs.py');
web_test(str_contains($workerPy, 'result = subprocess.run(["docker", "rm", "--force", container],')
  && str_contains($workerPy, 'ap.add_argument("--config", default=DEFAULT_CONFIG'),
  'the worker removes containers with rm --force and reads the configuration file it is given');

$dbWanted = getenv('COREUI_SELFTEST_DB') === '1';
if (!$dbWanted) {
  echo "CoreAI website acceptance: stream, work loop, chat workspace, journal claim, checkpoint resume and sandbox worker "
    . "wiring OK (no isolated database here)\n";
  exit(0);
}

// --- Isolated MariaDB ---------------------------------------------------------------------------------------------
require_once $root . '/api/config.php';
require_once $root . '/api/console_agent_runs.php';
require_once $root . '/api/project_files_store.php';
require_once $root . '/api/console_task_goals_store.php';
require_once $root . '/api/console_task_goals.php';
$dbName = (string)(getenv('COREUI_SELFTEST_DB_NAME') ?: '');
$dbUser = (string)(getenv('COREUI_SELFTEST_DB_USER') ?: '');
$dbPass = getenv('COREUI_SELFTEST_DB_PASS');
if ($dbPass === false && getenv('COREUI_SELFTEST_DB_PASS_STDIN') === '1') $dbPass = rtrim((string)fgets(STDIN), "\r\n");
web_test(preg_match('/^[a-zA-Z0-9_]{1,55}_selftest$/D', $dbName) === 1 && strcasecmp($dbName, (string)STU_DB_NAME) !== 0,
  'a dedicated *_selftest database is required; the production database is refused');
web_test($dbUser !== '' && is_string($dbPass) && $dbPass !== '', 'COREUI_SELFTEST_DB_USER and a password are required');
web_test(function_exists('curl_init') && function_exists('proc_open'), 'curl and proc_open are required');
try {
  // The options of stu_pdo() (api/db.php).
  $pdo = new PDO('mysql:host=' . STU_DB_HOST . ';port=' . (int)STU_DB_PORT . ';dbname=' . $dbName . ';charset=utf8mb4', $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_TIMEOUT => 5, PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci']);
} catch (PDOException $e) {
  web_test(false, 'the isolated database is not reachable (' . get_class($e) . ' ' . $e->getCode() . ')');
}
web_test((string)$pdo->query('SELECT DATABASE()')->fetchColumn() === $dbName, 'connected to the isolated database');
web_test(coreui_agent_run_schema_ready($pdo) && coreui_task_journal_schema_ready($pdo) && coreui_pfiles_schema_ready($pdo)
  && coreui_task_goals_schema_ready($pdo), 'the migrations of this release are applied');
$version = (string)$pdo->query('SELECT VERSION()')->fetchColumn();

// The sandbox worker needs Python with PyMySQL next to PHP (CI, a native install with the browser worker).
$python = (string)(getenv('COREUI_SELFTEST_WORKER_PYTHON') ?: 'python3');
exec(escapeshellarg($python) . ' -I -c ' . escapeshellarg('import pymysql') . ' 2>/dev/null', $ignored, $pyStatus);
$sandbox = $pyStatus === 0;

// The stand-in container runtime is started by the worker, so the test folder must allow running programs: the
// first temporary folder that does, as scripts/lib/exec-tmp.sh (a hardened host mounts /tmp noexec).
$old = umask(077);
$dir = '';
foreach (array_unique(array_filter([(string)getenv('TMPDIR'), sys_get_temp_dir(), '/tmp', '/var/tmp', '/dev/shm', $root . '/var/cache'])) as $base) {
  if (!is_dir($base) || !is_writable($base)) continue;
  $try = rtrim($base, '/') . '/coreai-website-' . bin2hex(random_bytes(6));
  if (!@mkdir($try, 0700)) continue;
  file_put_contents($try . '/probe', "#!/bin/sh\nexit 0\n");
  chmod($try . '/probe', 0700);
  exec(escapeshellarg($try . '/probe') . ' 2>/dev/null', $ignored, $probe);
  @unlink($try . '/probe');
  if ($probe === 0) { $dir = $try; break; }
  @rmdir($try);
}
web_test($dir !== '', 'a temporary folder that allows running programs');
foreach (['/sessions', '/cache', '/py', '/docker', '/bin'] as $sub) web_test(@mkdir($dir . $sub, 0700, true) || is_dir($dir . $sub), 'test folder ' . $sub);
umask($old);
$GLOBALS['WEB_DIAG'] = $dir . '/php-error.log';
$procs = [];
$users = [];
register_shutdown_function(static function () use (&$procs, &$users, $pdo, $dir): void {
  foreach (array_reverse($procs) as $p) {
    if (!is_resource($p)) continue;
    $st = proc_get_status($p);
    if ($st['running']) { @proc_terminate($p, 15); for ($i = 0; $i < 50 && proc_get_status($p)['running']; $i++) usleep(100000); }
    if (proc_get_status($p)['running']) @proc_terminate($p, 9);
    @proc_close($p);
  }
  try {
    if ($users !== []) $pdo->exec('DELETE FROM stu_users WHERE id IN (' . implode(',', array_map('intval', $users)) . ')');
  } catch (Throwable $ignored) {
    // The preflight drops the whole *_selftest database afterwards.
  }
  exec('rm -rf ' . escapeshellarg($dir));
});

$freePort = static function (): int {
  $s = stream_socket_server('tcp://127.0.0.1:0');
  $name = (string)stream_socket_get_name($s, false);
  fclose($s);
  return (int)substr($name, (int)strrpos($name, ':') + 1);
};
$corePort = $freePort();
// The private configuration of the test's servers and worker: a file in the test's own folder (0600), never argv or env.
$conf = "<?php\n";
foreach (['STU_DB_HOST' => (string)STU_DB_HOST, 'STU_DB_NAME' => $dbName, 'STU_DB_USER' => $dbUser, 'STU_DB_PASS' => $dbPass] as $k => $v) {
  $conf .= 'define(' . var_export($k, true) . ', ' . var_export($v, true) . ");\n";
}
$conf .= "define('STU_DB_PORT', " . (int)STU_DB_PORT . ");\n";
file_put_contents($dir . '/db.php', $conf);
file_put_contents($dir . '/worker-config.php', $conf . "define('STU_EMBER_PY_WORKDIR', " . var_export($dir . '/py', true) . ");\n"
  . "define('STU_EMBER_ENV_ENABLED', false);\ndefine('STU_EMBER_PROJECT_RUN_TIMEOUT', '60');\n");
chmod($dir . '/db.php', 0600);
chmod($dir . '/worker-config.php', 0600);

// --- Stand-in Core ------------------------------------------------------------------------------------------------
// A work call (the turn's streamed reply, or a call with the task protocol) gets the next reply of script.json and is
// counted; any other call gets a short text. "@@HOLD@@" holds the call until the test writes "release" (then the
// rest of the reply comes) or its client is gone; while it holds, a space goes out every 200 ms, so a closed
// connection is noticed, as Ollama notices it.
file_put_contents($dir . '/core.php', <<<'PHP'
<?php
$dir = __DIR__;
$uri = (string)$_SERVER['REQUEST_URI'];
$json = static function (array $data): void { header('Content-Type: application/json'); echo json_encode($data); };
if (str_starts_with($uri, '/api/show')) { $json(['capabilities' => ['completion', 'tools'], 'model_info' => ['general.context_length' => 32768]]); return; }
if (str_starts_with($uri, '/api/tags')) { $json(['models' => [['name' => 'ember-coreui:latest', 'model' => 'ember-coreui:latest']]]); return; }
if (str_starts_with($uri, '/api/ps')) { $json(['models' => []]); return; }
if (str_starts_with($uri, '/api/version')) { $json(['version' => '0.12.0']); return; }
if (!str_starts_with($uri, '/api/chat')) { http_response_code(404); return; }
$body = json_decode((string)file_get_contents('php://input'), true) ?: [];
$messages = (array)($body['messages'] ?? []);
if ($messages === []) { $json(['done' => true, 'done_reason' => 'load']); return; }
$prompt = implode("\n", array_map(static fn($m): string => (string)($m['content'] ?? ''), $messages));
$stream = !empty($body['stream']);
$work = $stream || str_contains($prompt, 'AUFTRAGSSTEUERUNG');
$fp = fopen($dir . '/core.lock', 'c');
flock($fp, LOCK_EX);
$script = json_decode((string)@file_get_contents($dir . '/script.json'), true) ?: [];
$reply = 'Gern.';
if ($work) {
  $reply = array_shift($script) ?? '@@EMPTY@@';
  file_put_contents($dir . '/script.json', json_encode($script));
}
$n = count(@file($dir . '/calls.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) + 1;
file_put_contents($dir . '/calls.jsonl', json_encode(['n' => $n, 'work' => $work, 'stream' => $stream,
  'checkpoint' => str_contains($prompt, '[COREAI_SERVER_CHECKPOINT]'), 'prompt_sha' => hash('sha256', $prompt),
  'run_record' => str_contains($prompt, 'prun bestaetigt, Exitcode 0 aus dem Sandbox-Lauf (nicht erneut ausfuehren)'),
  'proc_record' => str_contains($prompt, 'HTTP nicht geprueft (aus dem Prozessprotokoll; nicht erneut starten, mit [SERVER_ABRUF: /] pruefen)'),
  'tail' => substr($prompt, -600), 'reply' => substr($reply, 0, 80)]) . "\n", FILE_APPEND);
flock($fp, LOCK_UN);
if ($reply === '@@EMPTY@@') { http_response_code(500); $json(['error' => 'the test script has no reply left']); return; }
if (str_starts_with($reply, '@@HOLD@@')) {
  $reply = substr($reply, 8);
  ignore_user_abort(true);
  header('Content-Type: ' . ($stream ? 'application/x-ndjson' : 'application/json'));
  file_put_contents($dir . '/held', (string)$n);
  for ($i = 0; $i < 600; $i++) {
    if (is_file($dir . '/release')) { @unlink($dir . '/release'); break; }
    echo $stream ? "\n" : ' ';
    @ob_flush(); flush();
    if (connection_aborted()) { file_put_contents($dir . '/gone', (string)$n); return; }
    usleep(200000);
  }
}
if (!$stream) { $json(['message' => ['role' => 'assistant', 'content' => $reply], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 120, 'eval_count' => 40]); return; }
if (!headers_sent()) header('Content-Type: application/x-ndjson');
foreach (str_split($reply, 160) as $piece) { echo json_encode(['message' => ['role' => 'assistant', 'content' => $piece], 'done' => false]) . "\n"; @ob_flush(); flush(); }
echo json_encode(['message' => ['role' => 'assistant', 'content' => ''], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 120, 'eval_count' => 40]) . "\n";
PHP);

// --- App router ---------------------------------------------------------------------------------------------------
// The test's database, Core, lock namespace and cache are defined first; the host's api/config.local.php defines them
// again (muted warnings) without effect. /signin signs the test account in; the real endpoints do the rest.
file_put_contents($dir . '/app.php', <<<'PHP'
<?php
$root = (string)getenv('COREAI_ROOT');
require __DIR__ . '/db.php';
define('STU_EMBER_OLLAMA_URL', (string)getenv('WEB_CORE_URL'));
define('STU_EMBER_MODEL', 'ember-coreui:latest');
define('STU_EMBER_LOCK_NAMESPACE', (string)getenv('WEB_LOCK_NS'));
define('STU_EMBER_CACHE_DIR', __DIR__ . '/cache');
define('STU_EMBER_ENV_ENABLED', 'false');
define('STU_EMBER_PY_ENABLED', true);
set_error_handler(static fn(int $no, string $msg): bool => $no === E_WARNING && str_contains($msg, 'already defined'));
require_once $root . '/api/helpers.php';
restore_error_handler();
$path = (string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/signin') {
  stu_start_session();
  $_SESSION['stu_uid'] = (int)($_GET['uid'] ?? 0);
  header('Content-Type: application/json');
  echo json_encode(['ok' => stu_get_user_id() === (int)($_GET['uid'] ?? 0), 'csrf' => stu_csrf_token()]);
  return;
}
if (preg_match('~^/api/(chat|console_stream|console_messages|console_actions)\.php$~D', $path) === 1) {
  chdir($root . '/api');
  require $root . $path;
  return;
}
http_response_code(404);
PHP);

// --- Stand-in container runtime -----------------------------------------------------------------------------------
// Only the docker lines of tools/ember_project_runs.py and tools/ember_project_procs.py (checked above): run with /work
// bound to the staged folder, exec of the fetch script, stop, rm --force and ps. Never a sandbox.
file_put_contents($dir . '/bin/docker', <<<'PY'
#!/usr/bin/env python3
import os, signal, subprocess, sys, time
STATE = os.environ["COREAI_STANDIN_DOCKER_STATE"]
VALUE = {"--name", "--network", "--memory", "--memory-swap", "--cpus", "--pids-limit", "--cap-drop", "--security-opt",
         "--tmpfs", "--user", "-v", "-w", "-e", "-u", "-t", "--filter", "--format", "-f"}
def pid_of(name):
    try:
        with open(os.path.join(STATE, name + ".pid")) as fh:
            return int(fh.read().strip())
    except (OSError, ValueError):
        return None
def alive(pid):
    try:
        os.kill(pid, 0)
        return True
    except (OSError, TypeError):
        return False
def missing(name):
    sys.stderr.write("Error response from daemon: No such container: %s\n" % name)
    return 1
def end(name, grace):
    pid = pid_of(name)
    if not alive(pid):
        return missing(name)
    for sig, wait in ((signal.SIGTERM, grace), (signal.SIGKILL, 5)):
        try:
            os.killpg(pid, sig)
        except OSError:
            pass
        deadline = time.monotonic() + wait
        while alive(pid) and time.monotonic() < deadline:
            time.sleep(0.05)
        if not alive(pid):
            break
    print(name)
    return 0
def run(args):
    opts, env, i = {}, {"PATH": os.environ.get("PATH", "/usr/bin:/bin")}, 0
    while i < len(args) and args[i].startswith("-"):
        if args[i] in VALUE:
            if args[i] == "-e":
                key, _, value = args[i + 1].partition("=")
                env[key] = value
            else:
                opts.setdefault(args[i], []).append(args[i + 1])
            i += 2
        else:
            opts.setdefault(args[i], []).append("")
            i += 1
    command = args[i + 1:]
    work = [b.split(":")[0] for b in opts.get("-v", []) if b.split(":")[1:2] == ["/work"]]
    if len(work) != 1 or opts.get("-w") != ["/work"] or not command or "--rm" not in opts:
        sys.stderr.write("stand-in docker: unexpected run line\n")
        return 125
    name = opts["--name"][0]
    proc = subprocess.Popen(command, cwd=work[0], env=env, start_new_session=True,
                            stdin=None if "-i" in opts else subprocess.DEVNULL)
    with open(os.path.join(STATE, name + ".pid"), "w") as fh:
        fh.write(str(proc.pid))
    def forward(sig, _frame):
        try:
            os.killpg(proc.pid, sig)
        except OSError:
            pass
    signal.signal(signal.SIGTERM, forward)
    signal.signal(signal.SIGINT, forward)
    code = proc.wait()
    try:
        os.unlink(os.path.join(STATE, name + ".pid"))
    except OSError:
        pass
    return code if code >= 0 else 128 - code
def main(argv):
    cmd, args = (argv[0], argv[1:]) if argv else ("", [])
    if cmd == "run":
        return run(args)
    if cmd == "exec":
        i = 0
        while args[i].startswith("-"):
            i += 2 if args[i] in VALUE else 1
        name, line = args[i], args[i + 1:]
        if not alive(pid_of(name)):
            return missing(name)
        return subprocess.call([sys.executable] + line[1:] if line[:1] == ["python"] else line)
    if cmd == "stop":
        return end(args[-1], float(args[args.index("-t") + 1]) if "-t" in args else 10.0)
    if cmd == "rm":
        return end(args[-1], 0) if pid_of(args[-1]) is not None else missing(args[-1])
    if cmd == "ps":
        for entry in sorted(os.listdir(STATE)):
            if entry.endswith(".pid") and alive(pid_of(entry[:-4])):
                print(entry[:-4])
        return 0
    sys.stderr.write("stand-in docker: unsupported command\n")
    return 125
sys.exit(main(sys.argv[1:]))
PY);
chmod($dir . '/bin/docker', 0700);

$serverEnv = array_merge(getenv(), ['COREAI_ROOT' => $root, 'WEB_CORE_URL' => "http://127.0.0.1:{$corePort}/api/chat",
  'WEB_LOCK_NS' => 'coreai_web_' . bin2hex(random_bytes(6))]);
unset($serverEnv['COREUI_SELFTEST_DB_PASS']);
$serve = static function (int $port, string $router) use (&$procs, $dir, $serverEnv) {
  $p = proc_open([PHP_BINARY, '-d', 'output_buffering=0', '-d', 'display_errors=0', '-d', 'log_errors=1',
    '-d', 'error_log=' . $dir . '/php-error.log', '-d', 'session.save_path=' . $dir . '/sessions', '-d', 'max_execution_time=0',
    '-S', "127.0.0.1:{$port}", $router], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir . '/server.log', 'a'],
    2 => ['file', $dir . '/server.log', 'a']], $pipes, $dir, $serverEnv);
  web_test(is_resource($p), 'a test server starts');
  $procs[] = $p;
  for ($i = 0; $i < 100; $i++) {
    $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($c) { fclose($c); return $p; }
    usleep(100000);
  }
  web_test(false, 'the test server on port ' . $port . ' answers');
};
$serve($corePort, $dir . '/core.php');
$streamPort = $freePort();
$streamServer = $serve($streamPort, $dir . '/app.php');
// A second app server for the requests made while a stream is open (PHP's own server answers one at a time).
$sidePort = $freePort();
$serve($sidePort, $dir . '/app.php');
$worker = null;
if ($sandbox) {
  // Started as the worker service starts it (its modules come from tools/, so no -I here).
  $worker = proc_open([$python, $root . '/tools/ember_py_worker.py', '--config', $dir . '/worker-config.php', '--poll', '0.3'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir . '/worker.log', 'a'], 2 => ['file', $dir . '/worker.log', 'a']], $pipes, $dir,
    array_merge($serverEnv, ['PATH' => $dir . '/bin:' . (getenv('PATH') ?: '/usr/bin:/bin'), 'COREAI_STANDIN_DOCKER_STATE' => $dir . '/docker',
      'PYTHONDONTWRITEBYTECODE' => '1']));
  web_test(is_resource($worker), 'the sandbox worker starts');
  $procs[] = $worker;
  $started = false;
  for ($i = 0; $i < 150 && !$started && proc_get_status($worker)['running']; $i++) {
    $started = str_contains((string)@file_get_contents($dir . '/worker.log'), '[worker] startet.');
    if (!$started) usleep(100000);
  }
  web_test($started, 'the sandbox worker connects to the isolated database: '
    . implode(' | ', array_slice(file($dir . '/worker.log', FILE_IGNORE_NEW_LINES) ?: [], -3)));
}

// --- Client -------------------------------------------------------------------------------------------------------
$cookies = $dir . '/cookies.txt';
$csrf = '';
$http = static function (int $port, string $method, string $path, ?array $body = null) use ($cookies, &$csrf): array {
  $ch = curl_init("http://127.0.0.1:{$port}{$path}");
  curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $cookies, CURLOPT_COOKIEFILE => $cookies, CURLOPT_TIMEOUT => 300, CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CoreUI-CSRF: ' . $csrf]]);
  if ($method === 'POST') { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  $out = (string)curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  return [$code, $out];
};
$events = static function (string $raw): array {
  $list = [];
  foreach (preg_split("~\n\n~", trim($raw)) ?: [] as $block) {
    if (preg_match('~^event: (\w+)\ndata: (.*)$~s', trim($block), $m) === 1) $list[] = [$m[1], json_decode($m[2], true)];
  }
  return $list;
};
$named = static fn(array $list, string $name): array => array_values(array_map(static fn(array $e) => $e[1],
  array_filter($list, static fn(array $e): bool => $e[0] === $name)));
$workTitles = static function (array $list) use ($named): array {
  return array_map(static fn($w): string => (string)($w['event']['title'] ?? $w['title'] ?? ''), $named($list, 'work'));
};
$calls = static function () use ($dir): array {
  return array_map(static fn(string $l): array => json_decode($l, true),
    file($dir . '/calls.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
};
$script = static function (array $replies) use ($dir): void {
  file_put_contents($dir . '/script.json', json_encode(array_values($replies)));
  foreach (['held', 'gone', 'release', 'calls.jsonl'] as $f) @unlink($dir . '/' . $f);
};
$scriptLeft = static fn(): array => json_decode((string)@file_get_contents($dir . '/script.json'), true) ?: [];
$waitFor = static function (callable $ok, float $seconds): bool {
  $until = microtime(true) + $seconds;
  while (microtime(true) < $until) { if ($ok()) return true; usleep(50000); }
  return (bool)$ok();
};
$streamUrl = static fn(int $port, string $cid, string $sid, int $after): string =>
  "http://127.0.0.1:{$port}/api/console_stream.php?character_id=" . rawurlencode($cid) . '&session_id=' . rawurlencode($sid)
  . '&client_tz=Europe%2FBerlin&after_id=' . $after;
$openStream = static function (string $url, string $out) use (&$procs, $cookies, $dir) {
  $p = proc_open([PHP_BINARY, __FILE__, '--stream', $url, $cookies, $out], [0 => ['file', '/dev/null', 'r'],
    1 => ['file', $dir . '/client.log', 'a'], 2 => ['file', $dir . '/client.log', 'a']], $pipes, $dir);
  web_test(is_resource($p), 'the stream client starts');
  $procs[] = $p;
  return $p;
};
$ended = static fn($p): bool => !proc_get_status($p)['running'];

// The account and its character, as a person who signed up and opened the chat.
$uid = random_int(1500000000, 1900000000);
$users[] = $uid;
$cid = 'web' . bin2hex(random_bytes(6));
$pdo->prepare('INSERT INTO stu_users (id, username, is_guest, permission_level, created_at) VALUES (?, ?, 0, 0, NOW())')
  ->execute([$uid, 'website-' . bin2hex(random_bytes(4)) . '@coreui.invalid']);
$pdo->prepare('INSERT INTO stu_characters (id, user_id, name, name_norm) VALUES (?, ?, ?, ?)')->execute([$cid, $uid, 'Rick', $cid]);
$pdo->prepare('INSERT INTO stu_coreui_profiles (user_id, display_name) VALUES (?, ?)')->execute([$uid, 'Rick']);
[$code, $raw] = $http($sidePort, 'GET', '/signin?uid=' . $uid);
$signin = json_decode($raw, true) ?: [];
web_test($code === 200 && ($signin['ok'] ?? false) === true && (string)($signin['csrf'] ?? '') !== '', 'the test account signs in: ' . $raw);
$csrf = (string)$signin['csrf'];
$chatOf = static function (string $title, ?string $projectId = null) use ($pdo, $uid): string {
  $sid = 'cs_' . bin2hex(random_bytes(12));
  $pdo->prepare('INSERT INTO stu_console_sessions (id, user_id, project_id, title, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())')
    ->execute([$sid, $uid, $projectId, $title]);
  return $sid;
};
$send = static function (string $sid, string $message) use ($http, $sidePort, $cid): int {
  [$code, $raw] = $http($sidePort, 'POST', '/api/chat.php', ['action' => 'send', 'channel' => 'console', 'session_id' => $sid,
    'character_id' => $cid, 'message' => $message, 'client_tz' => 'Europe/Berlin', 'ember_client_async' => true]);
  $sent = json_decode($raw, true) ?: [];
  web_test($code === 200 && ($sent['ok'] ?? false) === true && ($sent['ember_pending'] ?? false) === true && (int)($sent['id'] ?? 0) > 0,
    'the turn is saved and waits for its stream: ' . substr($raw, 0, 300));
  return (int)$sent['id'];
};
$runOf = static function (string $sid) use ($pdo, $uid): array {
  $st = $pdo->prepare('SELECT r.run_id, r.status, r.error_code, r.response_message_id, j.status AS journal, j.last_step, j.last_verified_step, '
    . 'j.checkpoint_version FROM stu_console_agent_runs r LEFT JOIN stu_console_task_journal j ON j.run_id=r.run_id '
    . 'WHERE r.user_id=? AND r.session_id=? ORDER BY r.created_at');
  $st->execute([$uid, $sid]);
  return $st->fetchAll() ?: [];
};
$stepsOf = static function (string $run) use ($pdo, $uid): array {
  $st = $pdo->prepare('SELECT step_no, tool_name, input_sha256, state, proof_kind FROM stu_console_task_actions WHERE run_id=? AND user_id=? ORDER BY step_no');
  $st->execute([$run, $uid]);
  return $st->fetchAll() ?: [];
};
$filesOf = static function (string $projectId) use ($pdo, $uid): array {
  $st = $pdo->prepare('SELECT path, revision, sha256, content FROM stu_console_project_files WHERE user_id=? AND project_id=? ORDER BY path');
  $st->execute([$uid, $projectId]);
  $out = [];
  foreach ($st->fetchAll() ?: [] as $row) $out[(string)$row['path']] = $row;
  return $out;
};
$answersOf = static function (string $sid) use ($pdo, $uid): array {
  $st = $pdo->prepare("SELECT id, reply_to_id, message FROM stu_chat_messages WHERE user_id=? AND session_id=? AND character_id=? "
    . "AND deleted_at IS NULL ORDER BY id");
  $st->execute([$uid, $sid, (string)STU_EMBER_CHARACTER_ID]);
  return $st->fetchAll() ?: [];
};
$history = static function (string $sid) use ($http, $sidePort, $cid): array {
  [$code, $raw] = $http($sidePort, 'GET', '/api/console_messages.php?session_id=' . rawurlencode($sid) . '&character_id=' . rawurlencode($cid));
  $data = json_decode($raw, true);
  web_test($code === 200 && is_array($data) && ($data['ok'] ?? false) === true, 'the chat history loads: ' . substr($raw, 0, 300));
  return $data;
};
$write = static fn(string $path, string $body): string => "[DATEI_NEU: {$path}]\n{$body}\n[/DATEI_NEU]";
$goals = static fn(array $goals): string => '[AUFTRAGSZIELE]' . json_encode(['version' => 1, 'goals' => $goals], JSON_UNESCAPED_SLASHES) . '[/AUFTRAGSZIELE]';
$done = static fn(string $text): string => "[COREUI_TASK_DONE]\n{$text}\n[/COREUI_TASK_DONE]";
$page = "<!doctype html>\n<html lang=\"de\"><head><meta charset=\"utf-8\"><title>Sternwarte</title>"
  . "<link rel=\"stylesheet\" href=\"style.css\"></head>\n<body><h1>Sternwarte</h1><p id=\"zeit\"></p>"
  . "<script src=\"app.js\"></script></body></html>";
$style = "body { font-family: sans-serif; margin: 2rem; }\nh1 { color: #234; }";
$appJs = "document.getElementById('zeit').textContent = new Date().toLocaleDateString('de-DE');";
$summary = [];

// --- 1. A normal chat builds, reads, checks and previews a website in one turn ------------------------------------
// Without the sandbox worker the same turn without its check and preview: goals, the three files and their readback.
{
  $a = $chatOf('Sternwarte');
  $devPort = $freePort();
  $check = 'grep -q style.css index.html && grep -q app.js index.html && test -s app.js';
  $goalList = [['id' => 'seite', 'kind' => 'file', 'path' => 'index.html'], ['id' => 'stil', 'kind' => 'file', 'path' => 'style.css'],
    ['id' => 'skript', 'kind' => 'file', 'path' => 'app.js'],
    ['id' => 'seite_gelesen', 'kind' => 'readback', 'path' => 'index.html', 'depends_on' => ['seite']],
    ['id' => 'stil_gelesen', 'kind' => 'readback', 'path' => 'style.css', 'depends_on' => ['stil']],
    ['id' => 'skript_gelesen', 'kind' => 'readback', 'path' => 'app.js', 'depends_on' => ['skript']]];
  if ($sandbox) {
    $goalList[] = ['id' => 'test', 'kind' => 'check', 'input' => $check, 'depends_on' => ['seite_gelesen', 'stil_gelesen', 'skript_gelesen']];
    $goalList[] = ['id' => 'vorschau', 'kind' => 'http', 'input' => '/', 'depends_on' => ['test']];
  }
  $steps = array_merge([$goals($goalList), $write('index.html', $page), $write('style.css', $style), $write('app.js', $appJs),
    '[DATEI: index.html]', '[DATEI: style.css]', '[DATEI: app.js]'],
    $sandbox ? ["[AUSFUEHREN: {$check}]", "[SERVER_STARTEN: {$devPort} python3 -m http.server {$devPort}]", '[SERVER_ABRUF: /]'] : [],
    [$done('Die Seite Sternwarte mit index.html, style.css und app.js ist gespeichert, gelesen'
      . ($sandbox ? ', geprueft und in der Vorschau erreichbar.' : ' und bereit.'))]);
  $script($steps);
  $turn = $send($a, 'Baue mir bitte eine kleine Website "Sternwarte" mit Startseite, Stylesheet und Skript, pruefe sie und zeig sie mir.');
  [$code, $raw] = $http($streamPort, 'GET', substr($streamUrl($streamPort, $cid, $a, $turn), strlen("http://127.0.0.1:{$streamPort}")));
  $list = $events($raw);
  $doneEvents = $named($list, 'done');
  $titles = $workTitles($list);
  web_test($code === 200 && count($doneEvents) === 1 && $named($list, 'error') === [] && $named($list, 'cancelled') === [],
    'normal chat: one stream ends with one answer and no error: ' . substr($raw, -600));
  $answer = $doneEvents[0];
  web_test(str_contains((string)$answer['text'], 'Sternwarte mit index.html, style.css und app.js ist gespeichert')
    && ($answer['agent_task']['status'] ?? '') === 'completed' && (int)($answer['agent_task']['last_verified_step'] ?? 0) === count($steps) - 1,
    'normal chat: the answer is the report and the task ends completed with every step verified: ' . json_encode($answer['agent_task'] ?? null));
  web_test($scriptLeft() === [] && count(array_filter($calls(), static fn(array $c): bool => $c['work'])) === count($steps),
    'normal chat: every scripted step was asked for once, no repair and no "Continue" call');
  foreach (array_merge(['Projektdatei angelegt', 'Projektdatei gelesen', 'Arbeitsabschluss auf gepruefte Werkzeugschritte gestuetzt'],
      $sandbox ? ['Projekt ausgefuehrt, Exitcode 0', 'Server verifiziert, Port ' . $devPort, 'Server abgerufen, HTTP 200'] : []) as $title) {
    web_test(in_array($title, $titles, true), 'normal chat: the work timeline shows "' . $title . '": ' . json_encode($titles, JSON_UNESCAPED_UNICODE));
  }
  $runA = $runOf($a);
  web_test(count($runA) === 1 && $runA[0]['status'] === 'completed' && $runA[0]['error_code'] === null && $runA[0]['journal'] === 'completed'
    && (int)$runA[0]['response_message_id'] === (int)$answer['id'], 'normal chat: one run, completed, bound to its answer: ' . json_encode($runA));
  $stepsA = $stepsOf((string)$runA[0]['run_id']);
  web_test(array_column($stepsA, 'tool_name') === array_merge(['task_goals', 'pfile_write', 'pfile_write', 'pfile_write', 'pfile_read',
      'pfile_read', 'pfile_read'], $sandbox ? ['prun', 'pserver_start', 'pserver_fetch'] : [])
    && array_unique(array_column($stepsA, 'state')) === ['verified'],
    'normal chat: the journal holds each step once, in order, every one verified: ' . json_encode($stepsA));
  $progress = coreui_task_goals_progress($pdo, $uid, $a, (string)$runA[0]['run_id']);
  web_test(is_array($progress) && $progress['present'] === true && $progress['complete'] === true
    && count(array_filter($progress['goals'], static fn(array $g): bool => $g['status'] === 'verified')) === count($progress['goals']),
    'normal chat: every goal is verified by a server receipt: ' . json_encode($progress));
  $workspace = coreui_chat_workspace_id($pdo, $uid, $a);
  $filesA = $filesOf($workspace);
  web_test($workspace !== '' && array_keys($filesA) === ['app.js', 'index.html', 'style.css']
    // The file tool ends a text file with a line break (coreui_pftools_file_body).
    && $filesA['index.html']['content'] === $page . "\n" && $filesA['style.css']['content'] === $style . "\n"
    && $filesA['app.js']['content'] === $appJs . "\n"
    && array_unique(array_map('intval', array_column($filesA, 'revision'))) === [1],
    'normal chat: the chat\'s own workspace holds the three files as written, one revision each');
  $hidden = $pdo->prepare('SELECT workspace_session_id FROM stu_console_projects WHERE id=? AND user_id=?');
  $hidden->execute([$workspace, $uid]);
  web_test((string)$hidden->fetchColumn() === $a, 'normal chat: the workspace belongs to the chat, it is no project of the Projects list');
  $runRow = $pdo->prepare('SELECT status, exit_code FROM stu_console_project_runs WHERE user_id=? AND project_id=?');
  $runRow->execute([$uid, $workspace]);
  web_test($runRow->fetchAll() === ($sandbox ? [['status' => 'done', 'exit_code' => 0]] : []),
    'normal chat: the check ran once in the sandbox worker, exit code 0 (none without it)');
  $answersA = $answersOf($a);
  web_test(count($answersA) === 1 && (int)$answersA[0]['id'] === (int)$answer['id'] && (int)$answersA[0]['reply_to_id'] === $turn,
    'normal chat: the turn has exactly one answer of Mara');
  $view = $history($a);
  web_test(($view['active_run'] ?? null) === null, 'normal chat: after a reload no run is active and nothing is offered again');
  $summary[] = $sandbox ? 'normal chat (goals, 3 files, readback, check, server preview, report in one turn)'
    : 'normal chat (goals, 3 files, readback, report in one turn)';
}

// --- 2. A project chat adds a page; the person's files and another project stay as they are ----------------------
$projectOf = static function (string $name) use ($pdo, $uid): string {
  $id = bin2hex(random_bytes(16));
  $pdo->prepare("INSERT INTO stu_console_projects (id, user_id, name, context_mode) VALUES (?, ?, ?, 'open')")->execute([$id, $uid, $name]);
  return $id;
};
$club = $projectOf('Vereinsseite');
$other = $projectOf('Fotoalbum');
$start = "<!doctype html>\n<html lang=\"de\"><head><meta charset=\"utf-8\"><title>Verein</title><link rel=\"stylesheet\" href=\"style.css\"></head>\n"
  . "<body>\n<nav><a href=\"index.html\">Start</a></nav>\n<h1>Unser Verein</h1>\n</body></html>\n";
foreach (['index.html' => $start, 'style.css' => "nav { display: flex; gap: 1rem; }\n", 'README.md' => "# Vereinsseite\nVon Rick gepflegt.\n"] as $path => $text) {
  coreui_pfiles_write($pdo, $uid, $club, $path, $text, 'create');
}
coreui_pfiles_write($pdo, $uid, $other, 'index.html', "<!doctype html><title>Fotoalbum</title>\n", 'create');
$clubBefore = $filesOf($club);
$otherBefore = $filesOf($other);
$b = $chatOf('Kontaktseite', $club);
$contact = "<!doctype html>\n<html lang=\"de\"><head><meta charset=\"utf-8\"><title>Kontakt</title><link rel=\"stylesheet\" href=\"style.css\"></head>\n"
  . "<body><h1>Kontakt</h1><p>Schreib uns im Vereinsheim.</p></body></html>";
$steps = [
  $goals([['id' => 'kontakt', 'kind' => 'file', 'path' => 'kontakt.html'],
    ['id' => 'start_gelesen', 'kind' => 'readback', 'path' => 'index.html', 'depends_on' => ['kontakt']]]),
  $write('kontakt.html', $contact),
  "[DATEI_AENDERN: index.html]\n<<<<<<< SUCHEN\n<nav><a href=\"index.html\">Start</a></nav>\n=======\n"
    . "<nav><a href=\"index.html\">Start</a> <a href=\"kontakt.html\">Kontakt</a></nav>\n>>>>>>> ERSETZEN\n[/DATEI_AENDERN]",
  '[DATEI: index.html]',
  $done('Die Kontaktseite kontakt.html ist angelegt und auf der Startseite verlinkt; die uebrigen Dateien sind unveraendert.'),
];
$script($steps);
$turn = $send($b, 'Fuege unserer Vereinsseite bitte eine Kontaktseite hinzu und verlinke sie auf der Startseite.');
[$code, $raw] = $http($streamPort, 'GET', substr($streamUrl($streamPort, $cid, $b, $turn), strlen("http://127.0.0.1:{$streamPort}")));
$list = $events($raw);
$doneEvents = $named($list, 'done');
web_test($code === 200 && count($doneEvents) === 1 && $named($list, 'error') === []
  && ($doneEvents[0]['agent_task']['status'] ?? '') === 'completed'
  && str_contains((string)$doneEvents[0]['text'], 'kontakt.html ist angelegt und auf der Startseite verlinkt'),
  'project chat: one stream ends with the report and the task completed: ' . substr($raw, -600));
web_test($scriptLeft() === [] && count(array_filter($calls(), static fn(array $c): bool => $c['work'])) === count($steps),
  'project chat: every scripted step was asked for once');
$runB = $runOf($b);
web_test(count($runB) === 1 && $runB[0]['status'] === 'completed' && $runB[0]['journal'] === 'completed'
  && array_column($stepsOf((string)$runB[0]['run_id']), 'tool_name') === ['task_goals', 'pfile_write', 'pfile_edit', 'pfile_read'],
  'project chat: one completed run with goals, new page, change and readback: ' . json_encode($runB));
$progress = coreui_task_goals_progress($pdo, $uid, $b, (string)$runB[0]['run_id']);
web_test(is_array($progress) && $progress['complete'] === true, 'project chat: both goals are verified: ' . json_encode($progress));
$clubAfter = $filesOf($club);
web_test(array_keys($clubAfter) === ['README.md', 'index.html', 'kontakt.html', 'style.css'],
  'project chat: the page is added to the project, nothing else appears or goes: ' . implode(', ', array_keys($clubAfter)));
foreach (['README.md', 'style.css'] as $path) {
  web_test($clubAfter[$path]['sha256'] === $clubBefore[$path]['sha256'] && (int)$clubAfter[$path]['revision'] === 1,
    'project chat: the person\'s ' . $path . ' stays exactly as it was');
}
web_test((int)$clubAfter['index.html']['revision'] === 2
  && $clubAfter['index.html']['content'] === str_replace('<nav><a href="index.html">Start</a></nav>',
    '<nav><a href="index.html">Start</a> <a href="kontakt.html">Kontakt</a></nav>', $start)
  && (int)$clubAfter['kontakt.html']['revision'] === 1 && $clubAfter['kontakt.html']['content'] === $contact . "\n",
  'project chat: only the link line of the start page changed (revision 2), the new page has one revision');
$firstState = coreui_pfiles_revision($pdo, $uid, $club, 'index.html', 1);
web_test(($firstState['content'] ?? null) === $start, 'project chat: the start page as the person left it stays restorable as revision 1');
web_test($filesOf($other) === $otherBefore, 'project chat: the other project is untouched');
web_test(coreui_chat_workspace_id($pdo, $uid, $b) === '', 'project chat: the chat works in its project, no hidden workspace of its own');
web_test(count($answersOf($b)) === 1, 'project chat: the turn has exactly one answer of Mara');
$summary[] = 'project chat (new page and a one-line change; the person\'s files and another project unchanged)';

// --- 3. Cancel while Mara waits for the Core: ends at once, the saved files stay, no step follows ------------------
$c = $chatOf('Abbruch');
$script([$write('index.html', $page), $write('style.css', $style), '@@HOLD@@' . $write('app.js', $appJs)]);
$turn = $send($c, 'Baue mir bitte eine Startseite mit Stylesheet und Skript.');
$out = $dir . '/stream-cancel.txt';
$client = $openStream($streamUrl($streamPort, $cid, $c, $turn), $out);
web_test($waitFor(static fn(): bool => is_file($dir . '/held'), 60), 'cancel: Mara waits for the Core after two saved files');
$runC = $runOf($c);
web_test(count($runC) === 1 && $runC[0]['status'] === 'running', 'cancel: the run is running while the Core call is open');
$asked = microtime(true);
[$code, $raw] = $http($sidePort, 'POST', '/api/console_actions.php', ['action' => 'cancel_run', 'session_id' => $c, 'run_id' => (string)$runC[0]['run_id']]);
$cancel = json_decode($raw, true) ?: [];
web_test($code === 200 && ($cancel['ok'] ?? false) === true, 'cancel: the cancel request is accepted: ' . $raw);
web_test($waitFor(static fn(): bool => $ended($client), 20), 'cancel: the stream ends within seconds of the cancel');
$took = microtime(true) - $asked;
$list = $events((string)file_get_contents($out));
web_test($named($list, 'cancelled') !== [] && $named($list, 'done') === [], 'cancel: the stream reports the cancel and no answer: '
  . substr((string)file_get_contents($out), -500));
web_test($waitFor(static fn(): bool => is_file($dir . '/gone'), 10), 'cancel: the Core sees the waiting call end');
$runC = $runOf($c);
web_test($runC[0]['status'] === 'cancelled' && $runC[0]['journal'] === 'cancelled' && $runC[0]['response_message_id'] === null,
  'cancel: the run and its journal end cancelled: ' . json_encode($runC));
web_test(array_column($stepsOf((string)$runC[0]['run_id']), 'tool_name') === ['pfile_write', 'pfile_write']
  && array_unique(array_column($stepsOf((string)$runC[0]['run_id']), 'state')) === ['verified'],
  'cancel: the two finished steps stay verified, none follows');
$filesC = $filesOf(coreui_chat_workspace_id($pdo, $uid, $c));
web_test(array_keys($filesC) === ['index.html', 'style.css'] && array_unique(array_map('intval', array_column($filesC, 'revision'))) === [1],
  'cancel: the saved files stay, the file the held answer named is never written');
web_test(count(array_filter($calls(), static fn(array $x): bool => $x['work'])) === 3 && count($scriptLeft()) === 0,
  'cancel: no Core call follows the cancelled one');
web_test($answersOf($c) === [], 'cancel: no answer is saved for the cancelled turn');
$view = $history($c);
web_test(($view['active_run'] ?? null) === null, 'cancel: after a reload nothing is active and no resume is offered for a cancelled run');
$summary[] = sprintf('cancel during a Core call (stream ended %.1f s after the cancel, files kept)', $took);

// --- 4. The worker is lost while Mara waits for the Core; the reload offers the checkpoint, the reconnect resumes ---
$d = $chatOf('Neustart');
$killPort = $freePort();
$killServer = $serve($killPort, $dir . '/app.php');
$script([
  $goals([['id' => 'seite', 'kind' => 'file', 'path' => 'index.html'], ['id' => 'stil', 'kind' => 'file', 'path' => 'style.css'],
    ['id' => 'gelesen', 'kind' => 'readback', 'path' => 'index.html', 'depends_on' => ['seite', 'stil']]]),
  $write('index.html', $page), $write('style.css', $style),
  '@@HOLD@@[DATEI: index.html]',
  // After the reconnect: the resumed turn's first reply, then the report.
  '[DATEI: index.html]',
  $done('Startseite und Stylesheet sind gespeichert und die Startseite ist gelesen; nach der Unterbrechung habe ich nur den offenen Schritt nachgeholt.'),
]);
$turn = $send($d, 'Baue mir bitte eine Startseite mit Stylesheet und lies sie zur Kontrolle.');
$client = $openStream($streamUrl($killPort, $cid, $d, $turn), $dir . '/stream-lost.txt');
web_test($waitFor(static fn(): bool => is_file($dir . '/held'), 60), 'lost worker: Mara waits for the Core after the goals and two saved files');
proc_terminate($killServer, 9); // the PHP process that ran the stream dies with its request
web_test($waitFor(static fn(): bool => $ended($client), 20) && $waitFor(static fn(): bool => is_file($dir . '/gone'), 10),
  'lost worker: the stream and the Core call end with the killed server');
$runD = $runOf($d);
web_test(count($runD) === 1 && $runD[0]['status'] === 'running' && (int)$runD[0]['last_verified_step'] === 3 && $answersOf($d) === [],
  'lost worker: the dead worker left its run running with three confirmed steps and no answer: ' . json_encode($runD));
$runId = (string)$runD[0]['run_id'];
$view = $history($d);
web_test(($view['active_run']['id'] ?? '') === $runId && ($view['active_run']['status'] ?? '') === 'running'
  && !isset($view['active_run']['resume_checkpoint']),
  'lost worker: within the reaper\'s 180 seconds the reload shows the run as still working and offers nothing yet');
// The 180 seconds without a sign of life (COREUI_AGENT_RUN_STALE_SECONDS) are moved back in the row instead of waited for.
$pdo->prepare('UPDATE stu_console_agent_runs SET updated_at=DATE_SUB(NOW(3), INTERVAL ? SECOND) WHERE run_id=? AND user_id=?')
  ->execute([COREUI_AGENT_RUN_STALE_SECONDS + 20, $runId, $uid]);
$view = $history($d);
$offer = $view['active_run'] ?? null;
web_test(is_array($offer) && $offer['id'] === $runId && $offer['status'] === 'queued' && (int)$offer['turn_id'] === $turn
  && (int)($offer['resume_checkpoint'] ?? 0) === (int)$runD[0]['checkpoint_version'] && (int)$offer['resume_checkpoint'] > 0,
  'lost worker: the reload offers the verified checkpoint of the lost run: ' . json_encode($offer));
$before = count($calls());
[$code, $raw] = $http($streamPort, 'GET', substr($streamUrl($streamPort, $cid, $d, $turn), strlen("http://127.0.0.1:{$streamPort}")));
$list = $events($raw);
$doneEvents = $named($list, 'done');
web_test($code === 200 && count($doneEvents) === 1 && $named($list, 'error') === []
  && ($doneEvents[0]['agent_task']['status'] ?? '') === 'completed'
  && str_contains((string)$doneEvents[0]['text'], 'nur den offenen Schritt nachgeholt'),
  'lost worker: the reconnect resumes the run and ends it with the report: ' . substr($raw, -600));
$resumed = array_slice($calls(), $before);
web_test(count($resumed) >= 2 && $resumed[0]['work'] && $resumed[0]['checkpoint'] === true && $scriptLeft() === [],
  'lost worker: the resumed turn starts from the server checkpoint and asks only for the open steps');
$stepsD = $stepsOf($runId);
web_test(array_column($stepsD, 'tool_name') === ['task_goals', 'pfile_write', 'pfile_write', 'pfile_read']
  && array_unique(array_column($stepsD, 'state')) === ['verified'],
  'lost worker: the confirmed steps are not run again, the open readback follows them: ' . json_encode($stepsD));
$filesD = $filesOf(coreui_chat_workspace_id($pdo, $uid, $d));
web_test(array_keys($filesD) === ['index.html', 'style.css'] && array_unique(array_map('intval', array_column($filesD, 'revision'))) === [1],
  'lost worker: no file is written twice');
$runD = $runOf($d);
web_test(count($runD) === 1 && $runD[0]['status'] === 'completed' && $runD[0]['journal'] === 'completed'
  && (int)$runD[0]['response_message_id'] === (int)$doneEvents[0]['id'], 'lost worker: the same run ends completed with its answer');
$progress = coreui_task_goals_progress($pdo, $uid, $d, $runId);
web_test(is_array($progress) && $progress['complete'] === true, 'lost worker: the goals of the first attempt are verified after the resume');
web_test(count($answersOf($d)) === 1, 'lost worker: the turn has exactly one answer of Mara');
$view = $history($d);
web_test(($view['active_run'] ?? null) === null, 'lost worker: the checkpoint is offered once; after the answer nothing is offered again');
$before = count($calls());
[$code, $raw] = $http($streamPort, 'GET', substr($streamUrl($streamPort, $cid, $d, $turn), strlen("http://127.0.0.1:{$streamPort}")));
$again = $named($events($raw), 'done');
web_test($code === 200 && count($again) === 1 && (int)$again[0]['id'] === (int)$doneEvents[0]['id'] && count($calls()) === $before,
  'lost worker: another reconnect only sends the saved answer again, without a Core call');
$summary[] = 'lost worker during a Core call (checkpoint offered once after the reload, resumed without repeating a step)';

// --- 5. The worker is lost while the sandbox runs the check; the run's own record settles the step ----------------
if ($sandbox) {
  $e = $chatOf('Pruefung');
  $lostPort = $freePort();
  $lostServer = $serve($lostPort, $dir . '/app.php');
  $check = 'sleep 2 && grep -q style.css index.html';
  $script([
    $goals([['id' => 'seite', 'kind' => 'file', 'path' => 'index.html'], ['id' => 'stil', 'kind' => 'file', 'path' => 'style.css'],
      ['id' => 'test', 'kind' => 'check', 'input' => $check, 'depends_on' => ['seite', 'stil']]]),
    $write('index.html', $page), $write('style.css', $style),
    "[AUSFUEHREN: {$check}]",
    // After the reconnect: the check is already confirmed from the sandbox's record, so the report follows.
    $done('Startseite und Stylesheet sind gespeichert und die Pruefung ist mit Exitcode 0 bestanden.'),
  ]);
  $turn = $send($e, 'Baue mir bitte eine Startseite mit Stylesheet und pruefe, dass sie es einbindet.');
  $client = $openStream($streamUrl($lostPort, $cid, $e, $turn), $dir . '/stream-check.txt');
  $workspace = '';
  $sandboxRun = static function () use ($pdo, $uid, &$workspace): array {
    $q = $pdo->prepare('SELECT id, status, exit_code FROM stu_console_project_runs WHERE user_id=? AND project_id=? ORDER BY id');
    $q->execute([$uid, $workspace]);
    return $q->fetchAll() ?: [];
  };
  web_test($waitFor(static function () use ($pdo, $uid, $e, &$workspace, $sandboxRun): bool {
    $workspace = coreui_chat_workspace_id($pdo, $uid, $e);
    $rows = $workspace !== '' ? $sandboxRun() : [];
    return count($rows) === 1 && $rows[0]['status'] === 'running';
  }, 60), 'lost check: the sandbox runs the check after the two saved files');
  proc_terminate($lostServer, 9);
  web_test($waitFor(static fn(): bool => $ended($client), 20), 'lost check: the stream ends with the killed server');
  web_test($waitFor(static fn(): bool => ($sandboxRun()[0]['status'] ?? '') === 'done', 30) && (int)$sandboxRun()[0]['exit_code'] === 0,
    'lost check: the sandbox finishes the check on its own, exit code 0');
  $runE = $runOf($e);
  $runId = (string)$runE[0]['run_id'];
  $stepsE = $stepsOf($runId);
  web_test($runE[0]['status'] === 'running' && ($stepsE[3]['tool_name'] ?? '') === 'prun' && ($stepsE[3]['state'] ?? '') === 'claimed',
    'lost check: the dead worker left the check claimed, its run still running: ' . json_encode($stepsE));
  $pdo->prepare('UPDATE stu_console_agent_runs SET updated_at=DATE_SUB(NOW(3), INTERVAL ? SECOND) WHERE run_id=? AND user_id=?')
    ->execute([COREUI_AGENT_RUN_STALE_SECONDS + 20, $runId, $uid]);
  $view = $history($e);
  $offer = $view['active_run'] ?? null;
  $stepsE = $stepsOf($runId);
  web_test(is_array($offer) && $offer['id'] === $runId && (int)($offer['resume_checkpoint'] ?? 0) > 0
    && ($stepsE[3]['state'] ?? '') === 'verified' && ($stepsE[3]['proof_kind'] ?? '') === 'process',
    'lost check: the reload settles the check from the sandbox\'s record and offers the checkpoint: ' . json_encode([$offer, $stepsE[3] ?? null]));
  $before = count($calls());
  [$code, $raw] = $http($streamPort, 'GET', substr($streamUrl($streamPort, $cid, $e, $turn), strlen("http://127.0.0.1:{$streamPort}")));
  $list = $events($raw);
  $doneEvents = $named($list, 'done');
  web_test($code === 200 && count($doneEvents) === 1 && ($doneEvents[0]['agent_task']['status'] ?? '') === 'completed'
    && str_contains((string)$doneEvents[0]['text'], 'Pruefung ist mit Exitcode 0 bestanden'),
    'lost check: the reconnect resumes and ends with the report: ' . substr($raw, -600));
  $resumed = array_slice($calls(), $before);
  web_test(count($resumed) >= 1 && $resumed[0]['checkpoint'] === true && $resumed[0]['run_record'] === true && $scriptLeft() === [],
    'lost check: the resumed turn starts from the server checkpoint, which names the check as passed in the sandbox');
  web_test(count($sandboxRun()) === 1, 'lost check: the check ran once; the resume did not run it again');
  web_test(array_column($stepsOf($runId), 'tool_name') === ['task_goals', 'pfile_write', 'pfile_write', 'prun']
    && $runOf($e)[0]['status'] === 'completed', 'lost check: the run completes without a further step');
  $progress = coreui_task_goals_progress($pdo, $uid, $e, $runId);
  web_test(is_array($progress) && $progress['complete'] === true, 'lost check: the check goal is verified by the sandbox\'s own record');
  web_test(count($answersOf($e)) === 1, 'lost check: the turn has exactly one answer of Mara');
  $summary[] = 'lost worker during the sandbox check (settled from the run record, resumed without running it again)';
}

// --- 6. The worker is lost while the development server starts; the process's own record settles the step ---------
if ($sandbox) {
  $f = $chatOf('Vorschau');
  $startPort = $freePort();
  $startServer = $serve($startPort, $dir . '/app.php');
  $previewPort = $freePort();
  $script([
    $goals([['id' => 'seite', 'kind' => 'file', 'path' => 'index.html'],
      ['id' => 'vorschau', 'kind' => 'http', 'input' => '/', 'depends_on' => ['seite']]]),
    $write('index.html', $page),
    "[SERVER_STARTEN: {$previewPort} python3 -m http.server {$previewPort}]",
    // After the reconnect: the server already runs (named by its process record), so only its check follows.
    '[SERVER_ABRUF: /]',
    $done('Die Startseite ist gespeichert und die Vorschau ist erreichbar; nach der Unterbrechung habe ich den laufenden Server nur geprueft.'),
  ]);
  $turn = $send($f, 'Baue mir bitte eine Startseite und zeig sie mir in der Vorschau.');
  $client = $openStream($streamUrl($startPort, $cid, $f, $turn), $dir . '/stream-start.txt');
  $workspace = '';
  $procRows = static function () use ($pdo, $uid, &$workspace): array {
    $q = $pdo->prepare('SELECT id, status, port FROM stu_console_project_procs WHERE user_id=? AND project_id=? ORDER BY id');
    $q->execute([$uid, $workspace]);
    return $q->fetchAll() ?: [];
  };
  web_test($waitFor(static function () use ($pdo, $uid, $f, &$workspace, $procRows): bool {
    $workspace = coreui_chat_workspace_id($pdo, $uid, $f);
    $rows = $workspace !== '' ? $procRows() : [];
    return count($rows) === 1 && $rows[0]['status'] === 'running';
  }, 60), 'lost start: the sandbox runs the development server after the saved page');
  proc_terminate($startServer, 9); // the PHP process dies while it waits for the server's first answer
  web_test($waitFor(static fn(): bool => $ended($client), 20), 'lost start: the stream ends with the killed server');
  $runF = $runOf($f);
  $runId = (string)$runF[0]['run_id'];
  $stepsF = $stepsOf($runId);
  web_test($runF[0]['status'] === 'running' && ($stepsF[2]['tool_name'] ?? '') === 'pserver_start' && ($stepsF[2]['state'] ?? '') === 'claimed'
    && ($stepsF[2]['proof_kind'] ?? '') === 'proc_commit',
    'lost start: the dead worker left the server start claimed with the process store\'s marker: ' . json_encode($stepsF));
  $pdo->prepare('UPDATE stu_console_agent_runs SET updated_at=DATE_SUB(NOW(3), INTERVAL ? SECOND) WHERE run_id=? AND user_id=?')
    ->execute([COREUI_AGENT_RUN_STALE_SECONDS + 20, $runId, $uid]);
  $view = $history($f);
  $offer = $view['active_run'] ?? null;
  $stepsF = $stepsOf($runId);
  web_test(is_array($offer) && $offer['id'] === $runId && (int)($offer['resume_checkpoint'] ?? 0) > 0
    && ($stepsF[2]['state'] ?? '') === 'error' && ($stepsF[2]['proof_kind'] ?? '') === 'http' && $procRows()[0]['status'] === 'running',
    'lost start: the reload settles the start from the process record (running, HTTP not yet checked) and offers the checkpoint: '
    . json_encode([$offer, $stepsF[2] ?? null]));
  $before = count($calls());
  [$code, $raw] = $http($streamPort, 'GET', substr($streamUrl($streamPort, $cid, $f, $turn), strlen("http://127.0.0.1:{$streamPort}")));
  $list = $events($raw);
  $doneEvents = $named($list, 'done');
  web_test($code === 200 && count($doneEvents) === 1 && ($doneEvents[0]['agent_task']['status'] ?? '') === 'completed'
    && str_contains((string)$doneEvents[0]['text'], 'den laufenden Server nur geprueft'),
    'lost start: the reconnect resumes and ends with the report: ' . substr($raw, -600));
  $resumed = array_slice($calls(), $before);
  web_test(count($resumed) >= 2 && $resumed[0]['checkpoint'] === true && $resumed[0]['proc_record'] === true && $scriptLeft() === [],
    'lost start: the resumed turn starts from the server checkpoint, which names the running server and asks for its check');
  web_test(count($procRows()) === 1 && (int)$procRows()[0]['port'] === $previewPort,
    'lost start: the server was started once; the resume did not start it again');
  $stepsF = $stepsOf($runId);
  web_test(array_column($stepsF, 'tool_name') === ['task_goals', 'pfile_write', 'pserver_start', 'pserver_fetch']
    && array_column($stepsF, 'state') === ['verified', 'verified', 'error', 'verified'] && $runOf($f)[0]['status'] === 'completed',
    'lost start: the resumed turn only fetched the running server, and the run completes: ' . json_encode($stepsF));
  $progress = coreui_task_goals_progress($pdo, $uid, $f, $runId);
  web_test(is_array($progress) && $progress['complete'] === true, 'lost start: the preview goal is verified by the fetch of the same server');
  web_test(count($answersOf($f)) === 1, 'lost start: the turn has exactly one answer of Mara');
  $summary[] = 'lost worker during a development server start (settled from the process record, checked without a second start)';
}

if (proc_get_status($streamServer)['running'] !== true) web_test(false, 'the stream server stays up for the whole test');
$skipped = $sandbox ? '' : '; the sandbox check, the server preview, the lost check and the lost start were skipped: no Python with PyMySQL '
  . 'for the sandbox worker here';
echo 'CoreAI website acceptance: ' . implode('; ', $summary) . " OK (MariaDB {$version}, isolated database{$skipped})\n";
