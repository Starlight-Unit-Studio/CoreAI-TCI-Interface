<?php
declare(strict_types=1);
require_once __DIR__ . '/personal_tci_store.php';
require_once __DIR__ . '/personal_tci_rights.php';
require_once __DIR__ . '/console_session_store.php';
require_once __DIR__ . '/console_task_jobs.php';
require_once __DIR__ . '/personal_tci_workspace.php';
require_once __DIR__ . '/personal_tci_discovery.php';

/**
 * Personal TCI background work. This is a durable work queue, not a model
 * queue: every inference is made by the existing serial Core caller.
 * Only read-only capabilities may be registered for autonomous work.
 */
const COREUI_TCI_BG_LIMIT = 12;
const COREUI_TCI_BG_LEASE_SECONDS = 3600;
const COREUI_TCI_BG_REPEAT_MINUTES = [0,60,1440];
const COREUI_TCI_BG_SEEN_MAX = 200;

function coreui_tci_bg_ready(PDO $pdo): bool {
  try {
    $pdo->query('SELECT tci_id,user_id,enabled,auto_feed_enabled,proactive_enabled,proactive_public_web,proactive_start,proactive_end,proactive_timezone,proactive_taboos,last_proactive_at,initiative_threads_json,cursor_message_id,last_review_at FROM stu_personal_tci_background_prefs LIMIT 0');
    $pdo->query('SELECT id,tci_id,user_id,session_id,origin,status,lease_token,plan_json,evidence_json,repeat_minutes,next_run_at,seen_sources_json FROM stu_personal_tci_background_tasks LIMIT 0');
    return true;
  } catch (Throwable) { return false; }
}

function coreui_tci_bg_require(PDO $pdo, int $uid): array {
  $tci = coreui_tci_require($pdo, $uid);
  if (!coreui_tci_bg_ready($pdo)) coreui_tci_fail('migration_required', 503);
  return $tci;
}

function coreui_tci_bg_goal(mixed $value): string {
  if (!is_string($value)) return '';
  $value = trim($value);
  return $value !== '' && mb_strlen($value, 'UTF-8') <= 2000 ? $value : '';
}

function coreui_tci_bg_public(array $row): array {
  return [
    'id'=>(int)$row['id'], 'origin'=>(string)$row['origin'], 'goal'=>(string)$row['goal'],
    'status'=>(string)$row['status'], 'priority'=>(int)$row['priority'],
    'result_message_id'=>(int)($row['result_message_id'] ?? 0),
    'error'=>(string)($row['error_code'] ?? ''),
    'repeat_minutes'=>(int)($row['repeat_minutes']??0),
    'next_run_at'=>!empty($row['next_run_unix'])?gmdate('c',(int)$row['next_run_unix']):null,
    'created_at'=>(string)$row['created_at'], 'updated_at'=>(string)$row['updated_at'],
  ];
}

function coreui_tci_bg_state(PDO $pdo, int $uid): array {
  $tci = coreui_tci_require($pdo, $uid, true);
  $ready = coreui_tci_bg_ready($pdo);
  if (!$ready) return ['ok'=>true,'available'=>false,'enabled'=>false,'items'=>[],'tci_id'=>$tci['id']];
  $q = $pdo->prepare('SELECT enabled FROM stu_personal_tci_background_prefs WHERE user_id=? AND tci_id=?');
  $q->execute([$uid,$tci['id']]);
  $enabled = (int)$q->fetchColumn() === 1;
  $q = $pdo->prepare("SELECT *,UNIX_TIMESTAMP(next_run_at) AS next_run_unix FROM stu_personal_tci_background_tasks WHERE user_id=? AND tci_id=? AND status <> 'skipped' "
    . "ORDER BY CASE WHEN status IN ('queued','running','paused') THEN 0 ELSE 1 END, priority DESC, id DESC LIMIT 100");
  $q->execute([$uid,$tci['id']]);
  return ['ok'=>true,'available'=>coreui_tci_settings($pdo)['enabled'],'enabled'=>$enabled,
    'paused'=>$tci['status']==='paused','tci_id'=>$tci['id'],
    'items'=>array_map('coreui_tci_bg_public',$q->fetchAll(PDO::FETCH_ASSOC) ?: [])];
}

function coreui_tci_bg_lock_tci(PDO $pdo,int $uid,string $tci): void {
  $q=$pdo->prepare('SELECT id FROM stu_personal_tcis WHERE id=? AND user_id=? FOR UPDATE');
  $q->execute([$tci,$uid]);
  if (!$q->fetchColumn()) coreui_tci_fail('tci_not_found',404);
}

function coreui_tci_bg_set_enabled(PDO $pdo,int $uid,bool $on): void {
  $tci=$on?coreui_tci_bg_require($pdo,$uid):coreui_tci_require($pdo,$uid,true);
  if (!coreui_tci_bg_ready($pdo)) coreui_tci_fail('migration_required',503);
  coreui_task_jobs_atomic($pdo,static function()use($pdo,$uid,$tci,$on):void {
    coreui_tci_bg_lock_tci($pdo,$uid,$tci['id']);
    $q=$pdo->prepare('SELECT enabled FROM stu_personal_tci_background_prefs WHERE tci_id=? AND user_id=?');
    $q->execute([$tci['id'],$uid]);
    $was=(int)$q->fetchColumn()===1;
    if ($was===$on) return;
    // Opt-in is forward-looking; never review the existing private history
    // retroactively. A later new assistant reply may become a candidate.
    $q=$pdo->prepare("SELECT COALESCE(MAX(id),0) FROM stu_chat_messages WHERE user_id=? AND session_id=? AND channel='console'");
    $q->execute([$uid,(string)($tci['chat_session_id']??'')]);
    $cursor=(int)$q->fetchColumn();
    $q=$pdo->prepare('INSERT INTO stu_personal_tci_background_prefs (tci_id,user_id,enabled,cursor_message_id,last_review_at) '
      .'VALUES (?,?,?,?,NULL) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),cursor_message_id=VALUES(cursor_message_id),last_review_at=NULL,proactive_enabled=IF(VALUES(enabled)=0,0,proactive_enabled),proactive_public_web=IF(VALUES(enabled)=0,0,proactive_public_web)');
    $q->execute([$tci['id'],$uid,$on?1:0,$cursor]);
    if (!$on) {
      $q=$pdo->prepare("UPDATE stu_personal_tci_background_tasks SET status='cancelled',lease_token=NULL,lease_until=NULL,error_code='initiative_disabled' "
        ."WHERE user_id=? AND tci_id=? AND origin='initiative' AND status IN ('queued','running','paused')");
      $q->execute([$uid,$tci['id']]);
    }
  });
}

