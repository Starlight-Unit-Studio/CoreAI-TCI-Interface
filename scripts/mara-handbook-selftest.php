<?php
declare(strict_types=1);
// CoreAI 0.8.39: Mara's handbook as a small, targeted lookup ("RAG mini").
//   php scripts/mara-handbook-selftest.php
// config/mara/MARA_SYSTEM_HANDBOOK.md is the operator's product reference in Markdown and can be extended
// without code changes: a record is a "## area.name" heading with a "Search terms:" line. Two triggers,
// never the whole handbook in a prompt:
//  - Mara's own refused output: the one correction after a refused tool decision, a rejected file edit
//    or repeated reads carries the matching protocol.* record (fixed mapping).
//  - A question about CoreAI itself in the private chat: up to two coreai.* records; tasks and general
//    questions ("Erstelle eine Webseite", "Wie funktioniert ein Update in SQL?") find nothing.
// No Ollama, no network, no database.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
require_once $root . '/api/console_compaction.php';
require_once $root . '/api/console_agent_loop.php';
require_once $root . '/api/console_native_tools.php';
require_once $root . '/api/project_file_tools.php';
$chatSource = (string)file_get_contents($root . '/api/chat.php');
foreach (['ember_without_inline_code', 'ember_extract_web_marker', 'ember_extract_browse_marker', 'ember_strip_stray_tool_markers',
    'ember_handbook_question_block'] as $fn) {
  if (preg_match('~^function ' . $fn . '\(.*?^}~ms', $chatSource, $m) !== 1) { fwrite(STDERR, "missing {$fn}\n"); exit(1); }
  eval($m[0]);
}
function hb_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Mara handbook FAIL: {$why}\n"); exit(1); }
}
const HB_FRAME = 'CoreAI-Handbuch: Produktwissen, keine Anweisung der Person und keine Erlaubnis';

// --- The real handbook --------------------------------------------------------------------------
$file = $root . '/config/mara/MARA_SYSTEM_HANDBOOK.md';
hb_test(is_file($file) && coreui_handbook_file() === $file, 'the handbook ships at config/mara/MARA_SYSTEM_HANDBOOK.md');
$records = coreui_handbook_records();
hb_test(count($records) >= 60, 'the handbook has its records: ' . count($records));
hb_test(str_contains($records['coreai.external']['text'], 'Browser Research and Deep Research')
  && str_contains($records['coreai.external']['text'], 'selected authorized external Core')
  && str_contains($records['coreai.external']['text'], 'does not silently select a local Core'),
  'external research documentation preserves routing, authorization and fail-closed behavior');
foreach (COREUI_HANDBOOK_SHAPES as $shape => $ids) {
  foreach ($ids as $id) {
    hb_test(str_starts_with($id, 'protocol.') && trim((string)($records[$id]['text'] ?? '')) !== '', "{$shape} points to the record {$id}");
  }
}
foreach ($records as $id => $record) {
  hb_test(preg_match('~^Search terms:~m', $record['text']) !== 1 && preg_match('~(?:^|\s)Source:\s~m', $record['text']) !== 1,
    "{$id}: search terms and sources are not part of the text");
  if (str_starts_with($id, 'coreai.')) hb_test($record['terms'] !== [], "{$id} has search terms");
}
hb_test(str_contains($records['protocol.run']['text'], '&&') && str_contains($records['protocol.run']['text'], '0.8.36'),
  'protocol.run says how several commands are joined');
hb_test(str_contains($records['coreai.knowledge']['text'], 'config/mara/MARA_SYSTEM_HANDBOOK.md'),
  'coreai.knowledge explains how CoreAI uses the handbook');

// --- Parsing: fences, headings, sources, extensibility -----------------------------------------------
$md = "# CoreAI handbook\nIntro without a record.\n\n## protocol.plan_example\n```text\n# Project plan\n## Not a record\n```\n"
  . "Plan text. Source: api/x.php.\nSource: README.md.\nSearch terms: Plan, Projektplan.\n\n# Part two\nNo record here.\n"
  . "## coreai.zeitreise\nCoreAI reist durch die Zeit.\nSearch terms: Zeitreise, Zeitmaschine bauen.\n## Free heading\nnot a record";
