<?php
declare(strict_types=1);
// CoreAI 0.8.51: what Mara keeps from a conversation. Only what stays true about the person in a
// later, new chat; no tasks, work steps or work states. A turn that worked with tools is not
// reflected at all. What she keeps belongs to that account: a reflected memory never becomes a
// global memory of every account. Her memories in the prompt are marked as no task of this chat
// (0.8.52: with date and origin). Offline: the real functions loaded from chat.php, a fake
// Core and a fake database; no MariaDB, no Ollama, no account data.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
require_once $root . '/api/helpers.php';

function reflection_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Memory reflection FAIL: {$why}\n"); exit(1); }
}

// The fake Core and the recorded side effects.
$GLOBALS['MR_CORE_REPLY'] = '';
$GLOBALS['MR_CORE_CALLS'] = [];
$GLOBALS['MR_RUNTIME'] = [];
$GLOBALS['MR_REPUTATION'] = [];
$GLOBALS['MR_FETCHED'] = [];
function ember_memory_enabled(): bool { return true; }
function ember_reflect_enabled(): bool { return true; }
function ember_reflect_every_n(): int { return 1; }
function ember_reflect_model(): string { return 'core-test'; }
function ember_reflect_timeout(): int { return 6; }
function ember_call_ollama(string $model, string $sys, string $user, int $timeout, array $images = [], ?string $format = null, bool $think = true): ?string {
  $GLOBALS['MR_CORE_CALLS'][] = ['sys' => $sys, 'user' => $user];
  return $GLOBALS['MR_CORE_REPLY'];
}
function ember_is_fail_message(?string $msg): bool { return false; }
function ember_last_call_is_guardrail(): bool { return false; }
function ember_store_runtime_memory(PDO $pdo, array $senderChar, string $userMsg, string $emberAnswer): void {
  $GLOBALS['MR_RUNTIME'][] = $userMsg;
}
function ember_reputation_maybe_update(PDO $pdo, int $uid, string $characterId, string $userMsg, string $emberAnswer): void {
  $GLOBALS['MR_REPUTATION'][] = $userMsg;
}
function ember_tz(): string { return 'Europe/Berlin'; }
function ember_mem_fetch(PDO $pdo, int $uid, string $characterId, int $limit = 10): array { return $GLOBALS['MR_FETCHED']; }
function ember_mem_fetch_relevant(PDO $pdo, int $uid, string $characterId, string $query, int $limit = 10): array { return $GLOBALS['MR_FETCHED']; }

/** Offline database: the memory table's columns, no rows for the duplicate check, inserts recorded. */
final class MemoryFakeStatement extends PDOStatement {
  private array $rows = [];
  public function __construct(private MemoryFakePDO $db, private string $sql) {}
  public function execute(?array $params = null): bool {
    if (str_starts_with($this->sql, 'SHOW COLUMNS FROM ember_memories')) {
      foreach (['id' => 'int', 'fact' => 'text', 'relevance' => 'tinyint', 'scope' => "enum('global','user','character')",
        'user_id' => 'int', 'character_id' => 'varchar(64)', 'fact_hash' => 'char(32)', 'created_at' => 'datetime',
        'updated_at' => 'datetime', 'last_used_at' => 'datetime'] as $field => $type) {
        $this->rows[] = ['Field' => $field, 'Type' => $type];
      }
    } elseif (str_starts_with($this->sql, 'INSERT INTO ember_memories')) {
      $this->db->inserts[] = $params ?? [];
    }
    return true;
  }
  public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
    return array_shift($this->rows) ?? false;
  }
  public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
    $rows = $this->rows; $this->rows = []; return $rows;
  }
}
final class MemoryFakePDO extends PDO {
  public array $inserts = [];
  public function __construct() {}
  public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
    $st = new MemoryFakeStatement($this, $query); $st->execute(); return $st;
  }
  public function prepare(string $query, array $options = []): PDOStatement|false {
    return new MemoryFakeStatement($this, $query);
  }
}

