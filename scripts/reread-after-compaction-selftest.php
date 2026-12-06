<?php
declare(strict_types=1);
// CoreAI 0.8.38: reading a file again after the prompt compacted it is not a read loop.
//   php scripts/reread-after-compaction-selftest.php
// A project run with an external Core stopped after 13 steps with repeated_project_file_reads ("Ich habe
// dieselben Projektdateien wiederholt im gleichen Stand gelesen"). When the earlier tool results grow past
// the mark, CoreAI shows older file reads only as size and hash and tells the Core to read the source again
// when it needs it; the read loop guard then counted exactly those rereads and stopped the run. A reread
// now counts only while the earlier read is still shown in full. A Core that rereads files it can still
// see is stopped as before. The work view calls the steps of a run "Arbeitsschritte".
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
function rr_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Reread after compaction FAIL: {$why}\n"); exit(1); }
}
const RR_TOOLS = ['pfile_read', 'pfile_edit', 'pfile_write', 'prun'];
$done = "[COREUI_TASK_DONE]\nDie Seiten sind geprueft.\n[/COREUI_TASK_DONE]";

/** One scripted run; every read returns the same content for the same file (unchanged state). */
function rr_run(array $replies, int $bytes): array {
  $first = array_shift($replies);
  $prompts = [];
  $events = [];
  $tools = [];
  $loop = coreui_agent_loop_run($first, coreui_agent_next_tool($first, RR_TOOLS), 'BASIS', RR_TOOLS, 0,
    static function (string $prompt) use (&$replies, &$prompts): ?string { $prompts[] = $prompt; return array_shift($replies); },
    static function (array $tool) use (&$tools, $bytes): string {
      $tools[] = $tool;
      $path = trim((string)$tool['input']);
      return "Datei {$path} (Stand 1, {$bytes} Bytes):\n" . strtoupper($path) . '_' . str_repeat('x', $bytes);
    },
    static function (string $kind, string $state, string $title, array $meta) use (&$events): void { $events[] = [$kind, $state, $title, $meta]; },
    static fn(): bool => false);
  return ['loop'=>$loop, 'prompts'=>$prompts, 'events'=>$events, 'tools'=>$tools];
}
$read = static fn(string $path): string => "[DATEI: {$path}]";

// --- A Core that rereads a file it can still see is stopped as before ------------------------------
$replies = [$read('a.html'), $read('a.html'), $read('a.html'), $read('a.html'), $read('a.html'), $done];
$loop = rr_run($replies, 400);
rr_test(in_array($loop['loop']['reason'] ?? '', ['repeated_project_file_reads', 'no_progress'], true)
  && ($loop['loop']['outcome'] ?? '') === 'interrupted' && count($loop['tools']) <= 4,
  'rereading a visible file in the same state still stops the run: ' . json_encode([$loop['loop']['reason'] ?? null, count($loop['tools'])]));

// --- After compaction a reread is what CoreAI asked for --------------------------------------------
// An 8k window: the shown results may grow to 12 KB, then older reads become size and hash.
if (!function_exists('ember_model')) {
  function ember_model(): string { return 'stand-in:8k'; }
  function ember_ollama_context_window(string $model): ?int { return $model === 'stand-in:8k' ? 8192 : null; }
}
$legacy = rr_run([$done], 100);
rr_test(($legacy['loop']['outcome'] ?? '') === 'completed', 'an older context helper without a budget helper never causes an undefined call');
if (!function_exists('ember_context_budget_window')) {
  function ember_context_budget_window(string $model): int { return $model === 'stand-in:8k' ? 8192 : 4096; }
}
$replies = [$read('a.html'), $read('b.html'), $read('c.html'), $read('d.html'), $read('e.html'),
  $read('a.html'), $read('b.html'), $read('c.html'), $read('d.html'), $done];
$run = rr_run($replies, 5000);
$compacted = array_filter($run['prompts'], static fn(string $p): bool => str_contains($p, 'Bestaetigtes Werkzeugergebnis bereits verarbeitet'));
rr_test($compacted !== [], 'the scenario really compacts older reads');
rr_test(($run['loop']['outcome'] ?? '') === 'completed' && count($run['tools']) === 9
  && ($run['loop']['reason'] ?? '') !== 'repeated_project_file_reads',
  'rereading compacted files does not stop the run: ' . json_encode([$run['loop']['outcome'] ?? null, $run['loop']['reason'] ?? null, count($run['tools'])]));
$repeatNotes = array_filter($run['prompts'], static fn(string $p): bool => str_contains($p, 'Lies keine unveraenderte Datei erneut'));
rr_test($repeatNotes === [], 'no "do not read again" note for a reread of a compacted file');

// After three rereads of small files the Core still sees, the guard asks it to stop rereading; its next
// read of a big file that was compacted is allowed (it stopped the run before).
function rr_run_sized(array $sequence, array $sizes): array {
  $replies = array_map(static fn(string $p): string => "[DATEI: {$p}]", $sequence);
  $replies[] = "[COREUI_TASK_DONE]\nGeprueft.\n[/COREUI_TASK_DONE]";
  $first = array_shift($replies);
  $tools = [];
  $loop = coreui_agent_loop_run($first, coreui_agent_next_tool($first, RR_TOOLS), 'BASIS', RR_TOOLS, 0,
    static function (string $prompt) use (&$replies): ?string { return array_shift($replies); },
    static function (array $tool) use (&$tools, $sizes): string {
      $tools[] = $tool;
      $path = trim((string)$tool['input']);
      return "Datei {$path} (Stand 1):\n" . strtoupper($path) . str_repeat('x', $sizes[$path] ?? 100);
    },
    static function (string $kind, string $state, string $title, array $meta): void {},
    static fn(): bool => false);
  return ['loop'=>$loop, 'tools'=>$tools];
}
$mixed = rr_run_sized(['b.html', 'c.html', 'd.html', 'e.html', 'a.css', 'f.css', 'g.css', 'a.css', 'f.css', 'g.css', 'b.html'],
  ['b.html'=>5000, 'c.html'=>5000, 'd.html'=>5000, 'e.html'=>5000, 'a.css'=>300, 'f.css'=>300, 'g.css'=>300]);
rr_test(($mixed['loop']['outcome'] ?? '') === 'completed' && count($mixed['tools']) === 11,
  'after the reread warning a compacted file may still be read: ' . json_encode([$mixed['loop']['outcome'] ?? null, $mixed['loop']['reason'] ?? null, count($mixed['tools'])]));

// --- The work view label ---------------------------------------------------------------------------
$events = (string)file_get_contents($root . '/js/coreui-work-events.js');
rr_test(str_contains($events, "(key === 'steps' && event.meta.source !== 'image' ? 'Arbeitsschritte gesamt' : DETAIL_LABELS[key])")
  && str_contains($events, "steps:'Bildschritte gesamt'"), 'steps of a run are "Arbeitsschritte gesamt", of an image "Bildschritte gesamt"');

echo "CoreAI reread after compaction: a compacted file may be read again, visible rereads still stop the run OK\n";
