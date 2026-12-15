<?php
declare(strict_types=1);

/*
 * CoreAI 0.9.9 (#453): restore protection for account deletions.
 *
 * Restoring a database backup brings back every account that was deleted after
 * the backup was taken. The database cannot remember that, because the restore
 * replaces it. This ledger lives outside the database
 * (var/account-erasure/ledger.json) and holds, per deleted account, only its
 * number, its creation time (to tell it from a later account with the same
 * number) and the time of the deletion. No name, address, role or content.
 *
 * An account counts as returned when its number exists again with the same
 * creation time. Admin Core and the preflight report returned accounts as a
 * count; the owner deletes them again after a confirmation.
 *
 * An entry is kept as long as one of CoreAI's own database backups may still
 * hold the account: the updater lists the start times of its backups in
 * var/update/backups.json (it keeps the newest five, none older than 90 days).
 * Without that list (native installations, an unreadable file) every entry is
 * kept. Copies outside var/backups and full server snapshots are outside
 * CoreAI's reach; whoever restores those must check the report afterwards.
 *
 * A deletion writes its entry before the database commit and marks it as
 * pending; the commit confirms it, a rollback removes it again. A deletion that
 * cannot write the ledger does not happen (erasure_ledger_unavailable).
 */

const COREUI_ERASURE_LEDGER_VERSION = 1;
const COREUI_ERASURE_LEDGER_MAX_BYTES = 8388608;
const COREUI_ERASURE_LEDGER_MAX_ENTRIES = 100000;
// A backup that started up to an hour after a deletion still counts as holding the account.
const COREUI_ERASURE_LEDGER_MARGIN = 3600;
const COREUI_ERASURE_LEDGER_MAINTAIN_EVERY = 3600;
const COREUI_ERASURE_LEDGER_BATCH = 10;
const COREUI_ERASURE_LEDGER_CREATED = '~^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]{1,6})?$~D';

function coreui_erasure_ledger_dir(): string {
  return defined('COREUI_ERASURE_LEDGER_DIR') ? (string)COREUI_ERASURE_LEDGER_DIR : dirname(__DIR__) . '/var/account-erasure';
}

function coreui_erasure_ledger_backups_file(): string {
  return defined('COREUI_ERASURE_LEDGER_BACKUPS') ? (string)COREUI_ERASURE_LEDGER_BACKUPS : dirname(__DIR__) . '/var/update/backups.json';
}

/** One entry, strictly; anything else makes the ledger unreadable instead of silently dropping records. */
function coreui_erasure_ledger_entry(mixed $e): ?array {
  if (!is_array($e) || !is_int($e['uid'] ?? null) || $e['uid'] <= 0 || !is_string($e['created'] ?? null)
      || !preg_match(COREUI_ERASURE_LEDGER_CREATED, $e['created'])) return null;
  $deleted = $e['deleted'] ?? null;
  $pending = $e['pending'] ?? null;
  if (($deleted !== null && (!is_int($deleted) || $deleted <= 0)) || ($pending !== null && (!is_int($pending) || $pending <= 0))) return null;
  if ($deleted === null && $pending === null) return null;
  return ['uid'=>$e['uid'],'created'=>$e['created'],'deleted'=>$deleted,'pending'=>$pending];
}

function coreui_erasure_ledger_decode(string $raw): array {
  $data = json_decode($raw, true);
  if (!is_array($data) || ($data['version'] ?? null) !== COREUI_ERASURE_LEDGER_VERSION || !is_array($data['entries'] ?? null)
      || !is_int($data['maintained_at'] ?? 0) || count($data['entries']) > COREUI_ERASURE_LEDGER_MAX_ENTRIES) {
    throw new RuntimeException('erasure_ledger_invalid');
  }
  $entries = [];
  foreach ($data['entries'] as $raw) {
    $entry = coreui_erasure_ledger_entry($raw);
    if ($entry === null) throw new RuntimeException('erasure_ledger_invalid');
    $entries[coreui_erasure_ledger_key($entry['uid'], $entry['created'])] = $entry;
  }
  return ['entries'=>$entries,'maintained_at'=>(int)($data['maintained_at'] ?? 0)];
}

