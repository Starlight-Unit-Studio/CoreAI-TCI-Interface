<?php
declare(strict_types=1);
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/operations_store.php';
require_once __DIR__ . '/appearance_store.php';

// Intentionally available during maintenance and after logout. No private settings or tokens.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') stu_json(['ok'=>false,'error'=>'method_not_allowed'], 405);
$pdo = stu_pdo();
stu_json(['ok'=>true, 'notice'=>coreui_operations_notice($pdo), 'server_time'=>time(),
  'presentation'=>coreui_appearance_public($pdo)]);
