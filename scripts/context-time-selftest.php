<?php
declare(strict_types=1);
// CoreAI 0.8.53: time in Mara's context.
//   php scripts/context-time-selftest.php
// Every line of the private chat starts with its day and time in the person's time zone
// ("[heute 14:05] Lena: ...", "[gestern 21:40] Mara (du): ...", "[Di 01.12.2026 09:12] ..."); a stamp
// Mara copies to the start of her answer is removed. The summary of older messages names its span,
// and its own text keeps fixed dates. Private knowledge and project sources name the day they last
// changed, the other chats of a project, the saved plan and the project files their time.
// Offline: the helpers with a fixed instant, the real chat.php functions on SQLite and the wiring.
// With a database (api/config.local.php, or COREUI_SELFTEST_DB=1 with COREUI_DB_* set;
// COREUI_SELFTEST_DB=0 skips it): the same blocks against MariaDB with the database zone in UTC and
// in +01:00, every time read back to the second, all rolled back.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
$mode = (string)($argv[1] ?? '');

function ctime_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Context time FAIL: {$why}\n"); exit(1); }
}

// The person's zone in the private chat, as console_stream.php and the chat POST set it.
$GLOBALS['COREUI_CONSOLE_DATE_AWARE'] = true;
$GLOBALS['COREUI_CONSOLE_CLIENT_TZ'] = 'Europe/Berlin';

/** Berlin wall time as an instant (December: UTC+1). */
function ctime_at(string $berlin): int {
  return (new DateTimeImmutable($berlin, new DateTimeZone('Europe/Berlin')))->getTimestamp();
}

