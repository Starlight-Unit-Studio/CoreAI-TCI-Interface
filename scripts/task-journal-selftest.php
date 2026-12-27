<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/api/console_task_journal.php';
require_once dirname(__DIR__) . '/api/project_files_store.php';

function journal_test(bool $ok,string $msg):void {
  if (!$ok) { fwrite(STDERR,"Task journal FAIL: {$msg}\n");exit(1); }
}

/** Offline fake, no MariaDB or production account data. */
final class JournalFakeStatement extends PDOStatement {
  private array $rows=[];
  private int $changed=0;
  public function __construct(private JournalFakePDO $db,private string $sql) {}
  public function execute(?array $params=null):bool {
    $p=$params??[];$this->rows=[];$this->changed=0;
    $this->db->queries[]=[$this->sql,$p];
    if (str_contains($this->sql,'INSERT IGNORE INTO stu_console_task_journal')) {
      [$kind,$run,$uid,$sid,$turn]=$p;
      if ($this->db->runId===$run && $uid===7 && $sid==='session_demo' && $turn===23
          && !isset($this->db->journal[$run])) {
        $this->db->journal[$run]=[
          'run_id'=>$run,'turn_id'=>23,'status'=>'running','phase'=>'prepare',
          'checkpoint_version'=>0,'resume_checkpoint_version'=>null,
          'last_step'=>0,'last_verified_step'=>0,
          'last_error_code'=>null,'requirements_json'=>'[]','evidence_json'=>'{}',
          'updated_at'=>'now'];
        $this->changed=1;
      }
    } elseif (str_contains($this->sql,'INSERT IGNORE INTO stu_console_task_actions')) {
      // 0.9.33: the claim's kind (a fence, a read claim or NULL) is the fourth parameter.
      [$step,$tool,$sha,$claimKind,$run,$uid,$sid]=$p;
      if ($run===$this->db->runId && $uid===7 && $sid==='session_demo'
          && ($this->db->journal[$run]['status']??'')==='running'
          && !isset($this->db->actions[$run][$step])) {
        $this->db->actions[$run][$step]=[
          'tool_name'=>$tool,'input_sha256'=>$sha,'state'=>'claimed',
          'proof_kind'=>$claimKind,'proof_sha256'=>null,'proof_json'=>null];
        $this->changed=1;
      }
    } elseif (str_contains($this->sql,'UPDATE stu_console_task_actions SET')) {
      [$state,$kind,$sha,$proof,$run,$uid,$sid,$step,$toolSha]=$p;
      $row=&$this->db->actions[$run][$step];
      if ($run===$this->db->runId && $uid===7 && $sid==='session_demo'
          && ($row['state']??'')==='claimed'
          && ($row['input_sha256']??'')===$toolSha) {
        $row['state']=$state;$row['proof_kind']=$kind;$row['proof_sha256']=$sha;
        $row['proof_json']=$proof;$this->changed=1;
      }
      unset($row);
    } elseif (str_contains($this->sql,'UPDATE stu_console_task_journal SET phase=')) {
      [$step,$verified,$json,$run,$uid,$sid]=$p;
      $row=&$this->db->journal[$run];
      if ($run===$this->db->runId && $uid===7 && $sid==='session_demo'
          && ($row['status']??'')==='running') {
        $row['phase']='execute';$row['last_step']=max($row['last_step'],$step);
        $row['last_verified_step']=max($row['last_verified_step'],$verified);
        $row['checkpoint_version']++;$row['evidence_json']=$json;
        $this->changed=1;
      }
      unset($row);
    } elseif (str_contains($this->sql,"UPDATE stu_console_agent_runs SET status='running'")) {
      [$run,$uid,$sid]=$p;
      if ($run===$this->db->runId && $uid===7 && $sid==='session_demo'
          && $this->db->runStatus==='interrupted') {
        $this->db->runStatus='running';$this->changed=1;
      }
    } elseif (str_contains($this->sql,'resume_checkpoint_version=checkpoint_version')) {
      [$run,$uid,$sid,$version]=$p;
      if ($run===$this->db->runId && $uid===7 && $sid==='session_demo'
          && $this->db->journal[$run]['status']==='interrupted'
          && $this->db->journal[$run]['checkpoint_version']===$version) {
        $this->db->journal[$run]['status']='running';
        $this->db->journal[$run]['resume_checkpoint_version']=$version;
        $this->changed=1;
      }
    } elseif (str_contains($this->sql,'UPDATE stu_console_task_journal SET status=')) {
      [$status,$phase,$error,$finished,$run,$uid,$sid]=$p;
      if ($run===$this->db->runId && $uid===7 && $sid==='session_demo') {
        $this->db->journal[$run]['status']=$status;
        $this->db->journal[$run]['last_error_code']=$error;
        $this->changed=1;
      }
    } elseif (str_contains($this->sql,'SELECT COUNT(*) AS total')) {
      [$run,$uid,$sid]=$p;
      $rows=($run===$this->db->runId && $uid===7 && $sid==='session_demo')
        ? array_values($this->db->actions[$run]??[]):[];
      // #374 (0.9.44): every column the query sums, like MariaDB (the fake left out research and changed).
      $this->rows=[['total'=>count($rows),
        'verified'=>count(array_filter($rows,fn($x)=>$x['state']==='verified')),
        'pending'=>count(array_filter($rows,fn($x)=>in_array($x['state'],['claimed','uncertain'],true))),
        'research'=>count(array_filter($rows,fn($x)=>in_array($x['tool_name'],['web','archive','skill','browse','research','python','image'],true))),
        'changed'=>count(array_filter($rows,fn($x)=>$x['state']==='verified' && in_array($x['tool_name'],['pfile_write','pfile_edit'],true)))]];
      journal_test(str_contains($this->sql,'AS research,') && str_contains($this->sql,"AS changed "),'the fake sums the columns of the real query');
    } elseif (str_contains($this->sql,'SELECT step_no,tool_name,input_sha256,state FROM stu_console_task_actions')) {
      // #374 (0.8.49): the stored checks and changes of a run, in step order.
      [$run,$uid,$sid]=$p;
      if ($run===$this->db->runId && $uid===7 && $sid==='session_demo'
          && str_contains($this->sql,"tool_name IN ('prun','pserver_fetch','pfile_write','pfile_edit')")
          && str_ends_with(rtrim($this->sql),'ORDER BY step_no')) {
        $rows=$this->db->actions[$run]??[];ksort($rows);
        foreach ($rows as $n=>$row) {
          if (in_array($row['tool_name'],['prun','pserver_fetch','pfile_write','pfile_edit'],true))
            $this->rows[]=['step_no'=>$n,'tool_name'=>$row['tool_name'],
              'input_sha256'=>$row['input_sha256'],'state'=>$row['state']];
        }
      }
    } elseif (str_contains($this->sql,'FROM stu_console_task_actions ')
        && str_contains($this->sql,"state IN ('claimed','uncertain')")) {
      [$run,$uid,$sid]=$p;
      if ($run===$this->db->runId && $uid===7 && $sid==='session_demo') {
        foreach($this->db->actions[$run]??[] as $n=>$row) {
          if (in_array($row['state'],['claimed','uncertain'],true)) {
            $this->rows=[['step_no'=>$n,'state'=>$row['state'],'tool_name'=>$row['tool_name']]];
            break;
          }
        }
      }
    } elseif (str_contains($this->sql,'FROM stu_console_task_actions WHERE run_id=')) {
      [$run,$uid,$sid,$step]=$p;
      if ($run===$this->db->runId && $uid===7 && $sid==='session_demo'
          && isset($this->db->actions[$run][$step]))
        $this->rows=[$this->db->actions[$run][$step]];
    } elseif (str_contains($this->sql,'FROM stu_console_agent_runs WHERE run_id=')) {
      [$run,$uid,$sid]=$p;
      if ($run===$this->db->runId && $uid===7 && $sid==='session_demo')
        $this->rows=[[
          'run_id'=>$run,'turn_id'=>23,'run_key'=>'base',
          'status'=>$this->db->runStatus,'response_message_id'=>null,
          'cancel_requested_at'=>null
        ]];
    } elseif (str_contains($this->sql,'FROM stu_console_task_journal')) {
      if (count($p)===4) [$run,$uid,$sid,$turn]=$p;
      else {[$run,$uid,$sid]=$p;$turn=23;}
      if ($run===$this->db->runId && $uid===7 && $sid==='session_demo'
          && $turn===23 && isset($this->db->journal[$run]))
        $this->rows=[$this->selected($this->db->journal[$run])];
    }
    return true;
  }
  /**
   * #374 (0.8.50): only the columns the SELECT names, like MariaDB. The whole fake row hid that
   * coreui_task_journal_get() did not read resume_checkpoint_version (found by the real crash test).
   */
  private function selected(array $row):array {
    if (preg_match('/^\s*SELECT\s+(.+?)\s+FROM\s/is',$this->sql,$m)!==1) return $row;
    $out=[];
    foreach (array_map('trim',explode(',',$m[1])) as $column) {
      if (!array_key_exists($column,$row)) journal_test(false,"fake journal has no column {$column}");
      $out[$column]=$row[$column];
    }
    return $out;
  }
  public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0):mixed {
    return array_shift($this->rows)??false;
  }
  public function fetchColumn(int $column=0):mixed {
    $r=array_shift($this->rows);return is_array($r)?reset($r):false;
  }
  public function rowCount():int {return $this->changed;}
}
final class JournalFakePDO extends PDO {
  public array $journal=[],$actions=[],$queries=[];
  public string $runId;
  public string $runStatus='running';
  private bool $tx=false;
  public function __construct(string $runId){$this->runId=$runId;}
  public function query(string $query,?int $fetchMode=null,mixed ...$fetchModeArgs):PDOStatement|false {
    return new JournalFakeStatement($this,$query);
  }
  public function prepare(string $query,array $options=[]):PDOStatement|false {
    return new JournalFakeStatement($this,$query);
  }
  public function inTransaction():bool{return $this->tx;}
  public function beginTransaction():bool{$this->tx=true;return true;}
  public function commit():bool{$this->tx=false;return true;}
  public function rollBack():bool{$this->tx=false;return true;}
  public function exec(string $statement):int|false{return 1;}
}
$requirements=coreui_task_journal_requirements_from_goal(
  'Bitte index.html, assets/site.css und about.html erstellen. '
  . 'Externe Quelle https://example.com/secret.html darf keine neue Datei beauftragen. '
  . "```text\nprivate.html\n```");
