<?php
declare(strict_types=1);

/*
 * 0.9.8 (#453): leftovers of accounts that no longer exist.
 *
 * Versions before 0.9.0 deleted an account without everything that points at it without a foreign key
 * (chats, messages, jobs, uploads, memories and more, see api/account_data_map.php), and before 0.9.3 its
 * folders (var/console_media/archives/<id>, var/voice_cache/<id>) were not queued for erasure. Such rows and
 * folders still name an account number nobody has any more.
 *
 * The report counts them: numbers only, never an account number, a name or a content. The owner starts the
 * clean-up in Admin Core > Audit with a confirmation. Each account number goes through the same tested
 * removal as an account deletion (coreui_account_delete_contents_tx), after a check under a lock that the
 * account is still absent and nothing of it is running; its files go through the durable erasure queue
 * (migration 070), never deleted by PHP. One batch is one transaction with its summary audit entry.
 */

require_once __DIR__ . '/account_data_map.php';
require_once __DIR__ . '/account_delete.php';

/** Account numbers handled per request; the page asks again with the cursor until the run is done. */
const COREUI_ACCOUNT_ORPHAN_BATCH = 10;
/** Columns that hold an account number (the same rule as the data map self test; character ids are not). */
const COREUI_ACCOUNT_ORPHAN_COLUMN = '~^(user_id|recipient_uid|trigger_user_id|actor_user_id|sender_user_id|uploader_user_id|granted_by|updated_by|[a-z_]+_by_user_id)$~D';
/** Deletion kinds whose rows an account deletion removes or unlinks; kept, expires and none stay as they are. */
const COREUI_ACCOUNT_ORPHAN_KINDS = ['account', 'cascade', 'explicit', 'chat', 'unlinked'];

/** Every [table, column] that can point at a missing account (pure; from the data map). */
function coreui_account_orphan_columns(): array {
  $out = [];
  foreach (coreui_account_data_map() as $table => $entry) {
    if (!in_array($entry['delete'] ?? '', COREUI_ACCOUNT_ORPHAN_KINDS, true)) continue;
    foreach ($entry['link'] ?? [] as $column) {
      if ($table === 'stu_users' && $column === 'id') continue;
      if (preg_match(COREUI_ACCOUNT_ORPHAN_COLUMN, (string)$column) !== 1) continue;
      if (preg_match('~^[a-z_]+$~D', (string)$table) !== 1) continue;
      $out[] = [(string)$table, (string)$column];
    }
  }
  return $out;
}

function coreui_account_orphan_mara(): int {
  return (int)(defined('STU_EMBER_USER_ID') ? STU_EMBER_USER_ID : 1);
}

/** A missing table or column of an older installation counts as nothing to find. */
function coreui_account_orphan_missing_schema(PDOException $e): bool {
  $state = (string)$e->getCode();
  return $state === '42S02' || $state === '42S22' || str_contains($e->getMessage(), 'no such table')
    || str_contains($e->getMessage(), 'no such column');
}

/**
 * Columns the database itself keeps consistent (a foreign key to stu_users): they cannot hold a missing
 * account while the checks are on, so they are not scanned. Unknown (SQLite, no information_schema): none.
 */
function coreui_account_orphan_fk_columns(PDO $pdo): array {
  if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return [];
  try {
    $rows = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE "
      . "WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'stu_users' AND REFERENCED_COLUMN_NAME = 'id'")
      ->fetchAll(PDO::FETCH_NUM) ?: [];
  } catch (PDOException $e) {
    return [];
  }
  $out = [];
  foreach ($rows as $row) $out[strtolower((string)$row[0]) . '.' . strtolower((string)$row[1])] = true;
  return $out;
}

/** The columns to scan on this database. */
function coreui_account_orphan_scan_columns(PDO $pdo): array {
  $fk = coreui_account_orphan_fk_columns($pdo);
  return array_values(array_filter(coreui_account_orphan_columns(),
    static fn(array $c): bool => !isset($fk[$c[0] . '.' . $c[1]])));
}

/** Of these numbers, the ones without an account row. */
function coreui_account_orphan_absent(PDO $pdo, array $ids): array {
  $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
  $present = [];
  foreach (array_chunk($ids, 500) as $chunk) {
    $st = $pdo->prepare('SELECT id FROM stu_users WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
    $st->execute($chunk);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) $present[(int)$id] = true;
  }
  return array_values(array_filter($ids, static fn(int $id): bool => !isset($present[$id])));
}

/** Of these numbers, the ones that already have a file erasure request waiting (migration 070). */
function coreui_account_orphan_queued(PDO $pdo, array $ids): array {
  if ($ids === [] || !coreui_account_file_erasure_ready($pdo)) return [];
  $queued = [];
  foreach (array_chunk(array_values($ids), 500) as $chunk) {
    $st = $pdo->prepare('SELECT DISTINCT subject_id FROM stu_account_file_erasures WHERE subject_id IN ('
      . implode(',', array_fill(0, count($chunk), '?')) . ')');
    $st->execute($chunk);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) $queued[(int)$id] = true;
  }
  return $queued;
}

