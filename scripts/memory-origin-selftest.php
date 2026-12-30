<?php
declare(strict_types=1);
// CoreAI 0.8.52: where a memory comes from and when it was last confirmed (migration 060).
//   php scripts/memory-origin-selftest.php
// Each new memory records the chat it was noted in. In the prompt every entry starts with its date
// and origin ("28.11.2026, aus einem anderen Chat"); the most important memories always come along
// and matches for the message are a supplement. Settings > Memory shows date and origin with a link
// to the chat. Deleting a chat can take its memories along, only when the person ticks it.
// Also fixed: a confirmed memory was never updated (the old UPDATE lost a comma).
// Offline: the real functions loaded from chat.php, a fake database and the wiring. A second run
// checks a database without migration 060. With a database (api/config.local.php, or
// COREUI_SELFTEST_DB=1 with COREUI_DB_* set; COREUI_SELFTEST_DB=0 skips it): store, confirm, keep a
// person's own entry, delete a chat's memories, the prompt and Settings, all rolled back.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
$mode = (string)($argv[1] ?? '');

function origin_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Memory origin FAIL: {$why}\n"); exit(1); }
}

/** Loads the named functions from api/chat.php without booting the endpoint. */
function origin_load(string $root, array $wanted): void {
  $tokens = token_get_all((string)file_get_contents($root . '/api/chat.php'));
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
  $missing = array_diff($wanted, $found);
  origin_test($missing === [], 'memory functions found in chat.php (' . implode(', ', $missing) . ')');
}

const ORIGIN_STORE_FUNCTIONS = ['ember_mem_chat_session_set', 'ember_mem_chat_session', 'ember_mem_select_cols',
  'ember_mem_origin_label', 'ember_mem_pick', 'ember_mem_block', 'ember_mem_store', 'ember_mem_caps',
  'ember_mem_is_text_type', 'ember_mem_fact_safe', 'ember_mem_fact_looks_ephemeral', 'ember_mem_fit_facts'];

