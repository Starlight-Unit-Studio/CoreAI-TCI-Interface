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
    $pdo->query('SELECT message_id,user_id,tci_id,session_id,kind,title,sources_json,initiative_evidence_json,action_kind,feedback,feedback_at FROM stu_personal_tci_updates LIMIT 0');
    $pdo->query('SELECT id,user_id,tci_id,title,note,category,completed FROM stu_personal_tci_goals LIMIT 0');
    return true;
  } catch (Throwable) { return false; }
}

/** Only worker-confirmed, published results become entries. The source list is
 * from the read-only tool, not from claims in the generated report. */
function coreui_tci_workspace_index(PDO $pdo,array $job,int $message,string $tool,array $urls,string $proposalKind='',?array $initiativeEvidence=null,?string $resultTitle=null): void {
  if (!coreui_tci_workspace_ready($pdo)) return;
  $urls=array_slice(array_values(array_unique(array_filter($urls,static fn($url)=>is_string($url)
    && strlen($url)<=4096 && preg_match('~^https?://[^\s]+$~iD',$url) && filter_var($url,FILTER_VALIDATE_URL)!==false))),0,30);
  $kind=$job['origin']==='initiative' && $tool==='local'?($proposalKind==='goal'?'goal':'idea'):(in_array($job['origin'],['manual','feed','initiative'],true) && $tool==='web' && $urls?'feed':'result');
  $actionKind=$kind==='feed'?((function_exists('coreui_tci_news_task') && coreui_tci_news_task($job)) || ($job['origin']==='initiative' && ($initiativeEvidence['kind']??'')==='research')?'news':'research'):
    ($kind==='goal'?'task':($kind==='idea'?match($proposalKind){'checkin'=>'checkin','task'=>'task','draft'=>'research',default=>'idea'}:'research'));
  $q=$pdo->prepare('INSERT INTO stu_personal_tci_updates (message_id,user_id,tci_id,session_id,kind,title,sources_json,initiative_evidence_json,action_kind) VALUES (?,?,?,?,?,?,?,?,?)');
  $q->execute([$message,$job['user_id'],$job['tci_id'],$job['session_id'],$kind,$resultTitle??(string)$job['goal'],json_encode($urls,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),$initiativeEvidence===null?null:json_encode($initiativeEvidence,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$actionKind]);
}

/** Server-owned message type. Legacy articles were indexed as feed; legacy
 * proposals already have their type in the initiative evidence. No client type
 * or arbitrary model-produced operation can grant a capability. */
function coreui_tci_result_actions(array $row): array {
  $meta=json_decode((string)($row['initiative_evidence_json']??''),true);
  $meta=is_array($meta)?$meta:[];
  $kind=(string)($row['action_kind']??'');
  if (!in_array($kind,['news','research','idea','task','checkin'],true)) {
    $kind=match($row['kind']??'') {'feed'=>str_contains((string)($row['result_text']??$row['message']??''),'Zusammenfassung anhand der verfügbaren Suchtreffer.')?'news':'research','goal'=>'task','idea'=>match($meta['kind']??''){'checkin'=>'checkin','draft'=>'research','task'=>'task',default=>'idea'},default=>'research'};
  }
  $replies=coreui_tci_result_replies($meta['replies']??[]);
  return ['kind'=>$kind,'title'=>(string)$row['title'],'feedback'=>(string)($row['feedback']??''),'replies'=>$kind==='checkin'?$replies:[]];
}

function coreui_tci_result_replies(mixed $value): array {
  if (!is_array($value) || !array_is_list($value)) return [];
  $out=[];
  foreach (array_slice($value,0,3) as $reply) {
    if (!is_string($reply)) continue;
    $reply=trim($reply);
    if ($reply!=='' && mb_strlen($reply,'UTF-8')<=140 && !preg_match('/[<>\[\]{}\r\n]|https?:\/\//iu',$reply)) $out[]=$reply;
  }
  return array_values(array_unique($out));
}

function coreui_tci_result_feedback_allowed(string $kind,string $feedback): bool {
  if ($feedback==='') return true;
  return in_array($feedback,match($kind){'news','research','idea'=>['interested','dismissed'],'task'=>['interested','dismissed','resolved'],default=>[]},true);
}

/** Only an existing result in this exact TCI's live chat is writable. No chat
 * message, model call, task creation or goal completion is implicit in feedback. */
function coreui_tci_result_feedback(PDO $pdo,int $uid,mixed $id,mixed $feedback): array {
  $tci=coreui_tci_require($pdo,$uid);
  if (!coreui_tci_workspace_ready($pdo)) coreui_tci_fail('migration_required',503);
  if (!is_int($id) || $id<=0 || !is_string($feedback)) coreui_tci_fail('invalid_input',422);
  return coreui_task_jobs_atomic($pdo,static function()use($pdo,$uid,$tci,$id,$feedback):array {
    $q=$pdo->prepare('SELECT chat_session_id FROM stu_personal_tcis WHERE id=? AND user_id=? FOR UPDATE');
    $q->execute([$tci['id'],$uid]); $sid=$q->fetchColumn();
    if (!$sid || $sid!==$tci['chat_session_id']) coreui_tci_fail('activity_not_found',404);
    $q=$pdo->prepare("SELECT i.*,m.message AS result_text FROM stu_personal_tci_updates i JOIN stu_chat_messages m ON m.id=i.message_id AND m.user_id=i.user_id AND m.session_id=i.session_id AND m.character_id=i.tci_id AND m.channel='console' AND m.reply_to_id IS NULL AND m.deleted_at IS NULL WHERE i.message_id=? AND i.user_id=? AND i.tci_id=? AND i.session_id=? FOR UPDATE");
    $q->execute([$id,$uid,$tci['id'],$sid]); $row=$q->fetch(PDO::FETCH_ASSOC);
    if (!$row) coreui_tci_fail('activity_not_found',404);
    $actions=coreui_tci_result_actions($row);
    if (!coreui_tci_result_feedback_allowed($actions['kind'],$feedback)) coreui_tci_fail('invalid_input',422);
    if ($actions['feedback']!==$feedback) {
      $q=$pdo->prepare('UPDATE stu_personal_tci_updates SET feedback=?,feedback_at=IF(?=\'\',NULL,NOW()) WHERE message_id=? AND user_id=? AND tci_id=? AND session_id=?');
      $q->execute([$feedback,$feedback,$id,$uid,$tci['id'],$sid]);
    }
    $actions['feedback']=$feedback;
    return ['ok'=>true,'tci_id'=>$tci['id'],'message_id'=>$id,'actions'=>$actions];
  });
}

function coreui_tci_result_actions_map(PDO $pdo,int $uid,string $tid,string $sid,array $ids): array {
  if (!$ids || !coreui_tci_workspace_ready($pdo)) return [];
  $ph=implode(',',array_fill(0,count($ids),'?'));
  $q=$pdo->prepare("SELECT i.*,m.message AS result_text FROM stu_personal_tci_updates i JOIN stu_chat_messages m ON m.id=i.message_id AND m.user_id=i.user_id AND m.session_id=i.session_id AND m.character_id=i.tci_id AND m.channel='console' AND m.reply_to_id IS NULL AND m.deleted_at IS NULL WHERE i.user_id=? AND i.tci_id=? AND i.session_id=? AND i.message_id IN (".$ph.")");
  $q->execute([$uid,$tid,$sid,...$ids]); $out=[];
  foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['message_id']]=coreui_tci_result_actions($r);
  return $out;
}