function coreui_erasure_ledger_key(int $uid, string $created): string {
  return $uid . '|' . $created;
}

/** The ledger folder must be a real folder; a link could point the writes anywhere. */
function coreui_erasure_ledger_folder(): string {
  $dir = coreui_erasure_ledger_dir();
  if ($dir === '' || is_link($dir) || !is_dir($dir)) throw new RuntimeException('erasure_ledger_unavailable');
  return $dir;
}

function coreui_erasure_ledger_load(string $dir): array {
  $file = $dir . '/ledger.json';
  if (is_link($file)) throw new RuntimeException('erasure_ledger_invalid');
  if (!file_exists($file)) return ['entries'=>[],'maintained_at'=>0];
  if (!is_file($file) || !is_readable($file)) throw new RuntimeException('erasure_ledger_unavailable');
  $size = filesize($file);
  if ($size === false || $size > COREUI_ERASURE_LEDGER_MAX_BYTES) throw new RuntimeException('erasure_ledger_invalid');
  $raw = file_get_contents($file);
  if (!is_string($raw)) throw new RuntimeException('erasure_ledger_unavailable');
  return coreui_erasure_ledger_decode($raw);
}

function coreui_erasure_ledger_save(string $dir, array $data): void {
  $entries = array_values($data['entries']);
  usort($entries, static fn(array $a, array $b): int => [$a['uid'], $a['created']] <=> [$b['uid'], $b['created']]);
  $json = json_encode(['version'=>COREUI_ERASURE_LEDGER_VERSION,'maintained_at'=>(int)$data['maintained_at'],'entries'=>$entries],
    JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
  $tmp = $dir . '/.ledger-' . bin2hex(random_bytes(8)) . '.tmp';
  $handle = @fopen($tmp, 'x');
  $ok = $handle !== false && @fwrite($handle, $json . "\n") === strlen($json) + 1 && @fflush($handle) && @fsync($handle);
  if ($handle !== false) @fclose($handle);
  if ($ok) $ok = @chmod($tmp, 0660);
  if (!$ok || !@rename($tmp, $dir . '/ledger.json')) {
    @unlink($tmp);
    throw new RuntimeException('erasure_ledger_unavailable');
  }
}

/**
 * Runs $change on the ledger under an exclusive lock. $write=false only reads
 * and creates nothing, so a preflight running as root never leaves a file the
 * web app could not open.
 */
function coreui_erasure_ledger_locked(callable $change, bool $write) {
  $dir = coreui_erasure_ledger_folder();
  $lockFile = $dir . '/ledger.lock';
  if (is_link($lockFile)) throw new RuntimeException('erasure_ledger_invalid');
  if (!$write && !file_exists($lockFile)) {
    $data = coreui_erasure_ledger_load($dir);
    return $change($data);
  }
  $lock = @fopen($lockFile, $write ? 'c' : 'r');
  if ($lock === false) throw new RuntimeException('erasure_ledger_unavailable');
  try {
    if (!flock($lock, $write ? LOCK_EX : LOCK_SH)) throw new RuntimeException('erasure_ledger_unavailable');
    $data = coreui_erasure_ledger_load($dir);
    $result = $change($data);
    if ($write) coreui_erasure_ledger_save($dir, $data);
    return $result;
  } finally {
    flock($lock, LOCK_UN);
    fclose($lock);
  }
}

/** Deletions written in this request whose transaction has not reported back yet. */
function coreui_erasure_ledger_open(?array $add = null, bool $take = false): array {
  static $open = [];
  if ($add !== null) $open[coreui_erasure_ledger_key($add['uid'], $add['created'])] = $add;
  if (!$take) return $open;
  $taken = $open;
  $open = [];
  return $taken;
}

/** Inside the deletion transaction, as its last step: the account is about to be gone. */
function coreui_erasure_ledger_mark(int $uid, string $created, int $now): array {
  if ($uid <= 0 || !preg_match(COREUI_ERASURE_LEDGER_CREATED, $created) || $now <= 0) throw new RuntimeException('erasure_ledger_unavailable');
  coreui_erasure_ledger_locked(static function (array &$data) use ($uid, $created, $now): void {
    $key = coreui_erasure_ledger_key($uid, $created);
    $entry = $data['entries'][$key] ?? ['uid'=>$uid,'created'=>$created,'deleted'=>null,'pending'=>null];
    $entry['pending'] = $now;
    $data['entries'][$key] = $entry;
    if (count($data['entries']) > COREUI_ERASURE_LEDGER_MAX_ENTRIES) throw new RuntimeException('erasure_ledger_full');
  }, true);
  $mark = ['uid'=>$uid,'created'=>$created];
  coreui_erasure_ledger_open($mark);
  return $mark;
}

/** After the commit ($committed) or the rollback of the transaction that wrote $mark. */
function coreui_erasure_ledger_settle(array $mark, bool $committed): void {
  coreui_erasure_ledger_locked(static function (array &$data) use ($mark, $committed): void {
    $key = coreui_erasure_ledger_key((int)$mark['uid'], (string)$mark['created']);
    if (!isset($data['entries'][$key]) || $data['entries'][$key]['pending'] === null) return;
    if ($committed) {
      $data['entries'][$key]['deleted'] = $data['entries'][$key]['pending'];
      $data['entries'][$key]['pending'] = null;
    } elseif ($data['entries'][$key]['deleted'] === null) {
      unset($data['entries'][$key]);
    } else {
      // A repeated deletion of a returned account failed: the earlier deletion still stands.
      $data['entries'][$key]['pending'] = null;
    }
  }, true);
  $open = coreui_erasure_ledger_open(null, true);
  unset($open[coreui_erasure_ledger_key((int)$mark['uid'], (string)$mark['created'])]);
  foreach ($open as $other) coreui_erasure_ledger_open($other);
}

/** For every caller's rollback path: forgets the pending entries this request wrote. Never throws. */
function coreui_erasure_ledger_rollback(): void {
  foreach (coreui_erasure_ledger_open(null, true) as $mark) {
    try { coreui_erasure_ledger_settle($mark, false); }
    catch (Throwable $e) {
      // Still pending: the report counts it as a deletion that did not hold until the owner looks at it.
      if (function_exists('stu__log_error')) stu__log_error(['type'=>'erasure_ledger_failed','error'=>'rollback_not_recorded']);
    }
  }
}

/** After the commit; a failure here leaves the entry pending, which the next maintenance confirms. Never throws. */
function coreui_erasure_ledger_commit(?array $mark): void {
  if ($mark === null) return;
  try { coreui_erasure_ledger_settle($mark, true); }
  catch (Throwable $e) {
    if (function_exists('stu__log_error')) stu__log_error(['type'=>'erasure_ledger_failed','error'=>'commit_not_recorded']);
  }
}

/** Start times of CoreAI's own backups, or null when unknown (then every entry is kept). */
function coreui_erasure_ledger_backups(): ?array {
  $file = coreui_erasure_ledger_backups_file();
  if (is_link($file) || !is_file($file) || !is_readable($file) || (int)@filesize($file) > 65536) return null;
  $data = json_decode((string)@file_get_contents($file), true);
  if (!is_array($data) || ($data['version'] ?? null) !== 1 || !is_int($data['updated_at'] ?? null) || $data['updated_at'] <= 0
      || !is_array($data['backups'] ?? null) || count($data['backups']) > 1000) return null;
  foreach ($data['backups'] as $started) if (!is_int($started) || $started <= 0) return null;
  return ['updated_at'=>$data['updated_at'],'backups'=>array_values($data['backups'])];
}

/**
 * May the entry go? Only when the backup list was written after the deletion
 * (so it saw every backup older than it) and none of the listed backups started
 * before the deletion plus the margin.
 */
function coreui_erasure_ledger_expired(array $entry, ?array $backups): bool {
  if ($backups === null || $entry['pending'] !== null || $entry['deleted'] === null) return false;
  $limit = $entry['deleted'] + COREUI_ERASURE_LEDGER_MARGIN;
  if ($backups['updated_at'] < $limit) return false;
  foreach ($backups['backups'] as $started) if ($started <= $limit) return false;
  return true;
}

/** Which entries name an account that exists again with the same creation time. */
function coreui_erasure_ledger_present(PDO $pdo, array $entries): array {
  $present = [];
  $uids = array_values(array_unique(array_map(static fn(array $e): int => $e['uid'], $entries)));
  foreach (array_chunk($uids, 500) as $chunk) {
    $st = $pdo->prepare('SELECT id, created_at FROM stu_users WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
    $st->execute($chunk);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) $present[coreui_erasure_ledger_key((int)$row['id'], (string)$row['created_at'])] = true;
  }
  return $present;
}

/**
 * Counts for Admin Core and the preflight. With $maintain, also confirms
 * pending entries whose account is gone and drops entries no backup can hold
 * any more (never an entry whose account is present).
 */
function coreui_erasure_ledger_report(PDO $pdo, bool $maintain, int $now): array {
  $backups = coreui_erasure_ledger_backups();
  $count = static function (array &$data) use ($pdo, $maintain, $backups, $now): array {
    $present = coreui_erasure_ledger_present($pdo, $data['entries']);
    $returned = 0;
    foreach ($data['entries'] as $key => $entry) {
      if (isset($present[$key])) { $returned++; continue; }
      if (!$maintain) continue;
      if ($entry['pending'] !== null) {
        $data['entries'][$key]['deleted'] = $entry['pending'];
        $data['entries'][$key]['pending'] = null;
        $entry = $data['entries'][$key];
      }
      if (coreui_erasure_ledger_expired($entry, $backups)) unset($data['entries'][$key]);
    }
    if ($maintain) $data['maintained_at'] = $now;
    $oldest = $backups !== null && $backups['backups'] ? min($backups['backups']) : null;
    return ['returned'=>$returned,'held'=>count($data['entries']),'backups_known'=>$backups !== null,
      'backups'=>$backups !== null ? count($backups['backups']) : null,'oldest_backup'=>$oldest,'checked_at'=>gmdate('c', $now)];
  };
  return coreui_erasure_ledger_locked($count, $maintain);
}

/** Once an hour after a response: keeps the ledger as short as the backups allow. True when scheduled. */
function coreui_erasure_ledger_schedule(PDO $pdo): bool {
  try {
    $dir = coreui_erasure_ledger_dir();
    $file = $dir . '/ledger.json';
    if (!is_file($file) || is_link($file)) return false;
    // Every write refreshes the file time: most requests stop here without reading the ledger.
    clearstatcache(true, $file);
    if (time() - (int)@filemtime($file) < COREUI_ERASURE_LEDGER_MAINTAIN_EVERY) return false;
    $data = coreui_erasure_ledger_locked(static fn(array &$d): array => $d, false);
    if (!$data['entries'] || time() - (int)$data['maintained_at'] < COREUI_ERASURE_LEDGER_MAINTAIN_EVERY) return false;
  } catch (Throwable $e) {
    return false;
  }
  register_shutdown_function(static function () use ($pdo): void {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    try { coreui_erasure_ledger_report($pdo, true, time()); }
    catch (Throwable $e) { if (function_exists('stu__log_error')) stu__log_error(['type'=>'erasure_ledger_failed','error'=>'maintenance_failed']); }
  });
  return true;
}

/** Returned accounts above the cursor, by number: [uid, created] pairs. */
function coreui_erasure_ledger_returned(PDO $pdo, int $after, int $limit): array {
  $entries = coreui_erasure_ledger_locked(static fn(array &$d): array => $d['entries'], false);
  $present = coreui_erasure_ledger_present($pdo, $entries);
  $out = [];
  foreach ($entries as $key => $entry) if (isset($present[$key]) && $entry['uid'] > $after) $out[] = ['uid'=>$entry['uid'],'created'=>$entry['created']];
  usort($out, static fn(array $a, array $b): int => $a['uid'] <=> $b['uid']);
  return array_slice($out, 0, $limit);
}

/**
 * One returned account inside the caller's transaction: the account must still
 * be the one the ledger names. The entry keeps the account number and role.
 */
function coreui_erasure_ledger_redelete_one_tx(PDO $pdo, int $actorId, int $uid, string $created): array {
  $result = coreui_account_delete_tx($pdo, $uid, $created);
  $st = $pdo->prepare("INSERT INTO stu_admin_audit (actor_user_id, action_name, target_type, target_id, detail_json) "
    . "VALUES (?, 'user_delete_again', 'user', ?, ?)");
  $st->execute([$actorId, (string)$uid, json_encode(['permission_level'=>(int)$result['permission_level'],'reason'=>'restored'], JSON_THROW_ON_ERROR)]);
  return $result;
}

/** The same as one transaction, like a deletion in Admin Core > Users. */
function coreui_erasure_ledger_redelete_one(PDO $pdo, int $actorId, int $uid, string $created): array {
  $pdo->beginTransaction();
  try {
    $result = coreui_erasure_ledger_redelete_one_tx($pdo, $actorId, $uid, $created);
    $pdo->commit();
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    coreui_erasure_ledger_rollback();
    throw $e;
  }
  return coreui_account_delete_files($uid, $result);
}

/**
 * The owner deletes returned accounts again, ten per call above a cursor the
 * page passes back. Each account is its own transaction, like a deletion in
 * Admin Core > Users; running work skips it, a changed account is left alone.
 */
function coreui_erasure_ledger_redelete(PDO $pdo, int $actorId, int $level, mixed $confirm, mixed $after, ?callable $deleteOne = null): array {
  if ($level !== 0 || $actorId <= 0) throw new RuntimeException('owner_only');
  if ($confirm !== 'delete') throw new RuntimeException('redelete_confirmation_required');
  if (!is_string($after) || !preg_match('~^(0|[1-9][0-9]{0,18})$~D', $after)) throw new RuntimeException('invalid_redelete_cursor');
  if ($pdo->inTransaction()) throw new LogicException('redelete_nested_transaction');
  if ($deleteOne === null) {
    require_once __DIR__ . '/account_delete.php';
    $deleteOne = 'coreui_erasure_ledger_redelete_one';
  }
  $targets = coreui_erasure_ledger_returned($pdo, (int)$after, COREUI_ERASURE_LEDGER_BATCH);
  $out = ['deleted'=>0,'skipped'=>0,'failed'=>0,'next'=>$after,'done'=>count($targets) < COREUI_ERASURE_LEDGER_BATCH];
  foreach ($targets as $target) {
    $out['next'] = (string)$target['uid'];
    try {
      $deleteOne($pdo, $actorId, $target['uid'], $target['created']);
      $out['deleted']++;
    } catch (RuntimeException $e) {
      $code = $e->getMessage();
      if (str_starts_with($code, 'erasure_ledger_')) throw $e;
      if (in_array($code, ['account_busy','user_not_found','account_changed','protected_account'], true)) { $out['skipped']++; continue; }
      $out['failed']++;
      if (function_exists('stu__log_error')) stu__log_error(['type'=>'erasure_ledger_redelete_failed','reason'=>$e instanceof PDOException ? 'database' : $code]);
    }
  }
  return $out;
}
