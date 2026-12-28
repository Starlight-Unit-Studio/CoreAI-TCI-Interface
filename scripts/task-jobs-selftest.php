<?php
declare(strict_types=1);
require_once __DIR__.'/../api/console_agent_runs.php';
require_once __DIR__.'/../api/deep_research_store.php';
function jobs_test(bool $ok,string $why):void { if (!$ok) throw new RuntimeException($why); }
class TaskJobsSqlite extends PDO {
  private function dialect(string $sql):string {
    $sql=str_replace('DATE_ADD(NOW(), INTERVAL ? SECOND)',"CASE WHEN ?>=0 THEN '2026-12-06 15:00:00' END",$sql);
    $sql=str_replace(['INSERT IGNORE','NOW(3)','NOW()',' FOR UPDATE','GREATEST('],
      ['INSERT OR IGNORE',"'2026-12-06 15:00:00'","'2026-12-06 15:00:00'",'','MAX('],$sql);
    $sql=str_replace('UPDATE stu_console_agent_runs r SET r.response_message_id=',
      'UPDATE stu_console_agent_runs AS r SET response_message_id=',$sql);
    return str_replace('r.updated_at=','updated_at=',$sql);
  }
  public function prepare(string $query,array $options=[]):PDOStatement|false {
    return parent::prepare($this->dialect($query),$options);
  }
  public function query(string $query,?int $fetchMode=null,mixed ...$args):PDOStatement|false {
    return $fetchMode===null?parent::query($this->dialect($query)):parent::query($this->dialect($query),$fetchMode,...$args);
  }
}
$pdo=new TaskJobsSqlite('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE stu_chat_messages (id INTEGER PRIMARY KEY,user_id INTEGER,session_id TEXT,channel TEXT,message TEXT,deleted_at TEXT,reply_to_id INTEGER,character_id TEXT)');
$pdo->exec('CREATE TABLE stu_console_agent_runs (run_id TEXT PRIMARY KEY,user_id INTEGER,session_id TEXT,turn_id INTEGER,run_key TEXT DEFAULT \'base\',status TEXT,response_message_id INTEGER,browse_job_id INTEGER,cancel_requested_at TEXT,error_code TEXT,created_at TEXT,started_at TEXT,updated_at TEXT,finished_at TEXT)');
$pdo->exec('CREATE TABLE stu_console_task_journal (run_id TEXT PRIMARY KEY,user_id INTEGER,session_id TEXT,turn_id INTEGER,task_kind TEXT,status TEXT,phase TEXT,checkpoint_version INTEGER DEFAULT 0,resume_checkpoint_version INTEGER,last_step INTEGER DEFAULT 0,last_verified_step INTEGER DEFAULT 0,last_error_code TEXT,requirements_json TEXT,evidence_json TEXT,created_at TEXT,updated_at TEXT,finished_at TEXT)');
$pdo->exec('CREATE TABLE stu_console_task_actions (id INTEGER PRIMARY KEY,run_id TEXT,user_id INTEGER,session_id TEXT,step_no INTEGER,tool_name TEXT,input_sha256 TEXT,state TEXT,proof_kind TEXT,proof_sha256 TEXT,proof_json TEXT,created_at TEXT,updated_at TEXT,UNIQUE(run_id,step_no))');
$pdo->exec('CREATE TABLE stu_console_task_goals (run_id TEXT PRIMARY KEY,user_id INTEGER,session_id TEXT,turn_id INTEGER,source_sha256 TEXT,manifest_sha256 TEXT,manifest_json TEXT)');
$pdo->exec('CREATE TABLE stu_console_task_jobs (job_kind TEXT,job_id INTEGER,run_id TEXT,user_id INTEGER,session_id TEXT,step_no INTEGER,source_sha256 TEXT,job_sha256 TEXT,intent_sha256 TEXT,PRIMARY KEY(job_kind,job_id),UNIQUE(run_id,step_no),UNIQUE(run_id,job_kind,intent_sha256))');
$pdo->exec('CREATE TABLE stu_ember_browse_jobs (id INTEGER PRIMARY KEY,status TEXT,goal TEXT,start_url TEXT,channel TEXT,recipient_uid INTEGER,session_id TEXT,trigger_message_id INTEGER,model TEXT,num_ctx INTEGER,context_json TEXT,task_evidence_json TEXT,result_message_id INTEGER,error TEXT,finished_at TEXT)');
$pdo->exec('CREATE TABLE stu_deep_research_runs (id INTEGER PRIMARY KEY,user_id INTEGER,session_id TEXT,status TEXT,query TEXT,title TEXT,plan_json TEXT,model TEXT,num_ctx INTEGER,context_json TEXT,task_evidence_json TEXT,report_md TEXT,citations INTEGER,cancel_requested INTEGER DEFAULT 0,autostart_at TEXT,finished_at TEXT)');
$pdo->exec('CREATE TABLE stu_deep_research_sources (run_id INTEGER,n INTEGER,cited INTEGER)');
$sid='jobs-session-007'; $turn=0;
function jobs_run(PDO $pdo):string {
  global $sid,$turn; ++$turn;
  $run=str_pad(dechex($turn),32,'0',STR_PAD_LEFT);
  $pdo->prepare("INSERT INTO stu_chat_messages (id,user_id,session_id,channel,message) VALUES (?,7,?,'console',?)")
    ->execute([$turn,$sid,'Private original request '.$turn]);
  $pdo->prepare("INSERT INTO stu_console_agent_runs (run_id,user_id,session_id,turn_id,status,created_at) VALUES (?,7,?,?,'running','2026-12-06')")
    ->execute([$run,$sid,$turn]);
  jobs_test(coreui_task_journal_begin($pdo,7,$sid,$run,$turn),'real journal begins');
  return $run;
}
function jobs_source(PDO $pdo,string $kind,int $id,string $run):void {
  global $sid,$turn;
  if ($kind==='browse') {
    $pdo->prepare("INSERT INTO stu_ember_browse_jobs (id,status,goal,channel,recipient_uid,session_id,trigger_message_id,model,context_json) VALUES (?,'queued','Private browser goal','console',7,?,?,'extern:fixture','{\"identity\":\"provider-fixture\"}')")
      ->execute([$id,$sid,$turn]);
  } else {
    $pdo->prepare("INSERT INTO stu_deep_research_runs (id,user_id,session_id,status,query,plan_json,model,context_json) VALUES (?,7,?,'planned','Private research query','[\"private plan\"]','local:fixture','{\"selected_tokens\":130123}')")
      ->execute([$id,$sid]);
  }
  jobs_test(coreui_task_jobs_bind($pdo,7,$sid,$run,$kind,$id),'job binds to real claim');
}
function jobs_done(PDO $pdo,string $kind,int $id):void {
  global $sid,$turn;
  $body='Private report body '.$id;
  $e=json_encode(['version'=>1,'read_count'=>2,'read_sha256'=>str_repeat('a',64),'artifact_sha256'=>hash('sha256',$body)]);
  if ($kind==='browse') {
    $response=1000+$id;
    $pdo->prepare("INSERT INTO stu_chat_messages (id,user_id,session_id,channel,message,reply_to_id,character_id) VALUES (?,7,?,'console',?,?,'ember')")
      ->execute([$response,$sid,$body,$turn]);
    $pdo->prepare("UPDATE stu_ember_browse_jobs SET status='done',result_message_id=?,task_evidence_json=? WHERE id=?")->execute([$response,$e,$id]);
  } else {
    $pdo->prepare("UPDATE stu_deep_research_runs SET status='done',report_md=?,citations=1,task_evidence_json=? WHERE id=?")->execute([$body,$e,$id]);
    $pdo->prepare('INSERT INTO stu_deep_research_sources VALUES (?,1,1)')->execute([$id]);
  }
}
function jobs_status(PDO $pdo,string $run):string {
  global $sid;
  return (string)coreui_agent_run_get($pdo,7,$sid,$run)['status'];
}
// Plan acknowledgement cannot finish the async work. A background plan must
// not be selected as the foreground SSE run (checked below against its query).
$run=jobs_run($pdo); jobs_source($pdo,'research',1,$run);
jobs_test(coreui_task_jobs_bind($pdo,7,$sid,$run,'research',1),'binding duplicate is idempotent');
jobs_test((int)$pdo->query('SELECT COUNT(*) FROM stu_console_task_actions')->fetchColumn()===1,'duplicate binding creates no second action');
$pdo->exec("INSERT INTO stu_deep_research_runs (id,user_id,session_id,status,query,plan_json,model) SELECT 98,user_id,session_id,status,query,plan_json,'changed:core' FROM stu_deep_research_runs WHERE id=1");
jobs_test(!coreui_task_jobs_bind($pdo,7,$sid,$run,'research',98)
  && (int)$pdo->query('SELECT COUNT(*) FROM stu_console_task_actions')->fetchColumn()===1,'same intent cannot re-queue under a changed Core or new job ID');