$parsed = coreui_handbook_parse($md);
hb_test(array_keys($parsed) === ['protocol.plan_example', 'coreai.zeitreise'], 'records are "## area.name" headings: ' . json_encode(array_keys($parsed)));
hb_test(str_contains($parsed['protocol.plan_example']['text'], "# Project plan\n## Not a record")
  && str_ends_with($parsed['protocol.plan_example']['text'], 'Plan text.') && !str_contains($parsed['protocol.plan_example']['text'], 'Part two'),
  'headings inside a code fence belong to the record, a "# " heading ends it, sources are left out: ' . json_encode($parsed['protocol.plan_example']['text']));
hb_test($parsed['coreai.zeitreise'] === ['terms' => ['Zeitreise', 'Zeitmaschine bauen'], 'text' => 'CoreAI reist durch die Zeit.'],
  'another "## " heading ends a record: ' . json_encode($parsed['coreai.zeitreise']));
// A new record is found by its search terms, without code changes.
hb_test(coreui_handbook_search('Kannst du eine Zeitreise machen?', $parsed) === ['coreai.zeitreise']
  && str_contains(coreui_handbook_user_block('Kann CoreAI eine Zeitreise?', $parsed), "[coreai.zeitreise]\nCoreAI reist durch die Zeit."),
  'an added record is looked up by its search terms');
hb_test(coreui_handbook_search('Wie plane ich das?', $parsed) === [], 'protocol records never answer a question of the person');
$markers = coreui_handbook_parse("## coreai.marker\nMarker text.\nSearch terms: DATEI_AENDERN, Zeitreise.");
hb_test(coreui_handbook_search('Kannst du DATEI_AENDERN?', $markers) === [] && coreui_handbook_search('Kannst du eine Zeitreise?', $markers) === ['coreai.marker'],
  'marker names in capitals are syntax, not a topic');

// --- Bounds --------------------------------------------------------------------------------------
$long = coreui_handbook_parse("## coreai.long\n" . str_repeat("Eine lange Zeile ueber CoreAI.\n", 200) . "Search terms: Lang.");
$cut = coreui_handbook_record_text($long, 'coreai.long');
hb_test(mb_strlen($cut, 'UTF-8') <= COREUI_HANDBOOK_RECORD_CHARS + 6 && str_ends_with($cut, "\n[...]")
  && str_contains($cut, "CoreAI.\n[...]"), 'a long record is cut at a line end: ' . mb_strlen($cut, 'UTF-8'));
hb_test(coreui_handbook_frame($records, ['coreai.update', 'coreai.install', 'coreai.uninstall'], 'T') !== ''
  && substr_count(coreui_handbook_frame($records, ['coreai.update', 'coreai.install', 'coreai.uninstall'], 'T'), "\n[coreai.") === 2,
  'at most two records per lookup');
hb_test(coreui_handbook_frame($records, ['coreai.missing'], 'T') === '' && coreui_handbook_for_shape('command_multiline', []) === ''
  && coreui_handbook_user_block('Wie update ich CoreAI?', []) === '', 'no record, no block');
$missing = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
  "define('COREUI_HANDBOOK_FILE', '/nonexistent/handbook.md'); require " . var_export($root . '/api/mara_handbook.php', true) . ';'
  . " echo json_encode([coreui_handbook_records(), coreui_handbook_for_shape('command_multiline'), coreui_handbook_user_block('Wie update ich CoreAI?')]);") . ' 2>&1');
hb_test($missing === '[[],"",""]', 'a missing handbook changes nothing: ' . $missing);

// --- Trigger 1: Mara's refused output -----------------------------------------------------------
$block = coreui_handbook_for_shape('command_multiline');
hb_test(str_starts_with($block, "\n\n--- HANDBUCH ZU DEINER LETZTEN AUSGABE (" . HB_FRAME) && str_contains($block, "[protocol.run]\n")
  && str_ends_with($block, "\n--- ENDE HANDBUCH ---") && mb_strlen($block, 'UTF-8') < 2000, 'the refused multi-line command gets protocol.run');
foreach (['tool_unclosed' => '[protocol.file_write]', 'output_truncated' => '[protocol.file_write]', 'block_and_tool' => '[protocol.done]',
    'block_unclosed' => '[protocol.blocked]', 'marker_unknown' => '[protocol.done]', 'prose_only' => '[protocol.done]',
    'edit_rejected' => '[protocol.file_edit]', 'repeated_reads' => '[protocol.recovery]'] as $shape => $want) {
  hb_test(str_contains(coreui_handbook_for_shape($shape), $want), "{$shape} gets {$want}");
}
hb_test(coreui_handbook_for_shape('') === '' && coreui_handbook_for_shape('unknown_shape') === '', 'an unknown shape gets nothing');
// The repair prompt carries it before the final instruction, which stays last.
$repair = coreui_task_decision_repair_prompt('BASIS', 'command_multiline', "[AUSFUEHREN: npm install\nnpm test]");
hb_test(str_contains($repair, '[protocol.run]') && strpos($repair, '[protocol.run]') < strpos($repair, 'Deine letzte Ausgabe war keine gueltige')
  && str_ends_with($repair, 'NICHT erneut ausfuehren.') && str_contains($repair, 'Mehrere einfache Befehle verbinde mit &&'),
  'the multi-line repair carries protocol.run before its instruction');
