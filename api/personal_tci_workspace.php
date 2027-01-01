<?php
declare(strict_types=1);
require_once __DIR__ . '/personal_tci_store.php';
require_once __DIR__ . '/console_task_jobs.php';

const COREUI_TCI_FEED_MINUTES = [60,180,360,1440];
const COREUI_TCI_FEED_DEFAULT_MINUTES = 60;

const COREUI_TCI_GOAL_CATEGORIES = ['health','relationships','finance','career','interests','productivity','other'];

function coreui_tci_workspace_ready(PDO $pdo): bool {
  try {
    $pdo->query('SELECT auto_feed_enabled,proactive_enabled,proactive_public_web,proactive_start,proactive_end,proactive_timezone,proactive_taboos FROM stu_personal_tci_background_prefs LIMIT 0');
    $pdo->query('SELECT message_id,user_id,tci_id,session_id,kind,title,sources_json,initiative_evidence_json FROM stu_personal_tci_updates LIMIT 0');
    $pdo->query('SELECT id,user_id,tci_id,title,note,category,completed FROM stu_personal_tci_goals LIMIT 0');
    return true;
  } catch (Throwable) { return false; }
}

/** Only worker-confirmed, published results become entries. The source list is
 * from the read-only tool, not from claims in the generated report. */
function coreui_tci_workspace_index(PDO $pdo,array $job,int $message,string $tool,array $urls,string $proposalKind='',?array $initiativeEvidence=null): void {
  if (!coreui_tci_workspace_ready($pdo)) return;
  $urls=array_slice(array_values(array_unique(array_filter($urls,static fn($url)=>is_string($url)
    && strlen($url)<=4096 && preg_match('~^https?://[^\s]+$~iD',$url) && filter_var($url,FILTER_VALIDATE_URL)!==false))),0,30);
  $kind=$job['origin']==='initiative' && $tool==='local'?($proposalKind==='goal'?'goal':'idea'):(in_array($job['origin'],['manual','feed','initiative'],true) && $tool==='web' && $urls?'feed':'');
  if ($kind==='') return;
  $q=$pdo->prepare('INSERT INTO stu_personal_tci_updates (message_id,user_id,tci_id,session_id,kind,title,sources_json,initiative_evidence_json) VALUES (?,?,?,?,?,?,?,?)');
  $q->execute([$message,$job['user_id'],$job['tci_id'],$job['session_id'],$kind,(string)$job['goal'],json_encode($urls,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),$initiativeEvidence===null?null:json_encode($initiativeEvidence,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
}

function coreui_tci_workspace_state(PDO $pdo,int $uid): array {
  $tci=coreui_tci_require($pdo,$uid);
  if (!coreui_tci_workspace_ready($pdo)) coreui_tci_fail('migration_required',503);
  // Join the exact private chat message, never retain a parallel copy of its text.
  $q=$pdo->prepare("SELECT i.message_id,i.kind,i.title,i.sources_json,i.initiative_evidence_json,m.message,m.created_at FROM stu_personal_tci_updates i JOIN stu_chat_messages m ON m.id=i.message_id AND m.user_id=i.user_id AND m.session_id=i.session_id AND m.character_id=i.tci_id AND m.channel='console' AND m.deleted_at IS NULL WHERE i.user_id=? AND i.tci_id=? AND i.session_id=? ORDER BY i.message_id DESC LIMIT 100");
  $q->execute([$uid,$tci['id'],(string)($tci['chat_session_id']??'')]);
  $items=['feed'=>[],'idea'=>[],'goal'=>[]];
  foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $sources=json_decode((string)$row['sources_json'],true);
    $meta=json_decode((string)($row['initiative_evidence_json']??''),true);
    if (is_array($meta) && !empty($meta['expires']) && $meta['expires']<gmdate('Y-m-d')) continue;
    $items[$row['kind']][]=['message_id'=>(int)$row['message_id'],'title'=>$row['title'],'text'=>$row['message'],
      'sources'=>is_array($sources)?$sources:[],'created_at'=>$row['created_at'],'proposal_type'=>is_array($meta)?($meta['kind']??''):''];
  }
  $q=$pdo->prepare('SELECT id,title,note,category,completed,created_at,updated_at FROM stu_personal_tci_goals WHERE user_id=? AND tci_id=? ORDER BY completed ASC,id DESC LIMIT 200');
  $q->execute([$uid,$tci['id']]);
  $goals=array_map(static fn($r)=>array_replace($r,['id'=>(int)$r['id'],'completed'=>(bool)$r['completed']]),$q->fetchAll(PDO::FETCH_ASSOC));
  $q=$pdo->prepare('SELECT enabled,auto_feed_enabled,proactive_enabled,proactive_public_web,proactive_start,proactive_end,proactive_timezone,proactive_taboos FROM stu_personal_tci_background_prefs WHERE user_id=? AND tci_id=?');
  $q->execute([$uid,$tci['id']]); $prefs=$q->fetch(PDO::FETCH_ASSOC)?:[];
  $q=$pdo->prepare("SELECT status,error_code,repeat_minutes,UNIX_TIMESTAMP(next_run_at) AS next_run_unix FROM stu_personal_tci_background_tasks WHERE user_id=? AND tci_id=? AND origin='feed' ORDER BY id DESC LIMIT 1");
  $q->execute([$uid,$tci['id']]); $auto=$q->fetch(PDO::FETCH_ASSOC)?:[];
  return ['ok'=>true,'tci_id'=>$tci['id'],'feed'=>$items['feed'],'ideas'=>$items['idea'],'goal_suggestions'=>$items['goal'],'goals'=>$goals,
    'auto_feed_enabled'=>(int)($prefs['auto_feed_enabled']??0)===1,'initiative_enabled'=>(int)($prefs['enabled']??0)===1,
    'proactive'=>['public_web'=>(int)($prefs['proactive_public_web']??0)===1,'on'=>(int)($prefs['proactive_enabled']??0)===1,'start'=>$prefs['proactive_start']??'00:00','end'=>$prefs['proactive_end']??'00:00','timezone'=>$prefs['proactive_timezone']??'UTC','taboos'=>$prefs['proactive_taboos']??''],
    'auto_feed_repeat_minutes'=>in_array((int)($auto['repeat_minutes']??0),COREUI_TCI_FEED_MINUTES,true)?(int)$auto['repeat_minutes']:COREUI_TCI_FEED_DEFAULT_MINUTES,
    'auto_feed_status'=>$auto['status']??'','auto_feed_error'=>$auto['error_code']??'',
    'auto_feed_next'=>!empty($auto['next_run_unix'])?gmdate('c',(int)$auto['next_run_unix']):null,'paused'=>$tci['status']==='paused'];
}

function coreui_tci_workspace_goal(PDO $pdo,int $uid,array $body): void {
  $tci=coreui_tci_require($pdo,$uid);
  if (!coreui_tci_workspace_ready($pdo)) coreui_tci_fail('migration_required',503);
  $operation=$body['operation']??'';
  $id=$body['id']??0;
  if (!is_int($id) || $id<0 || !in_array($operation,['save','complete','reopen','delete'],true) || ($operation!=='save' && !$id)) coreui_tci_fail('invalid_input',422);
  $title=$note=$category='';
  if ($operation==='save') {
    $title=is_string($body['title']??null)?trim($body['title']):'';
    $note=is_string($body['note']??null)?trim($body['note']):'';
    $category=$body['category']??'';
    if ($title==='' || mb_strlen($title,'UTF-8')>200 || mb_strlen($note,'UTF-8')>4000 || !in_array($category,COREUI_TCI_GOAL_CATEGORIES,true)) coreui_tci_fail('invalid_input',422);
  }
  coreui_task_jobs_atomic($pdo,static function()use($pdo,$uid,$tci,$operation,$id,$title,$note,$category):void {
    $q=$pdo->prepare('SELECT id FROM stu_personal_tcis WHERE id=? AND user_id=? FOR UPDATE');
    $q->execute([$tci['id'],$uid]);
    if (!$q->fetchColumn()) coreui_tci_fail('tci_not_found',404);
    if ($id) {
      $q=$pdo->prepare('SELECT id FROM stu_personal_tci_goals WHERE id=? AND user_id=? AND tci_id=? FOR UPDATE');
      $q->execute([$id,$uid,$tci['id']]);
      if (!$q->fetchColumn()) coreui_tci_fail('activity_not_found',404);
      if ($operation==='delete') {
        $q=$pdo->prepare('DELETE FROM stu_personal_tci_goals WHERE id=? AND user_id=? AND tci_id=?');
        $q->execute([$id,$uid,$tci['id']]);
      } elseif ($operation==='save') {
        $q=$pdo->prepare('UPDATE stu_personal_tci_goals SET title=?,note=?,category=? WHERE id=? AND user_id=? AND tci_id=?');
        $q->execute([$title,$note,$category,$id,$uid,$tci['id']]);
      } else {
        $q=$pdo->prepare('UPDATE stu_personal_tci_goals SET completed=? WHERE id=? AND user_id=? AND tci_id=?');
        $q->execute([$operation==='complete'?1:0,$id,$uid,$tci['id']]);
      }
    } else {
      $q=$pdo->prepare('SELECT COUNT(*) FROM stu_personal_tci_goals WHERE user_id=? AND tci_id=?');
      $q->execute([$uid,$tci['id']]);
      if ((int)$q->fetchColumn()>=200) coreui_tci_fail('too_long',422);
      $q=$pdo->prepare('INSERT INTO stu_personal_tci_goals (user_id,tci_id,title,note,category) VALUES (?,?,?,?,?)');
      $q->execute([$uid,$tci['id'],$title,$note,$category]);
    }
  });
}
