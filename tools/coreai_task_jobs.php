<?php
declare(strict_types=1);
// Fixed local worker notification. No HTTP entry point, model call or replay.
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
if (realpath((string)($_SERVER['SCRIPT_FILENAME']??''))===__FILE__) {
  ini_set('display_errors','0');
  try {
    require_once dirname(__DIR__).'/api/db.php';
    require_once dirname(__DIR__).'/api/console_agent_runs.php';
    require_once dirname(__DIR__).'/api/config.php';
    $r=json_decode((string)stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    if (!is_array($r) || !in_array($r['kind']??null,['browse','research'],true)
        || !is_int($r['id']??null) || $r['id']<=0) throw new RuntimeException('invalid_task_job');
    $pdo=stu_pdo();
    $q=$pdo->prepare('SELECT user_id FROM stu_console_task_jobs WHERE job_kind=? AND job_id=?');
    $q->execute([$r['kind'],$r['id']]); $uid=(int)$q->fetchColumn();
    $ok=$uid>0 && coreui_task_jobs_reconcile_job($pdo,$uid,$r['kind'],$r['id']);
    echo json_encode(['ok'=>$ok]);
  } catch(Throwable $e) { echo '{"ok":false}'; exit(1); }
}