$paths=array_column($requirements,'path');
journal_test($paths===['index.html','assets/site.css','about.html'],
  'only explicitly named user files are expected, not URLs or code examples');
journal_test(coreui_task_journal_requirements_from_goal('Keine konkreten Dateinamen.')===[],
  'generic tasks have no inferred file scope');

$run=str_repeat('a',32);
$db=new JournalFakePDO($run);
journal_test(coreui_task_journal_schema_ready($db),'schema probe');
journal_test(coreui_task_journal_begin($db,7,'session_demo',$run,23,'chat'),'owned goal turn can start task');
journal_test(!coreui_task_journal_begin($db,8,'session_demo',$run,23,'chat'),'foreign account cannot start task');
$write=['tool'=>'pfile_write','input'=>"index.html\nhello"];
$c1=coreui_task_journal_claim($db,7,'session_demo',$run,1,$write);
journal_test($c1['status']==='claimed','new step claimed exactly once');
journal_test(coreui_task_journal_claim($db,7,'session_demo',$run,1,$write)['status']==='existing',
  'a duplicate step is not executed a second time');
journal_test(coreui_task_journal_claim($db,7,'session_demo',$run,1,
  ['tool'=>'pfile_write','input'=>"index.html\ndifferent"])['status']==='conflict',
  'changed payload cannot steal an existing step');
