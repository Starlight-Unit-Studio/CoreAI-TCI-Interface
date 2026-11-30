<?php
declare(strict_types=1);
// CoreAI 0.8.36: [AUSFUEHREN: ...] over several lines.
//   php scripts/run-multiline-selftest.php
// A project run with an external Core broke off after 25 steps with task_decision_invalid
// (command_multiline): the Core wrote "[AUSFUEHREN: npm install" and "npm test]" on two lines, twice.
// Simple lines are now joined into one command with " && "; a here-document, an open quote, shell
// blocks, more than 12 lines or more than 400 characters stay refused with the multi-line repair.
// No Ollama, no network, no database.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
require_once $root . '/api/console_compaction.php';
require_once $root . '/api/console_agent_loop.php';
require_once $root . '/api/console_native_tools.php';
require_once $root . '/api/project_file_tools.php';
$chatSource = (string)file_get_contents($root . '/api/chat.php');
foreach (['ember_without_inline_code', 'ember_extract_web_marker', 'ember_extract_browse_marker', 'ember_strip_stray_tool_markers'] as $fn) {
  if (preg_match('~^function ' . $fn . '\(.*?^}~ms', $chatSource, $m) !== 1) { fwrite(STDERR, "missing {$fn}\n"); exit(1); }
  eval($m[0]);
}
function rm_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Multi-line run FAIL: {$why}\n"); exit(1); }
}

// --- Which multi-line commands are joined, which stay refused -----------------------------------------
$joined = [
  "[AUSFUEHREN: npm install\nnpm test]" => 'npm install && npm test',
  "[AUSFUEHREN:\ncd app\nnpm test\n]" => 'cd app && npm test',
  "[AUSFUEHREN: npm install &&\nnpm test]" => 'npm install && npm test',
  "[AUSFUEHREN: npm ci ||\nnpm install]" => 'npm ci || npm install',
  "[AUSFUEHREN: npm run build \\\n  --silent\nnpm test]" => 'npm run build --silent && npm test',
  "[AUSFUEHREN: npm run build \\\n]" => 'npm run build',
  "[AUSFUEHREN: # erst pruefen\nnode --check app.js\n\n# fertig\n]" => 'node --check app.js',
  "[AUSFUEHREN: test -f a.js && [ -s a.js ]\nnode --check a.js]" => 'test -f a.js && [ -s a.js ] && node --check a.js',
  "Ich pruefe beide Dateien.\r\n[AUSFUEHREN: node --check app.js\r\nnode --check game.js]\r\n" => 'node --check app.js && node --check game.js',
];
foreach ($joined as $reply => $want) {
  rm_test(coreui_pftools_extract_run($reply) === $want && !coreui_task_multiline_command($reply),
    'joined: ' . json_encode($reply) . ' => ' . json_encode(coreui_pftools_extract_run($reply)));
}
$refused = [
  "[AUSFUEHREN: python - <<'PY'\nprint(1)\nPY\nnode --check app.js]",
  "[AUSFUEHREN: if [ -f a ]; then\necho ok\nfi]",
  "[AUSFUEHREN: for f in *.js; do\nnode --check \$f\ndone]",
  "[AUSFUEHREN: node -e \"console.log(1)\n\"]",
  "[AUSFUEHREN: build() {\nnpm run build\n}]",
  "[AUSFUEHREN: " . implode("\n", array_fill(0, 13, 'echo eins')) . ']',
  "[AUSFUEHREN: echo " . str_repeat('a', 300) . "\necho " . str_repeat('b', 300) . ']',
];
foreach ($refused as $reply) {
  rm_test(coreui_pftools_extract_run($reply) === null && coreui_task_multiline_command($reply),
    'refused: ' . json_encode(substr($reply, 0, 80)) . ' => ' . json_encode(coreui_pftools_extract_run($reply)));
}
// Single-line commands behave exactly as before.
foreach (['[AUSFUEHREN: npm test]' => 'npm test', '[AUSFUEHREN: python -c "print([1])"]' => 'python -c "print([1])"',
    "Jetzt teste ich.\n[AUSFUEHREN: node --check app.js]\nDanach lese ich weiter." => 'node --check app.js',
    '[AUSFUEHREN: test -f a.js && [ -s a.js ]]' => 'test -f a.js && [ -s a.js ]'] as $reply => $want) {
  rm_test(coreui_pftools_extract_run($reply) === $want && !coreui_task_multiline_command($reply), 'single line as before: ' . $reply);
}

// --- The task decision -----------------------------------------------------------------------------
$parse = static fn(string $reply): ?array => coreui_agent_next_tool($reply, ['prun']);
$d = coreui_task_decision("[AUSFUEHREN: npm install\nnpm test]", $parse);
rm_test($d['kind'] === 'action' && ($d['tool']['tool'] ?? '') === 'prun' && ($d['tool']['input'] ?? '') === 'npm install && npm test',
  'a joinable multi-line command is the next action: ' . json_encode($d));
$done = "[COREUI_TASK_DONE]\nFertig.\n[AUSFUEHREN: npm install\nnpm test]\n[/COREUI_TASK_DONE]";
rm_test(coreui_task_decision($done, $parse)['shape'] === 'block_and_tool', 'a joined command cannot hide inside a completion');
rm_test(coreui_task_decision("[AUSFUEHREN: if [ -f a ]; then\necho ok\nfi]", $parse)['shape'] === 'command_multiline',
  'a shell block keeps its own repair');
$repair = coreui_task_decision_repair_prompt('BASIS', 'command_multiline', '');
rm_test(str_contains($repair, 'Mehrere einfache Befehle verbinde mit &&'), 'the repair says how to join simple commands');

// --- A project run: the multi-line command runs once, joined, and the run finishes -------------------
$tools = [];
$replies = ["[AUSFUEHREN: npm install\nnpm test]", "[COREUI_TASK_DONE]\nDie Tests laufen.\n[/COREUI_TASK_DONE]"];
$loop = coreui_agent_loop_run('[DATEI: app.js]', ['tool'=>'pfile_read', 'input'=>'app.js'], 'BASIS',
  ['pfile_read', 'pfile_edit', 'pfile_write', 'prun'], 0,
  static function (string $prompt) use (&$replies): ?string { return array_shift($replies); },
  static function (array $tool) use (&$tools): string {
    $tools[] = $tool;
    return $tool['tool'] === 'prun' ? "Befehl: {$tool['input']}\nBeendet mit Exitcode 0 in 2 s." : "Datei app.js (Stand 1):\nconsole.log(1);";
  },
  static function (string $kind, string $state, string $title, array $meta): void {},
  static fn(): bool => false);
rm_test(count($tools) === 2 && $tools[1]['tool'] === 'prun' && $tools[1]['input'] === 'npm install && npm test'
  && ($loop['outcome'] ?? '') === 'completed' && $loop['out'] === 'Die Tests laufen.',
  'the run executes the joined command once and finishes: ' . json_encode([array_column($tools, 'input'), $loop['outcome'] ?? null]));

echo "CoreAI multi-line run: simple lines joined with &&, here-documents, open quotes and shell blocks refused, the run goes on OK\n";