$pdo->exec('DELETE FROM stu_deep_research_runs WHERE id=98');
jobs_test(!coreui_task_jobs_bind($pdo,8,$sid,$run,'research',1)
  && !coreui_task_jobs_bind($pdo,7,'other-session',$run,'research',1),'other owner/session cannot bind');
jobs_test(!coreui_task_journal_can_finish($pdo,7,$sid,$run),'queued job is an open claim');
$pdo->prepare('UPDATE stu_console_agent_runs SET response_message_id=900 WHERE run_id=?')->execute([$run]);
jobs_test(coreui_agent_run_transition($pdo,7,$sid,$run,'running','completed') && jobs_status($pdo,$run)==='waiting_tool','saved plan becomes waiting, never completed');
jobs_done($pdo,'research',1);
jobs_test(!coreui_task_jobs_reconcile_job($pdo,8,'research',1),'other owner cannot notify or read');
jobs_test(coreui_task_jobs_reconcile_job($pdo,7,'research',1) && jobs_status($pdo,$run)==='completed','actual read/citation/report evidence completes the same run');
$task=coreui_task_journal_get($pdo,7,$sid,$run);
jobs_test($task['status']==='completed' && (int)$task['checkpoint_version']===1 && (int)$task['last_verified_step']===1,'receipt and checkpoint are committed together');
coreui_task_jobs_reconcile_job($pdo,7,'research',1);
jobs_test((int)coreui_task_journal_get($pdo,7,$sid,$run)['checkpoint_version']===1,'duplicate notifications do not advance checkpoints or run tools');
// #374 (0.9.45): with Mara's own plan reply (coreui_dr_reply_text) as its answer the run has not answered the request
// yet. The verified research ends it as interrupted and takes the plan back as its answer, so it continues after it.
$run=jobs_run($pdo); $GLOBALS['COREUI_WORK_CONTEXT']=['agent_run_id'=>$run];
$id=coreui_dr_create($pdo,7,$sid,'Private plan query',['title'=>'Private plan title','steps'=>['Private plan step']],'local:fixture',null,45,null);
unset($GLOBALS['COREUI_WORK_CONTEXT']);
$plan=5000+$id;
$pdo->prepare("INSERT INTO stu_chat_messages (id,user_id,session_id,channel,message,reply_to_id,character_id) VALUES (?,7,?,'console',?,?,'ember')")
  ->execute([$plan,$sid,coreui_dr_reply_text($id,'Private plan title'),$turn]);