/** Feedback remains valid independently of how long ago the dialogue occurred.
 * Only real owned, non-deleted results are used; no duplicate text storage. */
function coreui_tci_result_feedback_context(PDO $pdo,int $uid,string $tid,string $sid,bool $lock=false): array {
  if (!coreui_tci_workspace_ready($pdo)) return [];
  $q=$pdo->prepare("SELECT i.message_id,i.kind,i.action_kind,i.title,i.feedback,i.sources_json,i.initiative_evidence_json,i.feedback_at,m.message FROM stu_personal_tci_updates i JOIN stu_chat_messages m ON m.id=i.message_id AND m.user_id=i.user_id AND m.session_id=i.session_id AND m.character_id=i.tci_id AND m.channel='console' AND m.reply_to_id IS NULL AND m.deleted_at IS NULL WHERE i.user_id=? AND i.tci_id=? AND i.session_id=? AND i.feedback<>'' ORDER BY i.feedback_at DESC,i.message_id DESC".($lock?' FOR UPDATE':''));
  $q->execute([$uid,$tid,$sid]); $out=[];
  foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $a=coreui_tci_result_actions($r);
    $out[]=['id'=>(int)$r['message_id'],'kind'=>$a['kind'],'title'=>mb_substr($a['title'],0,200,'UTF-8'),'feedback'=>$a['feedback'],
      'sources'=>json_decode((string)$r['sources_json'],true)?:[],'excerpt'=>mb_substr((string)$r['message'],0,1500,'UTF-8'),'at'=>$r['feedback_at']];
  }
  return $out;
}

/** Exact title/URL gates complement (not replace) the Core's semantic review.
 * Positive feedback on the same item, or revocation, takes precedence. Do not
 * block a genuinely new event merely because its broad subject is similar. */