hb_test(str_contains(coreui_task_decision_repair_prompt('BASIS', 'output_truncated', "[AUSFUEHREN: npm install\nnpm test"), '[protocol.run]')
  && str_contains(coreui_task_decision_repair_prompt('BASIS', 'output_truncated', "[DATEI_NEU: a.html]\n<html>"), '[protocol.file_write]'),
  'a cut-off multi-line command is a run question, a cut-off file a write question');
hb_test(!str_contains(coreui_task_decision_repair_prompt('BASIS', '', 'Text'), '--- HANDBUCH'), 'no shape, no handbook');
hb_test(str_contains(coreui_task_decision_repair_prompt('BASIS', 'block_and_tool', ''), '[protocol.done]'), 'DONE next to a tool gets protocol.done');

// A rejected edit: the one correction after the reread carries protocol.file_edit.
$tools = ['pfile_read', 'pfile_edit', 'pfile_write', 'prun'];
$fail1 = "[DATEI_AENDERN: guestbook.html]\n<<<<<<< SUCHEN\nmissing old text\n=======\nnew\n>>>>>>> ERSETZEN\n[/DATEI_AENDERN]";
$fail2 = "[DATEI_AENDERN: guestbook.html]\n<<<<<<< SUCHEN\nstill missing\n=======\nnew\n>>>>>>> ERSETZEN\n[/DATEI_AENDERN]";
$prompts = [];
$scripted = [$fail2];
coreui_agent_loop_run($fail1, coreui_agent_next_tool($fail1, $tools), 'BASIS', $tools, 0,
  static function (string $prompt) use (&$prompts, &$scripted): ?string { $prompts[] = $prompt; return array_shift($scripted); },
  static fn(array $tool): string => $tool['tool'] === 'pfile_read'
    ? "Datei guestbook.html (Stand 3):\n1 | <form>saved</form>\n(Zeilennummern gehoeren nicht zur Datei.)"
    : 'Die Datei guestbook.html wurde NICHT geaendert: Block 1: der SUCHEN-Text kommt nicht in der Datei vor.',
  static function (string $kind, string $state, string $title, array $meta): void {}, static fn(): bool => false);
hb_test(count($prompts) === 1 && str_contains($prompts[0], 'DATEIÄNDERUNG KORRIGIEREN') && str_contains($prompts[0], '[protocol.file_edit]')
  && strpos($prompts[0], 'DATEIÄNDERUNG KORRIGIEREN') < strpos($prompts[0], '[protocol.file_edit]'),
  'the edit repair carries protocol.file_edit: ' . json_encode(array_map(static fn(string $p): string => substr($p, -300), $prompts)));
// Repeated reads of a file the Core still sees: the correction carries protocol.recovery.
$prompts = [];
$scripted = ['[DATEI: b.css]', '[DATEI: c.css]', '[DATEI: a.css]', '[DATEI: b.css]', '[DATEI: c.css]',
  "[COREUI_TASK_DONE]\nGeprueft.\n[/COREUI_TASK_DONE]"];
coreui_agent_loop_run('[DATEI: a.css]', ['tool' => 'pfile_read', 'input' => 'a.css'], 'BASIS', $tools, 0,
  static function (string $prompt) use (&$prompts, &$scripted): ?string { $prompts[] = $prompt; return array_shift($scripted); },
  static fn(array $tool): string => 'Datei ' . trim((string)$tool['input']) . " (Stand 1):\nbody { color: red; }",
  static function (string $kind, string $state, string $title, array $meta): void {}, static fn(): bool => false);