jobs_test(coreui_dr_marker_id(coreui_dr_reply_text($id,'x'))===$id && coreui_task_jobs_research_plan_reply($pdo,7,$sid,$turn,$id)===$plan,
  'the plan store\'s reply is found as the research\'s plan reply');
jobs_test(coreui_agent_run_bind_response($pdo,7,$sid,$run,$plan) && coreui_agent_run_transition($pdo,7,$sid,$run,'running','completed')
  && jobs_status($pdo,$run)==='waiting_tool','the plan reply waits for its research, as before');
jobs_done($pdo,'research',$id);
jobs_test(coreui_task_jobs_reconcile_job($pdo,7,'research',$id),'the research is reconciled');
$row=coreui_agent_run_get($pdo,7,$sid,$run);
$task=coreui_task_journal_get($pdo,7,$sid,$run);
jobs_test($row['status']==='interrupted' && $row['error_code']==='async_research_continue' && empty($row['response_message_id'])
  && $task['status']==='interrupted' && (int)$task['checkpoint_version']===1 && (int)$task['last_verified_step']===1,
  'the verified research continues the run after its plan: '.json_encode([$row,$task]));
coreui_task_jobs_reconcile_job($pdo,7,'research',$id);
jobs_test(empty(coreui_agent_run_get($pdo,7,$sid,$run)['response_message_id']) && (int)coreui_task_journal_get($pdo,7,$sid,$run)['checkpoint_version']===1,
  'a duplicate notification changes nothing');