/** Separate permission for unsolicited local reviews while the chat is idle. */
function coreui_tci_bg_proactive_set(PDO $pdo,int $uid,array $body): void {
  $tci=coreui_tci_bg_require($pdo,$uid);
  $on=$body['on']??null; $start=$body['start']??null; $end=$body['end']??null; $zone=$body['timezone']??null; $taboos=$body['taboos']??null; $web=$body['public_web']??false;
  if (!is_bool($on) || !is_bool($web) || !is_string($start) || !is_string($end) || !is_string($zone) || !is_string($taboos)
      || mb_strlen($taboos,'UTF-8')>2000 || strlen($zone)>64
      || !in_array($zone,DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),true)
      || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$start) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$end)) coreui_tci_fail('invalid_input',422);
  if ($on && $tci['status']!=='active') coreui_tci_fail('tci_paused',409);
  if ($on) coreui_tci_chat_open($pdo,$uid,$tci);
  coreui_task_jobs_atomic($pdo,static function()use($pdo,$uid,$tci,$on,$start,$end,$zone,$taboos,$web):void {
    $tid=$tci['id']; coreui_tci_bg_lock_tci($pdo,$uid,$tid);
    $q=$pdo->prepare('SELECT enabled,proactive_enabled FROM stu_personal_tci_background_prefs WHERE user_id=? AND tci_id=? FOR UPDATE');
    $q->execute([$uid,$tid]); $old=$q->fetch(PDO::FETCH_ASSOC)?:[];
    if ($on && (int)($old['enabled']??0)!==1) coreui_tci_fail('invalid_input',422);
    $q=$pdo->prepare('INSERT INTO stu_personal_tci_background_prefs (tci_id,user_id,proactive_enabled,proactive_public_web,proactive_start,proactive_end,proactive_timezone,proactive_taboos) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE last_proactive_at=IF(proactive_enabled<>VALUES(proactive_enabled),NULL,last_proactive_at),proactive_enabled=VALUES(proactive_enabled),proactive_public_web=VALUES(proactive_public_web),proactive_start=VALUES(proactive_start),proactive_end=VALUES(proactive_end),proactive_timezone=VALUES(proactive_timezone),proactive_taboos=VALUES(proactive_taboos)');
    $q->execute([$tid,$uid,$on?1:0,$on&&$web?1:0,$start,$end,$zone,trim($taboos)]);
    if (!$on) {
      $q=$pdo->prepare("UPDATE stu_personal_tci_background_tasks SET status='cancelled',lease_token=NULL,lease_until=NULL,error_code='initiative_disabled' WHERE user_id=? AND tci_id=? AND origin='initiative' AND source_message_id IS NULL AND status IN ('queued','running','paused')");
      $q->execute([$uid,$tid]);
    }
  });
}

function coreui_tci_bg_periodic(array $job): bool {
  return ($job['origin']??'')==='initiative' && array_key_exists('source_message_id',$job) && empty($job['source_message_id']);
}

function coreui_tci_bg_delivery_open(PDO $pdo,array $job): bool {
  return ($job['origin']??'')==='manual' || coreui_tci_proactive_window(coreui_tci_proactive_settings($pdo,(int)$job['user_id'],(string)$job['tci_id']));
}

/** One durable periodic feed per personal TCI. Change its interval without
 * restarting an active lease, clearing receipts, or adding another task.
 * Revocation fences an in-flight call and preserves past publications. */
function coreui_tci_bg_feed_set(PDO $pdo,int $uid,bool $on,mixed $repeat=null): void {
  if ($repeat!==null && (!is_int($repeat) || !in_array($repeat,COREUI_TCI_FEED_MINUTES,true))) coreui_tci_fail('invalid_input',422);
  $tci=coreui_tci_bg_require($pdo,$uid);
  if ($on && $tci['status']!=='active') coreui_tci_fail('tci_paused',409);
  $sid=$on?coreui_tci_chat_open($pdo,$uid,$tci)['id']:(string)($tci['chat_session_id']??'');
  coreui_task_jobs_atomic($pdo,static function()use($pdo,$uid,$tci,$sid,$on,$repeat):void {
    $tid=$tci['id']; coreui_tci_bg_lock_tci($pdo,$uid,$tid);
    $q=$pdo->prepare('SELECT auto_feed_enabled FROM stu_personal_tci_background_prefs WHERE user_id=? AND tci_id=? FOR UPDATE');
    $q->execute([$uid,$tid]); $was=(int)$q->fetchColumn()===1;
    $q=$pdo->prepare("SELECT id,repeat_minutes,status FROM stu_personal_tci_background_tasks WHERE user_id=? AND tci_id=? AND origin='feed' ORDER BY id DESC LIMIT 1 FOR UPDATE");
    $q->execute([$uid,$tid]); $row=$q->fetch(PDO::FETCH_ASSOC);
    $prior=(int)($row['repeat_minutes']??0);
    $interval=$repeat??(in_array($prior,COREUI_TCI_FEED_MINUTES,true)?$prior:COREUI_TCI_FEED_DEFAULT_MINUTES);
    if (!$on && !$was) return;
    if ($on && $was && $row && in_array($row['status'],['queued','running','paused'],true)) {
      if ($prior!==$interval) {
        // Keep the last completion as the base of a queued schedule. An active
        // run finishes normally and uses the new interval when it settles.
        $q=$pdo->prepare("UPDATE stu_personal_tci_background_tasks SET next_run_at=CASE WHEN status='queued' AND attempts=0 AND next_run_at IS NOT NULL THEN GREATEST(NOW(),TIMESTAMPADD(MINUTE,?-repeat_minutes,next_run_at)) ELSE next_run_at END,repeat_minutes=? WHERE id=? AND user_id=? AND tci_id=? AND origin='feed'");
        $q->execute([$interval,$interval,$row['id'],$uid,$tid]);
      }
      return;
    }
    if ($on) {
      $q=$pdo->prepare("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE user_id=? AND tci_id=? AND status IN ('queued','running','paused')");
      $q->execute([$uid,$tid]);
      if ((int)$q->fetchColumn()>=COREUI_TCI_BG_LIMIT) coreui_tci_fail('background_limit',409);
    }
    $q=$pdo->prepare('INSERT INTO stu_personal_tci_background_prefs (tci_id,user_id,auto_feed_enabled) VALUES (?,?,?) ON DUPLICATE KEY UPDATE auto_feed_enabled=VALUES(auto_feed_enabled)');
    $q->execute([$tid,$uid,$on?1:0]);
    if (!$on) {
      $q=$pdo->prepare("UPDATE stu_personal_tci_background_tasks SET status='cancelled',lease_token=NULL,lease_until=NULL,plan_json=NULL,evidence_json=NULL,error_code='feed_disabled' WHERE user_id=? AND tci_id=? AND origin='feed' AND status IN ('queued','running','paused')");
      $q->execute([$uid,$tid]); return;
    }
    if ($row) {
      $q=$pdo->prepare("UPDATE stu_personal_tci_background_tasks SET session_id=?,repeat_minutes=?,status='queued',next_run_at=NULL,attempts=0,plan_json=NULL,evidence_json=NULL,lease_token=NULL,lease_until=NULL,error_code=NULL WHERE id=? AND user_id=? AND tci_id=? AND origin='feed'");
      $q->execute([$sid,$interval,$row['id'],$uid,$tid]);
    } else {
      $q=$pdo->prepare("INSERT INTO stu_personal_tci_background_tasks (user_id,tci_id,session_id,origin,goal,repeat_minutes,priority) VALUES (?,?,?,'feed','Automatischer Feed',?,0)");
      $q->execute([$uid,$tid,$sid,$interval]);
    }
  });
}