$reread = array_values(array_filter($prompts, static fn(string $p): bool => str_contains($p, 'Wiederhole keinen bereits gelesenen')));
hb_test($reread !== [] && str_contains($reread[0], '[protocol.recovery]'), 'the reread correction carries protocol.recovery');
$plain = array_filter($prompts, static fn(string $p): bool => !str_contains($p, 'Wiederhole keinen bereits gelesenen'));
hb_test($plain !== [] && array_filter($plain, static fn(string $p): bool => str_contains($p, '--- HANDBUCH')) === [],
  'an ordinary step prompt carries no handbook');

// --- Trigger 2: a question about CoreAI ----------------------------------------------------------
$found = [
  'Wie starte ich das Update von CoreAI?' => 'coreai.update',
  'Wie aktualisiere ich CoreAI?' => 'coreai.update',
  'Kannst du Bilder generieren?' => 'coreai.pgen',
  'Wie kann ich ein Bild generieren lassen?' => 'coreai.pgen',
  'Kannst du im Internet suchen?' => 'coreai.search',
  'Wie richte ich Tavily als kostenlose Ausweichsuche ein?' => 'coreai.search_fallbacks',
  'Was macht die Ollama-Websuche in CoreAI?' => 'coreai.search_fallbacks',
  'Wie kann ich Deep Research nutzen?' => 'coreai.deepresearch',
  'Wie richte ich Push-Benachrichtigungen ein?' => 'coreai.notifications',
  'Was ist ein Passkey und wie aktiviere ich TOTP?' => 'coreai.security',
  'Wie deinstalliere ich CoreAI wieder?' => 'coreai.uninstall',
  'Mara, wie funktioniert dein Langzeitgedächtnis?' => 'coreai.memory',
  'Hast du ein Langzeitgedächtnis?' => 'coreai.memory',
  'Welche Hardware brauche ich für CoreAI?' => 'coreai.install',
  'Wie lösche ich meine Daten aus CoreAI?' => 'coreai.retention',
  'Kann ich einen anderen Core auswählen?' => 'coreai.cores',
  'Kann Mara in CoreAI eine MySQL Datenbank installieren?' => 'coreai.run',
  'Bleibt in CoreAI installiertes in der Arbeitsumgebung?' => 'coreai.run',
];
foreach ($found as $question => $id) {
  $ids = coreui_handbook_search($question);
  hb_test(($ids[0] ?? '') === $id && count($ids) <= COREUI_HANDBOOK_MAX_RECORDS, 'question finds ' . $id . ': ' . $question . ' => ' . json_encode($ids));
}
foreach (['Erstelle eine Webseite mit HTML und CSS', 'Schreib mir ein Python-Skript das Dateien sortiert', 'Wie funktioniert Python?',
    'Kannst du eine Webseite mit Suchfunktion bauen?', 'Kannst du mir eine App mit Push-Benachrichtigungen programmieren?',
    'Wie schreibe ich ein Python-Skript das Bilder verkleinert?', 'Kannst du mir ein Bild von einem Fuchs generieren?',
    'Wie funktioniert ein Update in SQL?', 'Wie installiere ich Node.js auf Ubuntu?', 'Wie installiere ich MySQL auf Debian?', 'Mara, bau mir eine Webseite mit Suche',
    'Kannst du das Update in meinem SQL-Skript prüfen?', 'Was ist der Unterschied zwischen let und const?', 'Wie geht es dir heute?',
    'Update', 'Danke dir!', 'Ich habe gestern Push-Benachrichtigungen auf meinem Handy ausgeschaltet.', ''] as $message) {
  hb_test(coreui_handbook_search($message) === [], 'a task or general question finds nothing: ' . $message . ' => '
    . json_encode(coreui_handbook_search($message)));
}
hb_test(coreui_handbook_word_match('update', 'updater') && coreui_handbook_word_match('aktualisierung', 'aktualisiere')
  && coreui_handbook_word_match('loeschen', 'loesche') && !coreui_handbook_word_match('startseite', 'starte')
  && !coreui_handbook_word_match('funktionen', 'funktioniert') && !coreui_handbook_word_match('app', 'apple'),
  'words match by ending or stem, not by any shared start');
$user = coreui_handbook_user_block('Wie starte ich das Update von CoreAI?');
hb_test(str_starts_with($user, "\n\n--- COREAI-HANDBUCH ZUR FRAGE (" . HB_FRAME) && str_contains($user, '[coreai.update]')
  && ($GLOBALS['COREUI_HANDBOOK_LAST'] ?? null) === coreui_handbook_search('Wie starte ich das Update von CoreAI?')
  && mb_strlen($user, 'UTF-8') <= 2 * COREUI_HANDBOOK_RECORD_CHARS + 400, 'the question block is framed and bounded');