// ---------------------------------------------------------------------------------------------------
// A real database: the same blocks against MariaDB, rolled back.
// ---------------------------------------------------------------------------------------------------
if ($mode === '--database') {
  define('STU_CHAT_LIB', 1);
  require_once $root . '/api/config.php';
  require_once $root . '/api/helpers.php';
  require_once $root . '/api/db.php';
  require $root . '/api/chat.php';
  require_once $root . '/api/console_plan_store.php';
  $pdo = stu_pdo();
  $now = ember_turn_clock();
  $tsOf = static function (string $table, string $key, string $col, $id) use ($pdo): int {
    $st = $pdo->prepare("SELECT UNIX_TIMESTAMP({$col}) FROM {$table} WHERE {$key} = ?");
    $st->execute([$id]);
    return (int)$st->fetchColumn();
  };
  foreach (['+00:00', '+01:00'] as $zone) {
    $pdo->exec("SET time_zone = '" . $zone . "'");
    $pdo->beginTransaction();
    try {
      $uid = random_int(1500000000, 1900000000);
      $pdo->prepare('INSERT INTO stu_users (id, username, is_guest, permission_level, created_at) VALUES (?, ?, 0, 4, NOW())')
        ->execute([$uid, 'ctime-' . bin2hex(random_bytes(4)) . '@coreui.invalid']);
      $project = coreui_project_create($pdo, $uid, 'Zeitprojekt', 'open');
      $pid = (string)$project['id'];
      $chat = (string)coreui_console_session_create($pdo, $uid, 'Zeitchat', $pid)['id'];
      $other = (string)coreui_console_session_create($pdo, $uid, 'Nachbarchat', $pid)['id'];
      $msg = $pdo->prepare("INSERT INTO stu_chat_messages (channel, alliance_id, session_id, user_id, character_id, character_name, message, created_at)
        VALUES ('console', NULL, ?, ?, ?, ?, ?, FROM_UNIXTIME(?))");
      // Three days ago (a fixed stamp) and two minutes ago (today or, just after midnight, yesterday).
      $old = (int)(floor(($now - 3 * 86400) / 60) * 60);
      $recent = $now - 120;
      $msg->execute([$chat, $uid, 'op_1', 'Lena', 'Wie heisst das Projekt?', $old]);
      $oldId = (int)$pdo->lastInsertId();
      $msg->execute([$chat, $uid, ember_character_id(), 'Mara', 'Es heisst Nebelfalke.', $recent]);
      $msg->execute([$other, $uid, 'op_1', 'Lena', 'Im Nachbarchat steht der Port 8443.', $old]);
      ctime_test($tsOf('stu_chat_messages', 'id', 'created_at', $oldId) === $old, "database {$zone}: the instant of a message is read back to the second");

      // The lines of the chat.
      $ctx = ember_build_context($pdo, 12, 'console', $uid, $chat);
      ctime_test(str_contains($ctx, '[' . coreui_context_moment($old) . '] Lena: Wie heisst das Projekt?')
        && str_contains($ctx, '[' . coreui_context_stamp($recent, $now) . '] Mara (du): Es heisst Nebelfalke.'),
        "database {$zone}: each line of the chat carries its day and time in the person's zone ({$ctx})");

      // A summary stored before 0.8.53 (no span): looked up from the messages it covers.
      $pdo->prepare('INSERT INTO stu_kv (user_id, k, value, updated_at) VALUES (?, ?, ?, NOW())')
        ->execute([$uid, coreui_compact_key($chat), json_encode(['upto_id' => $oldId, 'summary' => '- Projekt Nebelfalke', 'folded' => 1, 'archived_upto' => $oldId])]);
      $state = coreui_compact_load_with_period($pdo, $uid, $chat);
      ctime_test(($state['from_ts'] ?? null) === $old && ($state['to_ts'] ?? null) === $old, "database {$zone}: the span of an older summary is looked up");
      $ctx = ember_build_context($pdo, 12, 'console', $uid, $chat);
      ctime_test(str_contains($ctx, '1 aeltere Nachrichten von ' . coreui_context_moment($old) . ';'), "database {$zone}: the summary names its span");

      // The other chats of the project.
      $projectCtx = coreui_project_context_block($pdo, $uid, $chat);
      ctime_test(str_contains($projectCtx, '[' . coreui_context_moment($old) . '] Nachbarchat / Lena: Im Nachbarchat steht der Port 8443.'),
        "database {$zone}: the project context carries the time of each line");

      // Private knowledge and a project source, with the day they last changed.
      $source = $pdo->prepare("INSERT INTO stu_user_knowledge_sources (uuid, user_id, project_id, title, original_name, stored_name, mime_type, status, created_at, updated_at)
        VALUES (?, ?, ?, ?, 'a.txt', ?, 'text/plain', 'ready', FROM_UNIXTIME(?), FROM_UNIXTIME(?))");
      $chunk = $pdo->prepare('INSERT INTO stu_user_knowledge_chunks (source_uuid, user_id, title, chunk_no, chunk_text) VALUES (?, ?, ?, 0, ?)');
      $private = bin2hex(random_bytes(16));
      $own = bin2hex(random_bytes(16));
      $source->execute([$private, $uid, null, 'Hausbuch', $private, $old, $old]);
      $chunk->execute([$private, $uid, 'Hausbuch', 'Der Zeitfalke wohnt im Hausbuch.']);
      $source->execute([$own, $uid, $pid, 'Projektbuch', $own, $old, $old]);
      $chunk->execute([$own, $uid, 'Projektbuch', 'Der Zeitfalke wohnt im Projektbuch.']);
      ctime_test($tsOf('stu_user_knowledge_sources', 'uuid', 'updated_at', $private) === $old, "database {$zone}: the change of a source is read back");
      $knowledge = coreui_private_knowledge_block($pdo, $uid, 'Zeitfalke', 4);
      ctime_test(str_contains($knowledge, '- [Hausbuch, Stand ' . coreui_context_day($old) . '] Der Zeitfalke wohnt im Hausbuch.'),
        "database {$zone}: private knowledge names the day its source last changed");
      $projectSources = coreui_project_knowledge_block($pdo, $uid, $pid, 'Zeitfalke');
      ctime_test(str_contains($projectSources, '- [Projektbuch, Stand ' . coreui_context_day($old) . '] Der Zeitfalke wohnt im Projektbuch.'),
        "database {$zone}: a project source names the day it last changed");

      // The saved plan and the project files.
      $plan = bin2hex(random_bytes(16));
      $pdo->prepare('INSERT INTO stu_console_project_plans (id, user_id, session_id, version, title, markdown, byte_size, sha256, created_at)
        VALUES (?, ?, ?, 1, ?, ?, 9, ?, FROM_UNIXTIME(?))')->execute([$plan, $uid, $chat, 'Startseite', '# Plan', hash('sha256', '# Plan'), $old]);
      ctime_test(str_contains(coreui_plan_prompt_block($pdo, $uid, $chat), "Titel: Startseite\nGespeichert: " . coreui_context_moment($old) . "\n"),
        "database {$zone}: the saved plan names when it was saved");
      $file = $pdo->prepare('INSERT INTO stu_console_project_files (id, project_id, user_id, path, content, size_bytes, sha256, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, 2048, ?, FROM_UNIXTIME(?), FROM_UNIXTIME(?))');
      $file->execute([bin2hex(random_bytes(16)), $pid, $uid, 'index.html', '<p>', hash('sha256', 'a'), $old, $old]);
      $file->execute([bin2hex(random_bytes(16)), $pid, $uid, 'style.css', 'p{}', hash('sha256', 'b'), $recent, $recent]);
      $hint = coreui_pftools_hint($pdo, $uid, $chat, false);
      ctime_test(str_contains($hint, 'Dateien des Projekts (Groesse, letzte Aenderung): index.html (2 KB, ' . coreui_context_day($old)
        . '), style.css (2 KB, ' . coreui_context_when($recent, $now) . ').'), "database {$zone}: the project files carry their last change ({$hint})");
    } finally {
      if ($pdo->inTransaction()) $pdo->rollBack();
    }
  }
  $pdo->exec('SET time_zone = SYSTEM');
  echo "database OK\n";
  exit(0);
}

// ---------------------------------------------------------------------------------------------------
// 1. The helpers, with a fixed instant: Thursday 03.12.2026, 14:30 in Berlin (13:30 UTC).
// ---------------------------------------------------------------------------------------------------
define('STU_CHAT_LIB', 1);
require $root . '/api/chat.php';
require_once $root . '/api/console_plan_store.php';

$now = ctime_at('2026-12-03 14:30');
$today = ctime_at('2026-12-03 09:12');
$yesterday = ctime_at('2026-12-02 21:40');
$tuesday = ctime_at('2026-12-01 09:12');
ctime_test(coreui_context_stamp($today, $now, 'Europe/Berlin') === 'heute 09:12', 'today reads "heute"');
ctime_test(coreui_context_stamp($yesterday, $now, 'Europe/Berlin') === 'gestern 21:40', 'yesterday reads "gestern"');
ctime_test(coreui_context_stamp($tuesday, $now, 'Europe/Berlin') === 'Di 01.12.2026 09:12', 'an older day with weekday and date');
// Half past midnight in Berlin is still the evening before in UTC: the day follows the person's zone.
$midnight = ctime_at('2026-12-03 00:30');
ctime_test(coreui_context_stamp($midnight, $now, 'Europe/Berlin') === 'heute 00:30'
  && coreui_context_stamp($midnight, $now, 'UTC') === 'gestern 23:30', 'day and time follow the person\'s zone');
// A quarter to one in the night in Berlin is still the day before in UTC: "heute" counts in the person's zone.
$night = ctime_at('2026-12-03 00:45');
ctime_test(coreui_context_stamp(ctime_at('2026-12-02 22:00'), $night, 'Europe/Berlin') === 'gestern 22:00'
  && coreui_context_stamp(ctime_at('2026-12-03 00:10'), $night, 'Europe/Berlin') === 'heute 00:10', 'today is the person\'s today');
ctime_test(coreui_context_stamp($today, $now, 'America/New_York') === 'heute 03:12', 'another zone');
ctime_test(coreui_context_stamp($today, $now, 'Mars/Olympus') === 'heute 08:12', 'an unknown zone reads as UTC');
ctime_test(coreui_context_stamp($today, $now) === 'heute 09:12', 'without a zone the person\'s zone from the request');
ctime_test(coreui_context_moment($today, 'Europe/Berlin') === 'Do 03.12.2026 09:12', 'a fixed moment never says "heute"');
ctime_test(coreui_context_day($tuesday, 'Europe/Berlin') === '01.12.2026', 'the day alone');
ctime_test(coreui_context_when($today, $now, 'Europe/Berlin') === 'heute 09:12' && coreui_context_when($tuesday, $now, 'Europe/Berlin') === '01.12.2026',
  'short form for lists');
ctime_test(coreui_context_period($tuesday, $yesterday, $now, 'Europe/Berlin') === 'Di 01.12.2026 09:12 bis gestern 21:40'
  && coreui_context_period($yesterday, $tuesday, $now, 'Europe/Berlin') === 'Di 01.12.2026 09:12 bis gestern 21:40', 'a span over days');
ctime_test(coreui_context_period($today, $today + 8880, $now, 'Europe/Berlin') === 'heute 09:12 bis 11:40', 'a span within one day names the day once');
ctime_test(coreui_context_period($today, $today, $now, 'Europe/Berlin') === 'heute 09:12' && coreui_context_period(null, $today, $now, 'Europe/Berlin') === 'heute 09:12'
  && coreui_context_period(null, null, $now) === '', 'a single moment, or nothing');
ctime_test(coreui_context_ts('1764755400') === 1764755400 && coreui_context_ts('1764755400.6') === 1764755400 && coreui_context_ts(null) === null
  && coreui_context_ts('0') === null && coreui_context_ts('') === null, 'database timestamps');

// A stamp copied to the start of an answer.
ctime_test(coreui_context_strip_copied_stamp('[heute 14:07] Mara (du): Hallo Lena.') === 'Hallo Lena.'
  && coreui_context_strip_copied_stamp('[Di 01.12.2026 09:12] Hallo Lena.') === 'Hallo Lena.'
  && coreui_context_strip_copied_stamp("  [gestern 21:40]  Mara (du):  Gute Nacht.") === 'Gute Nacht.', 'a copied stamp and speaker are removed');
ctime_test(coreui_context_strip_copied_stamp('Du hast [heute 14:05] gefragt.') === 'Du hast [heute 14:05] gefragt.'
  && coreui_context_strip_copied_stamp('[WEB: Wetter Koeln]') === '[WEB: Wetter Koeln]'
  && coreui_context_strip_copied_stamp("[heute 14:07]\nLena: Hallo") === "\nLena: Hallo", 'only a stamp at the very start, nothing else');
ctime_test(ember_sanitize_public_reply('[heute 14:07] Mara (du): Hallo Lena, schön dich zu sehen.') === 'Hallo Lena, schön dich zu sehen.',
  'the public answer has no copied stamp');

// ---------------------------------------------------------------------------------------------------
// 2. The conversation lines and the header (real chat.php on SQLite).
// ---------------------------------------------------------------------------------------------------
final class CtimeTestPdo extends PDO {
  public function prepare(string $query, array $options = []): PDOStatement|false {
    $query = str_replace(
      ['ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = NOW()', 'NOW()'],
      ['ON CONFLICT(user_id, k) DO UPDATE SET value = excluded.value, updated_at = CURRENT_TIMESTAMP', 'CURRENT_TIMESTAMP'],
      $query);
    // MariaDB's UNIX_TIMESTAMP(x); SQLite reads the stored time as UTC.
    $query = (string)preg_replace('~UNIX_TIMESTAMP\(((?:[^()]|\([^()]*\))*)\)~', "CAST(strftime('%s', $1) AS INTEGER)", $query);
    return parent::prepare($query, $options);
  }
}
$utc = static fn(int $ts): string => gmdate('Y-m-d H:i:s', $ts);
$pdo = new CtimeTestPdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE stu_kv (user_id INTEGER, k TEXT, value TEXT, updated_at TEXT, PRIMARY KEY (user_id, k))');
$pdo->exec('CREATE TABLE stu_chat_messages (id INTEGER PRIMARY KEY, channel TEXT, user_id INTEGER, session_id TEXT, alliance_id INTEGER NULL,
  deleted_at TEXT NULL, reply_to_id INTEGER NULL, character_id TEXT, character_name TEXT, message TEXT, created_at TEXT)');
$add = $pdo->prepare("INSERT INTO stu_chat_messages (channel, user_id, session_id, character_id, character_name, message, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
$clock = ember_turn_clock();
$past = (int)(floor(($clock - 3 * 86400) / 60) * 60);
$recent = $clock - 120;
$chat = 'cs_ctime000000000000000001';
$add->execute(['console', 7, $chat, 'op_1', 'Lena', 'Wie heisst das Projekt?', $utc($past)]);
$add->execute(['console', 7, $chat, ember_character_id(), 'Mara', 'Es heisst Nebelfalke.', $utc($past + 60)]);
$add->execute(['console', 7, $chat, 'op_1', 'Lena', 'Und der Port?', $utc($recent)]);
$add->execute(['global', 8, null, 'op_2', 'Kai', 'Hallo Runde', $utc($recent)]);
$lines = explode("\n", ember_build_context($pdo, 12, 'console', 7, $chat));
ctime_test($lines === [
  '[' . coreui_context_moment($past) . '] Lena: Wie heisst das Projekt?',
  '[' . coreui_context_moment($past + 60) . '] Mara (du): Es heisst Nebelfalke.',
  '[' . coreui_context_stamp($recent, $clock) . '] Lena: Und der Port?',
], 'each line of the private chat starts with its day and time: ' . implode(' | ', $lines));
ctime_test(ember_build_context($pdo, 12, 'global') === 'Kai: Hallo Runde', 'the global channel keeps its lines without times');
$follow = ember_knowledge_followup_query(implode("\n", $lines));
ctime_test(str_contains($follow, 'Wie heisst das Projekt?') && str_contains($follow, 'Und der Port?') && str_contains($follow, 'Es heisst Nebelfalke.')
  && !str_contains($follow, '['), 'the follow-up search still reads the words and Mara\'s answer, not the times');
$header = ember_context_header('console');
ctime_test(str_starts_with($header, 'Kontext (letzte Zeilen - jede beginnt mit Tag und Uhrzeit in eckigen Klammern')
  && str_contains($header, 'Zeilen mit (du) sind DEINE eigenen') && str_contains($header, 'schreibe keine solche Zeitangabe an den Anfang deiner Antwort')
  && str_ends_with($header, "):\n"), 'the header explains the times');
ctime_test(ember_context_header('global') === "Kontext (letzte Zeilen - Zeilen mit (du) sind DEINE eigenen, bereits gesendeten Antworten; beantworte sie NICHT erneut):\n",
  'the global channel keeps its header');

// The summary in front of the lines: a state from before 0.8.53 gets its span from the messages.
$pdo->prepare('INSERT INTO stu_kv (user_id, k, value, updated_at) VALUES (7, ?, ?, CURRENT_TIMESTAMP)')
  ->execute([coreui_compact_key($chat), json_encode(['upto_id' => 2, 'summary' => '- Projekt Nebelfalke', 'folded' => 2, 'archived_upto' => 2])]);
$state = coreui_compact_load_with_period($pdo, 7, $chat);
ctime_test($state['from_ts'] === $past && $state['to_ts'] === $past + 60, 'the span of an older summary is looked up');
ctime_test(str_starts_with(ember_build_context($pdo, 12, 'console', 7, $chat), '--- BISHERIGER VERLAUF (zusammengefasst, 2 aeltere Nachrichten vom '
  . coreui_context_period($past, $past + 60, $clock) . '; die Mitschrift liegt im Archiv'), 'the summary in the prompt names its span');

// ---------------------------------------------------------------------------------------------------
// 3. The summary itself: span, fixed dates in its text, archive times.
// ---------------------------------------------------------------------------------------------------
$block = coreui_compact_context_block(['summary' => '- Ziel', 'folded' => 18, 'upto_id' => 9, 'from_ts' => $tuesday, 'to_ts' => $yesterday], $now, 'Europe/Berlin');
ctime_test(str_starts_with($block, "--- BISHERIGER VERLAUF (zusammengefasst, 18 aeltere Nachrichten vom Di 01.12.2026 09:12 bis gestern 21:40; die Mitschrift liegt im Archiv, Details mit [ARCHIV: Stichworte]) ---\n- Ziel\n"),
  'the summary block names its span');
ctime_test(str_contains(coreui_compact_context_block(['summary' => '- Ziel', 'folded' => 1, 'upto_id' => 9, 'from_ts' => $today, 'to_ts' => $today], $now, 'Europe/Berlin'),
  '1 aeltere Nachrichten von heute 09:12;'), 'a single moment reads "von"');
ctime_test(str_contains(coreui_compact_context_block(['summary' => '- Ziel', 'folded' => 18, 'upto_id' => 9], $now, 'Europe/Berlin'), '18 aeltere Nachrichten; die Mitschrift'),
  'without a span the block stays as before');
$rows = [['id' => 5, 'mara' => false, 'name' => 'Lena', 'message' => 'Wir nehmen Port 8443.', 'created_at' => '', 'created_ts' => $tuesday],
  ['id' => 6, 'mara' => true, 'name' => 'Mara', 'message' => 'Notiert.', 'created_at' => '', 'created_ts' => null]];
$prompt = coreui_compact_prompt('', $rows, 4000, 'Europe/Berlin');
ctime_test(str_contains($prompt, "[Di 01.12.2026 09:12] Nutzer: Wir nehmen Port 8443.\nMara: Notiert.")
  && str_contains($prompt, 'immer als Datum (zum Beispiel 01.12.2026), nie als heute oder gestern'), 'the summary is written with fixed dates');
$fresh = coreui_compact_prompt('', [['id' => 7, 'mara' => false, 'name' => 'Lena', 'message' => 'Gerade eben.', 'created_at' => '', 'created_ts' => $clock - 60]], 4000);
ctime_test(str_contains($fresh, '[' . coreui_context_moment($clock - 60) . '] Nutzer: Gerade eben.') && !str_contains($fresh, '[heute ')
  && !str_contains($fresh, '[gestern '), 'a message of today is written with its date, since the summary is read again on later days');
ctime_test(str_contains(coreui_compact_markdown($rows, 'Mara', 'Europe/Berlin'), "### Lena · 01.12.2026 09:12 (#5)\n\nWir nehmen Port 8443.")
  && str_contains(coreui_compact_markdown($rows, 'Mara', 'Europe/Berlin'), "### Mara (#6)\n"), 'the archive in the person\'s zone, its format unchanged');
ctime_test(str_contains(coreui_compact_markdown([['id' => 1, 'mara' => false, 'name' => 'A', 'message' => 'x', 'created_at' => '2026-12-01 08:12:00']], 'Mara', 'UTC'),
  '### A · 01.12.2026 08:12 (#1)'), 'a row without its instant keeps the stored time');

// A run stores the span: the first fold sets the start, every later fold moves the end.
$session = 'cs_ctime000000000000000002';
for ($i = 0; $i < 20; $i++) {
  $add->execute(['console', 7, $session, $i % 2 ? ember_character_id() : 'op_1', $i % 2 ? 'Mara' : 'Lena', 'Nachricht ' . $i, $utc($past + $i * 600)]);
}
$first = (int)$pdo->query("SELECT MIN(id) FROM stu_chat_messages WHERE session_id = '{$session}'")->fetchColumn();
$archive = coreui_compact_archive_path(7, $session);
$summarize = static fn(string $p): ?string => '- Lena plant ein Spiel mit Port 8443';
coreui_compact_run($pdo, 7, $session, $summarize, false);
$state = coreui_compact_load($pdo, 7, $session);
ctime_test($state['from_ts'] === $past && $state['to_ts'] === $past + 7 * 600 && $state['upto_id'] === $first + 7, 'the first fold stores the span');
for ($i = 20; $i < 26; $i++) $add->execute(['console', 7, $session, 'op_1', 'Lena', 'Nachricht ' . $i, $utc($past + $i * 600)]);
coreui_compact_run($pdo, 7, $session, $summarize, false);
$state = coreui_compact_load($pdo, 7, $session);
ctime_test($state['from_ts'] === $past && $state['to_ts'] === $past + 13 * 600, 'a later fold keeps the start and moves the end');
coreui_compact_forget($pdo, 7, $session);
@rmdir(dirname($archive));

// ---------------------------------------------------------------------------------------------------
// 4. Sources, project chats and the time lookup (SQLite).
// ---------------------------------------------------------------------------------------------------
$pdo->exec('CREATE TABLE stu_console_projects (id TEXT, user_id INTEGER, name TEXT, context_mode TEXT, instructions_md TEXT, pinned_at TEXT, created_at TEXT, description TEXT)');
$pdo->exec('CREATE TABLE stu_console_sessions (id TEXT, user_id INTEGER, project_id TEXT, title TEXT, archived_at TEXT, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE stu_user_knowledge_sources (uuid TEXT, user_id INTEGER, project_id TEXT, title TEXT, status TEXT, created_at TEXT, updated_at TEXT)');
$pdo->exec('CREATE TABLE stu_user_knowledge_chunks (id INTEGER PRIMARY KEY, source_uuid TEXT, user_id INTEGER, chunk_no INTEGER, chunk_text TEXT, title TEXT)');
$pdo->exec('CREATE TABLE stu_console_project_plans (id TEXT, user_id INTEGER, session_id TEXT, created_at TEXT)');
$pdo->exec('CREATE TABLE stu_console_project_files (id TEXT, project_id TEXT, user_id INTEGER, path TEXT, updated_at TEXT)');
$pa = str_repeat('a', 32);
$pdo->prepare("INSERT INTO stu_console_projects (id, user_id, name, context_mode, created_at) VALUES (?, 7, 'Zeitprojekt', 'open', '2026-01-01')")->execute([$pa]);
$sess = $pdo->prepare("INSERT INTO stu_console_sessions VALUES (?, ?, ?, ?, NULL, '2026-01-01', '2026-01-01')");
$sess->execute(['cs_ctime_pa1', 7, $pa, 'Zeitchat']);
$sess->execute(['cs_ctime_pa2', 7, $pa, 'Nachbarchat']);
$add->execute(['console', 7, 'cs_ctime_pa2', 'op_1', 'Lena', 'Im Nachbarchat steht der Port 8443.', $utc($tuesday)]);
$neighbour = (int)$pdo->lastInsertId();
$src = $pdo->prepare("INSERT INTO stu_user_knowledge_sources VALUES (?, ?, ?, ?, 'ready', ?, ?)");
$chunk = $pdo->prepare('INSERT INTO stu_user_knowledge_chunks (source_uuid, user_id, chunk_no, chunk_text, title) VALUES (?, ?, 0, ?, ?)');
$src->execute([str_repeat('d', 32), 7, null, 'Hausbuch', $utc($tuesday), $utc($yesterday)]);
$chunk->execute([str_repeat('d', 32), 7, 'Der Zeitfalke wohnt im Hausbuch.', 'Hausbuch']);
$src->execute([str_repeat('e', 32), 7, $pa, 'Projektbuch', $utc($tuesday), $utc($tuesday)]);
$chunk->execute([str_repeat('e', 32), 7, 'Der Zeitfalke wohnt im Projektbuch.', 'Projektbuch']);
$src->execute([str_repeat('f', 32), 9, null, 'Fremdbuch', $utc($tuesday), $utc($tuesday)]);
$pdo->prepare("INSERT INTO stu_console_project_plans VALUES ('p1', 7, ?, ?)")->execute([$chat, $utc($tuesday)]);
$pdo->prepare("INSERT INTO stu_console_project_files VALUES ('f1', ?, 7, 'index.html', ?), ('f2', 'other', 7, 'index.html', ?)")
  ->execute([$pa, $utc($yesterday), $utc($tuesday)]);

ctime_test(coreui_context_times($pdo, 'message', 7, [$neighbour, $neighbour, '']) === [(string)$neighbour => $tuesday], 'times of messages');
ctime_test(coreui_context_times($pdo, 'knowledge', 7, [str_repeat('d', 32), str_repeat('f', 32)]) === [str_repeat('d', 32) => $yesterday],
  'the day a source last changed, only the account\'s own');
ctime_test(coreui_context_times($pdo, 'plan', 7, ['p1']) === ['p1' => $tuesday] && coreui_context_times($pdo, 'plan', 8, ['p1']) === [], 'the time of a plan, only its owner');
ctime_test(coreui_context_times($pdo, 'project_file', 7, ['index.html'], ['project_id' => $pa]) === ['index.html' => $yesterday]
  && coreui_context_times($pdo, 'project_file', 7, ['index.html']) === [], 'project files only within their project');
ctime_test(coreui_context_times($pdo, 'stu_users', 7, ['1']) === [] && coreui_context_times($pdo, 'message', 0, [$neighbour]) === []
  && coreui_context_times(new PDO('sqlite::memory:'), 'message', 7, [$neighbour]) === [], 'unknown kinds, no account or a failed lookup give nothing');

$knowledge = coreui_private_knowledge_block($pdo, 7, 'Zeitfalke', 4);
ctime_test(str_contains($knowledge, '- [Hausbuch, Stand 02.12.2026] Der Zeitfalke wohnt im Hausbuch.') && !str_contains($knowledge, 'Projektbuch'),
  'private knowledge names the day its source last changed');
$projectSources = coreui_project_knowledge_block($pdo, 7, $pa, 'Zeitfalke');
ctime_test(str_contains($projectSources, '- [Projektbuch, Stand 01.12.2026] Der Zeitfalke wohnt im Projektbuch.'), 'a project source names the day it last changed');
$projectCtx = coreui_project_context_block($pdo, 7, 'cs_ctime_pa1');
ctime_test(str_contains($projectCtx, '[' . coreui_context_stamp($tuesday, $clock) . '] Nachbarchat / Lena: Im Nachbarchat steht der Port 8443.'),
  'the other chats of a project carry the time of each line');
// Without the times (a lookup that fails) the blocks stay as they were.
$plain = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach (['stu_console_projects (id TEXT, user_id INTEGER, name TEXT, context_mode TEXT, instructions_md TEXT, pinned_at TEXT, created_at TEXT, description TEXT)',
  'stu_user_knowledge_sources (uuid TEXT, user_id INTEGER, project_id TEXT, title TEXT, status TEXT, created_at TEXT, updated_at TEXT)',
  'stu_user_knowledge_chunks (id INTEGER PRIMARY KEY, source_uuid TEXT, user_id INTEGER, chunk_no INTEGER, chunk_text TEXT, title TEXT)'] as $table) {
  $plain->exec('CREATE TABLE ' . $table);
}
$plain->exec("INSERT INTO stu_user_knowledge_sources VALUES ('" . str_repeat('d', 32) . "', 7, NULL, 'Hausbuch', 'ready', '2026-12-01', '2026-12-01')");
$plain->exec("INSERT INTO stu_user_knowledge_chunks (source_uuid, user_id, chunk_no, chunk_text, title) VALUES ('" . str_repeat('d', 32) . "', 7, 0, 'Der Zeitfalke wohnt im Hausbuch.', 'Hausbuch')");
ctime_test(str_contains(coreui_private_knowledge_block($plain, 7, 'Zeitfalke', 4), '- [Hausbuch] Der Zeitfalke wohnt im Hausbuch.'),
  'without the time the passage is kept as before');

// ---------------------------------------------------------------------------------------------------
// 5. Wiring.
// ---------------------------------------------------------------------------------------------------
$read = static fn(string $file): string => (string)file_get_contents($root . '/' . $file);
$once = static fn(string $text, string $needle): bool => substr_count($text, $needle) === 1;
$chatSrc = $read('api/chat.php');
ctime_test($once($chatSrc, "require_once __DIR__ . '/context_time.php';"), 'chat.php loads the helpers');
ctime_test($once($chatSrc, "\"SELECT id, user_id, character_id, character_name, message, UNIX_TIMESTAMP(created_at) AS created_ts\n")
  && $once($chatSrc, "\$stampTs = \$channel === 'console' ? coreui_context_ts(\$r['created_ts'] ?? null) : null;"), 'the private chat reads the instant of each line');
ctime_test(substr_count($chatSrc, "ember_context_header(\$channel) . (\$ctx !== '' ? \$ctx : \"(leer)\")") === 2
  && !str_contains($chatSrc, "\"Kontext (letzte Zeilen - Zeilen mit (du) sind DEINE eigenen, bereits gesendeten Antworten; beantworte sie NICHT erneut):\\n\" . (\$ctx"),
  'both prompt builders use the header');
ctime_test($once($chatSrc, '$content = trim(coreui_context_strip_copied_stamp($content));'), 'the answer is cleaned of a copied stamp');
ctime_test($once($read('api/knowledge_store.php'), "coreui_context_times(\$pdo, 'knowledge', \$uid, array_column(\$rows, 'source_uuid'))")
  && $once($read('api/console_project_store.php'), "coreui_context_times(\$pdo, 'message', \$uid, array_column(\$rows, 'id'))")
  && $once($read('api/console_project_store.php'), "coreui_context_times(\$pdo,'knowledge',\$uid,array_column(\$rows,'source_uuid'))")
  && $once($read('api/console_plan_store.php'), "coreui_context_times(\$pdo, 'plan', \$uid, [(string)\$plan['id']])")
  && $once($read('api/project_file_tools.php'), "coreui_context_times(\$pdo, 'project_file', \$uid, array_column(\$shown, 'path'), ['project_id' => \$projectId])"),
  'knowledge, project sources, project chats, the plan and the files look up their times');
foreach (['api/console_compaction.php', 'api/knowledge_store.php', 'api/console_project_store.php', 'api/console_plan_store.php', 'api/project_file_tools.php'] as $file) {
  ctime_test($once($read($file), "require_once __DIR__ . '/context_time.php';"), "{$file} loads the helpers");
}

// ---------------------------------------------------------------------------------------------------
// 6. Where configured, a real database.
// ---------------------------------------------------------------------------------------------------
$dbWanted = getenv('COREUI_SELFTEST_DB') !== '0'
  && (is_file($root . '/api/config.local.php') || getenv('COREUI_SELFTEST_DB') === '1');
if (!$dbWanted) {
  echo "CoreAI context time: day and time on each chat line, summary span, source and file dates, no copied stamp, wiring OK (no database here)\n";
  exit(0);
}
$out = []; $code = 1;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --database 2>&1', $out, $code);
ctime_test($code === 0 && trim(implode("\n", $out)) === 'database OK', 'database: ' . trim(implode(' ', $out)));
echo "CoreAI context time: day and time on each chat line, summary span, source and file dates, no copied stamp, wiring OK (database checked, rolled back)\n";