function coreui_tci_bg_repeating(array $job): bool {
  $repeat=(int)($job['repeat_minutes']??0);
  return $job['origin']==='feed'?in_array($repeat,COREUI_TCI_FEED_MINUTES,true):($job['origin']==='manual' && in_array($repeat,[60,1440],true));
}

function coreui_tci_bg_create(PDO $pdo,int $uid,mixed $raw,mixed $repeat=0): int {
  $tci=coreui_tci_bg_require($pdo,$uid);
  $goal=coreui_tci_bg_goal($raw);
  if ($goal==='' || !is_int($repeat) || !in_array($repeat,COREUI_TCI_BG_REPEAT_MINUTES,true)) coreui_tci_fail('invalid_input',422);
  if ($tci['status']!=='active') coreui_tci_fail('tci_paused',409);
  $session=coreui_tci_chat_open($pdo,$uid,$tci);
  return coreui_task_jobs_atomic($pdo,static function()use($pdo,$uid,$tci,$goal,$session,$repeat):int {
    coreui_tci_bg_lock_tci($pdo,$uid,$tci['id']);
    $q=$pdo->prepare("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE user_id=? AND tci_id=? AND status IN ('queued','running','paused')");
    $q->execute([$uid,$tci['id']]);
    if ((int)$q->fetchColumn()>=COREUI_TCI_BG_LIMIT) coreui_tci_fail('background_limit',409);
    $q=$pdo->prepare("INSERT INTO stu_personal_tci_background_tasks (user_id,tci_id,session_id,origin,goal,repeat_minutes) VALUES (?,?,?,'manual',?,?)");
    $q->execute([$uid,$tci['id'],$session['id'],$goal,$repeat]);
    return (int)$pdo->lastInsertId();
  });
}

/** Edit the existing manual task, not a second copy. The old lease and
 * checkpoints are invalidated atomically; a prior chat receipt remains intact.
 * Saving a paused job keeps it paused. Saving a finished job restarts it. */
function coreui_tci_bg_edit(PDO $pdo,int $uid,int $id,mixed $raw,mixed $repeat): void {
  $tci=coreui_tci_bg_require($pdo,$uid);
  $goal=coreui_tci_bg_goal($raw);
  if ($id<=0 || $goal==='' || !is_int($repeat) || !in_array($repeat,COREUI_TCI_BG_REPEAT_MINUTES,true)) coreui_tci_fail('invalid_input',422);
  coreui_task_jobs_atomic($pdo,static function()use($pdo,$uid,$tci,$id,$goal,$repeat):void {
    $tid=$tci['id']; coreui_tci_bg_lock_tci($pdo,$uid,$tid);
    $q=$pdo->prepare("SELECT status,origin,goal,repeat_minutes FROM stu_personal_tci_background_tasks WHERE id=? AND user_id=? AND tci_id=? FOR UPDATE");
    $q->execute([$id,$uid,$tid]); $row=$q->fetch(PDO::FETCH_ASSOC);
    if (!$row) coreui_tci_fail('activity_not_found',404);
    if ($row['origin']!=='manual' || $row['status']==='skipped') coreui_tci_fail('invalid_input',422);
    $live=in_array($row['status'],['queued','running','paused'],true);
    $changed=$row['goal']!==$goal || (int)$row['repeat_minutes']!==$repeat;
    if ($live && !$changed) return;
    if ($row['status']!=='paused' && $tci['status']!=='active') coreui_tci_fail('tci_paused',409);
    if (!$live) {
      $q=$pdo->prepare("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE user_id=? AND tci_id=? AND status IN ('queued','running','paused')");
      $q->execute([$uid,$tid]);
      if ((int)$q->fetchColumn()>=COREUI_TCI_BG_LIMIT) coreui_tci_fail('background_limit',409);
    }
    $status=$row['status']==='paused'?'paused':'queued';
    $q=$pdo->prepare("UPDATE stu_personal_tci_background_tasks SET goal=?,repeat_minutes=?,status=?,next_run_at=NULL,attempts=0,error_code=NULL,plan_json=NULL,evidence_json=NULL,lease_token=NULL,lease_until=NULL,seen_sources_json=IF(?,NULL,seen_sources_json) WHERE id=? AND user_id=? AND tci_id=? AND origin='manual'");
    $q->execute([$goal,$repeat,$status,$row['goal']!==$goal?1:0,$id,$uid,$tid]);
  });
}

/** Remove a task without deleting chat messages or workspace receipts.
 * Recent initiative tombstones retain only quota/source fencing data until
 * the rolling daily limit expires. Thus deleting history cannot buy more runs.
 * The automatic Feed is a subscription; stop it in its own settings first. */
function coreui_tci_bg_delete(PDO $pdo,int $uid,int $id): void {
  $tci=coreui_tci_require($pdo,$uid,true);
  if (!coreui_tci_bg_ready($pdo)) coreui_tci_fail('migration_required',503);
  if ($id<=0) coreui_tci_fail('invalid_input',422);
  coreui_task_jobs_atomic($pdo,static function()use($pdo,$uid,$tci,$id):void {
    $tid=$tci['id']; coreui_tci_bg_lock_tci($pdo,$uid,$tid);
    $q=$pdo->prepare("SELECT origin,status,created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY) AS recent FROM stu_personal_tci_background_tasks WHERE id=? AND user_id=? AND tci_id=? FOR UPDATE");
    $q->execute([$id,$uid,$tid]); $row=$q->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['status']==='skipped') coreui_tci_fail('activity_not_found',404);
    if ($row['origin']==='feed' && in_array($row['status'],['queued','running','paused'],true)) coreui_tci_fail('invalid_input',422);
    if ($row['origin']==='initiative' && (int)$row['recent']===1) {
      $q=$pdo->prepare("UPDATE stu_personal_tci_background_tasks SET status='skipped',goal='',plan_json=NULL,evidence_json=NULL,seen_sources_json=NULL,result_message_id=NULL,error_code=NULL,next_run_at=NULL,lease_token=NULL,lease_until=NULL WHERE id=? AND user_id=? AND tci_id=?");
    } else {
      $q=$pdo->prepare("DELETE FROM stu_personal_tci_background_tasks WHERE id=? AND user_id=? AND tci_id=?");
    }
    $q->execute([$id,$uid,$tid]);
  });
}

