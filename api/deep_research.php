<?php
declare(strict_types=1);
// CoreAI 0.7.38: Deep Research runs of the signed-in account (api/deep_research_store.php).
//   GET  ?action=status&id=N[&details=1]  plan, state, counts; with details sources, activity, report
//   GET  ?action=download&id=N            the report as a Markdown file (with the numbered sources)
//   POST {action: start|edit|cancel, id}  with X-CoreUI-CSRF
//   0.9.69: in the chat of the person's TCI a start needs its rights research and web (403 tci_right_denied), and
//   each start and stop goes into the TCI's history (api/personal_tci_rights.php). Stopping is always allowed.
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/deep_research_store.php';
require_once __DIR__ . '/console_agent_runs.php';

header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pdo = stu_pdo();
$uid = (int)stu_require_user_id();
if (!coreui_dr_ready($pdo)) stu_json(['ok' => false, 'error' => 'deep_research_migration_required'], 503);

if ($method === 'GET') {
  $action = (string)($_GET['action'] ?? 'status');
  $id = (int)($_GET['id'] ?? 0);
  $row = $id > 0 ? coreui_dr_row($pdo, $uid, $id) : null;
  if ($row === null) stu_json(['ok' => false, 'error' => 'not_found'], 404);
  coreui_task_jobs_reconcile_job($pdo,$uid,'research',$id);
  if ($action === 'download') {
    $public = coreui_dr_public($pdo, $row, true);
    if (!$public['has_report']) stu_json(['ok' => false, 'error' => 'no_report'], 409);
    $name = coreui_dr_file_name((string)$row['title']);
    require_once __DIR__ . '/content_origin.php';
    try {
      $export = coreui_content_origin_mark(coreui_dr_download_markdown((string)$row['title'], (string)$public['report'], $public['sources']), '.md');
    } catch (RuntimeException $e) {
      stu_json(['ok'=>false,'error'=>'content_origin_unavailable'], 503);
    }
    header('Content-Type: text/markdown; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    echo $export;
    exit;
  }
  if ($action !== 'status') stu_json(['ok' => false, 'error' => 'unknown_action'], 400);
  stu_json(['ok' => true, 'run' => coreui_dr_public($pdo, $row, !empty($_GET['details'])), 'csrf_token' => stu_csrf_token()]);
}

if ($method !== 'POST') {
  header('Allow: GET, POST');
  stu_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}
stu_require_csrf();
$body = json_decode((string)file_get_contents('php://input'), true);
$body = is_array($body) ? $body : [];
$action = (string)($body['action'] ?? '');
$id = (int)($body['id'] ?? 0);
$researchRow = $id > 0 ? coreui_dr_row($pdo, $uid, $id) : null;
if ($researchRow === null) stu_json(['ok' => false, 'error' => 'not_found'], 404);
if ($action === 'start' && function_exists('coreui_tci_research_start_refusal')) {
  $refusal = coreui_tci_research_start_refusal($pdo, $uid, $researchRow);
  if ($refusal !== '') stu_json(['ok' => false, 'error' => $refusal], $refusal === 'tci_not_found' ? 404 : 403);
}
$ok = match ($action) {
  'start' => coreui_dr_start($pdo, $uid, $id),
  'edit' => coreui_dr_edit($pdo, $uid, $id),
  'cancel' => coreui_dr_cancel($pdo, $uid, $id) !== 'missing',
  default => null,
};
if ($ok === null) stu_json(['ok' => false, 'error' => 'unknown_action'], 400);
coreui_task_jobs_reconcile_job($pdo,$uid,'research',$id);
if ($ok && ($action === 'start' || $action === 'cancel') && function_exists('coreui_tci_research_decided')) {
  try {
    coreui_tci_research_decided($pdo, $uid, $researchRow, $action === 'start' ? 'started' : 'stopped');
  } catch (Throwable $e) {
    // The decision is done; a missing history line never undoes it.
  }
}
$row = coreui_dr_row($pdo, $uid, $id);
stu_json(['ok' => $ok, 'error' => $ok ? null : 'wrong_state', 'run' => coreui_dr_public($pdo, $row)], $ok ? 200 : 409);