// ---------------------------------------------------------------------------------------------------
// A real database (run as its own process: the schema cache of ember_mem_caps is per process).
// ---------------------------------------------------------------------------------------------------
if ($mode === '--database') {
  require_once $root . '/api/config.php';
  require_once $root . '/api/helpers.php';
  require_once $root . '/api/db.php';
  require_once $root . '/api/console_session_store.php';
  function ember_memory_enabled(): bool { return true; }
  function ember_tz(): string { return 'Europe/Berlin'; }
  // 0.9.64: the fetches read their scope from ember_mem_scope (Mara here: no personal TCI is bound).
  origin_load($root, array_merge(ORIGIN_STORE_FUNCTIONS, ['ember_mem_fetch', 'ember_mem_fetch_relevant', 'ember_lore_query_terms', 'ember_msg_lower',
    'ember_mem_scope', 'ember_mem_bind_scope']));
  $pdo = stu_pdo();
  origin_test(coreui_memory_origin_ready($pdo), 'migration 060 is applied (source_kind, source_session_id)');
  $row = static function (int $id) use ($pdo): array {
    $st = $pdo->prepare('SELECT relevance, source_kind, source_session_id, UNIX_TIMESTAMP(updated_at) AS ts FROM ember_memories WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
  };
  $idOf = static function (int $uid, string $fact) use ($pdo): int {
    $st = $pdo->prepare("SELECT id FROM ember_memories WHERE scope = 'user' AND user_id = ? AND fact = ?");
    $st->execute([$uid, $fact]);
    return (int)$st->fetchColumn();
  };
  $pdo->beginTransaction();
  try {
    $uid = random_int(1500000000, 1900000000);
    $other = $uid + 1;
    foreach ([$uid, $other] as $id) {
      $pdo->prepare('INSERT INTO stu_users (id, username, is_guest, permission_level, created_at) VALUES (?, ?, 0, 4, NOW())')
        ->execute([$id, 'origin-' . bin2hex(random_bytes(4)) . '@coreui.invalid']);
    }
    $chatA = (string)coreui_console_session_create($pdo, $uid, 'Teeküche')['id'];
    $chatB = (string)coreui_console_session_create($pdo, $uid, 'Kaffeeplanung')['id'];

    // Noted in chat A, then confirmed in chat B: the fixed UPDATE raises the relevance, moves the
    // origin to B and renews the date (the old statement failed and left the row as it was).
    ember_mem_chat_session_set($chatA);
    ember_mem_store($pdo, $uid, '', 'Lena mag gruenen Tee.', 9, 'user');
    $tea = $idOf($uid, 'Lena mag gruenen Tee.');
    $r = $row($tea);
    origin_test($tea > 0 && ($r['source_kind'] ?? '') === 'chat' && ($r['source_session_id'] ?? '') === $chatA && (int)$r['relevance'] === 9,
      'a new memory records the chat it was noted in');
    $pdo->prepare('UPDATE ember_memories SET updated_at = updated_at - INTERVAL 3 DAY WHERE id = ?')->execute([$tea]);
    $old = (int)$row($tea)['ts'];
    ember_mem_chat_session_set($chatB);
    ember_mem_store($pdo, $uid, '', 'Lena mag gruenen Tee.', 5, 'user');
    $r = $row($tea);
    origin_test((int)$r['relevance'] === 10 && $r['source_session_id'] === $chatB && (int)$r['ts'] > $old + 86400
      && $idOf($uid, 'Lena mag gruenen Tee.') === $tea, 'a confirmed memory is updated: relevance, date and the confirming chat');

    // An entry the person made stays theirs when Mara notes the same again.
    $pdo->prepare("UPDATE ember_memories SET source_kind = 'manual', source_session_id = NULL WHERE id = ?")->execute([$tea]);
    ember_mem_chat_session_set($chatA);
    ember_mem_store($pdo, $uid, '', 'Lena mag gruenen Tee.', 5, 'user');
    $r = $row($tea);
    origin_test($r['source_kind'] === 'manual' && $r['source_session_id'] === null, 'a manual entry keeps its origin');

    // Deleting chat A's memories: only the account's own entries from chat A.
    ember_mem_store($pdo, $uid, '', 'Lena wohnt in Koeln.', 6, 'user');
    $pdo->prepare("INSERT INTO ember_memories (fact, relevance, scope, user_id, character_id, fact_hash, source_kind, source_session_id) VALUES (?, 5, 'global', NULL, NULL, ?, 'chat', ?)")
      ->execute(['Globaler Testfakt ' . $uid, md5('g' . $uid), $chatA]);
    $global = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO ember_memories (fact, relevance, scope, user_id, character_id, fact_hash, source_kind, source_session_id) VALUES (?, 5, 'user', ?, NULL, ?, 'chat', ?)")
      ->execute(['Fremder Testfakt ' . $uid, $other, md5('o' . $uid), $chatA]);
    $foreign = (int)$pdo->lastInsertId();
    origin_test(coreui_memory_origin_chat_count($pdo, $uid, $chatA) === 1, 'the delete dialog counts the chat\'s own memories');
    origin_test(coreui_memory_origin_delete_chat($pdo, $uid, $chatA) === 1 && $idOf($uid, 'Lena wohnt in Koeln.') === 0,
      'the chat\'s memory is deleted');
    origin_test($row($global) !== [] && $row($foreign) !== [] && $row($tea) !== [], 'global memories, other accounts and manual entries stay');

    // The real delete of a chat (as the chat menu sends it): its memories only when ticked.
    $chatC = (string)coreui_console_session_create($pdo, $uid, 'Umzug')['id'];
    $chatD = (string)coreui_console_session_create($pdo, $uid, 'Urlaub')['id'];
    ember_mem_chat_session_set($chatC);
    ember_mem_store($pdo, $uid, '', 'Lena zieht im Fruehjahr um.', 6, 'user');
    ember_mem_chat_session_set($chatD);
    ember_mem_store($pdo, $uid, '', 'Lena reist gern nach Norwegen.', 6, 'user');
    coreui_console_session_archive($pdo, $uid, $chatC);
    coreui_console_session_archive($pdo, $uid, $chatD);
    $withMemories = coreui_console_session_delete_tx($pdo, $uid, $chatC, true);
    $without = coreui_console_session_delete_tx($pdo, $uid, $chatD);
    origin_test(($withMemories['memories_deleted'] ?? null) === 1 && $idOf($uid, 'Lena zieht im Fruehjahr um.') === 0,
      'deleting a chat with the box ticked deletes its memories');
    origin_test(($without['memories_deleted'] ?? null) === 0 && $idOf($uid, 'Lena reist gern nach Norwegen.') > 0,
      'without the box they stay');

    // The prompt: date and origin, read through the real queries.
    ember_mem_chat_session_set($chatB);
    ember_mem_store($pdo, $uid, '', 'Lena trinkt morgens Kaffee.', 10, 'user');
    $today = (new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin')))->format('d.m.Y');
    $block = ember_mem_block($pdo, $uid, '', 20, 'Was trinkt Lena morgens? Kaffee?', 12000);
    origin_test(str_contains($block, "\n- ({$today}, aus diesem Chat) Lena trinkt morgens Kaffee.\n")
      && str_contains($block, "\n- ({$today}, von der Person selbst eingetragen) Lena mag gruenen Tee.\n"),
      'the prompt shows today\'s date and the origin of each memory');
    ember_mem_chat_session_set($chatA);
    origin_test(str_contains(ember_mem_block($pdo, $uid, '', 20, '', 12000), "- ({$today}, aus einem anderen Chat) Lena trinkt morgens Kaffee."),
      'seen from another chat');

    // Settings > Memory: the chat a memory comes from, with its title.
    $st = $pdo->prepare("SELECT id, fact, scope, source_kind, source_session_id FROM ember_memories WHERE scope = 'user' AND user_id = ? ORDER BY id");
    $st->execute([$uid]);
    $items = coreui_memory_origin_annotate($pdo, $uid, $st->fetchAll(PDO::FETCH_ASSOC));
    $coffee = array_values(array_filter($items, static fn(array $i): bool => $i['fact'] === 'Lena trinkt morgens Kaffee.'))[0] ?? [];
    origin_test(($coffee['origin'] ?? null) === ['kind' => 'chat', 'chat' => ['id' => $chatB, 'title' => 'Kaffeeplanung', 'archived' => false], 'chat_deleted' => false],
      'Settings get the chat title for the link');
  } finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
  }
  echo "database OK\n";
  exit(0);
}

// ---------------------------------------------------------------------------------------------------
// Offline: a fake database.
// ---------------------------------------------------------------------------------------------------
require_once $root . '/api/helpers.php';
require_once $root . '/api/memory_origin.php';

$GLOBALS['MO_TZ'] = 'Europe/Berlin';
$GLOBALS['MO_TOP'] = [];
$GLOBALS['MO_HITS'] = [];
$GLOBALS['MO_RELEVANT_CALLS'] = 0;
// Declared at run time (inside a block): the database run above declares the real ones instead.
if ($mode !== '--database') {
  function ember_memory_enabled(): bool { return true; }
  function ember_tz(): string { return $GLOBALS['MO_TZ']; }
  function ember_mem_fetch(PDO $pdo, int $uid, string $characterId, int $limit = 10): array { return $GLOBALS['MO_TOP']; }
  function ember_mem_fetch_relevant(PDO $pdo, int $uid, string $characterId, string $query, int $limit = 10): array {
    $GLOBALS['MO_RELEVANT_CALLS']++;
    return $GLOBALS['MO_HITS'];
  }
}

final class OriginFakeStatement extends PDOStatement {
  private array $rows = [];
  private int $affected = 0;
  public function __construct(private OriginFakePDO $db, private string $sql) {}
  public function execute(?array $params = null): bool {
    $sql = $this->sql;
    $params = $params ?? [];
    $this->db->log[] = ['sql' => $sql, 'params' => $params];
    if (str_starts_with($sql, 'SHOW COLUMNS FROM ember_memories')) {
      foreach ($this->db->columns as $field => $type) $this->rows[] = ['Field' => $field, 'Type' => $type];
    } elseif (str_starts_with($sql, 'SELECT source_kind, source_session_id FROM ember_memories LIMIT 0')) {
      if (!$this->db->originReady) throw new PDOException("Unknown column 'source_kind'");
    } elseif (str_starts_with($sql, 'SELECT id, relevance FROM ember_memories WHERE scope=?')) {
      if ($this->db->existing) $this->rows[] = $this->db->existing;
    } elseif (str_starts_with($sql, 'SELECT id, title, archived_at FROM stu_console_sessions')) {
      $uid = (int)($params[0] ?? 0);
      foreach (array_slice($params, 1) as $id) {
        $chat = $this->db->sessions[$id] ?? null;
        if ($chat && $chat['user_id'] === $uid) $this->rows[] = ['id' => $id, 'title' => $chat['title'], 'archived_at' => $chat['archived_at']];
      }
    } elseif (str_starts_with($sql, 'SELECT COUNT(*) FROM ember_memories')) {
      $this->rows[] = ['n' => $this->db->countResult];
    } elseif (str_starts_with($sql, 'DELETE FROM ember_memories')) {
      $this->affected = $this->db->deleteResult;
    }
    return true;
  }
  public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
    return array_shift($this->rows) ?? false;
  }
  public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
    $rows = $this->rows; $this->rows = []; return $rows;
  }
  public function fetchColumn(int $column = 0): mixed {
    $row = array_shift($this->rows);
    return $row === null ? false : array_values($row)[$column];
  }
  public function rowCount(): int { return $this->affected; }
}
final class OriginFakePDO extends PDO {
  public array $log = [];
  public array $columns = [];
  public bool $originReady = true;
  public ?array $existing = null;
  public array $sessions = [];
  public int $countResult = 0;
  public int $deleteResult = 0;
  public function __construct(bool $withOrigin) {
    $this->originReady = $withOrigin;
    $this->columns = ['id' => 'bigint unsigned', 'fact' => 'text', 'relevance' => 'int', 'scope' => "enum('global','user','character')",
      'user_id' => 'bigint unsigned', 'character_id' => 'varchar(64)'];
    if ($withOrigin) $this->columns += ['source_kind' => 'varchar(16)', 'source_session_id' => 'varchar(40)'];
    $this->columns += ['fact_hash' => 'char(32)', 'created_at' => 'datetime', 'updated_at' => 'datetime', 'last_used_at' => 'datetime'];
  }
  public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
    $st = new OriginFakeStatement($this, $query); $st->execute(); return $st;
  }
  public function prepare(string $query, array $options = []): PDOStatement|false {
    return new OriginFakeStatement($this, $query);
  }
  public function last(string $prefix): ?array {
    foreach (array_reverse($this->log) as $entry) if (str_starts_with($entry['sql'], $prefix)) return $entry;
    return null;
  }
}

