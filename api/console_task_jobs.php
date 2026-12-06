<?php
declare(strict_types=1);
require_once __DIR__ . '/console_task_journal.php';

/** Durable bindings, never a competing queue or an inference/replay runner. */
function coreui_task_jobs_ready(PDO $pdo): bool {
  try {
    $pdo->query('SELECT job_kind,job_id,run_id,user_id,session_id,step_no,source_sha256,job_sha256,intent_sha256 FROM stu_console_task_jobs LIMIT 0');
    $pdo->query('SELECT task_evidence_json,result_message_id FROM stu_ember_browse_jobs LIMIT 0');
    $pdo->query('SELECT task_evidence_json FROM stu_deep_research_runs LIMIT 0');
    return true;
  } catch (Throwable $e) { return false; }
}

/** Savepoints let job creation, its unique claim and binding commit together. */
function coreui_task_jobs_atomic(PDO $pdo, callable $work): mixed {
  static $serial=0;
  $save='coreui_async_'.++$serial;
  $outer=$pdo->inTransaction();
  if ($outer) $pdo->exec('SAVEPOINT '.$save); else $pdo->beginTransaction();
  try {
    $answer=$work();
    if ($outer) $pdo->exec('RELEASE SAVEPOINT '.$save); else $pdo->commit();
    return $answer;
  } catch (Throwable $e) {
    if ($outer) { $pdo->exec('ROLLBACK TO SAVEPOINT '.$save); $pdo->exec('RELEASE SAVEPOINT '.$save); }
    elseif ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
}

function coreui_task_jobs_source(PDO $pdo,string $kind,int $id,int $uid,string $session): ?array {
  $sql=match($kind) {
    'browse'=>"SELECT * FROM stu_ember_browse_jobs WHERE id=? AND recipient_uid=? AND session_id=? AND channel='console'",
    'research'=>'SELECT * FROM stu_deep_research_runs WHERE id=? AND user_id=? AND session_id=?',
    default=>throw new InvalidArgumentException('task_job_kind'),
  };
  $q=$pdo->prepare($sql.' LIMIT 1'); $q->execute([$id,$uid,$session]);
  $row=$q->fetch(PDO::FETCH_ASSOC);
  return is_array($row)?$row:null;
}

/** Only immutable dispatch facts; no prompts/URLs/content leave their source. */
function coreui_task_jobs_sha(string $kind,array $job): string {
  $keys=$kind==='browse'
    ? ['goal','start_url','channel','recipient_uid','session_id','trigger_message_id','model','num_ctx','context_json']
    : ['user_id','session_id','query','plan_json','model','num_ctx','context_json'];
  $facts=['kind'=>$kind];
  foreach ($keys as $key) $facts[$key]=isset($job[$key])?(string)$job[$key]:null;
  return hash('sha256',json_encode($facts,JSON_THROW_ON_ERROR));
}

function coreui_task_jobs_parent(PDO $pdo,int $uid,string $session,string $run,bool $lock=false): ?array {
  $q=$pdo->prepare('SELECT r.run_id,r.turn_id,r.status,r.error_code,r.response_message_id,r.cancel_requested_at,j.status AS journal_status,m.message '
    .'FROM stu_console_agent_runs r JOIN stu_console_task_journal j ON j.run_id=r.run_id '
    .'AND j.user_id=r.user_id AND j.session_id=r.session_id '
    .'JOIN stu_chat_messages m ON m.id=r.turn_id AND m.user_id=r.user_id AND m.session_id=r.session_id '
    ."AND m.channel='console' AND m.deleted_at IS NULL "
    .'WHERE r.run_id=? AND r.user_id=? AND r.session_id=? LIMIT 1'.($lock?' FOR UPDATE':''));
  $q->execute([$run,$uid,$session]); $row=$q->fetch(PDO::FETCH_ASSOC);
  return is_array($row)?$row:null;
}

/** Called inside the producer's INSERT transaction, before a worker can see it. */
function coreui_task_jobs_bind(PDO $pdo,int $uid,string $session,string $run,string $kind,int $id): bool {
  if (!coreui_task_journal_valid_ref($uid,$session,$run) || $id<=0 || !coreui_task_jobs_ready($pdo)) return false;
  try { return coreui_task_jobs_atomic($pdo,static function()use($pdo,$uid,$session,$run,$kind,$id):bool {
    $parent=coreui_task_jobs_parent($pdo,$uid,$session,$run,true);
    $job=coreui_task_jobs_source($pdo,$kind,$id,$uid,$session);
    if ($parent===null || $job===null || !empty($parent['cancel_requested_at'])) return false;
    if ($kind==='browse' && (int)$job['trigger_message_id']!==(int)$parent['turn_id']) return false;
    $source=hash('sha256',(string)$parent['message']); $digest=coreui_task_jobs_sha($kind,$job);
    $old=$pdo->prepare('SELECT run_id,user_id,session_id,source_sha256,job_sha256 FROM stu_console_task_jobs WHERE job_kind=? AND job_id=?');
    $old->execute([$kind,$id]); $row=$old->fetch(PDO::FETCH_ASSOC);
    if (is_array($row)) return $row['run_id']===$run && (int)$row['user_id']===$uid
      && $row['session_id']===$session && hash_equals($row['source_sha256'],$source) && hash_equals($row['job_sha256'],$digest);
    if ($parent['status']!=='running' || !in_array($job['status'],['planned','queued'],true)) return false;
    $intent=hash('sha256',$kind."\n".(string)($job[$kind==='browse'?'goal':'query']??''));
    $duplicate=$pdo->prepare('SELECT job_id FROM stu_console_task_jobs WHERE run_id=? AND job_kind=? AND intent_sha256=?');
    $duplicate->execute([$run,$kind,$intent]);
    // The parent lock serializes producers; a changed Core/window is not a
    // grant to re-queue an identical operation after an uncertain outcome.
    if ($duplicate->fetchColumn()!==false) return false;
    $q=$pdo->prepare('SELECT COALESCE(MAX(step_no),0)+1 FROM stu_console_task_actions WHERE run_id=?');
    $q->execute([$run]); $step=(int)$q->fetchColumn();
    $tool=['tool'=>$kind,'input'=>$kind.':'.$id];
    if ((coreui_task_journal_claim($pdo,$uid,$session,$run,$step,$tool)['status']??'')!=='claimed')
      throw new RuntimeException('task_job_claim_conflict');
    $q=$pdo->prepare('INSERT INTO stu_console_task_jobs (job_kind,job_id,run_id,user_id,session_id,step_no,source_sha256,job_sha256,intent_sha256) VALUES (?,?,?,?,?,?,?,?,?)');
    $q->execute([$kind,$id,$run,$uid,$session,$step,$source,$digest,$intent]);
    return true;
  }); } catch(Throwable $e) { error_log('[CoreAI] task job binding: '.get_class($e)); return false; }
}

/** Legacy callers without a run retain their old contract; real console runs must bind. */
function coreui_task_jobs_created(PDO $pdo,int $uid,string $session,string $kind,int $id): void {
  $ctx=$GLOBALS['COREUI_WORK_CONTEXT']??[];
  $run=is_array($ctx)?(string)($ctx['agent_run_id']??''):'';
  if ($run!=='' && !coreui_task_jobs_bind($pdo,$uid,$session,$run,$kind,$id))
    throw new RuntimeException('task_job_binding_failed');
}

function coreui_task_jobs_bindings(PDO $pdo,int $uid,string $session,string $run): array {
  $q=$pdo->prepare('SELECT b.*,a.state,a.proof_json,a.tool_name,a.input_sha256 FROM stu_console_task_jobs b '
    .'LEFT JOIN stu_console_task_actions a ON a.run_id=b.run_id AND a.step_no=b.step_no '
    .'AND a.user_id=b.user_id AND a.session_id=b.session_id '
    .'WHERE b.run_id=? AND b.user_id=? AND b.session_id=? ORDER BY b.step_no');
  $q->execute([$run,$uid,$session]); return $q->fetchAll(PDO::FETCH_ASSOC)?:[];
}

function coreui_task_jobs_has_binding(PDO $pdo,int $uid,string $session,string $run): bool {
  try {
    $q=$pdo->prepare('SELECT job_id FROM stu_console_task_jobs WHERE run_id=? AND user_id=? AND session_id=? LIMIT 1');
    $q->execute([$run,$uid,$session]); return (bool)$q->fetchColumn();
  } catch(Throwable $e) { return false; } // A pre-upgrade schema has no bindings.
}

/** Typed producer observations plus a real saved artifact, never model status text. */
function coreui_task_jobs_outcome(PDO $pdo,string $kind,array $job,int $uid,string $session,int $turn): array {
  $status=(string)$job['status'];
  if (in_array($status,['planned','editing','queued','running','writing'],true)) return ['status'=>'pending'];
  if (in_array($status,['cancelled','replaced'],true)) return ['status'=>'cancelled','reason'=>'async_cancelled'];
  if ($kind==='research' && !empty($job['cancel_requested'])) return ['status'=>'cancelled','reason'=>'async_cancelled'];
  if ($status==='error') return ['status'=>'failed','reason'=>'async_worker_failed'];
  if ($status!=='done') return ['status'=>'interrupted','reason'=>'async_outcome_unknown'];
  $e=json_decode((string)($job['task_evidence_json']??''),true);
  if (!is_array($e) || ($e['version']??null)!==1 || !is_int($e['read_count']??null) || $e['read_count']<1
      || !is_string($e['read_sha256']??null) || preg_match('/^[a-f0-9]{64}$/D',$e['read_sha256'])!==1)
    return ['status'=>'interrupted','reason'=>'async_read_evidence_missing'];
  $proof=['job_kind'=>$kind,'job_id'=>(int)$job['id'],'read_count'=>$e['read_count'],'read_sha256'=>$e['read_sha256']];
  if ($kind==='browse') {
    $id=(int)($job['result_message_id']??0);
    $q=$pdo->prepare("SELECT message FROM stu_chat_messages WHERE id=? AND user_id=? AND session_id=? "
      ."AND reply_to_id=? AND channel='console' AND deleted_at IS NULL AND character_id=? LIMIT 1");
    $character=function_exists('ember_character_id')?ember_character_id()
      :(defined('STU_EMBER_CHARACTER_ID')?(string)STU_EMBER_CHARACTER_ID:'ember');
    $q->execute([$id,$uid,$session,$turn,$character]);
    $artifact=$q->fetchColumn(); $proof['response_message_id']=$id;
  } else {
    $artifact=$job['report_md']??null;
    $q=$pdo->prepare('SELECT COUNT(*) FROM stu_deep_research_sources WHERE run_id=? AND cited=1');
    $q->execute([(int)$job['id']]); $count=(int)$q->fetchColumn();
    if ($count<1 || $count!==(int)($job['citations']??0)) return ['status'=>'interrupted','reason'=>'async_citations_missing'];
    $proof['citations']=$count;
  }
  if (!is_string($artifact) || trim($artifact)==='' || !is_string($e['artifact_sha256']??null)
      || !hash_equals(hash('sha256',$artifact),$e['artifact_sha256']))
    return ['status'=>'interrupted','reason'=>'async_artifact_missing'];
  $proof['artifact_sha256']=hash('sha256',$artifact); $proof['artifact_bytes']=strlen($artifact);
  return ['status'=>'completed','proof'=>$proof];
}

/** Called under the parent lock. A terminal receipt/checkpoint is committed exactly once. */
function coreui_task_jobs_collect(PDO $pdo,int $uid,string $session,string $run,array $parent): array {
  // The existing run is authoritative. Repair a lost status projection before
  // attempting a checkpoint; this never changes claims or verified work.
  if ($parent['journal_status']!==$parent['status'])
    coreui_task_journal_sync($pdo,$uid,$session,$run,(string)$parent['status'],$parent['error_code']??null);
  $bindings=coreui_task_jobs_bindings($pdo,$uid,$session,$run); $outcomes=[];
  foreach ($bindings as $b) {
    $kind=(string)$b['job_kind']; $job=coreui_task_jobs_source($pdo,$kind,(int)$b['job_id'],$uid,$session);
    $valid=$job!==null && $b['tool_name']===$kind
      && hash_equals((string)$b['input_sha256'],coreui_task_journal_tool_sha(['tool'=>$kind,'input'=>$kind.':'.$b['job_id']]))
      && hash_equals($b['source_sha256'],hash('sha256',(string)$parent['message']))
      && hash_equals($b['job_sha256'],coreui_task_jobs_sha($kind,$job))
      && ($kind!=='browse' || (int)$job['trigger_message_id']===(int)$parent['turn_id']);
    $outcome=$valid?coreui_task_jobs_outcome($pdo,$kind,$job,$uid,$session,(int)$parent['turn_id'])
      :['status'=>'interrupted','reason'=>'async_scope_changed'];
    if ($outcome['status']!=='pending' && $b['state']==='claimed') {
      $actual=$outcome['proof']??[];
      $actual['job_kind']=$kind; $actual['job_id']=(int)$b['job_id'];
      $actual['job_outcome']=$outcome['status'];
      $safe=json_encode($actual,JSON_THROW_ON_ERROR);
      if (!coreui_task_journal_finish($pdo,$uid,$session,$run,(int)$b['step_no'],
          ['tool'=>$kind,'input'=>$kind.':'.$b['job_id']],$outcome['status']==='completed'?'success':'error',
          $safe,$actual,(string)$parent['status'])) throw new RuntimeException('task_job_receipt_conflict');
    }
    $outcomes[]=$outcome;
  }
  return $outcomes;
}

function coreui_task_jobs_status(PDO $pdo,int $uid,string $session,string $run,array $outcomes): ?array {
  if ($outcomes===[]) return null;
  foreach (['pending','interrupted','failed','cancelled'] as $state) {
    foreach ($outcomes as $o) if ($o['status']===$state)
      return ['status'=>$state==='pending'?'waiting_tool':$state,'reason'=>$o['reason']??null];
  }
  // The CLI/status entry points do not load chat.php. Load the read-only
  // owner file store explicitly so fulfilled native goals are verifiable too.
  if (!function_exists('coreui_pfiles_task_files')) require_once __DIR__.'/project_files_store.php';
  return coreui_task_journal_can_finish($pdo,$uid,$session,$run)
    ?['status'=>'completed','reason'=>null]:['status'=>'interrupted','reason'=>'async_obligations_open'];
}

/** Read/reconcile only. Never invoke inference, queue a job or replay a side effect. */
function coreui_task_jobs_reconcile_run(PDO $pdo,int $uid,string $session,string $run): bool {
  if (!coreui_task_jobs_ready($pdo)) return false;
  try { return coreui_task_jobs_atomic($pdo,static function()use($pdo,$uid,$session,$run):bool {
    $parent=coreui_task_jobs_parent($pdo,$uid,$session,$run,true);
    if ($parent===null) {
      $owned=coreui_agent_run_get($pdo,$uid,$session,$run);
      if ($owned!==null && $owned['status']==='waiting_tool')
        coreui_agent_run_transition($pdo,$uid,$session,$run,'waiting_tool','interrupted','async_source_missing');
      return false;
    }
    if (!in_array($parent['status'],['running','waiting_tool'],true)) return false;
    $outcomes=coreui_task_jobs_collect($pdo,$uid,$session,$run,$parent);
    if ($outcomes===[]) return false;
    if ($parent['status']==='waiting_tool') {
      $next=coreui_task_jobs_status($pdo,$uid,$session,$run,$outcomes);
      if ($next['status']!=='waiting_tool') {
        if (!empty($parent['cancel_requested_at'])) $next=['status'=>'cancelled','reason'=>'async_cancelled'];
        // A browser has no initial plan reply; bind its exact producer-owned message.
        if ($next['status']==='completed' && empty($parent['response_message_id'])) {
          $response=0;
          foreach ($outcomes as $o) $response=max($response,(int)($o['proof']['response_message_id']??0));
          if ($response<=0 || !coreui_agent_run_bind_response($pdo,$uid,$session,$run,$response))
            $next=['status'=>'interrupted','reason'=>'async_response_missing'];
        }
        coreui_agent_run_transition($pdo,$uid,$session,$run,'waiting_tool',$next['status'],$next['reason']);
      }
    }
    return true;
  }); } catch(Throwable $e) { error_log('[CoreAI] task job reconciliation: '.get_class($e)); return false; }
}

function coreui_task_jobs_reconcile_job(PDO $pdo,int $uid,string $kind,int $id): bool {
  if ($uid<=0 || $id<=0 || !coreui_task_jobs_ready($pdo)) return false;
  $q=$pdo->prepare('SELECT run_id,session_id FROM stu_console_task_jobs WHERE job_kind=? AND job_id=? AND user_id=?');
  $q->execute([$kind,$id,$uid]); $b=$q->fetch(PDO::FETCH_ASSOC);
  return is_array($b) && coreui_task_jobs_reconcile_run($pdo,$uid,$b['session_id'],$b['run_id']);
}

/** Forward the existing owner cancellation fence to its exact producer jobs. */
function coreui_task_jobs_cancel(PDO $pdo,int $uid,string $session,string $run): void {
  foreach (coreui_task_jobs_bindings($pdo,$uid,$session,$run) as $b) {
    if ($b['job_kind']==='research') {
      $q=$pdo->prepare("UPDATE stu_deep_research_runs SET cancel_requested=1,"
        ."finished_at=CASE WHEN status IN ('planned','editing','queued') THEN NOW() ELSE finished_at END,"
        ."status=CASE WHEN status IN ('planned','editing','queued') THEN 'cancelled' ELSE status END "
        ."WHERE id=? AND user_id=? AND session_id=? AND status IN ('planned','editing','queued','running','writing')");
    } else {
      $q=$pdo->prepare("UPDATE stu_ember_browse_jobs SET status='error',error='async_cancelled',finished_at=NOW() "
        ."WHERE id=? AND recipient_uid=? AND session_id=? AND channel='console' AND status='queued'");
    }
    $q->execute([(int)$b['job_id'],$uid,$session]);
  }
  coreui_task_jobs_reconcile_run($pdo,$uid,$session,$run);
}