function coreui_tci_bg_update(PDO $pdo,int $uid,int $id,string $action): void {
  $tci=coreui_tci_bg_require($pdo,$uid);
  if (in_array($action,['retry','retry_hourly','retry_daily'],true)) {
    if ($tci['status']!=='active') coreui_tci_fail('tci_paused',409);
    coreui_task_jobs_atomic($pdo,static function()use($pdo,$uid,$tci,$id,$action):void {
      coreui_tci_bg_lock_tci($pdo,$uid,$tci['id']);
      $q=$pdo->prepare("SELECT status,origin,repeat_minutes FROM stu_personal_tci_background_tasks WHERE id=? AND user_id=? AND tci_id=? FOR UPDATE");
      $q->execute([$id,$uid,$tci['id']]); $row=$q->fetch(PDO::FETCH_ASSOC);
      if (!$row) coreui_tci_fail('activity_not_found',404);
      if ($row['status']!=='failed' || $row['origin']!=='manual') coreui_tci_fail('invalid_input',422);
      $q=$pdo->prepare("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE user_id=? AND tci_id=? AND status IN ('queued','running','paused')");
      $q->execute([$uid,$tci['id']]);
      if ((int)$q->fetchColumn()>=COREUI_TCI_BG_LIMIT) coreui_tci_fail('background_limit',409);
      $repeat=$action==='retry_hourly'?60:($action==='retry_daily'?1440:(int)$row['repeat_minutes']);
      $q=$pdo->prepare("UPDATE stu_personal_tci_background_tasks SET status='queued',repeat_minutes=?,next_run_at=NULL,attempts=0,error_code=NULL,plan_json=NULL,evidence_json=NULL,lease_token=NULL,lease_until=NULL WHERE id=? AND user_id=? AND tci_id=? AND status='failed'");
      $q->execute([$repeat,$id,$uid,$tci['id']]);
    });
    return;
  }
  // A paused or cancelled worker loses its fencing token immediately. Its
  // in-flight read-only call can finish but can no longer publish anything.
  $fragment=match($action) {
    'pause'=>"status='paused',lease_token=NULL,lease_until=NULL WHERE status IN ('queued','running')",
    'resume'=>"status='queued',lease_token=NULL,lease_until=NULL,attempts=0,error_code=NULL WHERE status='paused'",
    'cancel'=>"status='cancelled',lease_token=NULL,lease_until=NULL WHERE status IN ('queued','running','paused')",
    'high'=>"priority=2 WHERE status IN ('queued','paused')",
    'normal'=>"priority=1 WHERE status IN ('queued','paused')",
    default=>null,
  };
  if ($id<=0 || $fragment===null) coreui_tci_fail('invalid_input',422);
  $q=$pdo->prepare('UPDATE stu_personal_tci_background_tasks SET '.$fragment." AND id=? AND user_id=? AND tci_id=? AND origin<>'feed'");
  $q->execute([$id,$uid,$tci['id']]);
  if ($q->rowCount()===0) {
    $q=$pdo->prepare('SELECT origin FROM stu_personal_tci_background_tasks WHERE id=? AND user_id=? AND tci_id=?');
    $q->execute([$id,$uid,$tci['id']]);
    $origin=$q->fetchColumn();
    if ($origin===false) coreui_tci_fail('activity_not_found',404);
    if ($origin==='feed') coreui_tci_fail('invalid_input',422);
  }
}

/** No background work during maintenance or for a disabled, deleted, locked,
 * archived, paused or banned account/TCI. Verifies the immutable chat binding. */
function coreui_tci_bg_scope(PDO $pdo,array $job): bool {
  if (!coreui_tci_settings($pdo)['enabled'] || !empty(stu_maintenance_status($pdo)['enabled'])) return false;
  $q=$pdo->prepare("SELECT t.id FROM stu_personal_tcis t JOIN stu_users u ON u.id=t.user_id "
    ."JOIN stu_console_sessions s ON s.id=t.chat_session_id AND s.user_id=t.user_id AND s.personal_tci_id=t.id "
    ."LEFT JOIN stu_personal_tci_background_prefs p ON p.tci_id=t.id AND p.user_id=t.user_id "
    ."LEFT JOIN stu_user_security sec ON sec.user_id=t.user_id "
    ."WHERE t.id=? AND t.user_id=? AND s.id=? AND t.status='active' AND u.is_guest=0 "
    ."AND (u.banned_until IS NULL OR u.banned_until<=NOW()) AND COALESCE(sec.lockdown,0)=0 AND s.archived_at IS NULL AND s.locked_at IS NULL "
    ."AND (?='manual' OR (?='initiative' AND p.enabled=1 AND (?=0 OR p.proactive_enabled=1)) OR (?='feed' AND p.auto_feed_enabled=1))");
  $q->execute([$job['tci_id'],$job['user_id'],$job['session_id'],$job['origin'],$job['origin'],coreui_tci_bg_periodic($job)?1:0,$job['origin']]);
  return (bool)$q->fetchColumn();
}

/** One bounded review after a new conversation reply, at most once per 15
 * minutes per TCI. No review of automated messages (they have no reply_to_id).
 * No perpetual self-triggered chain. Idle reviews have a separate permission. */
function coreui_tci_bg_offer(PDO $pdo,?int $onlyUid=null): void {
  if (!coreui_tci_settings($pdo)['enabled'] || !empty(stu_maintenance_status($pdo)['enabled'])) return;
  $q=$pdo->query("SELECT p.user_id,p.tci_id,t.chat_session_id AS session_id FROM stu_personal_tci_background_prefs p "
    ."JOIN stu_personal_tcis t ON t.id=p.tci_id AND t.user_id=p.user_id AND t.status='active' "
    ."JOIN stu_users u ON u.id=t.user_id AND u.is_guest=0 AND (u.banned_until IS NULL OR u.banned_until<=NOW()) "
    ."JOIN stu_console_sessions s ON s.id=t.chat_session_id AND s.user_id=t.user_id AND s.personal_tci_id=t.id AND s.archived_at IS NULL AND s.locked_at IS NULL "
    ."LEFT JOIN stu_user_security sec ON sec.user_id=t.user_id "
    ."WHERE COALESCE(sec.lockdown,0)=0 AND p.enabled=1 AND (p.last_review_at IS NULL OR p.last_review_at<DATE_SUB(NOW(),INTERVAL 15 MINUTE)) "
    ."AND EXISTS (SELECT 1 FROM stu_chat_messages m WHERE m.user_id=p.user_id AND m.session_id=t.chat_session_id "
    ."AND m.character_id=t.id AND m.channel='console' AND m.deleted_at IS NULL AND m.reply_to_id IS NOT NULL AND m.id>p.cursor_message_id) "
    ."AND (SELECT COUNT(*) FROM stu_personal_tci_background_tasks x WHERE x.tci_id=t.id AND x.origin='initiative' AND x.created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY))<8 "
    ."AND NOT EXISTS (SELECT 1 FROM stu_personal_tci_background_tasks b WHERE b.tci_id=t.id AND b.status IN ('queued','running','paused') AND b.origin='initiative') "
    ."AND (".($onlyUid===null?"1=1":"p.user_id=".(int)$onlyUid).") ORDER BY COALESCE(p.last_review_at,'1970-01-01'),p.tci_id LIMIT 20");
  foreach ($q->fetchAll(PDO::FETCH_ASSOC) ?: [] as $scope) {
    $scope['origin']='initiative'; $scope['source_message_id']=1;
    if (!coreui_tci_bg_scope($pdo,$scope) || !coreui_tci_bg_delivery_open($pdo,$scope)) continue;
    $made=coreui_task_jobs_atomic($pdo,static function()use($pdo,$scope):bool {
      $uid=(int)$scope['user_id']; $tid=(string)$scope['tci_id']; $sid=(string)$scope['session_id'];
      coreui_tci_bg_lock_tci($pdo,$uid,$tid);
      $p=$pdo->prepare("SELECT cursor_message_id FROM stu_personal_tci_background_prefs WHERE tci_id=? AND user_id=? AND enabled=1 "
        ."AND (last_review_at IS NULL OR last_review_at<DATE_SUB(NOW(),INTERVAL 15 MINUTE)) FOR UPDATE");
      $p->execute([$tid,$uid]); $cursor=$p->fetchColumn();
      if ($cursor===false || !coreui_tci_bg_scope($pdo,$scope)) return false;
      $q=$pdo->prepare("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE tci_id=? AND user_id=? AND status IN ('queued','running','paused')");
      $q->execute([$tid,$uid]); if ((int)$q->fetchColumn()>=COREUI_TCI_BG_LIMIT) return false;
      $q=$pdo->prepare("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE tci_id=? AND user_id=? AND origin='initiative' AND created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY)");
      $q->execute([$tid,$uid]); if ((int)$q->fetchColumn()>=8) return false;
      $q=$pdo->prepare("SELECT id FROM stu_personal_tci_background_tasks WHERE tci_id=? AND user_id=? AND origin='initiative' AND status IN ('queued','running','paused')");
      $q->execute([$tid,$uid]); if ($q->fetchColumn()) return false;
      $q=$pdo->prepare("SELECT m.id FROM stu_chat_messages m JOIN stu_chat_messages u ON u.id=m.reply_to_id "
        ."AND u.user_id=m.user_id AND u.session_id=m.session_id AND u.channel='console' AND u.deleted_at IS NULL AND u.character_id<>m.character_id "
        ."WHERE m.user_id=? AND m.session_id=? AND m.character_id=? AND m.channel='console' AND m.deleted_at IS NULL AND m.id>? ORDER BY m.id DESC LIMIT 1");
      $q->execute([$uid,$sid,$tid,(int)$cursor]); $source=(int)$q->fetchColumn();
      if (!$source) return false;
      $q=$pdo->prepare("INSERT INTO stu_personal_tci_background_tasks (tci_id,user_id,session_id,origin,source_message_id,goal,priority) VALUES (?,?,?,'initiative',?,'Eigeninitiative',0)");
      $q->execute([$tid,$uid,$sid,$source]);
      $q=$pdo->prepare('UPDATE stu_personal_tci_background_prefs SET cursor_message_id=?,last_review_at=NOW() WHERE tci_id=? AND user_id=?');
      $q->execute([$source,$tid,$uid]); return true;
    });
    if ($made) return;
  }
}