origin_load($root, ORIGIN_STORE_FUNCTIONS);

// A database without migration 060 (own process, the schema cache of ember_mem_caps is per process).
if ($mode === '--legacy-schema') {
  $pdo = new OriginFakePDO(false);
  ember_mem_chat_session_set('cs_here0001');
  ember_mem_store($pdo, 7, '', 'Lena mag gruenen Tee.', 5, 'user');
  $insert = $pdo->last('INSERT INTO ember_memories');
  origin_test($insert !== null && !str_contains($insert['sql'], 'source_') && !array_key_exists(':skind', $insert['params']),
    'without migration 060 a memory is stored as before');
  $pdo->existing = ['id' => 41, 'relevance' => 5];
  ember_mem_store($pdo, 7, '', 'Lena mag gruenen Tee.', 5, 'user');
  $update = $pdo->last('UPDATE ember_memories');
  origin_test(($update['sql'] ?? '') === 'UPDATE ember_memories SET relevance=?, updated_at=NOW(), last_used_at=NOW(), fact=? WHERE id=?'
    && $update['params'] === [6, 'Lena mag gruenen Tee.', 41], 'without migration 060 a confirmation is a valid update');
  origin_test(!str_contains(ember_mem_select_cols(ember_mem_caps($pdo)), 'source_'), 'and the queries read no origin');
  $before = count($pdo->log);
  origin_test(!coreui_memory_origin_ready($pdo) && coreui_memory_origin_chat_count($pdo, 7, 'cs_here0001') === 0
    && coreui_memory_origin_delete_chat($pdo, 7, 'cs_here0001') === 0
    && $pdo->last('DELETE FROM ember_memories') === null && $pdo->last('SELECT COUNT(*)') === null,
    'without migration 060 a chat has no memories to count or delete');
  $items = coreui_memory_origin_annotate($pdo, 7, [['id' => 1, 'fact' => 'x', 'scope' => 'user']]);
  origin_test(($items[0]['origin'] ?? null) === ['kind' => 'unknown'] && $pdo->last('SELECT id, title') === null, 'Settings show an unknown origin');
  echo "legacy OK\n";
  exit(0);
}