function coreui_tci_feedback_blocks(array $feedback,string $title,array $urls=[]): bool {
  $norm=static fn(string $s):string=>mb_strtolower(trim(preg_replace('/\s+/u',' ',$s)??''),'UTF-8');
  $title=$norm($title); $urls=array_map(static fn($u)=>explode('#',(string)$u,2)[0],$urls);
  foreach ($feedback as $f) {
    $same=$title!=='' && $title===$norm((string)($f['title']??''));
    foreach (($f['sources']??[]) as $url) if (in_array(explode('#',(string)$url,2)[0],$urls,true)) $same=true;
    if ($same) return in_array($f['feedback']??'',['dismissed','resolved'],true);
  }
  return false;
}

/** Local ranking uses significant title terms from public article receipts.
 * It runs even for explicitly scheduled news on an external API Core: no
 * private preferences have to leave the server. Only a strong match to a
 * dismissed news topic is removed; positive matches move up, not monopolize. */
function coreui_tci_feedback_title_terms(string $title): array {
  $words=preg_split('/[^\p{L}]+/u',mb_strtolower($title,'UTF-8'),-1,PREG_SPLIT_NO_EMPTY)?:[];
  $stop=['aktuell','aktuelle','nachrichten','news','update','updates','januar','februar','märz','april','juni','juli','august','september','oktober','november','dezember','heute','neues','neue','neuer','artikel','report','about','latest','reports','today','current','release','released','releases','version','changes','change','stichtag','steht','wichtig','wichtige'];
  return array_values(array_unique(array_filter($words,static fn($w)=>mb_strlen($w,'UTF-8')>=5 && !in_array($w,$stop,true))));
}
function coreui_tci_feedback_filter_sources(array $rows,array $feedback): array {
  $ranked=[];
  foreach ($rows as $i=>$r) {
    if (!is_array($r) || coreui_tci_feedback_blocks($feedback,(string)($r['title']??''),[(string)($r['url']??'')])) continue;
    $terms=coreui_tci_feedback_title_terms((string)($r['title']??'')); $score=0; $blocked=false;
    foreach ($feedback as $f) {
      if (($f['kind']??'')!=='news') continue;
      $prior=coreui_tci_feedback_title_terms((string)($f['title']??''));
      $matches=array_intersect($terms,$prior);
      if (!$matches) continue;
      $strong=count($matches)>=2 && count($matches)/max(1,count($prior))>=0.5;
      // A single distinctive compound in a very narrow headline also counts.
      if (!$strong && count($prior)<=2) foreach ($matches as $word) if (mb_strlen($word,'UTF-8')>=12) $strong=true;
      if (!$strong) continue;
      $blocked=($f['feedback']??'')==='dismissed';
      if (($f['feedback']??'')==='interested') $score=1;
      break; // newest applicable explicit feedback wins
    }
    if (!$blocked) $ranked[]=['row'=>$r,'score'=>$score,'order'=>$i];
  }
  usort($ranked,static fn($a,$b)=>($b['score']<=>$a['score'])?:($a['order']<=>$b['order']));
  return array_column($ranked,'row');
}

function coreui_tci_workspace_state(PDO $pdo,int $uid): array {
  $tci=coreui_tci_require($pdo,$uid);
  if (!coreui_tci_workspace_ready($pdo)) coreui_tci_fail('migration_required',503);
  // Join the exact private chat message, never retain a parallel copy of its text.
  $q=$pdo->prepare("SELECT i.message_id,i.kind,i.title,i.sources_json,i.initiative_evidence_json,i.action_kind,i.feedback,m.message,m.created_at FROM stu_personal_tci_updates i JOIN stu_chat_messages m ON m.id=i.message_id AND m.user_id=i.user_id AND m.session_id=i.session_id AND m.character_id=i.tci_id AND m.channel='console' AND m.deleted_at IS NULL WHERE i.user_id=? AND i.tci_id=? AND i.session_id=? AND i.kind IN ('feed','idea','goal') ORDER BY i.message_id DESC LIMIT 100");
  $q->execute([$uid,$tci['id'],(string)($tci['chat_session_id']??'')]);
  $items=['feed'=>[],'idea'=>[],'goal'=>[]];
  foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
    if (!isset($items[$row['kind']])) continue;
    $sources=json_decode((string)$row['sources_json'],true);
    $meta=json_decode((string)($row['initiative_evidence_json']??''),true);
    if (is_array($meta) && !empty($meta['expires']) && $meta['expires']<gmdate('Y-m-d')) continue;
    $items[$row['kind']][]=['message_id'=>(int)$row['message_id'],'title'=>$row['title'],'text'=>$row['message'],
      'sources'=>is_array($sources)?$sources:[],'created_at'=>$row['created_at'],'proposal_type'=>is_array($meta)?($meta['kind']??''):'','actions'=>coreui_tci_result_actions($row)];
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