/** No fresh message is needed for an opted-in idle review. One review at most
 * every three hours, under the same eight/day and queue limits as initiative. */
function coreui_tci_bg_offer_periodic(PDO $pdo,?int $onlyUid=null): void {
  if (!coreui_tci_bg_ready($pdo) || !coreui_tci_settings($pdo)['enabled'] || !empty(stu_maintenance_status($pdo)['enabled'])) return;
  $q=$pdo->query("SELECT p.user_id,p.tci_id,t.chat_session_id AS session_id FROM stu_personal_tci_background_prefs p JOIN stu_personal_tcis t ON t.id=p.tci_id AND t.user_id=p.user_id AND t.status='active' WHERE p.enabled=1 AND p.proactive_enabled=1 AND (p.last_proactive_at IS NULL OR p.last_proactive_at<=DATE_SUB(NOW(),INTERVAL 3 HOUR)) AND (".($onlyUid===null?"1=1":"p.user_id=".(int)$onlyUid).") ORDER BY COALESCE(p.last_proactive_at,'1970-01-01'),p.tci_id LIMIT 20");
  foreach ($q->fetchAll(PDO::FETCH_ASSOC)?:[] as $scope) {
    $scope['origin']='initiative'; $scope['source_message_id']=null;
    if (!coreui_tci_bg_scope($pdo,$scope) || !coreui_tci_bg_delivery_open($pdo,$scope)) continue;
    $made=coreui_task_jobs_atomic($pdo,static function()use($pdo,$scope):bool {
      $uid=(int)$scope['user_id']; $tid=(string)$scope['tci_id']; $sid=(string)$scope['session_id'];
      coreui_tci_bg_lock_tci($pdo,$uid,$tid);
      $q=$pdo->prepare("SELECT proactive_enabled FROM stu_personal_tci_background_prefs WHERE user_id=? AND tci_id=? AND enabled=1 AND proactive_enabled=1 AND (last_proactive_at IS NULL OR last_proactive_at<=DATE_SUB(NOW(),INTERVAL 3 HOUR)) FOR UPDATE");
      $q->execute([$uid,$tid]); if (!$q->fetchColumn() || !coreui_tci_bg_scope($pdo,$scope) || !coreui_tci_bg_delivery_open($pdo,$scope)) return false;
      $q=$pdo->prepare("SELECT COUNT(*) AS active,COALESCE(SUM(origin='initiative'),0) AS initiative FROM stu_personal_tci_background_tasks WHERE user_id=? AND tci_id=? AND status IN ('queued','running','paused')");
      $q->execute([$uid,$tid]); $r=$q->fetch(PDO::FETCH_ASSOC);
      if ((int)$r['active']>=COREUI_TCI_BG_LIMIT || (int)$r['initiative']>0) return false;
      $q=$pdo->prepare("SELECT COUNT(*) FROM stu_personal_tci_background_tasks WHERE user_id=? AND tci_id=? AND origin='initiative' AND created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY)");
      $q->execute([$uid,$tid]); if ((int)$q->fetchColumn()>=8) return false;
      $q=$pdo->prepare("INSERT INTO stu_personal_tci_background_tasks (tci_id,user_id,session_id,origin,source_message_id,goal,priority) VALUES (?,?,?,'initiative',NULL,'Eigenständige Begleitung',0)");
      $q->execute([$tid,$uid,$sid]);
      $q=$pdo->prepare('UPDATE stu_personal_tci_background_prefs SET last_proactive_at=NOW() WHERE user_id=? AND tci_id=?');
      $q->execute([$uid,$tid]); return true;
    });
    if ($made) return;
  }
}

/** Reclaim only a read-only task, preserving its verified checkpoints. No
 * automatic replay is permitted for future adapters with side effects. */