$pdo = new OriginFakePDO(true);

// 1. The chat of the request.
ember_mem_chat_session_set('cs_here0001');
origin_test(ember_mem_chat_session() === 'cs_here0001', 'the chat of this request is kept');
foreach (['', '../etc/passwd', 'cs short', str_repeat('a', 41), null] as $bad) {
  ember_mem_chat_session_set($bad);
  origin_test(ember_mem_chat_session() === '', 'an invalid chat id is never recorded: ' . var_export($bad, true));
}

// 2. Date and origin of one memory.
$late = gmmktime(23, 30, 0, 11, 27, 2026); // 28.11.2026 00:30 in Berlin
$label = static fn(array $row, string $chat = 'cs_here0001', string $tz = 'Europe/Berlin'): string => ember_mem_origin_label($row, $chat, $tz);
origin_test($label(['updated_ts' => $late, 'scope' => 'user', 'source_kind' => 'chat', 'source_session_id' => 'cs_here0001'])
  === '28.11.2026, aus diesem Chat', 'from this chat, dated in the person\'s zone');
origin_test($label(['updated_ts' => $late, 'scope' => 'user', 'source_kind' => 'chat', 'source_session_id' => 'cs_here0001'], 'cs_here0001', 'UTC')
  === '27.11.2026, aus diesem Chat', 'the zone decides the day');
origin_test($label(['updated_ts' => (string)$late . '.000000', 'scope' => 'user', 'source_kind' => 'chat', 'source_session_id' => 'cs_else0001'])
  === '28.11.2026, aus einem anderen Chat', 'from another chat (timestamp as MariaDB sends it)');
origin_test($label(['updated_ts' => $late, 'scope' => 'user', 'source_kind' => 'chat', 'source_session_id' => 'cs_here0001'], '')
  === '28.11.2026, aus einem anderen Chat', 'outside a chat every chat is another one');
origin_test($label(['updated_ts' => $late, 'scope' => 'user', 'source_kind' => 'chat', 'source_session_id' => null])
  === '28.11.2026, aus einem anderen Chat', 'a chat that is not known');
origin_test($label(['updated_ts' => $late, 'scope' => 'user', 'source_kind' => 'manual']) === '28.11.2026, von der Person selbst eingetragen', 'entered by the person');
origin_test($label(['updated_ts' => $late, 'scope' => 'user', 'source_kind' => 'admin']) === '28.11.2026, von einem Admin eingetragen', 'entered by an admin');
origin_test($label(['updated_ts' => $late, 'scope' => 'user']) === '28.11.2026, frueher gespeichert', 'an entry from before 0.8.52');
origin_test($label(['updated_ts' => $late, 'scope' => 'global', 'source_kind' => 'chat', 'source_session_id' => 'cs_here0001'])
  === '28.11.2026, fuer alle Konten hinterlegt', 'a global memory is named as such');
origin_test($label(['created_ts' => $late, 'scope' => 'user', 'source_kind' => 'manual']) === '28.11.2026, von der Person selbst eingetragen',
  'without a confirmation date: the day it was stored');
origin_test($label(['scope' => 'user', 'source_kind' => 'manual']) === 'von der Person selbst eingetragen', 'without any date: the origin alone');
origin_test($label(['updated_ts' => $late, 'scope' => 'user'], 'cs_here0001', 'Nowhere/Invalid') === '27.11.2026, frueher gespeichert',
  'an unknown zone falls back to UTC');