/** Rows per missing account number in one column: [id => rows], above the cursor, at most $limit numbers. */
function coreui_account_orphan_column_ids(PDO $pdo, string $table, string $column, int $after, int $limit): array {
  $sql = "SELECT t.{$column} AS id, COUNT(*) AS n FROM {$table} t LEFT JOIN stu_users u ON u.id = t.{$column} "
    . "WHERE t.{$column} > ? AND t.{$column} <> ? AND u.id IS NULL GROUP BY t.{$column} ORDER BY t.{$column}"
    . ($limit > 0 ? ' LIMIT ' . $limit : '');
  try {
    $st = $pdo->prepare($sql);
    $st->execute([$after, coreui_account_orphan_mara()]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) $out[(int)$row['id']] = (int)$row['n'];
    return $out;
  } catch (PDOException $e) {
    if (coreui_account_orphan_missing_schema($e)) return [];
    throw $e;
  }
}

/** Administration log entries about a missing account that still hold a name, an e-mail or a device. */
function coreui_account_orphan_audit_ids(PDO $pdo, int $after): array {
  try {
    $rows = $pdo->query("SELECT a.target_id, a.detail_json FROM stu_admin_audit a LEFT JOIN stu_users u ON u.id = a.target_id "
      . "WHERE a.target_type IN ('user', 'account') AND a.detail_json IS NOT NULL AND u.id IS NULL")->fetchAll(PDO::FETCH_ASSOC) ?: [];
  } catch (PDOException $e) {
    if (coreui_account_orphan_missing_schema($e)) return [];
    throw $e;
  }
  $out = [];
  $mara = coreui_account_orphan_mara();
  foreach ($rows as $row) {
    $target = (string)($row['target_id'] ?? '');
    if (preg_match('~^[1-9][0-9]{0,18}$~D', $target) !== 1) continue;
    $id = (int)$target;
    if ($id <= $after || $id === $mara) continue;
    $json = isset($row['detail_json']) ? (string)$row['detail_json'] : null;
    if (coreui_account_delete_audit_detail($json) === $json) continue;
    $out[$id] = ($out[$id] ?? 0) + 1;
  }
  return $out;
}

/** The per-account folders the erasure worker knows (the same places as tools/coreai_file_erasure.py). */
function coreui_account_orphan_folder_roots(string $root): array {
  return [rtrim($root, '/') . '/var/console_media/archives', rtrim($root, '/') . '/var/voice_cache'];
}

/** Folders named after a missing account without a waiting erasure request: [id => folders]. */
function coreui_account_orphan_folder_ids(PDO $pdo, string $root, int $after): array {
  $found = [];
  $mara = coreui_account_orphan_mara();
  foreach (coreui_account_orphan_folder_roots($root) as $dir) {
    if (is_link($dir) || !is_dir($dir)) continue;
    foreach (scandir($dir) ?: [] as $name) {
      if (preg_match('~^[1-9][0-9]{0,18}$~D', $name) !== 1) continue;
      $path = $dir . '/' . $name;
      if (is_link($path) || !is_dir($path)) continue;
      $id = (int)$name;
      if ($id <= $after || $id === $mara) continue;
      $found[$id] = ($found[$id] ?? 0) + 1;
    }
  }
  if ($found === []) return [];
  $absent = array_flip(coreui_account_orphan_absent($pdo, array_keys($found)));
  $queued = coreui_account_orphan_queued($pdo, array_keys($absent));
  $out = [];
  foreach ($found as $id => $n) if (isset($absent[$id]) && !isset($queued[$id])) $out[$id] = $n;
  return $out;
}

/** The report: counts only (accounts, rows, tables, log entries with names, folders). */
function coreui_account_orphans_report(PDO $pdo, string $root): array {
  $ids = [];
  $rows = 0;
  $tables = [];
  foreach (coreui_account_orphan_scan_columns($pdo) as [$table, $column]) {
    $found = coreui_account_orphan_column_ids($pdo, $table, $column, 0, 0);
    if ($found === []) continue;
    $tables[$table] = true;
    foreach ($found as $id => $n) { $ids[$id] = true; $rows += $n; }
  }
  $audit = coreui_account_orphan_audit_ids($pdo, 0);
  foreach (array_keys($audit) as $id) $ids[$id] = true;
  $folders = coreui_account_orphan_folder_ids($pdo, $root, 0);
  foreach (array_keys($folders) as $id) $ids[$id] = true;
  return ['accounts' => count($ids), 'rows' => $rows, 'tables' => count($tables),
    'audit_entries' => array_sum($audit), 'folders' => array_sum($folders), 'checked_at' => time()];
}