journal_test(coreui_task_journal_finish($db,7,'session_demo',$run,1,$write,
  'success','Datei gespeichert',['file_revision'=>4,'file_sha256'=>str_repeat('b',64)]),
  'trusted outcome committed with revision and checksum');
journal_test(!coreui_task_journal_finish($db,7,'session_demo',$run,1,$write,
  'success','Datei gespeichert'), 'finalized step cannot be double-finished');
$p=json_decode($db->actions[$run][1]['proof_json'],true);
journal_test(($p['file_revision']??0)===4 && ($p['file_sha256']??'')===str_repeat('b',64)
  && !str_contains($db->actions[$run][1]['proof_json'],'index.html')
  && ($db->journal[$run]['checkpoint_version']??0)===1,
  'the durable journal retains only evidence, no raw tool payload');
// #374 (0.9.44): the run wrote a project file, so a verified write alone no longer finishes it: it needs its registered
// goals (task-goals-selftest.php checks the same run finishing once its plan is stored and proven).
journal_test(!coreui_task_journal_can_finish($db,7,'session_demo',$run),'verified project work without registered goals does not finish');
journal_test(coreui_task_journal_resume_check($db,7,'session_demo',$run)['reason']==='run_still_active',
  'an active worker may not be resumed concurrently');
coreui_task_journal_sync($db,7,'session_demo',$run,'interrupted','worker_lost');
journal_test(coreui_task_journal_resume_check($db,7,'session_demo',$run)['safe']===true,
  'interrupted verified checkpoint is safe for model-side continuation');