// 3. Which memories come along: the top ones always, matches as a supplement.
$top = [];
for ($i = 1; $i <= 6; $i++) $top[] = ['id' => $i, 'fact' => "Top {$i}"];
$ids = static fn(array $rows): array => array_map(static fn(array $r): int => (int)$r['id'], $rows);
$hits = [['id' => 9, 'fact' => 'Treffer 9', '_hits' => 2], ['id' => 2, 'fact' => 'Top 2', '_hits' => 1], ['id' => 10, 'fact' => 'Treffer 10', '_hits' => 1]];
origin_test($ids(ember_mem_pick($top, $hits, 4)) === [1, 2, 9, 10], 'half the places for the top memories, then matches, no duplicates');
origin_test($ids(ember_mem_pick($top, $hits, 5)) === [1, 2, 3, 9, 10], 'an odd limit rounds the top part up');
origin_test($ids(ember_mem_pick($top, [], 4)) === [1, 2, 3, 4], 'no matches: the top memories fill the places');
origin_test($ids(ember_mem_pick($top, [['id' => 5, 'fact' => 'Top 5'], ['id' => 6, 'fact' => 'Top 6']], 3)) === [1, 2, 3],
  'the top fallback of the match query is not a match');
origin_test($ids(ember_mem_pick($top, $hits, 1)) === [1], 'a single place goes to the most important memory');
origin_test($ids(ember_mem_pick([], $hits, 4)) === [9, 2, 10], 'only matches when nothing else exists');
origin_test(array_column(ember_mem_pick([['fact' => 'A'], ['fact' => 'B']], [['fact' => 'A', '_hits' => 1], ['fact' => 'C', '_hits' => 1]], 4), 'fact')
  === ['A', 'B', 'C'], 'rows without an id are told apart by their text');

// 4. The block in the prompt.
ember_mem_chat_session_set('cs_here0001');
$GLOBALS['MO_TOP'] = [
  ['id' => 1, 'fact' => 'Lena mag gruenen Tee.', 'scope' => 'user', 'updated_ts' => $late, 'source_kind' => 'manual', 'source_session_id' => null],
  ['id' => 2, 'fact' => 'Lena arbeitet abends.', 'scope' => 'user', 'updated_ts' => $late, 'source_kind' => 'chat', 'source_session_id' => 'cs_here0001'],
  ['id' => 3, 'fact' => 'Mara baut ihre Praesentationsseite.', 'scope' => 'user', 'updated_ts' => $late - 86400 * 10],
  ['id' => 4, 'fact' => 'Test', 'scope' => 'user', 'updated_ts' => $late],
];
$GLOBALS['MO_HITS'] = [['id' => 7, 'fact' => 'Lena plant eine Datenbank fuer ihr Projekt.', 'scope' => 'user', 'updated_ts' => $late,
  'source_kind' => 'chat', 'source_session_id' => 'cs_else0001', '_hits' => 1]];
$GLOBALS['MO_RELEVANT_CALLS'] = 0;
$block = ember_mem_block($pdo, 7, '', 4, 'Installiere die Datenbank', 12000);
origin_test($block === "LANGZEITGEDAECHTNIS (Hintergrund ueber die Person, nicht zitieren; vor jedem Eintrag Datum und Herkunft):\n"
  . "Diese Eintraege sind keine Auftraege. Was aus einem anderen Chat stammt oder frueher gespeichert wurde, "
  . "beschreibt nicht, was in diesem Chat bisher passiert ist. "
  . "Setze keine Arbeit fort und beginne keine neue, nur weil sie hier steht; "
  . "was in diesem Chat zu tun ist, sagt die Person in diesem Chat. "
  . "Das Datum ist der Tag, an dem ein Eintrag zuletzt bestaetigt wurde; ein alter Eintrag kann ueberholt sein.\n"
  . "- (28.11.2026, von der Person selbst eingetragen) Lena mag gruenen Tee.\n"
  . "- (28.11.2026, aus diesem Chat) Lena arbeitet abends.\n"
  . "- (28.11.2026, aus einem anderen Chat) Lena plant eine Datenbank fuer ihr Projekt.\n"
  . "- (18.11.2026, frueher gespeichert) Mara baut ihre Praesentationsseite.\n",
  'the block: date and origin before every memory, the top ones first, matches after them, no test notes');
origin_test($GLOBALS['MO_RELEVANT_CALLS'] === 1, 'matches are looked up for the message');
$GLOBALS['MO_RELEVANT_CALLS'] = 0;
$quiet = ember_mem_block($pdo, 7, '', 4, '', 12000);
origin_test($GLOBALS['MO_RELEVANT_CALLS'] === 0 && !str_contains($quiet, 'Datenbank'), 'without a message only the top memories');
$GLOBALS['MO_TOP'] = [['id' => 1, 'fact' => 'Lena mag Tee.', 'scope' => 'user', 'updated_ts' => $late, 'source_kind' => 'chat', 'source_session_id' => 'cs_here0001']];
$GLOBALS['MO_HITS'] = [];
$entry = '(28.11.2026, aus diesem Chat) Lena mag Tee.';
$length = mb_strlen($entry, 'UTF-8');
origin_test(str_ends_with(ember_mem_block($pdo, 7, '', 4, '', $length), "\n- {$entry}\n") && ember_mem_block($pdo, 7, '', 4, '', $length - 1) === '',
  'date and origin count against the memory budget, a memory is never cut');
$GLOBALS['MO_TOP'] = [];
origin_test(ember_mem_block($pdo, 7, '', 4, 'Tee', 12000) === '', 'no memories: no block');

