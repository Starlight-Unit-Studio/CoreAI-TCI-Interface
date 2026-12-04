<?php
declare(strict_types=1);
require_once __DIR__ . '/operations_store.php';

/** Server presentation defaults, separate from per-account display preferences. */
function coreui_appearance_load(PDO $pdo): array {
  $row = json_decode((string)stu_app_setting_get($pdo, 'owner_appearance', '{}'), true);
  return ['login_layout'=>is_array($row) && ($row['login_layout'] ?? '') === 'classic' ? 'classic' : 'stage',
    'welcome_greeting'=>is_array($row) && is_string($row['welcome_greeting'] ?? null) ? $row['welcome_greeting'] : ''];
}

function coreui_appearance_public(PDO $pdo): array {
  return ['login_layout'=>coreui_appearance_load($pdo)['login_layout']];
}

function coreui_appearance_save(PDO $pdo, int $uid, int $level, array $body): array {
  coreui_operations_authorize($uid, $level, (string)($_SERVER['REQUEST_METHOD'] ?? ''),
    stu_csrf_valid((string)($_SERVER['HTTP_X_COREUI_CSRF'] ?? '')));
  if ($level !== 0) throw new RuntimeException('owner_only');
  $layout = $body['login_layout'] ?? null;
  $greeting = $body['welcome_greeting'] ?? null;
  if (!in_array($layout, ['stage','classic'], true) || !is_string($greeting)
      || mb_strlen($greeting, 'UTF-8') > 500 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $greeting)) {
    throw new RuntimeException('invalid_appearance');
  }
  $settings = ['login_layout'=>$layout, 'welcome_greeting'=>trim($greeting)];
  $pdo->beginTransaction();
  try {
    coreui_operations_setting($pdo, 'owner_appearance', json_encode($settings, JSON_THROW_ON_ERROR));
    $pdo->prepare('INSERT INTO stu_admin_audit (actor_user_id,action_name,target_type,target_id,detail_json) VALUES (?,?,?,?,?)')
      ->execute([$uid,'appearance_save','system','',json_encode(['login_layout'=>$layout,'greeting_changed'=>true], JSON_THROW_ON_ERROR)]);
    $pdo->commit();
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
  return $settings;
}