// Load the real functions from chat.php, without booting the endpoint.
$chat = (string)file_get_contents($root . '/api/chat.php');
$stream = (string)file_get_contents($root . '/api/console_stream.php');
$tokens = token_get_all($chat);
$wanted = ['ember_reflect_maybe_store', 'ember_mem_store', 'ember_mem_caps', 'ember_mem_is_text_type',
  'ember_mem_fact_safe', 'ember_mem_fact_looks_ephemeral', 'ember_mem_block', 'ember_mem_fit_facts',
  'ember_mem_chat_session_set', 'ember_mem_chat_session', 'ember_mem_origin_label', 'ember_mem_pick',
  'ember_after_insert_tasks', 'ember_turn_is_tool_work', 'ember_should_reflect_exchange',
  'ember_msg_lower', 'ember_strip_thinking_block'];
$found = [];
for ($i = 0; $i < count($tokens); $i++) {
  if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) continue;
  $j = $i + 1;
  while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
  if (!is_array($tokens[$j]) || !in_array($tokens[$j][1], $wanted, true)) continue;
  $name = $tokens[$j][1];
  $code = ''; $depth = 0; $opened = false;
  for (; $i < count($tokens); $i++) {
    $token = $tokens[$i];
    $code .= is_array($token) ? $token[1] : $token;
    if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $depth++; $opened = true; }
    if ($token === '}') $depth--;
    if ($opened && $depth === 0) break;
  }
  eval($code);
  $found[] = $name;
}
sort($found); $expected = $wanted; sort($expected);
reflection_test($found === $expected, 'all memory functions found in chat.php (' . implode(', ', array_diff($wanted, $found)) . ')');

$pdo = new MemoryFakePDO();
$reflect = static function (string $coreReply, string $characterId = 'mara-user-7') use ($pdo): ?array {
  $pdo->inserts = [];
  $GLOBALS['MR_CORE_REPLY'] = $coreReply;
  ember_reflect_maybe_store($pdo, 7, $characterId, 'Ich mag dunkle Oberflaechen und arbeite abends.', 'Notiert, dann bleibt alles dunkel.');
  return $pdo->inserts[0] ?? null;
};

// 1. The question to the Core: only lasting facts about the person, no tasks or work states.
$GLOBALS['MR_CORE_CALLS'] = [];
$row = $reflect('{"store":true,"fact":"Patrick mag dunkle Oberflaechen.","relevance":6,"scope":"user"}');
$sys = (string)($GLOBALS['MR_CORE_CALLS'][0]['sys'] ?? '');
reflection_test(!str_contains($sys, 'Speichere alles'), 'the old "store everything" rule is gone');
foreach (['auch in einem spaeteren, neuen Chat noch gilt', 'NIEMALS speichern: Auftraege, Aufgaben, Arbeitsschritte, Projekt- oder Arbeitsstaende, Tests und Testlaeufe',
  'gebaut, installiert, geplant oder als Naechstes zu tun hat', 'Inhalte von Dateien, Webseiten oder Suchergebnissen',
  'Passwoerter, Tokens, API-Keys', 'setze store=false', '"scope":"user|character"'] as $rule) {
  reflection_test(str_contains($sys, $rule), "the Core is told: {$rule}");
}
reflection_test(!str_contains($sys, 'global|'), 'the Core is no longer offered a global memory');
reflection_test(is_array($row) && $row[':scope'] === 'user' && $row[':uid'] === 7 && $row[':cid'] === null
  && $row[':fact'] === 'Patrick mag dunkle Oberflaechen.' && $row[':rel'] === 6, 'a lasting fact is stored for the account');

// 2. Scope: whatever the Core answers, a reflected memory stays with the account.
$row = $reflect('{"store":true,"fact":"Patrick testet jede Version auf dem eigenen Server.","relevance":7,"scope":"global"}');
reflection_test(is_array($row) && $row[':scope'] === 'user' && $row[':uid'] === 7, '"global" from the Core becomes the account\'s own memory');
$row = $reflect('{"store":true,"fact":"Patrick spricht Deutsch.","relevance":5}');
reflection_test(is_array($row) && $row[':scope'] === 'user' && $row[':uid'] === 7, 'no scope: the account (it used to be global)');
$row = $reflect('{"store":true,"fact":"Patrick nennt seine Figur Rhea.","relevance":5,"scope":"Team"}');
reflection_test(is_array($row) && $row[':scope'] === 'user', 'an unknown scope: the account');
$row = $reflect('{"store":true,"fact":"Rhea ist Ingenieurin.","relevance":5,"scope":"Character"}');
reflection_test(is_array($row) && $row[':scope'] === 'character' && $row[':cid'] === 'mara-user-7' && $row[':uid'] === null,
  'the account\'s own character keeps its scope');