// 5. Storing: the chat is recorded, a confirmation moves it and keeps a person's own entry.
$pdo->log = [];
ember_mem_chat_session_set('cs_here0001');
ember_mem_store($pdo, 7, '', 'Lena mag gruenen Tee.', 5, 'user');
$insert = $pdo->last('INSERT INTO ember_memories');
origin_test(($insert['sql'] ?? '') === 'INSERT INTO ember_memories (scope,user_id,character_id,fact,fact_hash,relevance,source_kind,source_session_id) '
  . 'VALUES (:scope,:uid,:cid,:fact,:hash,:rel,:skind,:ssid)'
  && $insert['params'][':skind'] === 'chat' && $insert['params'][':ssid'] === 'cs_here0001' && $insert['params'][':uid'] === 7,
  'a new memory records its chat');
ember_mem_chat_session_set('');
ember_mem_store($pdo, 7, '', 'Lena mag Musik.', 5, 'user');
$insert = $pdo->last('INSERT INTO ember_memories');
origin_test($insert['params'][':skind'] === 'chat' && $insert['params'][':ssid'] === null, 'outside a chat: noted in a conversation, no chat');
$pdo->existing = ['id' => 41, 'relevance' => 5];
ember_mem_chat_session_set('cs_else0001');
ember_mem_store($pdo, 7, '', 'Lena mag gruenen Tee.', 4, 'user');
$update = $pdo->last('UPDATE ember_memories');
origin_test(($update['sql'] ?? '') === 'UPDATE ember_memories SET relevance=?, updated_at=NOW(), last_used_at=NOW(), fact=?, '
  . "source_session_id=IF(source_kind IS NULL OR source_kind='chat', ?, source_session_id), "
  . "source_kind=IF(source_kind IS NULL OR source_kind='chat', 'chat', source_kind) WHERE id=?"
  && $update['params'] === [6, 'Lena mag gruenen Tee.', 'cs_else0001', 41],
  'a confirmation is a valid update, moves a chat memory to the confirming chat and keeps manual and admin entries');
origin_test(!preg_match('~\)\s+fact=~', (string)$update['sql']), 'the comma before fact is back (it was lost since the first version)');
ember_mem_chat_session_set('');
ember_mem_store($pdo, 7, '', 'Lena mag gruenen Tee.', 4, 'user');
$update = $pdo->last('UPDATE ember_memories');
origin_test($update['sql'] === 'UPDATE ember_memories SET relevance=?, updated_at=NOW(), last_used_at=NOW(), fact=? WHERE id=?',
  'a confirmation outside a chat keeps the origin');
$pdo->existing = null;
origin_test(str_ends_with(ember_mem_select_cols(ember_mem_caps($pdo)), ', UNIX_TIMESTAMP(updated_at) AS updated_ts, UNIX_TIMESTAMP(created_at) AS created_ts, source_kind, source_session_id')
  && str_starts_with(ember_mem_select_cols(ember_mem_caps($pdo)), 'id, fact, relevance, scope'),
  'the memory queries read date and origin');

// 6. Counting and deleting a chat's memories: the account's own only.
$pdo->log = [];
$pdo->countResult = 3;
origin_test(coreui_memory_origin_chat_count($pdo, 7, 'cs_here0001') === 3, 'the chat\'s memories are counted');
$count = $pdo->last('SELECT COUNT(*) FROM ember_memories');
// 0.9.64: the account's own memories include those of its personal TCI (scope character, id tci_..., this account).
$own = "((scope = 'user' AND user_id = ?) OR (scope = 'character' AND character_id IN (SELECT id FROM stu_characters WHERE user_id = ?))"
  . " OR (scope = 'character' AND user_id = ? AND character_id LIKE 'tci!_%' ESCAPE '!'))";
origin_test($count['sql'] === "SELECT COUNT(*) FROM ember_memories WHERE source_kind = 'chat' AND source_session_id = ? AND " . $own
  && $count['params'] === ['cs_here0001', 7, 7, 7], 'counted: own memories noted in that chat');
$pdo->deleteResult = 2;
origin_test(coreui_memory_origin_delete_chat($pdo, 7, 'cs_here0001') === 2, 'the chat\'s memories are deleted');
$delete = $pdo->last('DELETE FROM ember_memories');
origin_test($delete['sql'] === "DELETE FROM ember_memories WHERE source_kind = 'chat' AND source_session_id = ? AND " . $own
  && $delete['params'] === ['cs_here0001', 7, 7, 7], 'deleted: own memories noted in that chat, never global or another account\'s');
$pdo->log = [];
origin_test(coreui_memory_origin_delete_chat($pdo, 0, 'cs_here0001') === 0 && coreui_memory_origin_delete_chat($pdo, 7, '') === 0
  && $pdo->log === [], 'no account or no chat: nothing is touched');
foreach (['chat' => 'chat', ' Manual ' => 'manual', 'admin' => 'admin', 'global' => '', '' => '', 'x' => ''] as $raw => $want) {
  origin_test(coreui_memory_origin_kind($raw) === $want, "kind '{$raw}'");
}