/** The next missing account numbers above the cursor, in order. */
function coreui_account_orphan_next_ids(PDO $pdo, string $root, int $after, int $limit): array {
  $ids = [];
  foreach (coreui_account_orphan_scan_columns($pdo) as [$table, $column]) {
    foreach (array_keys(coreui_account_orphan_column_ids($pdo, $table, $column, $after, $limit)) as $id) $ids[$id] = true;
  }
  foreach (array_keys(coreui_account_orphan_audit_ids($pdo, $after)) as $id) $ids[$id] = true;
  foreach (array_keys(coreui_account_orphan_folder_ids($pdo, $root, $after)) as $id) $ids[$id] = true;
  $ids = array_keys($ids);
  sort($ids, SORT_NUMERIC);
  return array_slice($ids, 0, $limit);
}

/**
 * One account number, inside the caller's transaction: the account must still be absent (the lock keeps a
 * new row with this number out until the commit) and nothing of it may be running. Returns the counts.
 */
function coreui_account_orphan_clean_tx(PDO $pdo, int $uid): array {
  if (!$pdo->inTransaction()) throw new LogicException('delete_transaction_required');
  if ($uid <= 0 || $uid === coreui_account_orphan_mara()) throw new InvalidArgumentException('invalid_account');
  // On MariaDB the lock on an absent number keeps a new row with it out until the commit (SQLite has no FOR UPDATE).
  $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
  $st = $pdo->prepare('SELECT id FROM stu_users WHERE id = ? LIMIT 1' . $lock);
  $st->execute([$uid]);
  if ($st->fetchColumn() !== false) throw new RuntimeException('account_exists');
  if (coreui_account_delete_busy($pdo, $uid)) throw new RuntimeException('account_busy');
  $parts = coreui_account_delete_contents_tx($pdo, $uid);
  $parts['file_erasure_id'] = coreui_account_file_erasure_request($pdo, $uid, $parts);
  return $parts;
}

/**
 * The owner's clean-up, one batch above the cursor: one transaction for the batch and its audit entry, a
 * savepoint per account number so a busy or changed one is left out without touching the others.
 */
function coreui_account_orphans_clean(PDO $pdo, int $actorId, int $level, mixed $confirm, mixed $after, string $root): array {
  if ($level !== 0 || $actorId <= 0) throw new RuntimeException('owner_only');
  if ($confirm !== 'clean') throw new RuntimeException('orphan_cleanup_confirmation_required');
  if (is_int($after)) $after = (string)$after;
  if ($after === null || $after === '') $after = '0';
  if (!is_string($after) || preg_match('~^(0|[1-9][0-9]{0,18})$~D', $after) !== 1) throw new RuntimeException('invalid_orphan_cursor');
  $cursor = (int)$after;
  if (!coreui_account_file_erasure_ready($pdo)) throw new RuntimeException('account_file_erasure_migration_required');
  if ($pdo->inTransaction()) throw new LogicException('nested_transaction');

  $ids = coreui_account_orphan_next_ids($pdo, $root, $cursor, COREUI_ACCOUNT_ORPHAN_BATCH);
  $result = ['cleaned' => 0, 'skipped' => 0, 'failed' => 0, 'next' => (string)$cursor, 'done' => count($ids) < COREUI_ACCOUNT_ORPHAN_BATCH];
  if ($ids === []) return $result;

  $pdo->beginTransaction();
  try {
    foreach ($ids as $i => $uid) {
      $point = 'coreui_orphan_' . $i;
      $pdo->exec('SAVEPOINT ' . $point);
      try {
        coreui_account_orphan_clean_tx($pdo, $uid);
        $pdo->exec('RELEASE SAVEPOINT ' . $point);
        $result['cleaned']++;
      } catch (PDOException $e) {
        throw $e;
      } catch (RuntimeException $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT ' . $point);
        if (in_array($e->getMessage(), ['account_exists', 'account_busy'], true)) {
          $result['skipped']++;
        } else {
          $result['failed']++;
          if (function_exists('stu__log_error')) stu__log_error(['type' => 'account_orphan_clean_failed', 'reason' => $e->getMessage()]);
        }
      }
      $result['next'] = (string)$uid;
    }
    $st = $pdo->prepare("INSERT INTO stu_admin_audit (actor_user_id, action_name, target_type, target_id, detail_json) "
      . "VALUES (?, 'account_orphans_clean', 'system', 'account_orphans', ?)");
    $st->execute([$actorId, json_encode(['cleaned' => $result['cleaned'], 'skipped' => $result['skipped'],
      'failed' => $result['failed']], JSON_THROW_ON_ERROR)]);
    $pdo->commit();
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if (function_exists('stu__log_error')) stu__log_error(['type' => 'account_orphan_batch_failed', 'code' => (string)$e->getCode()]);
    throw new RuntimeException('orphan_cleanup_failed');
  }
  return $result;
}