function coreui_tci_bg_claim(PDO $pdo,?int $onlyUid=null): ?array {
  if (!coreui_tci_bg_ready($pdo) || !coreui_tci_settings($pdo)['enabled'] || !empty(stu_maintenance_status($pdo)['enabled'])) return null;
  // Remove redacted initiative deletion markers once they no longer count against the daily allowance.
  $pdo->exec("DELETE FROM stu_personal_tci_background_tasks WHERE origin='initiative' AND status='skipped' AND goal='' AND created_at<DATE_SUB(NOW(),INTERVAL 1 DAY)");
  $pdo->exec("UPDATE stu_personal_tci_background_tasks SET status=CASE WHEN attempts>=3 AND origin<>'feed' THEN 'failed' ELSE 'queued' END,"
    ."error_code=CASE WHEN attempts>=3 THEN 'worker_lost' ELSE NULL END,next_run_at=CASE WHEN attempts>=3 AND origin='feed' THEN DATE_ADD(NOW(),INTERVAL repeat_minutes MINUTE) ELSE next_run_at END,plan_json=CASE WHEN attempts>=3 AND origin='feed' THEN NULL ELSE plan_json END,evidence_json=CASE WHEN attempts>=3 AND origin='feed' THEN NULL ELSE evidence_json END,attempts=CASE WHEN attempts>=3 AND origin='feed' THEN 0 ELSE attempts END,lease_token=NULL,lease_until=NULL WHERE status='running' AND lease_until<NOW()".($onlyUid===null?'':' AND user_id='.(int)$onlyUid));
  $q=$pdo->query("SELECT b.* FROM stu_personal_tci_background_tasks b JOIN stu_personal_tcis t ON t.id=b.tci_id AND t.user_id=b.user_id "
    ."JOIN stu_users u ON u.id=b.user_id AND u.is_guest=0 AND (u.banned_until IS NULL OR u.banned_until<=NOW()) "
    ."JOIN stu_console_sessions s ON s.id=b.session_id AND s.id=t.chat_session_id AND s.user_id=b.user_id AND s.personal_tci_id=t.id AND s.archived_at IS NULL AND s.locked_at IS NULL "
    ."LEFT JOIN stu_user_security sec ON sec.user_id=t.user_id "
    ."LEFT JOIN stu_personal_tci_background_prefs p ON p.tci_id=t.id AND p.user_id=t.user_id "
    ."WHERE COALESCE(sec.lockdown,0)=0 AND (b.origin='manual' OR (b.origin='initiative' AND p.enabled=1 AND (b.source_message_id IS NOT NULL OR p.proactive_enabled=1)) OR (b.origin='feed' AND p.auto_feed_enabled=1)) AND b.status='queued' AND (b.next_run_at IS NULL OR b.next_run_at<=NOW()) AND t.status='active' AND NOT EXISTS (SELECT 1 FROM stu_console_agent_runs r "
    ."WHERE r.user_id=b.user_id AND r.session_id=b.session_id AND ((r.status='queued' AND r.updated_at>DATE_SUB(NOW(),INTERVAL 10 MINUTE)) OR (r.status='running' AND r.updated_at>DATE_SUB(NOW(),INTERVAL 3 MINUTE)))) "
    ."AND (".($onlyUid===null?"1=1":"b.user_id=".(int)$onlyUid).") ORDER BY b.priority DESC,b.id LIMIT 40");
  foreach ($q->fetchAll(PDO::FETCH_ASSOC) ?: [] as $job) {
    if (!coreui_tci_bg_scope($pdo,$job) || !coreui_tci_bg_delivery_open($pdo,$job)) continue;
    $token=bin2hex(random_bytes(16));
    $q=$pdo->prepare("UPDATE stu_personal_tci_background_tasks SET status='running',attempts=attempts+1,lease_token=?,lease_until=DATE_ADD(NOW(),INTERVAL "
      .COREUI_TCI_BG_LEASE_SECONDS." SECOND) WHERE id=? AND user_id=? AND tci_id=? AND status='queued' AND (next_run_at IS NULL OR next_run_at<=NOW())");
    $q->execute([$token,$job['id'],$job['user_id'],$job['tci_id']]);
    if ($q->rowCount()===1) return $job+['claim_token'=>$token];
  }
  return null;
}

function coreui_tci_bg_current(PDO $pdo,array $job): bool {
  if (!coreui_tci_bg_scope($pdo,$job)) return false;
  $q=$pdo->prepare("SELECT id FROM stu_personal_tci_background_tasks WHERE id=? AND user_id=? AND tci_id=? AND status='running' AND lease_token=? AND lease_until>NOW()");
  $q->execute([$job['id'],$job['user_id'],$job['tci_id'],$job['claim_token']]);
  return (bool)$q->fetchColumn();
}

function coreui_tci_bg_checkpoint(PDO $pdo,array $job,string $phase,array $data,?string $goal=null): bool {
  if (!in_array($phase,['plan_json','evidence_json'],true) || !coreui_tci_bg_current($pdo,$job)) return false;
  $json=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
  $q=$pdo->prepare("UPDATE stu_personal_tci_background_tasks SET ".$phase."=?,goal=COALESCE(?,goal),lease_until=DATE_ADD(NOW(),INTERVAL "
    .COREUI_TCI_BG_LEASE_SECONDS." SECOND) WHERE id=? AND user_id=? AND tci_id=? AND status='running' AND lease_token=?");
  $q->execute([$json,$goal,$job['id'],$job['user_id'],$job['tci_id'],$job['claim_token']]);
  return $q->rowCount()===1;
}

function coreui_tci_bg_settle(PDO $pdo,array $job,string $status,?string $error=null): void {
  if (!in_array($status,['queued','failed','skipped'],true)) throw new InvalidArgumentException('background_status');
  if ($job['origin']==='feed' && $status==='failed') {
    $q=$pdo->prepare("UPDATE stu_personal_tci_background_tasks SET status='queued',next_run_at=DATE_ADD(NOW(),INTERVAL repeat_minutes MINUTE),attempts=0,plan_json=NULL,evidence_json=NULL,lease_token=NULL,lease_until=NULL,error_code=? WHERE id=? AND user_id=? AND tci_id=? AND origin='feed' AND status='running' AND lease_token=?");
    $q->execute([$error,$job['id'],$job['user_id'],$job['tci_id'],$job['claim_token']]); return;
  }

  $q=$pdo->prepare("UPDATE stu_personal_tci_background_tasks SET status=?,error_code=?,lease_token=NULL,lease_until=NULL "
    ."WHERE id=? AND user_id=? AND tci_id=? AND status='running' AND lease_token=?");
  $q->execute([$status,$error,$job['id'],$job['user_id'],$job['tci_id'],$job['claim_token']]);
}

/** Registered adapters are server code, not model input. A future connector
 * must supply a real account-scoped authorization check and a read-only
 * implementation. Missing, denied, write-capable and unregistered tools are
 * excluded. No plugin credentials are accepted or persisted in task rows. */
function coreui_tci_bg_tools(array $registry,array $job): array {
  $out=[];
  foreach ($registry as $id=>$adapter) {
    if (!is_string($id) || !preg_match('/^[a-z][a-z0-9_]{0,31}$/D',$id) || in_array($id,['local','none'],true)
        || !is_array($adapter) || ($adapter['read_only']??false)!==true
        || !is_callable($adapter['authorize']??null) || !is_callable($adapter['read']??null)) continue;
    try { if ($adapter['authorize']($job)===true) $out[$id]=$adapter; } catch (Throwable) {}
  }
  return $out;
}

function coreui_tci_bg_parse_plan(string $raw,array $allowed,bool $initiative): ?array {
  $raw=trim($raw);
  // Local and API Cores sometimes wrap an otherwise exact JSON response in
  // a Markdown fence. Accept only one complete object, never arbitrary prose.
  if (preg_match('~^```(?:json)?[ \t]*\R(.*?)\R?```$~isD',$raw,$m)===1) $raw=trim($m[1]);
  $d=json_decode($raw,true);
  if (!is_array($d) || !is_string($d['tool']??null)) return null;
  $tool=$d['tool'];
  if ($tool==='none' && $initiative) return ['tool'=>'none','goal'=>'','query'=>''];
  if ($tool!=='local' && !in_array($tool,$allowed,true)) return null;
  $goal=coreui_tci_bg_goal($d['goal']??null);
  $query=$d['query']??'';
  if ($goal==='' || !is_string($query) || mb_strlen($query,'UTF-8')>400 || ($tool!=='local' && trim($query)==='')) return null;
  return ['tool'=>$tool,'goal'=>$goal,'query'=>$tool==='local'?'':trim($query)]+(($initiative && ($d['kind']??'')==='goal' && $tool==='local')?['kind'=>'goal']:[]);
}