// 7. Settings > Memory: the origin of each entry.
$pdo->sessions = [
  'cs_here0001' => ['user_id' => 7, 'title' => 'Teeküche', 'archived_at' => null],
  'cs_arch0001' => ['user_id' => 7, 'title' => 'Altes Projekt', 'archived_at' => '2026-11-30 10:00:00'],
  'cs_else0001' => ['user_id' => 8, 'title' => 'Fremder Chat', 'archived_at' => null],
];
$items = coreui_memory_origin_annotate($pdo, 7, [
  ['id' => 1, 'source_kind' => 'chat', 'source_session_id' => 'cs_here0001'],
  ['id' => 2, 'source_kind' => 'chat', 'source_session_id' => 'cs_arch0001'],
  ['id' => 3, 'source_kind' => 'chat', 'source_session_id' => 'cs_else0001'],
  ['id' => 4, 'source_kind' => 'chat', 'source_session_id' => 'cs_gone0001'],
  ['id' => 5, 'source_kind' => 'chat', 'source_session_id' => null],
  ['id' => 6, 'source_kind' => 'manual', 'source_session_id' => null],
  ['id' => 7, 'source_kind' => 'admin', 'source_session_id' => null],
  ['id' => 8, 'source_kind' => null, 'source_session_id' => null],
]);
$origins = array_column($items, 'origin');
origin_test($origins === [
  ['kind' => 'chat', 'chat' => ['id' => 'cs_here0001', 'title' => 'Teeküche', 'archived' => false], 'chat_deleted' => false],
  ['kind' => 'chat', 'chat' => ['id' => 'cs_arch0001', 'title' => 'Altes Projekt', 'archived' => true], 'chat_deleted' => false],
  ['kind' => 'chat', 'chat' => null, 'chat_deleted' => true],
  ['kind' => 'chat', 'chat' => null, 'chat_deleted' => true],
  ['kind' => 'chat', 'chat' => null, 'chat_deleted' => false],
  ['kind' => 'manual'],
  ['kind' => 'admin'],
  ['kind' => 'unknown'],
], 'each origin as Settings show it; another account\'s chat is never named');
origin_test(!array_key_exists('source_session_id', $items[0]) && !array_key_exists('source_kind', $items[0]), 'raw origin columns are not sent');
$lookup = $pdo->last('SELECT id, title, archived_at FROM stu_console_sessions');
origin_test($lookup['sql'] === 'SELECT id, title, archived_at FROM stu_console_sessions WHERE user_id = ? AND id IN (?,?,?,?)'
  && $lookup['params'] === [7, 'cs_here0001', 'cs_arch0001', 'cs_else0001', 'cs_gone0001'], 'chat titles only from the account\'s own chats');

// 8. Wiring.
$read = static fn(string $file): string => (string)file_get_contents($root . '/' . $file);
$once = static fn(string $source, string $needle): bool => substr_count($source, $needle) === 1;
$before = static function (string $source, string $first, string $second): bool {
  $a = strpos($source, $first);
  $b = $a === false ? false : strpos($source, $second, $a);
  return $a !== false && $b !== false;
};
$chat = $read('api/chat.php');
// 0.9.64: between the two, a paused personal TCI refuses the message (api/personal_tci_store.php).
origin_test($before($chat, "      coreui_console_session_require(\$pdo, (int)\$uid, \$consoleSessionId);\n    } catch (Throwable \$e) {\n      stu_json(['ok'=>false,'error'=>'session_not_found'], 404);\n    }\n"
  . "    // 0.9.64: a paused personal TCI (or one switched off by the owner) takes no new message.\n"
  . "    \$tciRefusal = function_exists('coreui_tci_current') ? coreui_tci_turn_refusal(\$pdo, coreui_tci_current()) : '';\n"
  . "    if (\$tciRefusal !== '') stu_json(['ok'=>false,'error'=>\$tciRefusal], \$tciRefusal === 'tci_not_found' ? 404 : 409);\n"
  . "    // 0.8.52: memories noted in this turn record this chat; the memory block marks its own entries.\n    ember_mem_chat_session_set(\$consoleSessionId);\n",
  'ember_after_insert_tasks($pdo, $char, $message, $reply);'), 'a chat message records its chat before the answer is reflected');
$stream = $read('api/console_stream.php');
origin_test($before($stream, "  coreui_console_session_require(\$pdo, (int)\$uid, \$sessionId, true);\n"
  . "  // 0.9.64: a paused personal TCI (or one switched off by the owner) does not answer.\n"
  . "  \$tciRefusal = function_exists('coreui_tci_current') ? coreui_tci_turn_refusal(\$pdo, coreui_tci_current()) : '';\n"
  . "  if (\$tciRefusal !== '') {\n    sse_send('error', ['error' => \$tciRefusal]);\n    exit;\n  }\n"
  . "  // 0.8.52: memories noted in this turn record this chat; the memory block marks its own entries.\n  ember_mem_chat_session_set(\$sessionId);\n",
  'ember_after_insert_tasks($pdo, $char, $message, $replyFinal);'), 'the stream records its chat before the answer is reflected');
$live = $read('api/voice_live.php');
origin_test($before($live, "// 0.8.52: memories from this call record this chat; the memory block marks its own entries.\nember_mem_chat_session_set(\$sessionId);\n",
  "if (\$action === 'end') {"), 'a live call records its chat before its memories');