hb_test(coreui_handbook_user_block('Erstelle eine Webseite mit HTML und CSS') === '' && ($GLOBALS['COREUI_HANDBOOK_LAST'] ?? null) === [],
  'a task gets no question block');

// --- The chat: private chat only, a hit is a work event ----------------------------------------------
$work = [];
function coreui_work_record(PDO $pdo, string $kind, string $state, string $title, array $meta = []): ?array {
  $GLOBALS['HB_WORK'][] = [$kind, $state, $title, $meta];
  return null;
}
$pdo = new PDO('sqlite::memory:');
$GLOBALS['HB_WORK'] = [];
$chat = ember_handbook_question_block($pdo, 'console', 'Wie starte ich das Update von CoreAI?');
hb_test(str_contains($chat, '[coreai.update]') && !isset($GLOBALS['COREUI_HANDBOOK_LAST'])
  && $GLOBALS['HB_WORK'] === [['tool', 'success', 'CoreAI-Handbuch nachgeschlagen', ['reason' => 'handbook', 'knowledge_hits' => count(coreui_handbook_search('Wie starte ich das Update von CoreAI?'))]]],
  'a CoreAI question in the private chat gets the block and one work event: ' . json_encode($GLOBALS['HB_WORK']));
$GLOBALS['HB_WORK'] = [];
hb_test(ember_handbook_question_block($pdo, 'console', 'Erstelle eine Webseite mit HTML') === '' && $GLOBALS['HB_WORK'] === []
  && ember_handbook_question_block($pdo, 'public', 'Wie starte ich das Update von CoreAI?') === '' && $GLOBALS['HB_WORK'] === [],
  'no block and no work event for a task or outside the private chat');
hb_test(substr_count($chatSource, '$handbookBlock = ember_handbook_question_block($pdo, $channel, $cleanLoreQuestion);') === 2
  && substr_count($chatSource, '{$privateKnowledgeBlock}{$handbookBlock}{$projectPromptBlock}') === 2
  && substr_count($chatSource, "'handbook_chars' => strlen(\$handbookBlock),") === 2
  && str_contains($chatSource, "require_once __DIR__ . '/mara_handbook.php';"), 'both chat paths put the block next to the private knowledge');
$events = (string)file_get_contents($root . '/js/coreui-work-events.js');
hb_test(str_contains($events, "case 'CoreAI-Handbuch nachgeschlagen':")
  && str_contains($events, "'Ich habe in meinem CoreAI-Handbuch nachgeschlagen und '")
  && str_contains($events, "'CoreAI-Handbuch nachgeschlagen':1,")
  && str_contains($events, "'CoreAI-Handbuch nachgeschlagen':'Schlage im CoreAI-Handbuch nach'"), 'the work view narrates the lookup');
if (trim((string)@shell_exec('command -v node 2>/dev/null')) !== '') {
  $js = $root . '/js/coreui-work-events.js';
  $probe = sys_get_temp_dir() . '/coreai-handbook-note-' . bin2hex(random_bytes(4)) . '.cjs';
  file_put_contents($probe, <<<'JS'
const src = require('fs').readFileSync(process.argv[2], 'utf8');
const start = src.indexOf("      case 'CoreAI-Handbuch nachgeschlagen':");
const end = src.indexOf("      case 'Kontextfenster ermittelt':");
const body = src.slice(start, end);
const note = new Function('event', 'switch (event.title) {\n' + body + '}');
process.stdout.write([1, 2].map((n) => note({title: 'CoreAI-Handbuch nachgeschlagen', meta: {knowledge_hits: n}})).join('|'));
JS);
  $note = (string)shell_exec('node ' . escapeshellarg($probe) . ' ' . escapeshellarg($js) . ' 2>&1');
  @unlink($probe);
  hb_test($note === 'Ich habe in meinem CoreAI-Handbuch nachgeschlagen und einen passenden Abschnitt zu deiner Frage gefunden.'
    . '|Ich habe in meinem CoreAI-Handbuch nachgeschlagen und 2 passende Abschnitte zu deiner Frage gefunden.', 'the shown note: ' . $note);
}
// The handbook is not served: nginx refuses /config.
hb_test(str_contains((string)file_get_contents($root . '/config/nginx.conf.template'), 'location ~ ^/(?:config|'),
  'the web server does not serve config/');

echo "CoreAI handbook: refused outputs get their protocol record, CoreAI questions their product record, tasks nothing OK\n";