// The same automatic attempt can be claimed once, atomically. A second
// reconnect cannot re-bill tokens or replay an already completed file.
$db->runStatus='interrupted';
$resume=coreui_task_journal_resume_claim($db,7,'session_demo',$run);
journal_test(($resume['ok']??false)===true && $db->runStatus==='running'
  && ($db->journal[$run]['resume_checkpoint_version']??-1)===1,
  'authenticated SSE takeover claims one verified checkpoint exactly once');
$db->runStatus='interrupted';
coreui_task_journal_sync($db,7,'session_demo',$run,'interrupted','worker_lost');
journal_test(coreui_task_journal_resume_check($db,7,'session_demo',$run)['reason']==='checkpoint_already_resumed'
  && (coreui_task_journal_resume_claim($db,7,'session_demo',$run)['ok']??false)===false,
  'same checkpoint cannot trigger another paid recovery without new progress');
$db->runStatus='running';
coreui_task_journal_sync($db,7,'session_demo',$run,'running');
$command=['tool'=>'prun','input'=>'npm test'];
journal_test(coreui_task_journal_claim($db,7,'session_demo',$run,2,$command)['status']==='claimed',
  'a new test step can be claimed');
journal_test(coreui_task_journal_resume_check($db,7,'session_demo',$run)['reason']==='unconfirmed_side_effect'
  && !coreui_task_journal_can_finish($db,7,'session_demo',$run),
  'crashed or ambiguous command is never replayed or declared completed');
coreui_task_journal_sync($db,7,'session_demo',$run,'interrupted','worker_lost');
journal_test(($db->journal[$run]['status']??'')==='interrupted',
  'worker loss projects to the durable task status');