$row = $reflect('{"store":true,"fact":"Rhea ist Ingenieurin.","relevance":5,"scope":"character"}', '');
reflection_test(is_array($row) && $row[':scope'] === 'user' && $row[':uid'] === 7, 'no character: the account, never an empty character shared by others');
reflection_test($reflect('{"store":false,"fact":"","relevance":1,"scope":"user"}') === null, 'store=false stores nothing');

// 3. ember_mem_store itself: an unknown scope no longer turns into a global memory.
$pdo->inserts = [];
ember_mem_store($pdo, 7, 'mara-user-7', 'Patrick trinkt gern Tee.', 5, 'weird');
reflection_test(($pdo->inserts[0][':scope'] ?? '') === 'user' && ($pdo->inserts[0][':uid'] ?? null) === 7, 'unknown scope in the store: the account');
$pdo->inserts = [];
ember_mem_store($pdo, 7, 'mara-user-7', 'CoreAI laeuft auf einem eigenen Server.', 5, 'global');
reflection_test(($pdo->inserts[0][':scope'] ?? '') === 'global' && array_key_exists(':uid', $pdo->inserts[0] ?? [])
  && $pdo->inserts[0][':uid'] === null, 'an explicit global memory still works');

// 4. After the answer: a turn that worked with tools is not reflected; the rest still runs.
$char = ['id' => 'mara-user-7', 'user_id' => 7, 'name' => 'Patrick'];
$afterInsert = static function (array $flags) use ($pdo, $char): bool {
  foreach (['COREUI_TOOL_WORK_TURN', 'COREUI_TASK_RESUME_ACTIVE', 'COREUI_AGENT_TASK_OUTCOME', 'COREUI_PROJECT_ISOLATED',
    'COREUI_VISION_TURN', 'COREUI_VOICE_TURN', 'STU_EMBER_LAST_CALL'] as $flag) unset($GLOBALS[$flag]);
  foreach ($flags as $flag => $value) $GLOBALS[$flag] = $value;
  $GLOBALS['MR_CORE_CALLS'] = []; $GLOBALS['MR_RUNTIME'] = []; $GLOBALS['MR_REPUTATION'] = [];
  $GLOBALS['MR_CORE_REPLY'] = '{"store":true,"fact":"Patrick mag klare Antworten.","relevance":5,"scope":"user"}';
  ember_after_insert_tasks($pdo, $char, 'Installiere bitte die Datenbank im Projekt und richte sie ein.', 'Ich habe die Datenbank installiert.');
  return $GLOBALS['MR_CORE_CALLS'] !== [];
};
reflection_test($afterInsert([]) && $GLOBALS['MR_RUNTIME'] !== [] && $GLOBALS['MR_REPUTATION'] !== [], 'an ordinary turn is reflected');
reflection_test(!$afterInsert(['COREUI_TOOL_WORK_TURN' => true]), 'a tool work turn is not reflected');
reflection_test($GLOBALS['MR_RUNTIME'] !== [] && $GLOBALS['MR_REPUTATION'] !== [], 'name facts and the relationship value still run after a tool turn');
reflection_test(!isset($GLOBALS['COREUI_TOOL_WORK_TURN']), 'the tool work mark ends with its turn');
reflection_test(!$afterInsert(['COREUI_TASK_RESUME_ACTIVE' => true]), 'a resumed task is not reflected');
reflection_test(!$afterInsert(['COREUI_AGENT_TASK_OUTCOME' => 'completed']) && !$afterInsert(['COREUI_AGENT_TASK_OUTCOME' => 'interrupted']),
  'a turn with a work-loop outcome is not reflected');