// Browser's exact, owned result is bound; another message or a prose-only DONE
// cannot replace the artifact/read proof. A notification lost after DB commit
// is recovered by the existing waiting-run reconciliation route.
$run=jobs_run($pdo); jobs_source($pdo,'browse',2,$run);
coreui_agent_run_transition($pdo,7,$sid,$run,'running','waiting_tool');
jobs_done($pdo,'browse',2);
coreui_agent_run_reconcile_waiting_tool($pdo,7,$sid,$run);
jobs_test(jobs_status($pdo,$run)==='completed'
  && (int)coreui_agent_run_get($pdo,7,$sid,$run)['response_message_id']===1002,'reconciliation recovers exact browser reply without replay');
foreach (['reads','artifact','scope','source','owner','citations','failure','cancel','obligation'] as $fault) {
  $run=jobs_run($pdo); $id=10+$turn; $kind=$fault==='owner'?'browse':'research';
  jobs_source($pdo,$kind,$id,$run);
  $pdo->prepare('UPDATE stu_console_agent_runs SET response_message_id=900 WHERE run_id=?')->execute([$run]);
  if ($fault==='obligation') coreui_task_goals_save($pdo,7,$sid,$run,
    ['version'=>2,'goals'=>[['id'=>'test','kind'=>'check','input'=>'private exact test','covers'=>['Private original request']]]],['prun']);
  coreui_agent_run_transition($pdo,7,$sid,$run,'running','completed');
  jobs_done($pdo,$kind,$id);
  switch($fault) {
    case 'reads': $pdo->prepare("UPDATE stu_deep_research_runs SET task_evidence_json='{\"version\":1,\"read_count\":true}' WHERE id=?")->execute([$id]); break;
    case 'artifact': $pdo->prepare("UPDATE stu_deep_research_runs SET report_md='forged success prose' WHERE id=?")->execute([$id]); break;
    case 'scope': $pdo->prepare("UPDATE stu_deep_research_runs SET model='different:core' WHERE id=?")->execute([$id]); break;
    case 'source': $pdo->prepare("UPDATE stu_chat_messages SET message='changed request' WHERE id=?")->execute([$turn]); break;
    case 'owner': $pdo->prepare('UPDATE stu_chat_messages SET user_id=8 WHERE id=?')->execute([1000+$id]); break;
    case 'citations': $pdo->prepare('DELETE FROM stu_deep_research_sources WHERE run_id=?')->execute([$id]); break;
    case 'failure': $pdo->prepare("UPDATE stu_deep_research_runs SET status='error' WHERE id=?")->execute([$id]); break;
    case 'cancel': $pdo->prepare("UPDATE stu_console_agent_runs SET cancel_requested_at='2026-12-06' WHERE run_id=?")->execute([$run]); break;
  }
  jobs_test(coreui_task_jobs_reconcile_job($pdo,7,$kind,$id),'terminal source is reconciled: '.$fault);
  jobs_test(jobs_status($pdo,$run)===match($fault){'failure'=>'failed','cancel'=>'cancelled',default=>'interrupted'},'truthful terminal status: '.$fault);
}
// Queued cancellation is forwarded to the producer; no model/worker replay.
$run=jobs_run($pdo); jobs_source($pdo,'research',70,$run);
coreui_agent_run_transition($pdo,7,$sid,$run,'running','waiting_tool');
coreui_agent_run_request_cancel($pdo,7,$sid,$run);
jobs_test(jobs_status($pdo,$run)==='cancelled' && $pdo->query('SELECT status FROM stu_deep_research_runs WHERE id=70')->fetchColumn()==='cancelled','queued cancel closes source and shared task');
// A callback may race before the PHP parent saves its plan; record once, let
// the existing foreground completion transition decide the final lifecycle.
$run=jobs_run($pdo); jobs_source($pdo,'research',71,$run); jobs_done($pdo,'research',71);
jobs_test(coreui_task_jobs_reconcile_job($pdo,7,'research',71) && jobs_status($pdo,$run)==='running','early worker callback cannot prematurely finish foreground work');
$pdo->prepare('UPDATE stu_console_agent_runs SET response_message_id=900 WHERE run_id=?')->execute([$run]);
coreui_agent_run_transition($pdo,7,$sid,$run,'running','completed');
jobs_test(jobs_status($pdo,$run)==='completed','foreground completion sees the already confirmed result');
// A crash/failure during checkpoint persistence rolls back the receipt too.
$run=jobs_run($pdo); jobs_source($pdo,'research',72,$run);
$pdo->prepare('UPDATE stu_console_agent_runs SET response_message_id=900 WHERE run_id=?')->execute([$run]);
coreui_agent_run_transition($pdo,7,$sid,$run,'running','completed'); jobs_done($pdo,'research',72);
$pdo->prepare("UPDATE stu_console_task_journal SET status='running' WHERE run_id=?")->execute([$run]);
$pdo->exec("CREATE TRIGGER reject_async_checkpoint BEFORE UPDATE OF checkpoint_version ON stu_console_task_journal BEGIN SELECT RAISE(FAIL,'checkpoint unavailable'); END");
jobs_test(!coreui_task_jobs_reconcile_job($pdo,7,'research',72) && jobs_status($pdo,$run)==='waiting_tool', 'failed checkpoint cannot publish terminal status');
$q=$pdo->prepare('SELECT state FROM stu_console_task_actions WHERE run_id=?');$q->execute([$run]);
jobs_test($q->fetchColumn()==='claimed' && (int)coreui_task_journal_get($pdo,7,$sid,$run)['checkpoint_version']===0, 'async receipt/checkpoint roll back together');
$q->closeCursor();
$pdo->exec('DROP TRIGGER reject_async_checkpoint');
jobs_test(coreui_task_jobs_reconcile_job($pdo,7,'research',72) && jobs_status($pdo,$run)==='completed'
  && coreui_task_journal_get($pdo,7,$sid,$run)['status']==='completed','reconcile repairs lost status projection and recovers saved result without re-execution');
