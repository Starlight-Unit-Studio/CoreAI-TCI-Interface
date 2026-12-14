<?php
declare(strict_types=1);

/** Operator policy; zero explicitly keeps guest accounts until manual removal. */
function coreui_guest_retention_days(mixed $value): int {
  return in_array((string)$value, ['0','7','14','30','90'], true) ? (int)$value : 30;
}

function coreui_guest_retention_ready(PDO $pdo): bool {
  try { $pdo->query('SELECT guest_last_active_ts FROM stu_users LIMIT 0'); return true; }
  catch (Throwable $e) { return false; }
}

/** Touch the account row that erasure also locks, before granting this authenticated request. */
function coreui_guest_activity(PDO $pdo, int $uid, int $now): bool {
  $st = $pdo->prepare('SELECT is_guest FROM stu_users WHERE id=? LIMIT 1');
  $st->execute([$uid]);
  $guest = $st->fetchColumn();
  if ($guest === false) return false;
  if ((int)$guest !== 1) return true;
  $st = $pdo->prepare('UPDATE stu_users SET guest_last_active_ts=? WHERE id=? AND is_guest=1');
  $st->execute([$now,$uid]);
  // An erasure that won the row lock must not let a stale request re-use the deleted identity.
  if ($st->rowCount() > 0) return true;
  $st = $pdo->prepare('SELECT id FROM stu_users WHERE id=? LIMIT 1');
  $st->execute([$uid]);
  return $st->fetchColumn() !== false;
}

/** Recheck the policy and inactivity while holding the same row lock as account conversion/activity. */
function coreui_guest_retention_delete_tx(PDO $pdo, int $uid, int $cutoff): array {
  require_once __DIR__ . '/account_delete.php';
  if (!$pdo->inTransaction()) throw new LogicException('delete_transaction_required');
  $st = $pdo->prepare('SELECT id,is_guest,permission_level,guest_last_active_ts,UNIX_TIMESTAMP(created_at) AS created_ts '
    . 'FROM stu_users WHERE id=? LIMIT 1 FOR UPDATE');
  $st->execute([$uid]);
  $row = $st->fetch(PDO::FETCH_ASSOC);
  if (!$row || (int)$row['is_guest'] !== 1 || (int)$row['permission_level'] === 0
      || $uid === (int)(defined('STU_EMBER_USER_ID') ? STU_EMBER_USER_ID : 1)
      || (int)($row['guest_last_active_ts'] ?: $row['created_ts']) >= $cutoff) return ['deleted'=>false];
  $result = coreui_account_delete_tx($pdo, $uid);
  $st = $pdo->prepare('INSERT INTO stu_admin_audit (actor_user_id,action_name,target_type,target_id,detail_json,created_at) '
    . "VALUES (0,'account.guest_expired','account',?,?,NOW())");
  $st->execute([(string)$uid,json_encode(['permission_level'=>(int)$row['permission_level']])]);
  return ['deleted'=>true] + $result;
}

function coreui_guest_retention_delete(PDO $pdo, int $uid, int $cutoff): array {
  if ($pdo->inTransaction()) throw new LogicException('delete_nested_transaction');
  $pdo->beginTransaction();
  try {
    $result = coreui_guest_retention_delete_tx($pdo,$uid,$cutoff);
    if (empty($result['deleted'])) { $pdo->rollBack(); return $result; }
    $pdo->commit();
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    coreui_erasure_ledger_rollback();
    throw $e;
  }
  return coreui_account_delete_files($uid, $result);
}

/** A bounded round; cursor advances past busy accounts so one unfinished job cannot starve the rest. */
function coreui_guest_retention_run(PDO $pdo, int $now, int $excludeUid = 0): array {
  if ($pdo->inTransaction() || !coreui_guest_retention_ready($pdo)) return ['deleted'=>0,'skipped'=>0];
  $days = coreui_guest_retention_days(stu_app_setting_get($pdo,'guest_retention_days','30'));
  if ($days === 0) return ['deleted'=>0,'skipped'=>0];
  $cutoff = $now - $days * 86400;
  $cursor = max(0,(int)stu_app_setting_get($pdo,'guest_retention_cursor','0'));
  $st = $pdo->prepare('SELECT id FROM stu_users WHERE is_guest=1 AND permission_level<>0 AND id>? AND id<>? AND id<>? '
    . 'AND CASE WHEN guest_last_active_ts>0 THEN guest_last_active_ts ELSE UNIX_TIMESTAMP(created_at) END < ? ORDER BY id LIMIT 10');
  $st->execute([$cursor,$excludeUid,(int)(defined('STU_EMBER_USER_ID') ? STU_EMBER_USER_ID : 1),$cutoff]);
  $ids = $st->fetchAll(PDO::FETCH_COLUMN);
  $out = ['deleted'=>0,'skipped'=>0];
  foreach ($ids as $uid) {
    $cursor = (int)$uid;
    try { $result = coreui_guest_retention_delete($pdo,(int)$uid,$cutoff); $out[$result['deleted'] ? 'deleted' : 'skipped']++; }
    catch (Throwable $e) {
      $out['skipped']++;
      if ($e->getMessage() !== 'account_busy' && function_exists('stu__log_error')) {
        stu__log_error(['type'=>'guest_retention_failed','error'=>'cleanup_failed']);
      }
    }
  }
  stu_app_setting_set($pdo,'guest_retention_cursor',$ids ? (string)$cursor : '0');
  return $out;
}

/** One server-wide round per five minutes of authenticated site use, after sending the response. */
function coreui_guest_retention_claim(PDO $pdo, int $now): bool {
  if ($pdo->inTransaction()) return false;
  if (coreui_guest_retention_days(stu_app_setting_get($pdo,'guest_retention_days','30')) === 0) return false;
  $pdo->exec("INSERT INTO stu_app_settings (k,value,updated_at) VALUES ('guest_retention_due','0',NOW()) ON DUPLICATE KEY UPDATE k=VALUES(k)");
  $st = $pdo->prepare("UPDATE stu_app_settings SET value=?,updated_at=NOW() WHERE k='guest_retention_due' AND CAST(value AS UNSIGNED)<=?");
  $st->execute([(string)($now+300),$now]);
  return $st->rowCount() === 1;
}

function coreui_guest_retention_schedule(PDO $pdo, int $now, int $excludeUid): bool {
  if (!coreui_guest_retention_claim($pdo,$now)) return false;
  register_shutdown_function(static function () use ($pdo,$now,$excludeUid): void {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    try { coreui_guest_retention_run($pdo,$now,$excludeUid); }
    catch (Throwable $e) {
      if (function_exists('stu__log_error')) stu__log_error(['type'=>'guest_retention_failed','error'=>'round_failed']);
    }
  });
  return true;
}