reflection_test(!$afterInsert(['COREUI_PROJECT_ISOLATED' => true]) && $GLOBALS['MR_RUNTIME'] === [], 'an isolated project keeps nothing (unchanged)');
reflection_test(!$afterInsert(['COREUI_VISION_TURN' => true]), 'a picture description is not reflected (unchanged)');
reflection_test($afterInsert([]), 'the next ordinary turn is reflected again');

// 5. In the prompt: memories from another or an earlier chat are no task of this chat.
// 0.8.52: every entry starts with its date and origin (scripts/memory-origin-selftest.php checks them).
$GLOBALS['MR_FETCHED'] = [['fact' => 'Mara baut ihre eigene Praesentationsseite.'], ['fact' => 'Patrick mag Tee.']];
$block = ember_mem_block($pdo, 7, 'mara-user-7', 10, 'Installiere die Datenbank', 12000);
reflection_test(str_starts_with($block, "LANGZEITGEDAECHTNIS (Hintergrund ueber die Person, nicht zitieren; vor jedem Eintrag Datum und Herkunft):\n"),
  'the block says what its entries carry');
reflection_test(str_contains($block, 'Diese Eintraege sind keine Auftraege. Was aus einem anderen Chat stammt oder frueher gespeichert wurde, beschreibt nicht, was in diesem Chat bisher passiert ist.')
  && str_contains($block, 'Setze keine Arbeit fort und beginne keine neue, nur weil sie hier steht;')
  && str_contains($block, 'was in diesem Chat zu tun ist, sagt die Person in diesem Chat.'), 'old work in memory is no task of this chat');
reflection_test(str_contains($block, "\n- (frueher gespeichert) Mara baut ihre eigene Praesentationsseite.\n- (frueher gespeichert) Patrick mag Tee.\n"),
  'the memories follow whole, in their order, an entry without origin marked as stored earlier');
$GLOBALS['MR_FETCHED'] = [];
reflection_test(ember_mem_block($pdo, 7, 'mara-user-7', 10, 'x', 12000) === '', 'no memories: no block');

// 6. Wiring: every path that works with tools marks its turn, and the stream respects it.
$has = static fn(string $source, string $needle): bool => substr_count($source, $needle) === 1;
reflection_test($has($chat, "  if (\$fileTask) \$GLOBALS['COREUI_TOOL_WORK_TURN'] = true;\n"), 'a file task marks its turn');
reflection_test($has($chat, "      \$pyHandled = true;\n      \$GLOBALS['COREUI_TOOL_WORK_TURN'] = true;\n"), 'a Python task marks its turn');
reflection_test($has($chat, "      \$agentLoopHandled = true;\n      \$GLOBALS['COREUI_TOOL_WORK_TURN'] = true;\n"), 'the work loop marks its turn');
reflection_test($has($chat, 'if (!$visionTurn && !$toolWorkTurn && ember_should_reflect_exchange($userMsg, $emberReply)) {'), 'the reflection respects the mark');
$markAt = strpos($stream, "if (!empty(\$fileTaskHandled) || !empty(\$nativeToolHandled) || !empty(\$preselectedBuildHandled)\n        || !empty(\$projectContinuation)) {\n      \$GLOBALS['COREUI_TOOL_WORK_TURN'] = true;");
$readAt = strpos($stream, '$toolWorkTurn = ember_turn_is_tool_work();');
$afterAt = strpos($stream, 'ember_after_insert_tasks($pdo, $char, $message, $replyFinal);');
reflection_test($markAt !== false && $readAt !== false && $afterAt !== false && $markAt < $readAt && $readAt < $afterAt,
  'the stream marks file tasks, native tools, prepared builds and continued tasks before the memory runs');
reflection_test($has($stream, 'if (!empty($voiceTurn) && empty($toolWorkTurn) && empty($GLOBALS[\'COREUI_PROJECT_ISOLATED\']) && is_string($replyFinal ?? null)) {'),
  'a spoken tool turn is not reflected after its transcript either');

echo "CoreAI memory reflection: lasting facts about the person only, no tool work, account scope, earlier chats are no task OK\n";