function coreui_tci_bg_source(PDO $pdo,array $job,bool $lock=false): ?array {
  if ($job['origin']==='manual') {
    $context=['goal'=>$job['goal']];
    if (coreui_tci_bg_repeating($job) && coreui_tci_news_task($job)) $context['feedback']=json_encode(coreui_tci_result_feedback_context($pdo,(int)$job['user_id'],(string)$job['tci_id'],(string)$job['session_id'],$lock),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
    return $context;
  }
  $prefs=coreui_tci_proactive_settings($pdo,(int)$job['user_id'],(string)$job['tci_id'],$lock);
  if ($job['origin']==='feed') {
    $context=coreui_tci_discovery_context($pdo,$job,$lock);
    if ($context===null) return null;
    $context['taboos']=$prefs['taboos'];
    if ($prefs['on']) {
      $companion=coreui_tci_proactive_context($pdo,$job,$prefs,$lock);
      $context['dialogue']=$companion['dialogue']; $context['threads']=$companion['threads'];
      $context['tracked_goals']=$companion['tracked_goals'];
      if ($prefs['public_web']) $context+=$companion;
    }
    return $context;
  }
  if (coreui_tci_bg_periodic($job)) {
    if (!$prefs['on']) return null;
    $context=coreui_tci_discovery_context($pdo,$job,$lock);
    return $context===null?null:$context+coreui_tci_proactive_context($pdo,$job,$prefs,$lock);
  }
  $q=$pdo->prepare("SELECT u.message AS request,m.message AS answer FROM stu_chat_messages m JOIN stu_chat_messages u "
    ."ON u.id=m.reply_to_id AND u.user_id=m.user_id AND u.session_id=m.session_id AND u.channel='console' AND u.deleted_at IS NULL "
    ."WHERE m.id=? AND m.user_id=? AND m.session_id=? AND m.character_id=? AND m.channel='console' AND m.deleted_at IS NULL AND u.character_id<>m.character_id".($lock?' FOR UPDATE':''));
  $q->execute([$job['source_message_id'],$job['user_id'],$job['session_id'],$job['tci_id']]);
  $row=$q->fetch(PDO::FETCH_ASSOC);
  if (!$row) return null;
  $context=array_map('strval',$row)+['active_goals'=>coreui_tci_workspace_ready($pdo)?coreui_tci_discovery_goals($pdo,(int)$job['user_id'],(string)$job['tci_id'],$lock):'','taboos'=>$prefs['taboos']];
  {
    $discovery=coreui_tci_discovery_context($pdo,$job,$lock);
    if ($discovery===null) return null;
    $context+=coreui_tci_proactive_context($pdo,$job,$prefs,$lock)+$discovery;
  }
  return $context;
}

/** Return only new, valid source URLs; preserve a bounded history of hashes.
 * URL-level deduplication is not a judgment about whether two articles cover the same event. */
function coreui_tci_bg_new_sources(array $rows,mixed $previous): array {
  $seen=[];
  if (is_array($previous)) foreach ($previous as $h) if (is_string($h) && preg_match('/^[a-f0-9]{64}$/D',$h)) $seen[$h]=true;
  $out=[];
  foreach ($rows as $row) {
    $url=is_array($row)?(string)($row['url']??''):'';
    if (!preg_match('~^https?://[^\s]+$~iD',$url)) continue;
    $key=hash('sha256',explode('#',$url,2)[0]);
    if (isset($seen[$key])) continue;
    $seen[$key]=true; $out[]=$row;
  }
  return ['rows'=>$out,'seen'=>array_slice(array_keys($seen),-COREUI_TCI_BG_SEEN_MAX)];
}

/** For a recurring web task with no new verified URLs: keep the schedule,
 * publish no duplicate chat message or notification. Scope and lease are rechecked. */
function coreui_tci_bg_no_update(PDO $pdo,array $job,callable $allow,string $sourceHash,string $reason,?array $seen=null): bool {
  if (!in_array($reason,['no_new_sources','web_no_results','no_relevant_sources','no_topic','no_news_articles','invalid_news_report'],true) || !coreui_tci_bg_repeating($job)) return false;
  return coreui_task_jobs_atomic($pdo,static function()use($pdo,$job,$allow,$sourceHash,$reason,$seen):bool {
    coreui_tci_bg_lock_tci($pdo,(int)$job['user_id'],(string)$job['tci_id']);
    if (!coreui_tci_bg_current($pdo,$job) || !$allow()) return false;
    $source=coreui_tci_bg_source($pdo,$job,true);
    if ($source===null || !hash_equals($sourceHash,hash('sha256',json_encode($source,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE)))) return false;
    $q=$pdo->prepare("UPDATE stu_personal_tci_background_tasks SET status='queued',next_run_at=DATE_ADD(NOW(),INTERVAL repeat_minutes MINUTE),attempts=0,plan_json=NULL,evidence_json=NULL,lease_token=NULL,lease_until=NULL,error_code=?,seen_sources_json=COALESCE(?,seen_sources_json) WHERE id=? AND user_id=? AND tci_id=? AND status='running' AND lease_token=? AND ((origin='feed' AND repeat_minutes IN (60,180,360,1440)) OR (origin='manual' AND repeat_minutes IN (60,1440)))");
    $encoded=$seen===null?null:json_encode(array_slice(array_values(array_filter($seen,static fn($h)=>is_string($h)&&preg_match('/^[a-f0-9]{64}$/D',$h))),-COREUI_TCI_BG_SEEN_MAX),JSON_THROW_ON_ERROR);
    $q->execute([$reason,$encoded,$job['id'],$job['user_id'],$job['tci_id'],$job['claim_token']]);
    return $q->rowCount()===1;
  });
}

/** Commit one actual TCI message and its completion receipt together. Never
 * impersonate a human, attach it as a variant to an existing turn, or publish
 * if the identity, chat, source or capability has been revoked. */
function coreui_tci_bg_complete(PDO $pdo,array $job,string $text,callable $allow,string $sourceHash,array $seen=[],string $tool='',array $urls=[],string $kind='',?array $initiativeEvidence=null): int {
  return coreui_task_jobs_atomic($pdo,static function()use($pdo,$job,$text,$allow,$sourceHash,$seen,$tool,$urls,$kind,$initiativeEvidence):int {
    $uid=(int)$job['user_id']; $tid=(string)$job['tci_id']; $sid=(string)$job['session_id'];
    coreui_tci_bg_lock_tci($pdo,$uid,$tid);
    $q=$pdo->prepare("SELECT goal FROM stu_personal_tci_background_tasks WHERE id=? AND user_id=? AND tci_id=? AND status='running' AND lease_token=? FOR UPDATE");
    $q->execute([$job['id'],$uid,$tid,$job['claim_token']]);
    $indexGoal=$q->fetchColumn();
    if ($indexGoal===false || !coreui_tci_bg_current($pdo,$job) || !$allow() || !coreui_tci_bg_delivery_open($pdo,$job)) return 0;
    $source=coreui_tci_bg_source($pdo,$job,true);
    if ($source===null || !hash_equals($sourceHash,hash('sha256',json_encode($source,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE)))) return 0;
    $tci=coreui_tci_for_user($pdo,$uid);
    if (!$tci || $tci['id']!==$tid || trim($text)==='') return 0;
    // Feedback changed during inference invalidates the source hash above.
    // An ignored exact result must never bypass the local filtering at delivery.
    $feedback=json_decode($source['feedback']??'[]',true)?:[];
    $headline=trim(explode("\n",trim($text),2)[0]," #*\t\r");
    if (coreui_tci_feedback_blocks($feedback,$initiativeEvidence['title']??$headline,$urls)) return 0;
    $q=$pdo->prepare("INSERT INTO stu_chat_messages (channel,alliance_id,session_id,user_id,character_id,character_name,message,reply_to_id,created_at) VALUES ('console',NULL,?,?,?,?,?,NULL,NOW())");
    $q->execute([$sid,$uid,$tid,$tci['name'],$text]);
    $id=(int)$pdo->lastInsertId();
    if ($id<=0) throw new RuntimeException('background_message_missing');
    coreui_console_session_touch($pdo,$uid,$sid,$id);
    if ($initiativeEvidence!==null) $indexGoal=(string)$initiativeEvidence['title'];
    if (coreui_tci_news_task($job) && $tool==='web') {
      $first=trim(explode("\n",trim($text),2)[0]," #*\t\r");
      if ($first!=='') $indexGoal=mb_substr($first,0,200,'UTF-8');
    }
    coreui_tci_workspace_index($pdo,array_replace($job,['goal'=>(string)$indexGoal]),$id,$tool,$urls,$kind,$initiativeEvidence);
    $repeat=coreui_tci_bg_repeating($job);
    if ($repeat) {
      $seen=array_slice(array_values(array_filter($seen,static fn($h)=>is_string($h)&&preg_match('/^[a-f0-9]{64}$/D',$h))),-COREUI_TCI_BG_SEEN_MAX);
      $q=$pdo->prepare("UPDATE stu_personal_tci_background_tasks SET status='queued',next_run_at=DATE_ADD(NOW(),INTERVAL repeat_minutes MINUTE),attempts=0,plan_json=NULL,evidence_json=NULL,seen_sources_json=?,result_message_id=?,lease_token=NULL,lease_until=NULL,error_code=NULL WHERE id=? AND user_id=? AND tci_id=? AND lease_token=? AND status='running' AND ((origin='feed' AND repeat_minutes IN (60,180,360,1440)) OR (origin='manual' AND repeat_minutes IN (60,1440)))");
      $q->execute([json_encode($seen,JSON_THROW_ON_ERROR),$id,$job['id'],$uid,$tid,$job['claim_token']]);
    } else {
      $q=$pdo->prepare("UPDATE stu_personal_tci_background_tasks SET status='done',result_message_id=?,lease_token=NULL,lease_until=NULL,error_code=NULL WHERE id=? AND user_id=? AND tci_id=? AND lease_token=? AND status='running'");
      $q->execute([$id,$job['id'],$uid,$tid,$job['claim_token']]);
    }
    if ($q->rowCount()!==1) throw new RuntimeException('background_receipt_missing');
    return $id;
  });
}

/** Persist a local review and its optional real chat receipt atomically. The
 * current source and consent are rechecked under lock. A silent review still
 * learns, but does not create an empty message or send a notification. */
function coreui_tci_bg_companion_finish(PDO $pdo,array $job,array $review,callable $allow,string $hash,array $urls=[],array $seen=[]): ?int {
  return coreui_task_jobs_atomic($pdo,static function()use($pdo,$job,$review,$allow,$hash,$urls,$seen):?int {
    $uid=(int)$job['user_id']; $tid=(string)$job['tci_id']; coreui_tci_bg_lock_tci($pdo,$uid,$tid);
    if (!coreui_tci_bg_current($pdo,$job) || !$allow()) return null;
    $source=coreui_tci_bg_source($pdo,$job,true);
    if ($source===null || !hash_equals($hash,hash('sha256',json_encode($source,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE)))) return null;
    $prefs=coreui_tci_proactive_settings($pdo,$uid,$tid,true);
    if ((coreui_tci_bg_periodic($job) && !$prefs['on']) || ($urls && !$prefs['public_web'])) return null;
    $message=$review['message']; $id=0;
    $today=(new DateTimeImmutable('now',new DateTimeZone($prefs['timezone'])))->format('Y-m-d');
    if ($message!==null && coreui_tci_bg_delivery_open($pdo,$job)) {
      // No one-message-per-day quota: the existing review cadence and budget
      // decide opportunities, and actual receipts suppress repeated content.
      $q=$pdo->prepare("SELECT i.title,i.initiative_evidence_json,m.message FROM stu_personal_tci_updates i JOIN stu_chat_messages m ON m.id=i.message_id AND m.user_id=i.user_id AND m.session_id=i.session_id AND m.deleted_at IS NULL WHERE i.user_id=? AND i.tci_id=? AND i.session_id=? AND m.created_at>=DATE_SUB(NOW(),INTERVAL 7 DAY) ORDER BY i.message_id DESC LIMIT 100");
      $q->execute([$uid,$tid,$job['session_id']]); $duplicate=false;
      $publishedText=$message['title']."\n\n".$message['text'];
      foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (trim($r['message'])===trim($publishedText)) $duplicate=true;
      }
      $expiry=$message['expires'];
      if (!$duplicate && ($expiry==='' || $expiry>=$today)
          && !coreui_tci_proactive_taboo($message['title'].' '.$message['text'],$prefs['taboos'])
          && !coreui_tci_feedback_blocks(json_decode($source['feedback']??'[]',true)?:[],$message['title'],$urls)) {
        $meta=['source'=>$message['source'],'kind'=>$message['kind'],'title'=>$message['title'],'expires'=>$expiry,'replies'=>$message['replies']??[]];
        $id=coreui_tci_bg_complete($pdo,$job,$publishedText,$allow,$hash,$seen,$urls?'web':'local',$urls,$message['kind'],$meta);
        if ($id===0) return null;
      }
    }
    if ($id===0) {
      if (coreui_tci_bg_repeating($job)) {
        if (!coreui_tci_bg_no_update($pdo,$job,$allow,$hash,'no_relevant_sources',$seen?:null)) return null;
      } else coreui_tci_bg_settle($pdo,$job,'skipped');
    }
    $q=$pdo->prepare('UPDATE stu_personal_tci_background_prefs SET initiative_threads_json=? WHERE user_id=? AND tci_id=? AND enabled=1');
    $q->execute([json_encode($review['threads'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$uid,$tid]);
    return $id;
  });
}