// Actual producer INSERT participates in that transaction, including context.
$run=jobs_run($pdo); $GLOBALS['COREUI_WORK_CONTEXT']=['agent_run_id'=>$run];
$id=coreui_dr_create($pdo,7,$sid,'Private fresh query',['title'=>'Private title','steps'=>['Private step']],
  'extern:fixture',null,45,['identity'=>'private new provider']);
jobs_test(coreui_task_jobs_has_binding($pdo,7,$sid,$run) && coreui_task_jobs_source($pdo,'research',$id,7,$sid)!==null,
  'production research creator inserts source, claim and binding atomically');
unset($GLOBALS['COREUI_WORK_CONTEXT']);
// A deleted original turn cannot fall back to legacy browser completion.
$run=jobs_run($pdo); jobs_source($pdo,'browse',73,$run);
coreui_agent_run_transition($pdo,7,$sid,$run,'running','waiting_tool'); jobs_done($pdo,'browse',73);
$pdo->prepare("UPDATE stu_chat_messages SET deleted_at='2026-12-06' WHERE id=?")->execute([$turn]);
coreui_agent_run_reconcile_waiting_tool($pdo,7,$sid,$run);
jobs_test(jobs_status($pdo,$run)==='interrupted','deleted source is never legacy success');
// Real file proof in the lean worker/status context, without the chat/tool
// dispatcher. Verify named projects and hidden normal-chat workspaces alike.
$pdo->exec('CREATE TABLE stu_console_projects (id TEXT PRIMARY KEY,user_id INTEGER,name TEXT,context_mode TEXT,instructions_md TEXT,pinned_at TEXT,created_at TEXT,description TEXT,workspace_session_id TEXT)');
$pdo->exec('CREATE TABLE stu_console_sessions (id TEXT PRIMARY KEY,user_id INTEGER,project_id TEXT)');
$pdo->exec('CREATE TABLE stu_console_project_files (id TEXT PRIMARY KEY,project_id TEXT,user_id INTEGER,path TEXT,content TEXT,size_bytes INTEGER,sha256 TEXT,revision INTEGER,updated_at TEXT)');
$pdo->exec('CREATE TABLE stu_console_project_file_revisions (file_id TEXT,revision INTEGER,path TEXT,content TEXT,size_bytes INTEGER,sha256 TEXT,source TEXT,session_id TEXT,message_id INTEGER,created_at TEXT)');
$originalSid=$sid;
foreach (['named','hidden','stale','foreign','missing'] as $i=>$mode) {
  $sid='jobs-files-00'.$i; $run=jobs_run($pdo); $id=80+$i;
  $pid=str_pad(dechex(800+$i),32,'0',STR_PAD_LEFT); $sha=hash('sha256','actual file content');
  $pdo->prepare('INSERT INTO stu_console_sessions VALUES (?,7,?)')->execute([$sid,in_array($mode,['hidden','missing'],true)?null:$pid]);
  if ($mode!=='missing') {
    $owner=$mode==='foreign'?8:7;
    $pdo->prepare("INSERT INTO stu_console_projects (id,user_id,name,context_mode,workspace_session_id) VALUES (?,?,'Owned project','open',?)")
      ->execute([$pid,$owner,$mode==='hidden'?$sid:null]);
    $pdo->prepare("INSERT INTO stu_console_project_files VALUES (?,?,?,'index.html','actual file content',19,?,1,'2026-12-06')")
      ->execute(['file-'.$i,$pid,$owner,$sha]);
  }
  coreui_task_goals_save($pdo,7,$sid,$run,['version'=>2,'goals'=>[['id'=>'file','kind'=>'file','path'=>'index.html',
    'covers'=>['Private original request']]]],['pfile_read','pfile_write']);
  coreui_task_journal_seed_requirements($pdo,7,$sid,$run,[['kind'=>'file','path'=>'Index.html','origin'=>'user_turn']]);
  $tool=['tool'=>'pfile_write','input'=>'index.html'];
  jobs_test(coreui_task_journal_claim($pdo,7,$sid,$run,1,$tool)['status']==='claimed','native file action claimed');
  jobs_test(coreui_task_journal_finish($pdo,7,$sid,$run,1,$tool,'success','Saved private file',
    ['file_path'=>'index.html','file_sha256'=>$sha,'file_revision'=>1]),'native file receipt saved');
  jobs_source($pdo,'research',$id,$run);
  $pdo->prepare('UPDATE stu_console_agent_runs SET response_message_id=900 WHERE run_id=?')->execute([$run]);
  coreui_agent_run_transition($pdo,7,$sid,$run,'running','completed'); jobs_done($pdo,'research',$id);
  if ($mode==='stale') $pdo->prepare('UPDATE stu_console_project_files SET revision=2,sha256=? WHERE project_id=?')->execute([str_repeat('b',64),$pid]);
  $before=(int)$pdo->query('SELECT COUNT(*) FROM stu_console_projects')->fetchColumn();
  jobs_test(coreui_task_jobs_reconcile_job($pdo,7,'research',$id),'worker verifies native file obligations: '.$mode);
  jobs_test(jobs_status($pdo,$run)===(in_array($mode,['named','hidden'],true)?'completed':'interrupted'),
    'real owned current files complete; stale/foreign/missing files remain open: '.$mode);
  jobs_test((int)$pdo->query('SELECT COUNT(*) FROM stu_console_projects')->fetchColumn()===$before,'verification never creates a workspace');
}
$sid=$originalSid;
// Rollback all three writes if a binding cannot be registered.
$run=jobs_run($pdo); $before=(int)$pdo->query('SELECT COUNT(*) FROM stu_deep_research_runs')->fetchColumn();
try {
  coreui_task_jobs_atomic($pdo,static function()use($pdo,$sid):void {
    $pdo->exec("INSERT INTO stu_deep_research_runs (id,user_id,session_id,status) VALUES (99,7,'jobs-session-007','planned')");
    if (!coreui_task_jobs_bind($pdo,8,$sid,str_repeat('f',32),'research',99)) throw new RuntimeException('refused');
  });
  jobs_test(false,'invalid binding accepted');
} catch(RuntimeException $expected) {}
jobs_test((int)$pdo->query('SELECT COUNT(*) FROM stu_deep_research_runs')->fetchColumn()===$before,'no orphan producer job after refused atomic binding');
$private=json_encode($pdo->query('SELECT * FROM stu_console_task_jobs')->fetchAll(PDO::FETCH_ASSOC))
  .json_encode($pdo->query('SELECT * FROM stu_console_task_actions')->fetchAll(PDO::FETCH_ASSOC))
  .json_encode($pdo->query('SELECT evidence_json FROM stu_console_task_journal')->fetchAll(PDO::FETCH_ASSOC));
