<?php
declare(strict_types=1);

require_once __DIR__ . '/account_delete.php';

/** A separate self-service path; administration never permits deleting oneself. */
function coreui_account_self_delete_refusal(array $user): string {
  $id = (int)($user['id'] ?? 0);
  if ($id <= 0) return 'user_not_found';
  if ($id === (int)(defined('STU_EMBER_USER_ID') ? STU_EMBER_USER_ID : 1)
      || (int)($user['permission_level'] ?? 4) === 0) return 'protected_account';
  if (!empty($user['is_guest']) || (string)($user['password_hash'] ?? '') === '') return 'password_required';
  return '';
}

function coreui_account_self_delete_state(PDO $pdo, int $uid): array {
  $st = $pdo->prepare('SELECT id,permission_level,is_guest,password_hash FROM stu_users WHERE id=? LIMIT 1');
  $st->execute([$uid]);
  $user = $st->fetch(PDO::FETCH_ASSOC);
  $reason = coreui_account_self_delete_refusal(is_array($user) ? $user : []);
  return ['allowed'=>$reason === '', 'reason'=>$reason];
}

/** Only the authenticated account, with its current locked password; no target argument from HTTP. */
function coreui_account_self_delete_tx(PDO $pdo, int $uid, string $password, string $word): array {
  if (!$pdo->inTransaction()) throw new LogicException('delete_transaction_required');
  if (!in_array(trim($word), ['LÖSCHEN','DELETE'], true)) throw new InvalidArgumentException('account_delete_confirmation_required');
  $st = $pdo->prepare('SELECT id,permission_level,is_guest,password_hash FROM stu_users WHERE id=? LIMIT 1 FOR UPDATE');
  $st->execute([$uid]);
  $user = $st->fetch(PDO::FETCH_ASSOC);
  $reason = coreui_account_self_delete_refusal(is_array($user) ? $user : []);
  if ($reason !== '') throw new RuntimeException($reason);
  if ($password === '' || strlen($password) > 1024 || !password_verify($password, (string)$user['password_hash'])) {
    throw new RuntimeException('invalid_current_password');
  }
  $result = coreui_account_delete_tx($pdo, $uid);
  // The number and role alone, as in the administration path; no names or credentials.
  $st = $pdo->prepare('INSERT INTO stu_admin_audit (actor_user_id,action_name,target_type,target_id,detail_json,created_at) '
    . "VALUES (?,'account.self_deleted','account',?,?,NOW())");
  $st->execute([$uid,(string)$uid,json_encode(['permission_level'=>(int)$user['permission_level']])]);
  return $result;
}

function coreui_account_self_delete(PDO $pdo, int $uid, string $password, string $word): array {
  if ($pdo->inTransaction()) throw new LogicException('delete_nested_transaction');
  $pdo->beginTransaction();
  try {
    $result = coreui_account_self_delete_tx($pdo, $uid, $password, $word);
    $pdo->commit();
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    coreui_erasure_ledger_rollback();
    throw $e;
  }
  return coreui_account_delete_files($uid, $result);
}
