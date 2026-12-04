<?php
declare(strict_types=1);

// Published operational UI state. No model calls, user notifications or queue mutations.
function coreui_operations_notice(PDO $pdo, ?int $now = null): array {
  $now ??= time();
  $row = json_decode((string)stu_app_setting_get($pdo, 'system_notice', '{}'), true);
  $text = is_array($row) ? (string)($row['text'] ?? '') : '';
  $expiry = is_array($row) ? (int)($row['expires_at'] ?? 0) : 0;
  $active = !empty($row['enabled']) && $text !== '' && ($expiry === 0 || $expiry > $now);
  return ['active'=>$active, 'text'=>$active ? $text : '', 'expires_at'=>$active && $expiry > 0 ? $expiry : null];
}

/** Strict transactional write using the shared settings table; no file fallback on failure. */
function coreui_operations_setting(PDO $pdo, string $key, string $value): void {
  $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
    ? 'INSERT INTO stu_app_settings (k,value) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET value=excluded.value'
    : 'INSERT INTO stu_app_settings (k,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)';
  $pdo->prepare($sql)->execute([$key, $value]);
}

function coreui_operations_authorize(int $uid, int $level, string $method, bool $csrf): void {
  if ($uid <= 0 || !in_array($level, [0,1], true)) throw new RuntimeException('insufficient_permissions');
  if ($method !== 'POST') throw new RuntimeException('method_not_allowed');
  if (!$csrf) throw new RuntimeException('csrf_failed');
}

function coreui_operations_mutate(PDO $pdo, int $uid, int $level, string $action, array $body): array {
  coreui_operations_authorize($uid, $level, (string)($_SERVER['REQUEST_METHOD'] ?? ''),
    stu_csrf_valid((string)($_SERVER['HTTP_X_COREUI_CSRF'] ?? '')));
  $notice = null;
  if ($action === 'notice_publish') {
    if (!is_string($body['text'] ?? null)) throw new RuntimeException('invalid_notice');
    $text = trim($body['text']);
    if ($text === '' || mb_strlen($text, 'UTF-8') > 1000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text)) {
      throw new RuntimeException('invalid_notice');
    }
    $minutes = $body['minutes'] ?? 0;
    if (!is_int($minutes) || $minutes < 0 || $minutes > 10080) throw new RuntimeException('invalid_notice_timer');
    $notice = ['enabled'=>true, 'text'=>$text, 'expires_at'=>$minutes > 0 ? time() + $minutes * 60 : 0];
  } elseif ($action === 'notice_disable') {
    $notice = ['enabled'=>false, 'text'=>'', 'expires_at'=>0];
  } elseif ($action !== 'sessions_revoke') {
    throw new RuntimeException('unknown_action');
  }
  if ($action === 'sessions_revoke' && (($body['confirm'] ?? '') !== 'REVOKE'
      || !is_bool($body['keep_current'] ?? null))) throw new RuntimeException('confirmation_required');
  if ($action === 'sessions_revoke' && !coreui_auth_session_schema_ready($pdo)) throw new RuntimeException('auth_sessions_unavailable');
  $pdo->beginTransaction();
  try {
    $count = 0;
    if ($notice !== null) coreui_operations_setting($pdo, 'system_notice', json_encode($notice, JSON_THROW_ON_ERROR));
    else {
      $count = coreui_auth_session_revoke_global($pdo, $uid, $body['keep_current']);
      // Invalidate pre-token sessions too. A later explicit sign-in can issue a fresh token.
      coreui_operations_setting($pdo, 'auth_global_epoch', bin2hex(random_bytes(16)));
    }
    // Audit is part of the same commit, so failed audit storage cannot hide a mutation.
    $detail = ['affected_count'=>$count];
    if ($notice !== null) $detail['expires_at'] = $notice['expires_at'];
    else $detail['keep_current'] = $body['keep_current'];
    $pdo->prepare('INSERT INTO stu_admin_audit (actor_user_id,action_name,target_type,target_id,detail_json) VALUES (?,?,?,?,?)')
      ->execute([$uid, $action, 'system', '', json_encode($detail, JSON_THROW_ON_ERROR)]);
    $pdo->commit();
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
  return ['ok'=>true, 'revoked_count'=>$count, 'notice'=>coreui_operations_notice($pdo), 'server_time'=>time()];
}