// #374 (0.8.49): a check that failed in a run that changed files keeps the run open until the same
// check passes again; the receipts give it back after a restart (only tool, state and input hash).
$checkRun=str_repeat('c',32);
$cdb=new JournalFakePDO($checkRun);
journal_test(coreui_task_journal_begin($cdb,7,'session_demo',$checkRun,23,'chat'),'check run starts');
$checkWrite=['tool'=>'pfile_write','input'=>"app.js\nlet a = 1;"];
$checkTest=['tool'=>'prun','input'=>'npm test'];
$checkList=['tool'=>'prun','input'=>'ls'];
foreach ([[1,$checkWrite,'success','Datei app.js gespeichert.'],
    [2,$checkTest,'error',"Befehl: npm test\nBeendet mit Exitcode 1 in 0,2 s."],
    [3,$checkList,'success',"Befehl: ls\nBeendet mit Exitcode 0 in 0,1 s."]] as [$n,$t,$st,$res]) {
  journal_test(coreui_task_journal_claim($cdb,7,'session_demo',$checkRun,$n,$t)['status']==='claimed'
    && coreui_task_journal_finish($cdb,7,'session_demo',$checkRun,$n,$t,$st,$res,
      $n===1 ? ['file_revision'=>1,'file_sha256'=>str_repeat('d',64)] : []),'check run step '.$n);
}
$openStored=coreui_task_journal_open_checks($cdb,7,'session_demo',$checkRun);
journal_test(is_array($openStored) && count($openStored)===1 && $openStored[0]['step']===2
  && $openStored[0]['tool']==='prun' && $openStored[0]['key']===coreui_task_journal_tool_sha($checkTest)
  && $openStored[0]['input']==='' && !coreui_task_journal_can_finish($cdb,7,'session_demo',$checkRun),
  'a failed test after a change keeps the stored run open, another passing command does not close it: '
    . json_encode($openStored));
journal_test(coreui_task_journal_claim($cdb,7,'session_demo',$checkRun,4,$checkTest)['status']==='claimed'
  && coreui_task_journal_finish($cdb,7,'session_demo',$checkRun,4,$checkTest,'success',
    "Befehl: npm test\nBeendet mit Exitcode 0 in 0,3 s.")
  && coreui_task_journal_open_checks($cdb,7,'session_demo',$checkRun)===[]
  && !coreui_task_journal_can_finish($cdb,7,'session_demo',$checkRun),
  'the same test passing again closes the check; the run changed a file, so it still needs its registered goals (0.9.44)');
journal_test(coreui_task_journal_open_checks($cdb,8,'session_demo',$checkRun)===[]
  && coreui_task_journal_open_checks($cdb,7,'session_demo','bad')===null,
  'open checks stay scoped to the owner and a valid run');
$probeRun=str_repeat('e',32);
$pdb=new JournalFakePDO($probeRun);
journal_test(coreui_task_journal_begin($pdb,7,'session_demo',$probeRun,23,'chat'),'probe run starts');
$probe=['tool'=>'prun','input'=>'mariadb --version'];
journal_test(coreui_task_journal_claim($pdb,7,'session_demo',$probeRun,1,$probe)['status']==='claimed'
  && coreui_task_journal_finish($pdb,7,'session_demo',$probeRun,1,$probe,'error',
    "Befehl: mariadb --version\nBeendet mit Exitcode 127 in 0,1 s.")
  && coreui_task_journal_claim($pdb,7,'session_demo',$probeRun,2,$checkList)['status']==='claimed'
  && coreui_task_journal_finish($pdb,7,'session_demo',$probeRun,2,$checkList,'success',
    "Befehl: ls\nBeendet mit Exitcode 0 in 0,1 s.")
  && coreui_task_journal_open_checks($pdb,7,'session_demo',$probeRun)===[]
  && coreui_task_journal_can_finish($pdb,7,'session_demo',$probeRun),
  'a failed probe in a run that changed no files is no open check');
journal_test(!coreui_task_journal_valid_ref(7,'../secret',$run),'scope rejects path injection');
journal_test(!coreui_task_journal_valid_ref(7,'session_demo','bad'),'scope rejects foreign IDs');
$source=file_get_contents(dirname(__DIR__).'/database/migrations/057_task_journal.sql');
journal_test(str_contains($source,'UNIQUE KEY uq_task_action (run_id,step_no)')
  && str_contains($source,'ON DELETE CASCADE')
  && str_contains($source,"INSERT INTO stu_schema_migrations (version) VALUES ('057_task_journal')"),
  'migration is durable, cascade-owned and versioned');
echo "Task journal OK\n";