foreach (['Private original','Private browser','Private report','Private research','private plan','provider-fixture','private exact test'] as $secret)
  jobs_test(!str_contains($private,$secret),'private source is not copied into task metadata');
// Missing migration is a real producer failure, with no orphan job.
$run=jobs_run($pdo); $GLOBALS['COREUI_WORK_CONTEXT']=['agent_run_id'=>$run];
$before=(int)$pdo->query('SELECT COUNT(*) FROM stu_deep_research_runs')->fetchColumn();
$pdo->exec('DROP TABLE stu_console_task_jobs');
try {
  coreui_dr_create($pdo,7,$sid,'private missing schema',['title'=>'Title','steps'=>['Step']]);
  jobs_test(false,'missing migration allowed an untracked new job');
} catch(RuntimeException $expected) {}
unset($GLOBALS['COREUI_WORK_CONTEXT']);
jobs_test((int)$pdo->query('SELECT COUNT(*) FROM stu_deep_research_runs')->fetchColumn()===$before,'missing migration rolls producer INSERT back');
$runs=file_get_contents(__DIR__.'/../api/console_agent_runs.php');
jobs_test(str_contains($runs,"AND NOT (status='waiting_tool' AND response_message_id IS NOT NULL)"),'background plan does not occupy foreground SSE slot');
$bridge=file_get_contents(__DIR__.'/../tools/coreai_task_jobs.php');
jobs_test(str_contains($bridge,"PHP_SAPI!=='cli'") && !str_contains($bridge,'ember_call_ollama'),'notification bridge is CLI-only and never infers');
echo "CoreAI async task journal: atomic binding, scope, real saved artifacts, typed reads, checkpoints, cancellation and missed-notification recovery OK\n";