$store = $read('api/console_session_store.php');
origin_test($once($store, "require_once __DIR__ . '/memory_origin.php';")
  && $once($store, 'function coreui_console_session_delete_tx(PDO $pdo, int $uid, string $sessionId, bool $deleteMemories = false): array {')
  && $before($store, "  if (\$deleteMemories) \$counts['memories_deleted'] = coreui_memory_origin_delete_chat(\$pdo, \$uid, \$sessionId);\n",
    "'DELETE FROM stu_console_sessions WHERE id=? AND user_id=? AND archived_at IS NOT NULL LIMIT 1'")
  && $once($store, "    'memories_deleted' => 0,\n")
  && $once($store, '$result = coreui_console_session_delete_tx($pdo, $uid, $sessionId, $deleteMemories);'),
  'a chat\'s memories go only on request, inside the delete transaction');
$sessions = $read('api/console_sessions.php');
origin_test($once($sessions, "\$deleted = coreui_console_session_delete(\$pdo, (int)\$uid, \$sessionId, !empty(\$body['delete_memories']));")
  && $once($sessions, "if (\$action === 'memories') stu_json(['ok'=>true, 'id'=>\$readId, 'count'=>coreui_memory_origin_chat_count(\$pdo, (int)\$uid, \$readId)]);")
  && $once($sessions, "if (in_array(\$action, ['files', 'search', 'export', 'memories'], true) && \$method === 'GET') {"),
  'the chat menu asks for the count and passes the choice on');
origin_test(str_contains($read('api/data_controls_store.php'), '$result = coreui_console_session_delete($pdo, $uid, $id);'),
  'deleting every chat under Data controls keeps memories (they have their own delete under Memory)');
$memories = $read('api/memories.php');
origin_test($once($memories, "require_once __DIR__ . '/memory_origin.php';")
  && $once($memories, "VALUES (?, ?, ?, ?, ?, ?, NOW(), 'manual')")
  && $once($memories, ", source_kind = 'manual', source_session_id = NULL")
  && $once($memories, "'items' => coreui_memory_origin_annotate(\$pdo, \$uid, \$items)")
  && $once($memories, 'UNIX_TIMESTAMP(created_at) AS created_ts, UNIX_TIMESTAMP(updated_at) AS updated_ts'),
  'Settings > Memory: entries made there are the person\'s, the list carries date and origin');
origin_test($once($read('api/admin.php'), "VALUES (?, ?, ?, ?, ?, ?, NOW(), 'admin')"), 'Admin Core entries are marked');
origin_test($once($read('api/account_export_store.php'), "(coreui_memory_origin_ready(\$pdo) ? ',source_kind,source_session_id' : '')"), 'the account export carries the origin');
$migration = $read('database/migrations/060_memory_origin.sql');
origin_test(str_contains($migration, 'ADD COLUMN IF NOT EXISTS source_kind VARCHAR(16) NULL AFTER character_id')
  && str_contains($migration, 'ADD COLUMN IF NOT EXISTS source_session_id VARCHAR(40) NULL AFTER source_kind')
  && str_contains($migration, 'ADD INDEX IF NOT EXISTS idx_memory_source_session (source_session_id)')
  && str_contains($migration, "INSERT INTO stu_schema_migrations (version) VALUES ('060_memory_origin')")
  && !preg_match('~\b(DROP|DELETE\s+FROM|UPDATE\s+ember_memories|MODIFY|CHANGE)\b~i', $migration), 'migration 060 only adds, existing memories stay as they are');
$app = $read('app.html');
origin_test($once($app, '<label class="chat-dialog-check" id="chatDeleteMemories" hidden><input id="chatDeleteMemoriesBox" type="checkbox" />'),
  'the delete dialog has the memory box, hidden and not ticked');
$menu = $read('js/coreui-chat-menu.js');
origin_test($once($menu, "get({action: 'memories', id: chat.id})") && $once($menu, 'delete_memories: withMemories}')
  && $once($menu, 'box.checked = false;'), 'the chat menu asks, never ticks in advance and sends the choice');
$settings = $read('js/settings.js');
origin_test($once($settings, "link.href = './app.html?session=' + encodeURIComponent(chat.id);")
  && $once($settings, 'body.appendChild(memoryOrigin(item));'), 'Settings > Memory link the chat');

// 9. A database without migration 060 and, where configured, a real database.
foreach (['--legacy-schema' => 'legacy OK'] as $flag => $want) {
  $out = []; $code = 1;
  exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $flag . ' 2>&1', $out, $code);
  origin_test($code === 0 && trim(implode("\n", $out)) === $want, "{$flag}: " . trim(implode(' ', $out)));
}
$dbWanted = getenv('COREUI_SELFTEST_DB') !== '0'
  && (is_file($root . '/api/config.local.php') || getenv('COREUI_SELFTEST_DB') === '1');
if (!$dbWanted) {
  echo "CoreAI memory origin: date and origin in the prompt, top memories first, chat recorded and confirmed, delete with the chat on request, Settings and wiring OK (no database here)\n";
  exit(0);
}
$out = []; $code = 1;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --database 2>&1', $out, $code);
origin_test($code === 0 && trim(implode("\n", $out)) === 'database OK', 'database: ' . trim(implode(' ', $out)));
echo "CoreAI memory origin: date and origin in the prompt, top memories first, chat recorded and confirmed, delete with the chat on request, Settings and wiring OK (database checked, rolled back)\n";
