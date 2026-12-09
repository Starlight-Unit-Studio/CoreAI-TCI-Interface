<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
// 0.9.0 (#453): the copy itself is built in account_export_store.php (every table in account_data_map.php).
require_once __DIR__ . '/account_export_store.php';

$pdo = stu_pdo();
$uid = stu_require_user_id();
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
  stu_json(['ok'=>false, 'error'=>'method_not_allowed'], 405);
}
stu_require_csrf();

try {
  try {
    $export = coreui_account_export_build($pdo, (int)$uid);
  } catch (RuntimeException $e) {
    if ($e->getMessage() === 'account_not_found') stu_json(['ok'=>false, 'error'=>'account_not_found'], 404);
    throw $e;
  }

  try {
    $pdo->prepare(
      "INSERT INTO stu_admin_audit (actor_user_id,action_name,target_type,target_id,detail_json,created_at) "
      . "VALUES (?,'account.data_exported','account',?,NULL,NOW())"
    )->execute([$uid, (string)$uid]);
  } catch (Throwable $auditError) {}

  $json = json_encode($export, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
  if (!is_string($json)) throw new RuntimeException('export_encode_failed');
  $filename = 'coreai-tci-interface-account-' . gmdate('Ymd-His') . '.json';
  header('Content-Type: application/json; charset=utf-8');
  header('Content-Disposition: attachment; filename="' . $filename . '"');
  header('Cache-Control: no-store, max-age=0');
  header('X-Content-Type-Options: nosniff');
  echo $json;
  exit;
} catch (Throwable $e) {
  if (function_exists('stu__log_error')) {
    stu__log_error(['type'=>'account_export_failed', 'uid'=>$uid, 'message'=>$e->getMessage()]);
  }
  stu_json(['ok'=>false, 'error'=>'export_failed'], 500);
}
