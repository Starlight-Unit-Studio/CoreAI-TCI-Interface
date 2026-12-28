<?php
declare(strict_types=1);
require_once __DIR__ . '/console_task_goals_store.php';
// #374 (0.8.49): the open checks are judged by the same pure rule as in the agent loop.
require_once __DIR__ . '/console_task_control.php';

/**
 * Owner-scoped, durable task journal for all console agent runs.
 *
 * This module never executes a model or tool, never stores prompts, source
 * code, provider secrets, stdout or thinking, and never replays side effects.
 * It records authoritative, hashed tool claims and verified receipts.
 * An uncertain prior claim is STOPPED, not treated as permission to retry.
 */
function coreui_task_journal_schema_ready(PDO $pdo): bool {
  try {
    $pdo->query('SELECT run_id,user_id,session_id,turn_id,status,phase,checkpoint_version,resume_checkpoint_version,'
      . 'last_step,last_verified_step,requirements_json,evidence_json FROM stu_console_task_journal LIMIT 0');
    $pdo->query('SELECT id,run_id,user_id,session_id,step_no,tool_name,input_sha256,'
      . 'state,proof_kind,proof_sha256,proof_json FROM stu_console_task_actions LIMIT 0');
    return true;
  } catch (Throwable $e) { return false; }
}

function coreui_task_journal_valid_ref(int $uid, string $session, string $run): bool {
  return $uid > 0
    && preg_match('/^[A-Za-z0-9_-]{8,40}$/D',$session) === 1
    && preg_match('/^[a-f0-9]{32}$/D',$run) === 1;
}

/** The owned source turn is the canonical goal, not a model-created summary. */
function coreui_task_journal_begin(PDO $pdo, int $uid, string $session,
    string $run, int $turn, string $kind = 'agent'): bool {
  if (!coreui_task_journal_valid_ref($uid,$session,$run) || $turn <= 0
      || !in_array($kind,['agent','plan','browser','research','image','chat'],true)
      || !coreui_task_journal_schema_ready($pdo)) return false;
  $s = $pdo->prepare(
    "INSERT IGNORE INTO stu_console_task_journal
      (run_id,user_id,session_id,turn_id,task_kind,status,phase,
       requirements_json,evidence_json)
    SELECT r.run_id,r.user_id,r.session_id,r.turn_id,?,'running','prepare','[]','{}'
    FROM stu_console_agent_runs r
    WHERE r.run_id=? AND r.user_id=? AND r.session_id=?
      AND r.turn_id=? AND r.status='running'");
  $s->execute([$kind,$run,$uid,$session,$turn]);
  $check=$pdo->prepare('SELECT run_id FROM stu_console_task_journal '
    . 'WHERE run_id=? AND user_id=? AND session_id=? AND turn_id=? LIMIT 1');
  $check->execute([$run,$uid,$session,$turn]);
  return (bool)$check->fetchColumn();
}

function coreui_task_journal_get(PDO $pdo, int $uid, string $session, string $run): ?array {
  if (!coreui_task_journal_valid_ref($uid,$session,$run)) return null;
  // #374 (0.8.50): resume_checkpoint_version too. Without it resume_check never saw a checkpoint that was
  // already resumed once, and reopening the chat offered a resume that resume_claim then refused.
  $s=$pdo->prepare('SELECT run_id,turn_id,status,phase,checkpoint_version,resume_checkpoint_version,last_step,'
    . 'last_verified_step,last_error_code,requirements_json,evidence_json,updated_at '
    . 'FROM stu_console_task_journal WHERE run_id=? AND user_id=? AND session_id=? LIMIT 1');
  $s->execute([$run,$uid,$session]);
  $row=$s->fetch(PDO::FETCH_ASSOC);
  return is_array($row) ? $row : null;
}

/**
 * Structural deliverables named explicitly by the user, not inferred from
 * general phrasing. A URL, code block or model-written guess cannot
 * silently enlarge the user's scope.
 */
function coreui_task_journal_requirements_from_goal(string $goal): array {
  if ($goal==='' || strlen($goal)>20000 || preg_match('//u',$goal)!==1) return [];
  $safe=(string)preg_replace('~```[\s\S]*?```~u','', $goal);
  $name='[A-Za-z0-9_+-]+(?:/[A-Za-z0-9_.+-]+){0,6}\\.(?:html?|css|js|mjs|json|md|txt|svg|py|ts|tsx|jsx|vue|svelte)';
  // Review 0.8.34: a name may end a sentence ("... und app.js."); a dot followed by more of a name may not.
  $file='(?<![A-Za-z0-9_./:@-])(' . $name . ')(?![A-Za-z0-9_/-]|\\.[A-Za-z0-9_])';
  // Stabilize 0.8.33: only a file the person asks to create or change is a deliverable that must exist
  // at the end. A library name ("Node.js", "Three.js"), a file to delete and the old name of a renamed
  // or moved file are no deliverables; a run with them could never finish.
  $create='~\b(?:erstell|anleg|leg\w*\s+\S+\s+an|schreib|bau|generier|erzeug|mach|programmier|entwickl|ergaenz|ergänz|'
    . 'hinzufueg|hinzufüg|fueg|füg|aender|änder|anpass|pass\w*\s+an|bearbeit|ueberarbeit|überarbeit|aktualisier|korrigier|'
    . 'verbesser|repar|implementier|neue?[nrsm]?\b|create|write|build|make|generate|add|implement|update|edit|modify|fix|change|'
    // Review 0.8.34: "Ich brauche eine Landingpage: index.html und style.css" asks for files as well.
    . 'brauch|benoetig|benötig|moecht|möcht|wuensch|wünsch|need|want)~iu';
  $removeWord='(?:l(?:ö|oe|o)sch|entfern|delete|remove|wegmach)\w*';
  $remove='~\b' . $removeWord . '~iu';
  $rename='~\b(?:benenn|umbenenn|rename|verschieb|move|mv)\w*~iu';
  $keep=[];
  // Review 0.8.34: a list that follows a request ("Erstelle folgende Dateien:" and lines "- index.html",
  // "Erstelle eine Seite." and bare names, "Dateien: a.html, b.js") belongs to that request. The intent
  // carries over list lines only; any other sentence ends it.
  $listLine='~^\s*(?:(?:[-*•+]|\d+[.)])(?:\s|$)|(?:dateien|datei|files?)\s*:|' . $file . ')~iu';
  $carry=false;
  // Sentences end at . ! ? ; or a line break that is not part of a file name.
  foreach (preg_split('~(?<=[.!?;])\s+|\R+~u',$safe) ?: [] as $sentence) {
    $isList=preg_match($listLine,$sentence)===1;
    $intent=preg_match($create,(string)preg_replace([$remove,$rename],' ',$sentence))===1;
    if (preg_match_all('~' . $file . '~iu',$sentence,$hits,PREG_OFFSET_CAPTURE)<1) {
      if ($intent) $carry=true;
      elseif (!$isList) $carry=false;
      continue;
    }
    $carried=$carry && $isList;
    $carry=$intent || $carried;
    $drop=[];
    if (preg_match($rename,$sentence)===1) {
      // "benenne app.js in main.js um", "rename a.js to b.js": the first name is gone afterwards.
      if (preg_match_all('~' . $file . '\s+(?:in|zu|nach|to|into|als|as)\s+(?:den\s+|die\s+|das\s+)?' . $file . '~iu',
          $sentence,$pairs)>0) {
        foreach ($pairs[1] as $old) $drop[strtolower((string)$old)]=true;
      }
    }
    if (preg_match($remove,$sentence)===1) {
      $list='(?:\s*(?:,|und|and|sowie|oder|or)\s*(?:die\s+|den\s+|das\s+|the\s+)?' . $file . ')*';
      // "loesche alt.html und alt.css", "alt.html bitte loeschen": these names are gone afterwards.
      foreach (['~\b' . $removeWord . '\s+(?:(?:die|den|das|the|datei|dateien|file|files)\s+)*' . $file . $list . '~iu',
          '~' . $file . $list . '\s+(?:\w+\s+){0,2}' . $removeWord . '~iu'] as $pattern) {
        if (preg_match_all($pattern,$sentence,$gone,PREG_SET_ORDER)>0) {
          foreach ($gone as $match) {
            preg_match_all('~' . $file . '~iu',$match[0],$names);
            foreach ($names[1] as $old) $drop[strtolower((string)$old)]=true;
          }
        }
      }
    }
    $creates=preg_match($create,(string)preg_replace([$remove,$rename],' ',$sentence))===1
      || (preg_match($rename,$sentence)===1 && $drop!==[]) || $carried;
    if (!$creates) continue;
    foreach ($hits[1] as [$found]) {
      $found=(string)$found;
      // A capitalised name.js without a folder is a library or product, not a file to create.
      if (!str_contains($found,'/') && preg_match('~^[A-Z][A-Za-z0-9_+-]*\.m?js$~D',$found)===1) continue;
      if (isset($drop[strtolower($found)])) continue;
      $keep[]=$found;
    }
  }
  $unique=[];
  foreach ($keep as $name) {
    try {
      if (!function_exists('coreui_pfiles_path')) continue;
      $path=coreui_pfiles_path($name);
      $unique[strtolower($path)]=['kind'=>'file','path'=>$path,'origin'=>'user_turn'];
    } catch (Throwable $ignored) {}
  }
  return array_values($unique);
}

/** Store explicit target paths only before the first tool claim. */
function coreui_task_journal_seed_requirements(PDO $pdo,int $uid,string $session,
    string $run,array $requirements): bool {
  if (!coreui_task_journal_valid_ref($uid,$session,$run)) return false;
  $safe=[];
  foreach ($requirements as $r) {
    if (!is_array($r) || ($r['kind']??'')!=='file'
        || ($r['origin']??'')!=='user_turn') return false;
    $path=(string)($r['path']??'');
    try { if (!function_exists('coreui_pfiles_path')) return false;
      $path=coreui_pfiles_path($path);
    } catch(Throwable $e) { return false; }
    $safe[]=['kind'=>'file','path'=>$path,'origin'=>'user_turn'];
  }
  $payload=json_encode($safe,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
  $q=$pdo->prepare('UPDATE stu_console_task_journal SET requirements_json=?,updated_at=NOW(3) '
    . "WHERE run_id=? AND user_id=? AND session_id=? AND checkpoint_version=0 "
    . "AND phase='prepare' AND requirements_json='[]'");
  $q->execute([$payload,$run,$uid,$session]);
  return $q->rowCount()===1 || $safe===[];
}

function coreui_task_journal_requirements_satisfied(PDO $pdo,int $uid,string $session,
    array $requirements): bool {
  if ($requirements===[])return true;
  if (!function_exists('coreui_pfiles_task_files')) return false;
  try {
    $listing=coreui_pfiles_task_files($pdo,$uid,$session);
    $files=[];
    // Stabilize 0.8.33: "Index.html" in the request and a saved index.html are the same deliverable.
    foreach ($listing as $f) {
      $files[strtolower((string)($f['path']??''))]=(string)($f['sha256']??'');
    }
    foreach ($requirements as $r) {
      if (!is_array($r) || ($r['kind']??'')!=='file')return false;
      $name=strtolower((string)($r['path']??''));
      if (!isset($files[$name]) || preg_match('/^[a-f0-9]{64}$/D',$files[$name])!==1)
        return false;
    }
    return true;
  } catch(Throwable $e) {return false;}
}

/** Tool arguments are not persisted. Only the cryptographic identity is. */
function coreui_task_journal_tool_sha(array $tool): string {
  return hash('sha256', (string)($tool['tool'] ?? '') . "\n" . (string)($tool['input'] ?? ''));
}

/**
 * #374 (0.9.22): the tools whose effect the project store commits in its own transaction
 * (api/project_files_store.php, coreui_pfiles_write). Their claims are fenced: the write locks the claim,
 * refuses a claim that is no longer open, and commits a marker on it together with the file.
 */
const COREUI_TASK_JOURNAL_STORE_TOOLS = ['pfile_write','pfile_edit'];

/**
 * #374 (0.9.28): the native plan step (api/console_native_tools.php). Every Markdown version it saves is written
 * by the plan store (coreui_plan_save) under a fence of its own, so a lost worker's plan step can be settled later.
 */
const COREUI_TASK_JOURNAL_PLAN_TOOL = 'plan';

/**
 * #374 (0.9.28): the project writer's build of a saved plan. A verified one is never built again.
 * #374 (0.9.39): its claim is fenced like a Python step's. The project writer's job is queued under it
 * (coreui_console_py_enqueue with coreui_task_journal_build_fence), and the job queue records the job and the requested
 * file names on the claim in the same transaction, so a lost worker's build is settled later from that job's own record
 * and files (coreui_task_journal_build_outcome), never built a second time. A build names at most this many files.
 */
const COREUI_TASK_JOURNAL_BUILD_TOOL = 'plan_build';
const COREUI_TASK_JOURNAL_BUILD_MAX_FILES = 256;

/**
 * #374 (0.9.30): a command in the project's sandbox (api/project_runs_store.php). Its run outlives a lost worker in
 * the sandbox worker, so the claim is fenced: the run store queues the run and records its id on the claim in one
 * transaction, and a lost worker's step is settled later from the run's own record (exit code), never run again.
 */
const COREUI_TASK_JOURNAL_RUN_TOOL = 'prun';

/**
 * #374 (0.9.33): the process steps whose effect the process store commits in its own transaction
 * (api/project_procs_store.php): starting a program or a development server, sending it input and stopping it. The
 * process outlives a lost worker in the sandbox worker, so the claims are fenced like a command's: the store records
 * the process (and the input line) on the claim in the same transaction, and a lost worker's step is settled later
 * from the process's own record, never started, sent or stopped a second time.
 */
const COREUI_TASK_JOURNAL_PROC_TOOLS = ['pproc_start','pserver_start','pproc_input','pproc_stop'];

/**
 * #374 (0.9.33): the reading steps of the project tools. They run inside the request and change nothing (a file read,
 * a look at the process output, a GET to the development server), so a lost worker's claim of one is settled as not
 * finished instead of blocking every resume; the resumed Core reads again when it needs the result.
 * 0.9.35: also the reads outside the project (a web search, the chat archive, a skill, an attached document).
 */
const COREUI_TASK_JOURNAL_SETTLED_READS = ['pfile_read','pproc_output','pserver_fetch','web','archive','skill','document'];

/**
 * #374 (0.9.34): the version tools of a project (save a version, create or switch a working state, merge one). The
 * version store does each in one transaction of its own; with the claim locked in it and its marker written there, a
 * lost worker's step is settled from that marker: with it the step was done, without it nothing changed.
 */
const COREUI_TASK_JOURNAL_VCS_TOOLS = ['pvcs_commit','pvcs_branch','pvcs_merge'];

/**
 * #374 (0.9.35): the step that fixes a task's goals. The goals store saves the run's manifest and writes its marker on
 * the claim in one transaction (coreui_task_journal_goals_lock/_commit), so a lost worker's step is settled from it.
 */
const COREUI_TASK_JOURNAL_GOALS_TOOL = 'task_goals';

/**
 * #374 (0.9.36): the Python step of the work loop. Its job is queued under the claim (coreui_console_py_enqueue), and
 * the job's own record settles a lost worker's step. A live request gives up on its job after at most 240 seconds
 * (ember_py_wait_seconds); a job still running this long after it was queued has no one waiting for it any more.
 */
const COREUI_TASK_JOURNAL_PY_TOOL = 'python';
const COREUI_TASK_JOURNAL_PY_SETTLE_SECONDS = 300;

/**
 * #374 (0.9.37): the image step of the work loop. The image store keeps each image and writes its marker on the claim
 * in one transaction (coreui_task_journal_image_lock/_commit), so a lost worker's step is settled from the images kept.
 */
const COREUI_TASK_JOURNAL_IMAGE_TOOL = 'image';

/**
 * Atomic insert/compare. A duplicate step is never executed twice, even
 * when the original worker died before recording its result.
 * `claimed` means this worker acquired a NEW claim, not a prior claim.
 */
function coreui_task_journal_claim(PDO $pdo, int $uid, string $session, string $run,
    int $step, array $tool): array {
  if (!coreui_task_journal_valid_ref($uid,$session,$run) || $step <= 0
      || $step > 100000000 || !isset($tool['tool'],$tool['input'])
      || !is_string($tool['tool']) || !is_string($tool['input'])
      || preg_match('/^[a-z][a-z0-9_]{0,31}$/D',$tool['tool']) !== 1) {
    return ['status'=>'invalid'];
  }
  $hash=coreui_task_journal_tool_sha($tool);
  // #374 (0.9.22): a file step is fenced. The project store commits its write together with a marker
  // on this claim (coreui_task_journal_store_lock/_commit), so a lost worker's step can be settled later.
  $fenced=in_array($tool['tool'],COREUI_TASK_JOURNAL_STORE_TOOLS,true);
  // #374 (0.9.28): a plan step is fenced the same way; the plan store commits each version with a marker on it.
  $planFenced=$tool['tool']===COREUI_TASK_JOURNAL_PLAN_TOOL;
  // #374 (0.9.30): a sandbox command too; the run store records its run on the claim (coreui_task_journal_run_commit).
  $runFenced=$tool['tool']===COREUI_TASK_JOURNAL_RUN_TOOL;
  // #374 (0.9.33): a process step too; the process store records its process on the claim (coreui_task_journal_proc_commit).
  $procFenced=in_array($tool['tool'],COREUI_TASK_JOURNAL_PROC_TOOLS,true);
  // #374 (0.9.33): a reading step is marked, so a lost worker's read can be settled as not finished.
  $readClaim=in_array($tool['tool'],COREUI_TASK_JOURNAL_SETTLED_READS,true);
  // #374 (0.9.34): a version step too; the version store writes its marker in its own transaction.
  $vcsFenced=in_array($tool['tool'],COREUI_TASK_JOURNAL_VCS_TOOLS,true);
  // #374 (0.9.35): the goals step too; the goals store writes its marker in its own transaction.
  $goalsFenced=$tool['tool']===COREUI_TASK_JOURNAL_GOALS_TOOL;
  // #374 (0.9.36): the Python step too; the job queue records its job on the claim.
  $pyFenced=$tool['tool']===COREUI_TASK_JOURNAL_PY_TOOL;
  // #374 (0.9.37): the image step too; the image store records each image it keeps on the claim.
  $imageFenced=$tool['tool']===COREUI_TASK_JOURNAL_IMAGE_TOOL;
  // #374 (0.9.39): the build step too; the job queue records the project writer's job on the claim.
  $buildFenced=$tool['tool']===COREUI_TASK_JOURNAL_BUILD_TOOL;
  $claimKind=$fenced ? 'store_fence' : ($planFenced ? 'plan_fence' : ($runFenced ? 'run_fence'
    : ($procFenced ? 'proc_fence' : ($vcsFenced ? 'vcs_fence' : ($goalsFenced ? 'goals_fence'
    : ($pyFenced ? 'py_fence' : ($imageFenced ? 'image_fence' : ($buildFenced ? 'build_fence'
    : ($readClaim ? 'read_claim' : null)))))))));
  try {
    $insert=$pdo->prepare(
      'INSERT IGNORE INTO stu_console_task_actions '
      . '(run_id,user_id,session_id,step_no,tool_name,input_sha256,state,proof_kind) '
      . "SELECT j.run_id,j.user_id,j.session_id,?,?,?,'claimed',? "
      . 'FROM stu_console_task_journal j '
      . 'JOIN stu_console_agent_runs r ON r.run_id=j.run_id '
      . 'WHERE j.run_id=? AND j.user_id=? AND j.session_id=? '
      . "AND j.status='running' AND r.status='running' AND r.cancel_requested_at IS NULL");
    $insert->execute([$step,$tool['tool'],$hash,$claimKind,$run,$uid,$session]);
    if ($insert->rowCount() === 1) {
      // The write of exactly this tool in this request carries the claim (coreui_task_journal_store_fence).
      if ($fenced) $GLOBALS['COREUI_TASK_STORE_FENCE']=['uid'=>$uid,'session'=>$session,'run'=>$run,
        'step'=>$step,'tool'=>$tool['tool'],'sha256'=>$hash];
      // The plan versions of exactly this step in this request carry the claim (coreui_task_journal_plan_fence).
      if ($planFenced) $GLOBALS['COREUI_TASK_PLAN_FENCE']=['uid'=>$uid,'session'=>$session,'run'=>$run,
        'step'=>$step,'sha256'=>$hash];
      // The sandbox run of exactly this command in this request carries the claim (coreui_task_journal_run_fence).
      if ($runFenced) $GLOBALS['COREUI_TASK_RUN_FENCE']=['uid'=>$uid,'session'=>$session,'run'=>$run,
        'step'=>$step,'sha256'=>$hash];
      // The process store's effect of exactly this step in this request carries the claim (coreui_task_journal_proc_fence).
      if ($procFenced) $GLOBALS['COREUI_TASK_PROC_FENCE']=['uid'=>$uid,'session'=>$session,'run'=>$run,
        'step'=>$step,'tool'=>$tool['tool'],'sha256'=>$hash];
      // The version store's change of exactly this step in this request carries the claim (coreui_task_journal_vcs_fence).
      if ($vcsFenced) $GLOBALS['COREUI_TASK_VCS_FENCE']=['uid'=>$uid,'session'=>$session,'run'=>$run,
        'step'=>$step,'tool'=>$tool['tool'],'sha256'=>$hash];
      // The goals store's manifest of exactly this step in this request carries the claim (coreui_task_journal_goals_fence).
      if ($goalsFenced) $GLOBALS['COREUI_TASK_GOALS_FENCE']=['uid'=>$uid,'session'=>$session,'run'=>$run,
        'step'=>$step,'sha256'=>$hash];
      // The Python job of exactly this step in this request carries the claim (coreui_task_journal_py_fence).
      if ($pyFenced) $GLOBALS['COREUI_TASK_PY_FENCE']=['uid'=>$uid,'session'=>$session,'run'=>$run,
        'step'=>$step,'sha256'=>$hash];
      // The images of exactly this step in this request carry the claim (coreui_task_journal_image_fence).
      if ($imageFenced) $GLOBALS['COREUI_TASK_IMAGE_FENCE']=['uid'=>$uid,'session'=>$session,'run'=>$run,
        'step'=>$step,'sha256'=>$hash];
      // The project writer's job of exactly this build in this request carries the claim (coreui_task_journal_build_fence).
      if ($buildFenced) $GLOBALS['COREUI_TASK_BUILD_FENCE']=['uid'=>$uid,'session'=>$session,'run'=>$run,
        'step'=>$step,'sha256'=>$hash];
      return ['status'=>'claimed','sha256'=>$hash];
    }
    $read=$pdo->prepare('SELECT tool_name,input_sha256,state,proof_kind,proof_sha256 '
      . 'FROM stu_console_task_actions WHERE run_id=? AND user_id=? '
      . 'AND session_id=? AND step_no=? LIMIT 1');
    $read->execute([$run,$uid,$session,$step]);
    $row=$read->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) return ['status'=>'unavailable'];
    if (!hash_equals((string)$row['input_sha256'],$hash)
        || $row['tool_name'] !== $tool['tool']) return ['status'=>'conflict'];
    // Even a previously VERIFIED step is not rerun. A future resume uses
    // stored receipts or a NEW, explicitly authorized read.
    return ['status'=>'existing','state'=>(string)$row['state'],
      'proof_kind'=>(string)($row['proof_kind'] ?? ''),
      'proof_sha256'=>(string)($row['proof_sha256'] ?? '')];
  } catch (Throwable $e) {
    error_log('[CoreAI] task claim: '.get_class($e));
    return ['status'=>'unavailable'];
  }
}

/** The kind of receipt a tool's step gets (also the kind of a receipt settled after a lost worker, 0.9.33). */
function coreui_task_journal_proof_type(string $kind): string {
  return in_array($kind,['pfile_read','pfile_write','pfile_edit'],true) ? 'file'
    : (in_array($kind,['prun','pproc_start','pproc_output','pproc_input'],true) ? 'process'
    : (in_array($kind,['pserver_start','pserver_fetch'],true) ? 'http'
    : (in_array($kind,['pvcs_commit','pvcs_branch','pvcs_merge'],true) ? 'version' : 'tool')));
}

/** Server-controlled, bounded proof. Raw output is hashed but never logged. */
function coreui_task_journal_proof(string $result, string $state,
    array $tool, array $actual = []): array {
  $kind = (string)($tool['tool'] ?? '');
  $type = coreui_task_journal_proof_type($kind);
  $proof = ['kind'=>$type,'result_bytes'=>strlen($result),
    'result_sha256'=>hash('sha256',$result)];
  if (in_array($kind,['browse','research'],true) && ($actual['job_kind']??null)===$kind
      && is_int($actual['job_id']??null) && $actual['job_id']>0) {
    $proof['kind']='async_job';
    $proof['job_kind']=$kind; $proof['job_id']=$actual['job_id'];
    foreach (['read_count','artifact_bytes','citations','response_message_id'] as $key)
      if (is_int($actual[$key]??null) && $actual[$key]>=0) $proof[$key]=$actual[$key];
    foreach (['read_sha256','artifact_sha256'] as $key)
      if (is_string($actual[$key]??null) && preg_match('/^[a-f0-9]{64}$/D',$actual[$key])) $proof[$key]=$actual[$key];
    if (in_array($actual['job_outcome']??null,['completed','interrupted','failed','cancelled'],true))
      $proof['job_outcome']=$actual['job_outcome'];
  }
  // #374 (0.9.27): an image step names the images the store kept (coreui_image_step_result): server UUIDs,
  // their count against the requested one and one SHA-256 over UUID and file hash. No prompt, no path.
  if ($kind==='image' && ($actual['artifact_kind']??null)==='image') {
    $proof['kind']='artifact';
    $proof['artifact_kind']='image';
    $uuids=[];
    foreach ((array)($actual['image_uuids']??[]) as $uuid)
      if (is_string($uuid) && preg_match('/^[a-f0-9]{32}$/D',$uuid) && !in_array($uuid,$uuids,true) && count($uuids)<4) $uuids[]=$uuid;
    $proof['image_uuids']=$uuids;
    $proof['image_count']=count($uuids);
    if (is_int($actual['requested_count']??null) && $actual['requested_count']>=1 && $actual['requested_count']<=4)
      $proof['requested_count']=$actual['requested_count'];
    if (is_string($actual['artifact_sha256']??null) && preg_match('/^[a-f0-9]{64}$/D',$actual['artifact_sha256']))
      $proof['artifact_sha256']=$actual['artifact_sha256'];
  }
  // #374 (0.9.28): a plan step names the versions the plan store kept for it (coreui_task_journal_plan_receipt):
  // the first and last version, how many it saved, the last one's id, SHA-256 and size, whether that one is
  // complete, and the fixed word for why the step stopped. No Markdown.
  if ($kind===COREUI_TASK_JOURNAL_PLAN_TOOL && ($actual['artifact_kind']??null)==='plan') {
    $proof['kind']='artifact';
    $proof['artifact_kind']='plan';
    foreach (['plan_first_version','plan_version','plan_saves','plan_bytes'] as $key)
      if (is_int($actual[$key]??null) && $actual[$key]>0) $proof[$key]=$actual[$key];
    if (is_string($actual['plan_id']??null) && preg_match('/^[a-f0-9]{32}$/D',$actual['plan_id']))
      $proof['plan_id']=$actual['plan_id'];
    if (is_string($actual['plan_sha256']??null) && preg_match('/^[a-f0-9]{64}$/D',$actual['plan_sha256']))
      $proof['plan_sha256']=$actual['plan_sha256'];
    $proof['plan_complete']=($actual['plan_complete']??null)===true;
    if (is_string($actual['plan_stop']??null) && preg_match('/^[a-z_]{1,40}$/D',$actual['plan_stop']))
      $proof['plan_stop']=$actual['plan_stop'];
  }
  // #374 (0.9.28): a build step names what the project writer delivered for the turn (coreui_native_build_receipt):
  // its Python job, the number of files against the requested ones, one SHA-256 over their names and hashes and
  // whether one of them is partial. No source, no path.
  if ($kind===COREUI_TASK_JOURNAL_BUILD_TOOL && ($actual['artifact_kind']??null)==='project_build') {
    $proof['kind']='artifact';
    $proof['artifact_kind']='project_build';
    if (is_int($actual['job_id']??null) && $actual['job_id']>0) $proof['job_id']=$actual['job_id'];
    foreach (['file_count','requested_count'] as $key)
      if (is_int($actual[$key]??null) && $actual[$key]>=0 && $actual[$key]<=10000) $proof[$key]=$actual[$key];
    if (is_string($actual['artifact_sha256']??null) && preg_match('/^[a-f0-9]{64}$/D',$actual['artifact_sha256']))
      $proof['artifact_sha256']=$actual['artifact_sha256'];
    $proof['partial']=($actual['partial']??null)===true;
  }
  if (isset($actual['file_path']) && is_string($actual['file_path']) && function_exists('coreui_pfiles_path')) {
    try { $proof['file_path'] = coreui_pfiles_path($actual['file_path']); } catch (Throwable $e) {}
  }
  if (isset($actual['file_revision']) && is_numeric($actual['file_revision']))
    $proof['file_revision']=max(0,(int)$actual['file_revision']);
  if (isset($actual['file_sha256']) && is_string($actual['file_sha256'])
      && preg_match('/^[a-f0-9]{64}$/D',$actual['file_sha256']))
    $proof['file_sha256']=$actual['file_sha256'];
  if (isset($actual['exit_code']) && is_numeric($actual['exit_code']))
    $proof['exit_code']=(int)$actual['exit_code'];
  if (isset($actual['http_code']) && is_numeric($actual['http_code']))
    $proof['http_code']=max(0,min(599,(int)$actual['http_code']));
  $proof['verified']=$state==='success';
  return $proof;
}

/**
 * CAS: only an earlier owned, claimed action can finish. Advance checkpoint
 * in the SAME transaction as the verified step receipt. Fail closed on
 * duplicates and unknown outcomes; never fabricate a successful file.
 */
/** Stabilize 0.8.33: tools that only read or look; they leave nothing behind that could still be pending. */
const COREUI_TASK_JOURNAL_READ_ONLY = ['pfile_read','pproc_output','pserver_fetch','web','archive','skill','browse','python'];

/**
 * Stabilize 0.8.33: the durable state of a finished step. 'uncertain' blocked DONE and every resume for
 * the rest of the run, but a finished step with an 'info' result has a KNOWN outcome: a read that found
 * nothing new, a stop or input with no process running (nothing was executed), or a start the tool did
 * not confirm (a failed confirmation, so 'error'). Only a claim without a result stays open ('claimed').
 */
function coreui_task_journal_proof_state(array $tool, string $state, string $result): string {
  if ($state === 'success') return 'verified';
  if ($state === 'error') return 'error';
  $kind = (string)($tool['tool'] ?? '');
  $result = ltrim($result);
  if (in_array($kind, COREUI_TASK_JOURNAL_READ_ONLY, true)
      || str_starts_with($result, 'Gerade laeuft kein Prozess')
      || str_starts_with($result, 'In diesem Projekt wurde noch kein Prozess')) return 'verified';
  return 'error';
}

function coreui_task_journal_finish(PDO $pdo, int $uid, string $session, string $run,
    int $step, array $tool, string $state, string $result,
    array $actual = [], string $expectedStatus = 'running'): bool {
  if (!coreui_task_journal_valid_ref($uid,$session,$run) || $step <= 0
      || !in_array($state,['success','error','info'],true)) return false;
  if ($expectedStatus!=='running' && !($expectedStatus==='waiting_tool'
      && in_array($tool['tool']??null,['browse','research'],true)
      && ($actual['job_kind']??null)===($tool['tool']??null) && is_int($actual['job_id']??null))) return false;
  $proof=coreui_task_journal_proof($result,$state,$tool,$actual);
  $proofState=coreui_task_journal_proof_state($tool,$state,$result);
  $hash=coreui_task_journal_tool_sha($tool);
  $outer=$pdo->inTransaction();
  if ($outer) $pdo->exec('SAVEPOINT coreui_task_journal_step');
  else $pdo->beginTransaction();
  try {
    $update=$pdo->prepare('UPDATE stu_console_task_actions SET '
      . 'state=?,proof_kind=?,proof_sha256=?,proof_json=?,updated_at=NOW(3) '
      . "WHERE run_id=? AND user_id=? AND session_id=? AND step_no=? "
      . "AND input_sha256=? AND state='claimed'");
    $update->execute([$proofState,$proof['kind'],(string)$proof['result_sha256'],
      json_encode($proof,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
      $run,$uid,$session,$step,$hash]);
    if ($update->rowCount() !== 1) throw new RuntimeException('task_step_already_finalized');
    $journal=$pdo->prepare("UPDATE stu_console_task_journal SET phase='execute',"
      . 'last_step=GREATEST(last_step,?),'
      . 'last_verified_step=GREATEST(last_verified_step,?),'
      . 'checkpoint_version=checkpoint_version+1,'
      . 'evidence_json=?,updated_at=NOW(3) '
      . 'WHERE run_id=? AND user_id=? AND session_id=? AND status=?');
    // The checkpoint stores only a small receipt, not the raw source.
    $summary=json_encode(['step'=>$step,'tool'=>$tool['tool'],'proof'=>$proof],
      JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $journal->execute([$step,$state==='success' ? $step : 0,$summary,
      $run,$uid,$session,$expectedStatus]);
    if ($journal->rowCount() !== 1) throw new RuntimeException('task_checkpoint_conflict');
    if ($outer) $pdo->exec('RELEASE SAVEPOINT coreui_task_journal_step');
    else $pdo->commit();
    $fence=$GLOBALS['COREUI_TASK_STORE_FENCE'] ?? null;
    if (is_array($fence) && ($fence['run'] ?? '')===$run && ($fence['step'] ?? 0)===$step)
      unset($GLOBALS['COREUI_TASK_STORE_FENCE']);
    $fence=$GLOBALS['COREUI_TASK_PLAN_FENCE'] ?? null;
    if (is_array($fence) && ($fence['run'] ?? '')===$run && ($fence['step'] ?? 0)===$step)
      unset($GLOBALS['COREUI_TASK_PLAN_FENCE']);
    $fence=$GLOBALS['COREUI_TASK_RUN_FENCE'] ?? null;
    if (is_array($fence) && ($fence['run'] ?? '')===$run && ($fence['step'] ?? 0)===$step)
      unset($GLOBALS['COREUI_TASK_RUN_FENCE']);
    $fence=$GLOBALS['COREUI_TASK_PROC_FENCE'] ?? null;
    if (is_array($fence) && ($fence['run'] ?? '')===$run && ($fence['step'] ?? 0)===$step)
      unset($GLOBALS['COREUI_TASK_PROC_FENCE']);
    $fence=$GLOBALS['COREUI_TASK_VCS_FENCE'] ?? null;
    if (is_array($fence) && ($fence['run'] ?? '')===$run && ($fence['step'] ?? 0)===$step)
      unset($GLOBALS['COREUI_TASK_VCS_FENCE']);
    $fence=$GLOBALS['COREUI_TASK_GOALS_FENCE'] ?? null;
    if (is_array($fence) && ($fence['run'] ?? '')===$run && ($fence['step'] ?? 0)===$step)
      unset($GLOBALS['COREUI_TASK_GOALS_FENCE']);
    $fence=$GLOBALS['COREUI_TASK_PY_FENCE'] ?? null;
    if (is_array($fence) && ($fence['run'] ?? '')===$run && ($fence['step'] ?? 0)===$step)
      unset($GLOBALS['COREUI_TASK_PY_FENCE']);
    $fence=$GLOBALS['COREUI_TASK_IMAGE_FENCE'] ?? null;
    if (is_array($fence) && ($fence['run'] ?? '')===$run && ($fence['step'] ?? 0)===$step)
      unset($GLOBALS['COREUI_TASK_IMAGE_FENCE']);
    $fence=$GLOBALS['COREUI_TASK_BUILD_FENCE'] ?? null;
    if (is_array($fence) && ($fence['run'] ?? '')===$run && ($fence['step'] ?? 0)===$step)
      unset($GLOBALS['COREUI_TASK_BUILD_FENCE']);
    return true;
  } catch (Throwable $e) {
    if ($outer) $pdo->exec('ROLLBACK TO SAVEPOINT coreui_task_journal_step');
    elseif ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[CoreAI] task checkpoint: '.get_class($e));
    return false;
  }
}

/**
 * #374 (0.9.22): the open fenced claim of this request for exactly this tool, or null. Only the tool that
 * claimed the step gets it (same account, chat, tool and SHA-256 of tool and input), so any other write
 * of the request stays unfenced and can never close or mark this claim.
 */
function coreui_task_journal_store_fence(int $uid, string $session, array $tool): ?array {
  $fence=$GLOBALS['COREUI_TASK_STORE_FENCE'] ?? null;
  if (!is_array($fence) || ($fence['uid'] ?? null)!==$uid || ($fence['session'] ?? null)!==$session
      || ($fence['tool'] ?? null)!==($tool['tool'] ?? null)
      || !in_array($fence['tool'],COREUI_TASK_JOURNAL_STORE_TOOLS,true)
      || !is_string($fence['sha256'] ?? null)
      || !hash_equals($fence['sha256'],coreui_task_journal_tool_sha($tool))) return null;
  return $fence;
}

/**
 * #374 (0.9.22): inside the project store's write transaction, before the file row is touched. Locks the
 * claim; a claim that is no longer open (settled after a lost worker, finished, another tool) refuses the
 * write. A settlement that holds the lock first makes this wait, and one that comes later waits for it.
 */
function coreui_task_journal_store_lock(PDO $pdo, array $fence): void {
  if (!$pdo->inTransaction() || !coreui_task_journal_valid_ref((int)($fence['uid'] ?? 0),
      (string)($fence['session'] ?? ''),(string)($fence['run'] ?? ''))) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare('SELECT id FROM stu_console_task_actions WHERE run_id=? AND user_id=? AND session_id=? '
    . "AND step_no=? AND tool_name=? AND input_sha256=? AND state='claimed' AND proof_kind='store_fence' FOR UPDATE");
  $q->execute([(string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],
    (string)$fence['tool'],(string)$fence['sha256']]);
  if ($q->fetchColumn()===false) throw new RuntimeException('task_step_closed');
}

/**
 * #374 (0.9.22): the store's own receipt, written in the same transaction as the file and its revision.
 * The claim stays 'claimed' (the worker's receipt follows with coreui_task_journal_finish); a claim with this
 * marker but no receipt is a write that committed. $changed false: the file already had this content.
 */
function coreui_task_journal_store_commit(PDO $pdo, array $fence, array $file, bool $changed): void {
  $path=(string)($file['path'] ?? '');
  $sha=(string)($file['sha256'] ?? '');
  $revision=(int)($file['revision'] ?? 0);
  if ($path==='' || $revision<=0 || preg_match('/^[a-f0-9]{64}$/D',$sha)!==1) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare("UPDATE stu_console_task_actions SET proof_kind='store_commit',proof_json=?,updated_at=NOW(3) "
    . "WHERE run_id=? AND user_id=? AND session_id=? AND step_no=? AND input_sha256=? AND state='claimed' "
    . "AND proof_kind='store_fence'");
  $q->execute([json_encode(['store'=>['file_path'=>$path,'file_revision'=>$revision,'file_sha256'=>$sha,
      'changed'=>$changed]],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
    (string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],(string)$fence['sha256']]);
  if ($q->rowCount()!==1) throw new RuntimeException('task_step_closed');
}

/** The store's receipt of a fenced claim: what was committed and the file it was committed to. */
function coreui_task_journal_store_marker(?string $proofJson): ?array {
  $meta=json_decode((string)$proofJson,true);
  $store=is_array($meta) ? ($meta['store'] ?? null) : null;
  if (!is_array($store) || !is_string($store['file_path'] ?? null) || $store['file_path']===''
      || !is_int($store['file_revision'] ?? null) || $store['file_revision']<=0
      || !is_string($store['file_sha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/D',$store['file_sha256'])!==1) return null;
  return ['file_path'=>$store['file_path'],'file_revision'=>$store['file_revision'],'file_sha256'=>$store['file_sha256']];
}

/**
 * #374 (0.9.22): for the worker's own receipt, the file and revision this step committed (not the current
 * state of the file, which another change may have moved on). Null for an unfenced or uncommitted step.
 */
function coreui_task_journal_store_receipt(PDO $pdo, int $uid, string $session, string $run, int $step): ?array {
  if (!coreui_task_journal_valid_ref($uid,$session,$run) || $step<=0) return null;
  try {
    $q=$pdo->prepare('SELECT proof_json FROM stu_console_task_actions WHERE run_id=? AND user_id=? AND session_id=? '
      . "AND step_no=? AND state='claimed' AND proof_kind='store_commit' LIMIT 1");
    $q->execute([$run,$uid,$session,$step]);
    $json=$q->fetchColumn();
    return is_string($json) ? coreui_task_journal_store_marker($json) : null;
  } catch (Throwable $e) {
    error_log('[CoreAI] task store receipt: '.get_class($e));
    return null;
  }
}

/**
 * #374 (0.9.28): the open plan claim of this request, or null. Only the plan step of the same account and chat
 * gets it (coreui_task_journal_claim sets it for the 'plan' tool alone), so no other write goes under it.
 */
function coreui_task_journal_plan_fence(int $uid, string $session): ?array {
  $fence=$GLOBALS['COREUI_TASK_PLAN_FENCE'] ?? null;
  if (!is_array($fence) || ($fence['uid'] ?? null)!==$uid || ($fence['session'] ?? null)!==$session
      || !is_string($fence['run'] ?? null) || !is_int($fence['step'] ?? null) || $fence['step']<=0
      || !is_string($fence['sha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/D',$fence['sha256'])!==1) return null;
  return $fence;
}

/**
 * #374 (0.9.28): inside the plan store's insert transaction, before the version is written. Locks the open plan
 * claim and returns the marker of the versions it already saved (null for the first one). A claim that is no
 * longer open (settled after a lost worker, finished) refuses the write; a settlement that holds the lock first
 * makes this wait, and one that comes later waits for it.
 */
function coreui_task_journal_plan_lock(PDO $pdo, array $fence): ?array {
  if (!$pdo->inTransaction() || !coreui_task_journal_valid_ref((int)($fence['uid'] ?? 0),
      (string)($fence['session'] ?? ''),(string)($fence['run'] ?? ''))) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare('SELECT proof_kind,proof_json FROM stu_console_task_actions WHERE run_id=? AND user_id=? AND session_id=? '
    . "AND step_no=? AND tool_name=? AND input_sha256=? AND state='claimed' AND proof_kind IN ('plan_fence','plan_commit') FOR UPDATE");
  $q->execute([(string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],
    COREUI_TASK_JOURNAL_PLAN_TOOL,(string)$fence['sha256']]);
  $row=$q->fetch(PDO::FETCH_ASSOC);
  if (!is_array($row)) throw new RuntimeException('task_step_closed');
  if ($row['proof_kind']==='plan_fence') return null;
  $marker=coreui_task_journal_plan_marker($row['proof_json']);
  if ($marker===null) throw new RuntimeException('task_step_closed');
  return $marker;
}

/**
 * #374 (0.9.28): the plan store's own receipt, written in the same transaction as the new version: the step's
 * first and last version, how many it saved, and the last one's id, SHA-256, size and completeness. The claim
 * stays 'claimed' (the worker's receipt follows with coreui_task_journal_finish).
 */
function coreui_task_journal_plan_commit(PDO $pdo, array $fence, ?array $prior, array $saved, bool $complete): void {
  $version=(int)($saved['version'] ?? 0);
  $marker=['plan_first_version'=>$prior!==null ? $prior['plan_first_version'] : $version,'plan_version'=>$version,
    'plan_saves'=>$prior!==null ? $prior['plan_saves']+1 : 1,'plan_id'=>(string)($saved['id'] ?? ''),
    'plan_sha256'=>(string)($saved['sha256'] ?? ''),'plan_bytes'=>(int)($saved['byte_size'] ?? 0),'plan_complete'=>$complete];
  $json=json_encode(['plan'=>$marker],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
  if (coreui_task_journal_plan_marker($json)===null) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare("UPDATE stu_console_task_actions SET proof_kind='plan_commit',proof_json=?,updated_at=NOW(3) "
    . "WHERE run_id=? AND user_id=? AND session_id=? AND step_no=? AND input_sha256=? AND state='claimed' "
    . "AND proof_kind IN ('plan_fence','plan_commit')");
  $q->execute([$json,(string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],
    (string)$fence['sha256']]);
  if ($q->rowCount()!==1) throw new RuntimeException('task_step_closed');
}

/** #374 (0.9.28): the plan store's receipt on a plan claim, or null when it is not a valid one. */
function coreui_task_journal_plan_marker(?string $proofJson): ?array {
  $meta=json_decode((string)$proofJson,true);
  $plan=is_array($meta) ? ($meta['plan'] ?? null) : null;
  if (!is_array($plan)) return null;
  foreach (['plan_first_version','plan_version','plan_saves','plan_bytes'] as $key)
    if (!is_int($plan[$key] ?? null) || $plan[$key]<=0) return null;
  if ($plan['plan_first_version']>$plan['plan_version'] || $plan['plan_bytes']>262144
      || !is_string($plan['plan_id'] ?? null) || preg_match('/^[a-f0-9]{32}$/D',$plan['plan_id'])!==1
      || !is_string($plan['plan_sha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/D',$plan['plan_sha256'])!==1
      || !is_bool($plan['plan_complete'] ?? null)) return null;
  return ['plan_first_version'=>$plan['plan_first_version'],'plan_version'=>$plan['plan_version'],
    'plan_saves'=>$plan['plan_saves'],'plan_id'=>$plan['plan_id'],'plan_sha256'=>$plan['plan_sha256'],
    'plan_bytes'=>$plan['plan_bytes'],'plan_complete'=>$plan['plan_complete']];
}

/**
 * #374 (0.9.28): for the worker's own receipt, the versions this plan step saved, from the plan store's marker
 * (not from the worker's memory). Null for a plan step that saved nothing.
 */
function coreui_task_journal_plan_receipt(PDO $pdo, int $uid, string $session, string $run, int $step): ?array {
  if (!coreui_task_journal_valid_ref($uid,$session,$run) || $step<=0) return null;
  try {
    $q=$pdo->prepare('SELECT proof_json FROM stu_console_task_actions WHERE run_id=? AND user_id=? AND session_id=? '
      . "AND step_no=? AND tool_name=? AND state='claimed' AND proof_kind='plan_commit' LIMIT 1");
    $q->execute([$run,$uid,$session,$step,COREUI_TASK_JOURNAL_PLAN_TOOL]);
    $json=$q->fetchColumn();
    return is_string($json) ? coreui_task_journal_plan_marker($json) : null;
  } catch (Throwable $e) {
    error_log('[CoreAI] task plan receipt: '.get_class($e));
    return null;
  }
}

/**
 * #374 (0.9.30): the open command claim of this request for exactly this command, or null. Only the prun step that
 * claimed it gets it (same account, chat and SHA-256 of tool and input), so no other run goes under it.
 */
function coreui_task_journal_run_fence(int $uid, string $session, array $tool): ?array {
  $fence=$GLOBALS['COREUI_TASK_RUN_FENCE'] ?? null;
  if (!is_array($fence) || ($fence['uid'] ?? null)!==$uid || ($fence['session'] ?? null)!==$session
      || ($tool['tool'] ?? null)!==COREUI_TASK_JOURNAL_RUN_TOOL || !is_string($fence['run'] ?? null)
      || !is_int($fence['step'] ?? null) || $fence['step']<=0 || !is_string($fence['sha256'] ?? null)
      || !hash_equals($fence['sha256'],coreui_task_journal_tool_sha($tool))) return null;
  return $fence;
}

/**
 * #374 (0.9.30): inside the run store's queue transaction, before the run is queued. Locks the open command claim;
 * a claim that is no longer open (settled after a lost worker, finished) or already has its run refuses the queue,
 * so one claim never starts a second run. A settlement that holds the lock first makes this wait.
 */
function coreui_task_journal_run_lock(PDO $pdo, array $fence): void {
  if (!$pdo->inTransaction() || !coreui_task_journal_valid_ref((int)($fence['uid'] ?? 0),
      (string)($fence['session'] ?? ''),(string)($fence['run'] ?? ''))) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare('SELECT id FROM stu_console_task_actions WHERE run_id=? AND user_id=? AND session_id=? '
    . "AND step_no=? AND tool_name=? AND input_sha256=? AND state='claimed' AND proof_kind='run_fence' FOR UPDATE");
  $q->execute([(string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],
    COREUI_TASK_JOURNAL_RUN_TOOL,(string)$fence['sha256']]);
  if ($q->fetchColumn()===false) throw new RuntimeException('task_step_closed');
}

/**
 * #374 (0.9.30): the run store's own receipt, written in the same transaction as the queued run: the project and the
 * run's id. The claim stays 'claimed' (the worker's receipt follows with coreui_task_journal_finish); a claim with
 * this marker but no receipt names the run whose record settles it.
 */
function coreui_task_journal_run_commit(PDO $pdo, array $fence, string $projectId, int $projectRunId): void {
  $json=json_encode(['run'=>['project_id'=>$projectId,'project_run_id'=>$projectRunId]],
    JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
  if (coreui_task_journal_run_marker($json)===null) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare("UPDATE stu_console_task_actions SET proof_kind='run_commit',proof_json=?,updated_at=NOW(3) "
    . "WHERE run_id=? AND user_id=? AND session_id=? AND step_no=? AND input_sha256=? AND state='claimed' "
    . "AND proof_kind='run_fence'");
  $q->execute([$json,(string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],
    (string)$fence['sha256']]);
  if ($q->rowCount()!==1) throw new RuntimeException('task_step_closed');
}

/** #374 (0.9.30): the run store's receipt on a command claim, or null when it is not a valid one. */
function coreui_task_journal_run_marker(?string $proofJson): ?array {
  $meta=json_decode((string)$proofJson,true);
  $run=is_array($meta) ? ($meta['run'] ?? null) : null;
  if (!is_array($run) || !is_string($run['project_id'] ?? null) || preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$run['project_id'])!==1
      || !is_int($run['project_run_id'] ?? null) || $run['project_run_id']<=0) return null;
  return ['project_id'=>$run['project_id'],'project_run_id'=>$run['project_run_id']];
}

/**
 * #374 (0.9.30): what the sandbox's own record says about the run of a command claim: null while it is queued or
 * running (the claim stays open), else the receipt it settles to. A run whose record is gone has an unknown outcome.
 * 0.9.40: the run store's own rule ends a run whose sandbox worker is gone first (coreui_pruns_reap: worker_lost once it
 * runs longer than any live run may, no_worker once it waited too long), as a process's record is since 0.9.33, so a
 * lost sandbox worker's command never keeps its claim open for ever. The store's own error code goes on the receipt.
 */
function coreui_task_journal_run_outcome(PDO $pdo, int $uid, array $marker): ?array {
  if (!function_exists('coreui_pruns_reap')) require_once __DIR__ . '/project_runs_store.php';
  coreui_pruns_reap($pdo, $uid, $marker['project_id']);
  $q=$pdo->prepare('SELECT status,exit_code,error FROM stu_console_project_runs WHERE id=? AND user_id=? AND project_id=?');
  $q->execute([$marker['project_run_id'],$uid,$marker['project_id']]);
  $row=$q->fetch(PDO::FETCH_ASSOC);
  $base=['kind'=>'process','reconciled'=>'run_record','project_run_id'=>$marker['project_run_id']];
  if (!is_array($row)) return ['state'=>'uncertain','proof'=>['reconciled'=>'run_record_missing']+$base+['verified'=>false]];
  $status=(string)$row['status'];
  if ($status==='queued' || $status==='running') return null;
  $exit=$status==='done' && $row['exit_code']!==null && is_numeric($row['exit_code']) ? (int)$row['exit_code'] : null;
  $proof=$base+['run_status'=>preg_match('/^[a-z_]{1,24}$/D',$status)===1 ? $status : 'error'];
  if ($exit!==null) $proof['exit_code']=$exit;
  // Only the store's own codes (worker_lost, worker_restart, no_worker, timeout, ...), never the text of an error.
  if (is_string($row['error']) && preg_match('/^[a-z_]{1,40}$/D',$row['error'])===1) $proof['run_error']=$row['error'];
  $proof['verified']=$exit===0;
  return ['state'=>$exit===0 ? 'verified' : 'error','proof'=>$proof];
}

/**
 * #374 (0.9.33): what a process step does in the process store: 'start', 'input' or 'stop'; '' for any other tool.
 */
function coreui_task_journal_proc_action(string $tool): string {
  return match ($tool) { 'pproc_start','pserver_start' => 'start', 'pproc_input' => 'input', 'pproc_stop' => 'stop', default => '' };
}

/**
 * #374 (0.9.33): the open process claim of this request for exactly this step, or null. Only the process step that
 * claimed it gets it (same account, chat, tool and SHA-256 of tool and input), so no other process goes under it.
 */
function coreui_task_journal_proc_fence(int $uid, string $session, array $tool): ?array {
  $fence=$GLOBALS['COREUI_TASK_PROC_FENCE'] ?? null;
  if (!is_array($fence) || ($fence['uid'] ?? null)!==$uid || ($fence['session'] ?? null)!==$session
      || ($fence['tool'] ?? null)!==($tool['tool'] ?? null)
      || !in_array($fence['tool'],COREUI_TASK_JOURNAL_PROC_TOOLS,true) || !is_string($fence['run'] ?? null)
      || !is_int($fence['step'] ?? null) || $fence['step']<=0 || !is_string($fence['sha256'] ?? null)
      || !hash_equals($fence['sha256'],coreui_task_journal_tool_sha($tool))) return null;
  return $fence;
}

/**
 * #374 (0.9.33): inside the process store's transaction, before the process, the input line or the stop is written.
 * Locks the open process claim; a claim that is no longer open (settled after a lost worker, finished) or already has
 * its process refuses the write, so one claim never starts, sends or stops twice. A settlement that holds the lock
 * first makes this wait.
 */
function coreui_task_journal_proc_lock(PDO $pdo, array $fence): void {
  if (!$pdo->inTransaction() || !coreui_task_journal_valid_ref((int)($fence['uid'] ?? 0),
      (string)($fence['session'] ?? ''),(string)($fence['run'] ?? ''))
      || !in_array($fence['tool'] ?? null,COREUI_TASK_JOURNAL_PROC_TOOLS,true)) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare('SELECT id FROM stu_console_task_actions WHERE run_id=? AND user_id=? AND session_id=? '
    . "AND step_no=? AND tool_name=? AND input_sha256=? AND state='claimed' AND proof_kind='proc_fence' FOR UPDATE");
  $q->execute([(string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],
    (string)$fence['tool'],(string)$fence['sha256']]);
  if ($q->fetchColumn()===false) throw new RuntimeException('task_step_closed');
}

/**
 * #374 (0.9.33): the process store's own receipt, written in the same transaction as its effect: the project, the
 * process and what was done to it (with the id of the input line). The claim stays 'claimed' (the worker's receipt
 * follows with coreui_task_journal_finish); a claim with this marker but no receipt names the record that settles it.
 */
function coreui_task_journal_proc_commit(PDO $pdo, array $fence, string $projectId, int $procId, string $action,
    ?int $inputId = null): void {
  if ($action==='' || coreui_task_journal_proc_action((string)($fence['tool'] ?? ''))!==$action)
    throw new RuntimeException('task_step_closed');
  $marker=['project_id'=>$projectId,'proc_id'=>$procId,'action'=>$action];
  if ($inputId!==null) $marker['input_id']=$inputId;
  $json=json_encode(['proc'=>$marker],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
  if (coreui_task_journal_proc_marker($json)===null) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare("UPDATE stu_console_task_actions SET proof_kind='proc_commit',proof_json=?,updated_at=NOW(3) "
    . "WHERE run_id=? AND user_id=? AND session_id=? AND step_no=? AND tool_name=? AND input_sha256=? "
    . "AND state='claimed' AND proof_kind='proc_fence'");
  $q->execute([$json,(string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],
    (string)$fence['tool'],(string)$fence['sha256']]);
  if ($q->rowCount()!==1) throw new RuntimeException('task_step_closed');
}

/** #374 (0.9.33): the process store's receipt on a process claim, or null when it is not a valid one. */
function coreui_task_journal_proc_marker(?string $proofJson): ?array {
  $meta=json_decode((string)$proofJson,true);
  $proc=is_array($meta) ? ($meta['proc'] ?? null) : null;
  if (!is_array($proc) || !is_string($proc['project_id'] ?? null) || preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$proc['project_id'])!==1
      || !is_int($proc['proc_id'] ?? null) || $proc['proc_id']<=0
      || !in_array($proc['action'] ?? null,['start','input','stop'],true)) return null;
  $input=$proc['input_id'] ?? null;
  if ($proc['action']==='input' ? (!is_int($input) || $input<=0) : $input!==null) return null;
  $marker=['project_id'=>$proc['project_id'],'proc_id'=>$proc['proc_id'],'action'=>$proc['action']];
  if ($proc['action']==='input') $marker['input_id']=$input;
  return $marker;
}

/**
 * #374 (0.9.33): what the process's own record says about a process claim: null while it still decides (a process
 * waiting for the sandbox, an input line not yet taken by a running program, a stop the program has not followed yet),
 * else the receipt it settles to. The process store's own rule ends a process whose sandbox worker is gone first
 * (coreui_pprocs_reap), so its record never waits for ever. A record that is gone has an unknown outcome.
 *   start: a running program is confirmed; a running development server is an error receipt that names it, because
 *          its HTTP check is not confirmed (it is not started again; the resumed Core fetches it); a process that
 *          ended is an error receipt with its state and exit code.
 *   input: a line the sandbox worker took is confirmed; one the program can no longer take is an error receipt.
 *   stop:  a process that is no longer running is confirmed.
 */
function coreui_task_journal_proc_outcome(PDO $pdo, int $uid, array $marker, string $tool): ?array {
  if (!function_exists('coreui_pprocs_reap')) require_once __DIR__ . '/project_procs_store.php';
  coreui_pprocs_reap($pdo, $uid, $marker['project_id']);
  $q=$pdo->prepare('SELECT status,port,exit_code,error FROM stu_console_project_procs WHERE id=? AND user_id=? AND project_id=?');
  $q->execute([$marker['proc_id'],$uid,$marker['project_id']]);
  $row=$q->fetch(PDO::FETCH_ASSOC);
  $base=['kind'=>coreui_task_journal_proof_type($tool),'reconciled'=>'proc_record','action'=>$marker['action'],
    'proc_id'=>$marker['proc_id']];
  $missing=['state'=>'uncertain','proof'=>['reconciled'=>'proc_record_missing']+$base+['verified'=>false]];
  if (!is_array($row)) return $missing;
  $status=(string)$row['status'];
  $active=$status==='queued' || $status==='running';
  $proof=$base+['run_status'=>preg_match('/^[a-z_]{1,24}$/D',$status)===1 ? $status : 'error'];
  if ($row['port']!==null && is_numeric($row['port'])) $proof['port']=(int)$row['port'];
  if ($row['exit_code']!==null && is_numeric($row['exit_code'])) $proof['exit_code']=(int)$row['exit_code'];
  // Only the store's own codes (worker_lost, no_worker, idle, ...), never the text of an error.
  if (is_string($row['error']) && preg_match('/^[a-z_]{1,40}$/D',$row['error'])===1) $proof['proc_error']=$row['error'];
  if ($marker['action']==='stop') return $active ? null : ['state'=>'verified','proof'=>$proof+['verified'=>true]];
  if ($marker['action']==='input') {
    $q=$pdo->prepare('SELECT sent_at FROM stu_console_project_proc_input WHERE id=? AND proc_id=?');
    $q->execute([$marker['input_id'],$marker['proc_id']]);
    $line=$q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($line)) return $missing;
    $proof['input_id']=$marker['input_id'];
    if ($line['sent_at']!==null) return ['state'=>'verified','proof'=>$proof+['delivered'=>true,'verified'=>true]];
    return $active ? null : ['state'=>'error','proof'=>$proof+['delivered'=>false,'verified'=>false]];
  }
  if ($status==='queued') return null;
  if ($status==='running' && $tool!=='pserver_start') return ['state'=>'verified','proof'=>$proof+['verified'=>true]];
  if ($status==='running') return ['state'=>'error','proof'=>$proof+['http_verified'=>false,'verified'=>false]];
  return ['state'=>'error','proof'=>$proof+['verified'=>false]];
}

/** #374 (0.9.34): what the version store may record for a version tool: pvcs_branch creates or switches. */
function coreui_task_journal_vcs_actions(string $tool): array {
  return match ($tool) { 'pvcs_commit' => ['commit'], 'pvcs_branch' => ['branch','switch'], 'pvcs_merge' => ['merge'], default => [] };
}

/**
 * #374 (0.9.34): the open version claim of this request for exactly this step, or null. Only the version step that
 * claimed it gets it (same account, chat, tool and SHA-256 of tool and input), so no other change goes under it.
 */
function coreui_task_journal_vcs_fence(int $uid, string $session, array $tool): ?array {
  $fence=$GLOBALS['COREUI_TASK_VCS_FENCE'] ?? null;
  if (!is_array($fence) || ($fence['uid'] ?? null)!==$uid || ($fence['session'] ?? null)!==$session
      || ($fence['tool'] ?? null)!==($tool['tool'] ?? null)
      || !in_array($fence['tool'],COREUI_TASK_JOURNAL_VCS_TOOLS,true) || !is_string($fence['run'] ?? null)
      || !is_int($fence['step'] ?? null) || $fence['step']<=0 || !is_string($fence['sha256'] ?? null)
      || !hash_equals($fence['sha256'],coreui_task_journal_tool_sha($tool))) return null;
  return $fence;
}

/**
 * #374 (0.9.34): first inside the version store's transaction, before anything changes. Locks the open version
 * claim; a claim that is no longer open (settled after a lost worker, finished) or already has its change refuses
 * it, so one claim never saves, creates, switches or merges twice. A settlement that holds the lock first makes this
 * wait.
 */
function coreui_task_journal_vcs_lock(PDO $pdo, array $fence): void {
  if (!$pdo->inTransaction() || !coreui_task_journal_valid_ref((int)($fence['uid'] ?? 0),
      (string)($fence['session'] ?? ''),(string)($fence['run'] ?? ''))
      || !in_array($fence['tool'] ?? null,COREUI_TASK_JOURNAL_VCS_TOOLS,true)) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare('SELECT id FROM stu_console_task_actions WHERE run_id=? AND user_id=? AND session_id=? '
    . "AND step_no=? AND tool_name=? AND input_sha256=? AND state='claimed' AND proof_kind='vcs_fence' FOR UPDATE");
  $q->execute([(string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],
    (string)$fence['tool'],(string)$fence['sha256']]);
  if ($q->fetchColumn()===false) throw new RuntimeException('task_step_closed');
}

/**
 * #374 (0.9.34): the version store's own receipt, written in the same transaction as its change: the project, what
 * was done, the working state and, for a saved or merged version, its id. Only ids, never a name or a message. The
 * claim stays 'claimed' (the worker's receipt follows with coreui_task_journal_finish).
 */
function coreui_task_journal_vcs_commit(PDO $pdo, array $fence, string $projectId, string $action, int $branchId,
    ?int $commitId = null): void {
  if (!in_array($action,coreui_task_journal_vcs_actions((string)($fence['tool'] ?? '')),true))
    throw new RuntimeException('task_step_closed');
  $marker=['project_id'=>$projectId,'action'=>$action,'branch_id'=>$branchId];
  if ($commitId!==null) $marker['commit_id']=$commitId;
  $json=json_encode(['vcs'=>$marker],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
  if (coreui_task_journal_vcs_marker($json)===null) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare("UPDATE stu_console_task_actions SET proof_kind='vcs_commit',proof_json=?,updated_at=NOW(3) "
    . "WHERE run_id=? AND user_id=? AND session_id=? AND step_no=? AND tool_name=? AND input_sha256=? "
    . "AND state='claimed' AND proof_kind='vcs_fence'");
  $q->execute([$json,(string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],
    (string)$fence['tool'],(string)$fence['sha256']]);
  if ($q->rowCount()!==1) throw new RuntimeException('task_step_closed');
}

/** #374 (0.9.34): the version store's receipt on a version claim, or null when it is not a valid one. */
function coreui_task_journal_vcs_marker(?string $proofJson): ?array {
  $meta=json_decode((string)$proofJson,true);
  $vcs=is_array($meta) ? ($meta['vcs'] ?? null) : null;
  if (!is_array($vcs) || !is_string($vcs['project_id'] ?? null) || preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$vcs['project_id'])!==1
      || !in_array($vcs['action'] ?? null,['commit','branch','switch','merge'],true)
      || !is_int($vcs['branch_id'] ?? null) || $vcs['branch_id']<=0) return null;
  $commit=$vcs['commit_id'] ?? null;
  if (in_array($vcs['action'],['commit','merge'],true) ? (!is_int($commit) || $commit<=0) : $commit!==null) return null;
  $marker=['project_id'=>$vcs['project_id'],'action'=>$vcs['action'],'branch_id'=>$vcs['branch_id']];
  if ($commit!==null) $marker['commit_id']=$commit;
  return $marker;
}

/**
 * #374 (0.9.35): the open goals claim of this request for exactly this step, or null. Only the goals step that
 * claimed it gets it (same account, chat and SHA-256 of tool and input), so no other manifest goes under it.
 */
function coreui_task_journal_goals_fence(int $uid, string $session, array $tool): ?array {
  $fence=$GLOBALS['COREUI_TASK_GOALS_FENCE'] ?? null;
  if (!is_array($fence) || ($fence['uid'] ?? null)!==$uid || ($fence['session'] ?? null)!==$session
      || ($tool['tool'] ?? null)!==COREUI_TASK_JOURNAL_GOALS_TOOL || !is_string($fence['run'] ?? null)
      || !is_int($fence['step'] ?? null) || $fence['step']<=0 || !is_string($fence['sha256'] ?? null)
      || !hash_equals($fence['sha256'],coreui_task_journal_tool_sha($tool))) return null;
  return $fence;
}

/**
 * #374 (0.9.35): first inside the goals store's transaction, before the manifest is saved. Locks the open goals
 * claim; a claim that is no longer open (settled after a lost worker, finished) or already has its manifest refuses
 * it. A settlement that holds the lock first makes this wait.
 */
function coreui_task_journal_goals_lock(PDO $pdo, array $fence): void {
  if (!$pdo->inTransaction() || !coreui_task_journal_valid_ref((int)($fence['uid'] ?? 0),
      (string)($fence['session'] ?? ''),(string)($fence['run'] ?? ''))) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare('SELECT id FROM stu_console_task_actions WHERE run_id=? AND user_id=? AND session_id=? '
    . "AND step_no=? AND tool_name=? AND input_sha256=? AND state='claimed' AND proof_kind='goals_fence' FOR UPDATE");
  $q->execute([(string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],
    COREUI_TASK_JOURNAL_GOALS_TOOL,(string)$fence['sha256']]);
  if ($q->fetchColumn()===false) throw new RuntimeException('task_step_closed');
}

/**
 * #374 (0.9.35): the goals store's own receipt, written in the same transaction as the manifest: its SHA-256, the
 * number of goals and whether this step saved it (false: the same manifest was already the run's). Never a goal's
 * text. The claim stays 'claimed' (the worker's receipt follows with coreui_task_journal_finish).
 */
function coreui_task_journal_goals_commit(PDO $pdo, array $fence, string $manifestSha, int $goalCount, bool $saved): void {
  $json=json_encode(['goals'=>['manifest_sha256'=>$manifestSha,'goal_count'=>$goalCount,'saved'=>$saved]],
    JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
  if (coreui_task_journal_goals_marker($json)===null) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare("UPDATE stu_console_task_actions SET proof_kind='goals_commit',proof_json=?,updated_at=NOW(3) "
    . "WHERE run_id=? AND user_id=? AND session_id=? AND step_no=? AND tool_name=? AND input_sha256=? "
    . "AND state='claimed' AND proof_kind='goals_fence'");
  $q->execute([$json,(string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],
    COREUI_TASK_JOURNAL_GOALS_TOOL,(string)$fence['sha256']]);
  if ($q->rowCount()!==1) throw new RuntimeException('task_step_closed');
}

/** #374 (0.9.35): the goals store's receipt on a goals claim, or null when it is not a valid one. */
function coreui_task_journal_goals_marker(?string $proofJson): ?array {
  $meta=json_decode((string)$proofJson,true);
  $goals=is_array($meta) ? ($meta['goals'] ?? null) : null;
  if (!is_array($goals) || !is_string($goals['manifest_sha256'] ?? null)
      || preg_match('/^[a-f0-9]{64}$/D',$goals['manifest_sha256'])!==1
      || !is_int($goals['goal_count'] ?? null) || $goals['goal_count']<1 || $goals['goal_count']>100000
      || !is_bool($goals['saved'] ?? null)) return null;
  return ['manifest_sha256'=>$goals['manifest_sha256'],'goal_count'=>$goals['goal_count'],'saved'=>$goals['saved']];
}

/**
 * #374 (0.9.36): the open python claim of this request for exactly this step, or null. Only the python step that
 * claimed it gets it (same account, chat and SHA-256 of tool and input), so no other job goes under it.
 */
function coreui_task_journal_py_fence(int $uid, string $session, array $tool): ?array {
  $fence=$GLOBALS['COREUI_TASK_PY_FENCE'] ?? null;
  if (!is_array($fence) || ($fence['uid'] ?? null)!==$uid || ($fence['session'] ?? null)!==$session
      || ($tool['tool'] ?? null)!==COREUI_TASK_JOURNAL_PY_TOOL || !is_string($fence['run'] ?? null)
      || !is_int($fence['step'] ?? null) || $fence['step']<=0 || !is_string($fence['sha256'] ?? null)
      || !hash_equals($fence['sha256'],coreui_task_journal_tool_sha($tool))) return null;
  return $fence;
}

/**
 * #374 (0.9.36): first inside the job queue's transaction, before the job is queued. Locks the open python claim; a
 * claim that is no longer open (settled after a lost worker, finished) or already has its job refuses the queue, so
 * one claim never queues a second job. A settlement that holds the lock first makes this wait.
 */
function coreui_task_journal_py_lock(PDO $pdo, array $fence): void {
  if (!$pdo->inTransaction() || !coreui_task_journal_valid_ref((int)($fence['uid'] ?? 0),
      (string)($fence['session'] ?? ''),(string)($fence['run'] ?? ''))) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare('SELECT id FROM stu_console_task_actions WHERE run_id=? AND user_id=? AND session_id=? '
    . "AND step_no=? AND tool_name=? AND input_sha256=? AND state='claimed' AND proof_kind='py_fence' FOR UPDATE");
  $q->execute([(string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],
    COREUI_TASK_JOURNAL_PY_TOOL,(string)$fence['sha256']]);
  if ($q->fetchColumn()===false) throw new RuntimeException('task_step_closed');
}

/**
 * #374 (0.9.36): the job queue's own receipt, written in the same transaction as the queued job: the job's id, never
 * its code or output. The claim stays 'claimed' (the worker's receipt follows with coreui_task_journal_finish).
 */
function coreui_task_journal_py_commit(PDO $pdo, array $fence, int $jobId): void {
  $json=json_encode(['python'=>['job_id'=>$jobId]],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
  if (coreui_task_journal_py_marker($json)===null) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare("UPDATE stu_console_task_actions SET proof_kind='py_commit',proof_json=?,updated_at=NOW(3) "
    . "WHERE run_id=? AND user_id=? AND session_id=? AND step_no=? AND tool_name=? AND input_sha256=? "
    . "AND state='claimed' AND proof_kind='py_fence'");
  $q->execute([$json,(string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],
    COREUI_TASK_JOURNAL_PY_TOOL,(string)$fence['sha256']]);
  if ($q->rowCount()!==1) throw new RuntimeException('task_step_closed');
}

/** #374 (0.9.36): the job queue's receipt on a python claim, or null when it is not a valid one. */
function coreui_task_journal_py_marker(?string $proofJson): ?array {
  $meta=json_decode((string)$proofJson,true);
  $py=is_array($meta) ? ($meta['python'] ?? null) : null;
  if (!is_array($py) || !is_int($py['job_id'] ?? null) || $py['job_id']<=0) return null;
  return ['job_id'=>$py['job_id']];
}

/**
 * #374 (0.9.36): what the job's own record says about a lost worker's python step, inside the settlement's
 * transaction: null while its job may still run for someone (the claim stays open), else the receipt it settles to.
 * A job still queued is withdrawn, so it never runs for a request that is gone; a job running past the limit ends
 * without a result, as a live request that stopped waiting would end it. A job whose record is gone has an unknown
 * outcome. The job is never queued again here.
 */
function coreui_task_journal_py_outcome(PDO $pdo, int $uid, string $session, array $marker): ?array {
  $base=['kind'=>'tool','reconciled'=>'py_record','py_job_id'=>$marker['job_id']];
  $end=$pdo->prepare("UPDATE stu_ember_py_jobs SET status='error',error='worker_lost',finished_at=NOW() "
    . "WHERE id=? AND recipient_uid=? AND session_id=? AND channel='console' AND (status='queued' "
    . 'OR (status=\'running\' AND created_at < DATE_SUB(NOW(), INTERVAL ? SECOND)))');
  $q=$pdo->prepare('SELECT status,exit_code,error FROM stu_ember_py_jobs '
    . "WHERE id=? AND recipient_uid=? AND session_id=? AND channel='console' FOR UPDATE");
  $q->execute([$marker['job_id'],$uid,$session]);
  $row=$q->fetch(PDO::FETCH_ASSOC);
  if (!is_array($row)) return ['state'=>'uncertain','proof'=>['reconciled'=>'py_record_missing']+$base+['verified'=>false]];
  $status=(string)$row['status'];
  if ($status==='queued' || $status==='running') {
    $end->execute([$marker['job_id'],$uid,$session,COREUI_TASK_JOURNAL_PY_SETTLE_SECONDS]);
    if ($end->rowCount()!==1) return null;
    // Withdrawn before the Python worker took it: the code never ran.
    if ($status==='queued') return ['state'=>'error','proof'=>['kind'=>'tool','reconciled'=>'py_not_started',
      'py_job_id'=>$marker['job_id'],'verified'=>false]];
    return ['state'=>'error','proof'=>$base+['py_status'=>'error','py_error'=>'worker_lost','verified'=>false]];
  }
  $exit=$row['exit_code']!==null && is_numeric($row['exit_code']) ? (int)$row['exit_code'] : null;
  $error=trim((string)($row['error'] ?? ''));
  $proof=$base+['py_status'=>$status==='done' ? 'done' : 'error'];
  if ($exit!==null) $proof['exit_code']=$exit;
  if ($error!=='' && preg_match('/^[a-z_]{1,40}$/D',$error)===1) $proof['py_error']=$error;
  $proof['verified']=$status==='done' && $exit===0 && $error==='';
  return ['state'=>$proof['verified'] ? 'verified' : 'error','proof'=>$proof];
}

/**
 * #374 (0.9.36): the end of a confirmed Python job's output for the resumed Core, read from the job's own record at
 * the resume (the journal keeps no output). Brackets and control characters are replaced, so the output can never
 * open or close a marker of the context.
 */
function coreui_task_journal_py_output(PDO $pdo, int $uid, string $session, int $jobId): string {
  try {
    $q=$pdo->prepare("SELECT stdout FROM stu_ember_py_jobs WHERE id=? AND recipient_uid=? AND session_id=? "
      . "AND channel='console' AND status='done'");
    $q->execute([$jobId,$uid,$session]);
    $out=(string)($q->fetchColumn() ?: '');
  } catch (Throwable $e) {
    return '';
  }
  if (!mb_check_encoding($out,'UTF-8')) $out=mb_convert_encoding($out,'UTF-8','UTF-8');
  $out=trim((string)preg_replace('/\s+/u',' ',strtr((string)preg_replace('/[\x00-\x1F\x7F]/u',' ',$out),
    ['['=>'(',']'=>')'])));
  if (mb_strlen($out,'UTF-8')>400) $out='...'.mb_substr($out,-400,null,'UTF-8');
  return $out;
}

/**
 * #374 (0.9.37): the open image claim of this request for exactly this step, or null. Only the image step that
 * claimed it gets it (same account, chat and SHA-256 of tool and input), with the number of images the step makes
 * (1, 2 or 4), so no other image is kept under it.
 */
function coreui_task_journal_image_fence(int $uid, string $session, array $tool, int $requested): ?array {
  $fence=$GLOBALS['COREUI_TASK_IMAGE_FENCE'] ?? null;
  if (!is_array($fence) || ($fence['uid'] ?? null)!==$uid || ($fence['session'] ?? null)!==$session
      || ($tool['tool'] ?? null)!==COREUI_TASK_JOURNAL_IMAGE_TOOL || !in_array($requested,[1,2,4],true)
      || !is_string($fence['run'] ?? null) || !is_int($fence['step'] ?? null) || $fence['step']<=0
      || !is_string($fence['sha256'] ?? null) || !hash_equals($fence['sha256'],coreui_task_journal_tool_sha($tool))) return null;
  return $fence+['requested'=>$requested];
}

/**
 * #374 (0.9.37): the image claim of $fence, locked inside the image store's transaction, with the images it already
 * kept. A claim that is no longer open (settled after a lost worker, finished), whose marker is not valid or does not
 * fit the step, or that already kept every image of its step refuses the image. A settlement that holds the lock
 * first makes this wait.
 */
function coreui_task_journal_image_claim(PDO $pdo, array $fence): array {
  if (!$pdo->inTransaction() || !coreui_task_journal_valid_ref((int)($fence['uid'] ?? 0),
      (string)($fence['session'] ?? ''),(string)($fence['run'] ?? ''))
      || !in_array($fence['requested'] ?? null,[1,2,4],true)) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare('SELECT proof_kind,proof_json FROM stu_console_task_actions WHERE run_id=? AND user_id=? AND session_id=? '
    . "AND step_no=? AND tool_name=? AND input_sha256=? AND state='claimed' AND proof_kind IN ('image_fence','image_commit') "
    . 'FOR UPDATE');
  $q->execute([(string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],
    COREUI_TASK_JOURNAL_IMAGE_TOOL,(string)$fence['sha256']]);
  $row=$q->fetch(PDO::FETCH_ASSOC);
  if (!is_array($row)) throw new RuntimeException('task_step_closed');
  $made=[];
  if ($row['proof_kind']==='image_commit') {
    $marker=coreui_task_journal_image_marker($row['proof_json']);
    if ($marker===null || $marker['requested']!==$fence['requested']) throw new RuntimeException('task_step_closed');
    $made=$marker['made'];
  }
  if (count($made)>=$fence['requested']) throw new RuntimeException('task_step_closed');
  return ['kind'=>(string)$row['proof_kind'],'made'=>$made];
}

/** #374 (0.9.37): first inside the image store's transaction, before the image is written. */
function coreui_task_journal_image_lock(PDO $pdo, array $fence): void {
  coreui_task_journal_image_claim($pdo,$fence);
}

/**
 * #374 (0.9.37): the image store's own receipt, written in the same transaction as the image's media entry: the
 * images this step kept so far (server UUID and SHA-256 of the file) and how many it makes; never a prompt or a path.
 * The claim stays 'claimed' (the worker's receipt follows with coreui_task_journal_finish).
 */
function coreui_task_journal_image_commit(PDO $pdo, array $fence, string $uuid, string $sha256): void {
  if (preg_match('/^[a-f0-9]{32}$/D',$uuid)!==1 || preg_match('/^[a-f0-9]{64}$/D',$sha256)!==1)
    throw new RuntimeException('task_step_closed');
  $open=coreui_task_journal_image_claim($pdo,$fence);
  if (in_array($uuid,array_column($open['made'],'uuid'),true)) throw new RuntimeException('task_step_closed');
  $made=array_merge($open['made'],[['uuid'=>$uuid,'sha256'=>$sha256]]);
  $json=json_encode(['image'=>['requested'=>$fence['requested'],'made'=>$made]],
    JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
  if (coreui_task_journal_image_marker($json)===null) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare("UPDATE stu_console_task_actions SET proof_kind='image_commit',proof_json=?,updated_at=NOW(3) "
    . "WHERE run_id=? AND user_id=? AND session_id=? AND step_no=? AND tool_name=? AND input_sha256=? "
    . "AND state='claimed' AND proof_kind=?");
  $q->execute([$json,(string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],
    COREUI_TASK_JOURNAL_IMAGE_TOOL,(string)$fence['sha256'],$open['kind']]);
  if ($q->rowCount()!==1) throw new RuntimeException('task_step_closed');
}

/** #374 (0.9.37): the image store's receipt on an image claim, or null when it is not a valid one. */
function coreui_task_journal_image_marker(?string $proofJson): ?array {
  $meta=json_decode((string)$proofJson,true);
  $image=is_array($meta) ? ($meta['image'] ?? null) : null;
  if (!is_array($image) || !in_array($image['requested'] ?? null,[1,2,4],true) || !is_array($image['made'] ?? null)
      || !array_is_list($image['made']) || $image['made']===[] || count($image['made'])>$image['requested']) return null;
  $made=[];
  foreach ($image['made'] as $one) {
    if (!is_array($one) || !is_string($one['uuid'] ?? null) || preg_match('/^[a-f0-9]{32}$/D',$one['uuid'])!==1
        || !is_string($one['sha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/D',$one['sha256'])!==1
        || isset($made[$one['uuid']])) return null;
    $made[$one['uuid']]=$one['sha256'];
  }
  $list=[];
  foreach ($made as $uuid=>$sha) $list[]=['uuid'=>(string)$uuid,'sha256'=>$sha];
  return ['requested'=>$image['requested'],'made'=>$list];
}

/**
 * #374 (0.9.37): what the image store's receipt says about a lost worker's image step, inside the settlement's
 * transaction: the images it kept that this account still has (a generated image of its own), in the order they were
 * made, with the proof a finished image step gets. The step is done when every image it makes was kept and is still
 * there; else it failed and keeps the ones that are there. No image is made again here.
 */
function coreui_task_journal_image_outcome(PDO $pdo, int $uid, array $marker): array {
  $uuids=array_column($marker['made'],'uuid');
  $q=$pdo->prepare('SELECT uuid FROM stu_console_media WHERE user_id=? AND kind=? AND rel_path LIKE ? '
    . 'AND uuid IN ('.implode(',',array_fill(0,count($uuids),'?')).')');
  $q->execute(array_merge([$uid,'image','var/console_media/images/%'],$uuids));
  $found=array_flip(array_map('strval',$q->fetchAll(PDO::FETCH_COLUMN) ?: []));
  $kept=[]; $lines=[];
  foreach ($marker['made'] as $one) {
    if (!isset($found[$one['uuid']])) continue;
    $kept[]=$one['uuid'];
    $lines[]=$one['uuid'].':'.$one['sha256'];
  }
  $proof=['kind'=>'artifact','artifact_kind'=>'image','reconciled'=>'image_commit','image_uuids'=>$kept,
    'image_count'=>count($kept),'requested_count'=>$marker['requested'],'made_count'=>count($marker['made'])];
  if ($lines!==[]) $proof['artifact_sha256']=hash('sha256',implode("\n",$lines));
  $proof['verified']=count($kept)===$marker['requested'];
  return $proof;
}

/**
 * #374 (0.9.28): the next free step number of a run, for a native step outside the work loop (a plan or a build
 * of the stream's first reply). 0 when the receipts cannot be read.
 */
function coreui_task_journal_next_step(PDO $pdo, int $uid, string $session, string $run): int {
  if (!coreui_task_journal_valid_ref($uid,$session,$run)) return 0;
  try {
    $q=$pdo->prepare('SELECT COALESCE(MAX(step_no),0)+1 FROM stu_console_task_actions WHERE run_id=? AND user_id=? AND session_id=?');
    $q->execute([$run,$uid,$session]);
    return max(0,(int)$q->fetchColumn());
  } catch (Throwable $e) {
    error_log('[CoreAI] task next step: '.get_class($e));
    return 0;
  }
}

/**
 * #374 (0.9.28, kept in the journal since 0.9.39): what a build delivered, from the project writer's files (pure): its
 * job, the files, how many of the requested ones are missing, one SHA-256 over "name:sha256" lines and whether one is
 * partial. The live build (api/console_native_tools.php) and the settlement of a lost worker's build use the same one.
 */
function coreui_task_journal_build_files_receipt(int $jobId, array $files, array $requested): array {
  $lines=[];
  $names=[];
  $partial=false;
  foreach ($files as $file) {
    $name=is_array($file) ? (string)($file['name'] ?? '') : '';
    $lines[]=$name.':'.(is_array($file) ? (string)($file['sha256'] ?? '') : '');
    $names[strtolower($name)]=true;
    if (!is_array($file) || !empty($file['partial'])) $partial=true;
  }
  $missing=0;
  foreach ($requested as $name) if (!isset($names[strtolower((string)$name)])) $missing++;
  return ['artifact_kind'=>'project_build','job_id'=>max(0,$jobId),'file_count'=>count($files),
    'requested_count'=>count($requested),'missing'=>$missing,
    'artifact_sha256'=>$files!==[] ? hash('sha256',implode("\n",$lines)) : '','partial'=>$partial];
}

/** #374 (0.9.28): a build is verified only with its job's files, every requested one among them, none partial (pure). */
function coreui_task_journal_build_verified(array $receipt): bool {
  return (int)($receipt['job_id'] ?? 0)>0 && (int)($receipt['file_count'] ?? 0)>0
    && ($receipt['missing'] ?? 1)===0 && ($receipt['partial'] ?? true)===false
    && preg_match('/^[a-f0-9]{64}$/D',(string)($receipt['artifact_sha256'] ?? ''))===1;
}

/**
 * #374 (0.9.39): the requested file names of a build as a list, or null when they cannot be recorded on its claim: at
 * least one, at most COREUI_TASK_JOURNAL_BUILD_MAX_FILES, each a flat source file name as the build request allows it.
 */
function coreui_task_journal_build_names($names): ?array {
  if (!is_array($names) || !array_is_list($names) || $names===[]
      || count($names)>COREUI_TASK_JOURNAL_BUILD_MAX_FILES) return null;
  foreach ($names as $name) {
    if (!is_string($name)
        || preg_match('~^[A-Za-z0-9][A-Za-z0-9._-]{0,90}\.(?:html?|css|js|json|txt|md|svg|py)$~iD',$name)!==1) return null;
  }
  return $names;
}

/**
 * #374 (0.9.39): records the file names of the build request on its open claim's fence, right after the claim and
 * before the project writer starts; the job queue writes them on the claim with the writer's job
 * (coreui_task_journal_build_commit), so a lost worker's build is checked against them. False without that claim or
 * with names it cannot record: then nothing may be built.
 */
function coreui_task_journal_build_request(int $uid, string $session, array $tool, array $requested): bool {
  $fence=$GLOBALS['COREUI_TASK_BUILD_FENCE'] ?? null;
  $names=coreui_task_journal_build_names(array_values($requested));
  if (!is_array($fence) || $names===null || ($fence['uid'] ?? null)!==$uid || ($fence['session'] ?? null)!==$session
      || ($tool['tool'] ?? null)!==COREUI_TASK_JOURNAL_BUILD_TOOL || !is_string($fence['sha256'] ?? null)
      || !hash_equals($fence['sha256'],coreui_task_journal_tool_sha($tool))) return false;
  $GLOBALS['COREUI_TASK_BUILD_FENCE']['requested']=$names;
  return true;
}

/**
 * #374 (0.9.39): the open build claim of this request for exactly this build request, with its requested file names,
 * or null. Only the project writer of the build that claimed it gets it (same account, chat and SHA-256 of tool and
 * input), so no other job goes under it. 'kind' tells the job queue it is a build's fence.
 */
function coreui_task_journal_build_fence(int $uid, string $session, array $tool): ?array {
  $fence=$GLOBALS['COREUI_TASK_BUILD_FENCE'] ?? null;
  if (!is_array($fence) || ($fence['uid'] ?? null)!==$uid || ($fence['session'] ?? null)!==$session
      || ($tool['tool'] ?? null)!==COREUI_TASK_JOURNAL_BUILD_TOOL || !is_string($fence['run'] ?? null)
      || !is_int($fence['step'] ?? null) || $fence['step']<=0 || !is_string($fence['sha256'] ?? null)
      || !hash_equals($fence['sha256'],coreui_task_journal_tool_sha($tool))
      || coreui_task_journal_build_names($fence['requested'] ?? null)===null) return null;
  return ['kind'=>'build']+$fence;
}

/**
 * #374 (0.9.39): first inside the job queue's transaction, before the project writer's job is queued. Locks the open
 * build claim; a claim that is no longer open (settled after a lost worker, finished) or already has its job refuses
 * the queue, so one build never queues a second writer job. A settlement that holds the lock first makes this wait.
 */
function coreui_task_journal_build_lock(PDO $pdo, array $fence): void {
  if (!$pdo->inTransaction() || !coreui_task_journal_valid_ref((int)($fence['uid'] ?? 0),
      (string)($fence['session'] ?? ''),(string)($fence['run'] ?? ''))) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare('SELECT id FROM stu_console_task_actions WHERE run_id=? AND user_id=? AND session_id=? '
    . "AND step_no=? AND tool_name=? AND input_sha256=? AND state='claimed' AND proof_kind='build_fence' FOR UPDATE");
  $q->execute([(string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],
    COREUI_TASK_JOURNAL_BUILD_TOOL,(string)$fence['sha256']]);
  if ($q->fetchColumn()===false) throw new RuntimeException('task_step_closed');
}

/**
 * #374 (0.9.39): the job queue's own receipt of a build, written in the same transaction as the writer's job: the job's
 * id and the requested file names, never sources or paths. The claim stays 'claimed' (the worker's receipt follows
 * with coreui_task_journal_finish).
 */
function coreui_task_journal_build_commit(PDO $pdo, array $fence, int $jobId): void {
  $names=coreui_task_journal_build_names($fence['requested'] ?? null);
  if ($names===null) throw new RuntimeException('task_step_closed');
  $json=json_encode(['build'=>['job_id'=>$jobId,'requested'=>$names]],
    JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
  if (coreui_task_journal_build_marker($json)===null) throw new RuntimeException('task_step_closed');
  $q=$pdo->prepare("UPDATE stu_console_task_actions SET proof_kind='build_commit',proof_json=?,updated_at=NOW(3) "
    . "WHERE run_id=? AND user_id=? AND session_id=? AND step_no=? AND tool_name=? AND input_sha256=? "
    . "AND state='claimed' AND proof_kind='build_fence'");
  $q->execute([$json,(string)$fence['run'],(int)$fence['uid'],(string)$fence['session'],(int)$fence['step'],
    COREUI_TASK_JOURNAL_BUILD_TOOL,(string)$fence['sha256']]);
  if ($q->rowCount()!==1) throw new RuntimeException('task_step_closed');
}

/** #374 (0.9.39): the job queue's receipt on a build claim, or null when it is not a valid one. */
function coreui_task_journal_build_marker(?string $proofJson): ?array {
  $meta=json_decode((string)$proofJson,true);
  $build=is_array($meta) ? ($meta['build'] ?? null) : null;
  if (!is_array($build) || !is_int($build['job_id'] ?? null) || $build['job_id']<=0) return null;
  $names=coreui_task_journal_build_names($build['requested'] ?? null);
  return $names===null ? null : ['job_id'=>$build['job_id'],'requested'=>$names];
}

/**
 * #374 (0.9.39): what the project writer's job and its files say about a lost worker's build, inside the settlement's
 * transaction: null while its job may still run for someone (the claim stays open), else the receipt it settles to.
 * A job still queued is withdrawn, so it never writes files for a request that is gone; one running past the limit ends
 * without a result, as a live request that stopped waiting would end it. A finished job's files are checked as the
 * live build checks them (coreui_console_artifact_prepare_job: the job's turn and revision, still current, and every
 * file's size and SHA-256): verified only with every requested file among them and none partial. A job whose record
 * is gone has an unknown outcome. Nothing is built again here.
 */
function coreui_task_journal_build_outcome(PDO $pdo, int $uid, string $session, array $marker): ?array {
  $base=['kind'=>'artifact','artifact_kind'=>'project_build','job_id'=>$marker['job_id'],
    'requested_count'=>count($marker['requested'])];
  $q=$pdo->prepare('SELECT status,trigger_message_id,trigger_revision FROM stu_ember_py_jobs '
    . "WHERE id=? AND recipient_uid=? AND session_id=? AND channel='console' FOR UPDATE");
  $q->execute([$marker['job_id'],$uid,$session]);
  $row=$q->fetch(PDO::FETCH_ASSOC);
  if (!is_array($row)) return ['state'=>'uncertain','proof'=>['reconciled'=>'build_record_missing']+$base
    +['file_count'=>0,'verified'=>false]];
  $status=(string)$row['status'];
  if ($status==='queued' || $status==='running') {
    $end=$pdo->prepare("UPDATE stu_ember_py_jobs SET status='error',error='worker_lost',finished_at=NOW() "
      . "WHERE id=? AND recipient_uid=? AND session_id=? AND channel='console' AND (status='queued' "
      . 'OR (status=\'running\' AND created_at < DATE_SUB(NOW(), INTERVAL ? SECOND)))');
    $end->execute([$marker['job_id'],$uid,$session,COREUI_TASK_JOURNAL_PY_SETTLE_SECONDS]);
    if ($end->rowCount()!==1) return null;
    // Withdrawn before the Python worker took it: the writer never ran.
    if ($status==='queued') return ['state'=>'error','proof'=>['reconciled'=>'build_not_started']+$base
      +['file_count'=>0,'verified'=>false]];
    return ['state'=>'error','proof'=>['reconciled'=>'build_record']+$base+['file_count'=>0,'missing'=>count($marker['requested']),
      'partial'=>false,'build_status'=>'error','build_error'=>'worker_lost','verified'=>false]];
  }
  $files=[];
  $readable=true;
  try {
    if (!function_exists('coreui_console_artifact_prepare_job')) require_once __DIR__ . '/console_artifact_store.php';
    $files=array_values((array)coreui_console_artifact_prepare_job($pdo,$uid,$session,(int)$row['trigger_message_id'],
      (int)$row['trigger_revision'],$marker['job_id'])['files']);
  } catch (PDOException $e) {
    throw $e; // the settlement rolls back and the claim stays open
  } catch (Throwable $e) {
    $readable=false; // a changed turn, a changed or missing file: no files of this build count
  }
  $receipt=coreui_task_journal_build_files_receipt($marker['job_id'],$files,$marker['requested']);
  $verified=$readable && coreui_task_journal_build_verified($receipt);
  $proof=['reconciled'=>'build_record']+$base+['file_count'=>$receipt['file_count'],'missing'=>$receipt['missing'],
    'partial'=>$receipt['partial'],'build_status'=>$status==='done' ? 'done' : 'error'];
  if ($receipt['artifact_sha256']!=='') $proof['artifact_sha256']=$receipt['artifact_sha256'];
  if (!$readable) $proof['build_files']='unavailable';
  $proof['verified']=$verified;
  return ['state'=>$verified ? 'verified' : 'error','proof'=>$proof];
}

/**
 * #374 (0.9.28): the verified builds of a run, in step order, from their receipts: job, file count and one SHA-256
 * over the delivered files. With $inputSha only the builds of exactly that build request. Empty when there are
 * none or the receipts cannot be read. The caller checks the job's files are still kept and unchanged.
 */
function coreui_task_journal_builds(PDO $pdo, int $uid, string $session, string $run, ?string $inputSha = null): array {
  if (!coreui_task_journal_valid_ref($uid,$session,$run)
      || ($inputSha!==null && preg_match('/^[a-f0-9]{64}$/D',$inputSha)!==1)) return [];
  try {
    $s=$pdo->prepare('SELECT step_no,proof_json FROM stu_console_task_actions '
      . "WHERE run_id=? AND user_id=? AND session_id=? AND tool_name=? AND state='verified' AND proof_kind='artifact' "
      . ($inputSha!==null ? 'AND input_sha256=? ' : '') . 'ORDER BY step_no');
    $s->execute($inputSha!==null ? [$run,$uid,$session,COREUI_TASK_JOURNAL_BUILD_TOOL,$inputSha]
      : [$run,$uid,$session,COREUI_TASK_JOURNAL_BUILD_TOOL]);
    $builds=[];
    while (is_array($row=$s->fetch(PDO::FETCH_ASSOC))) {
      $proof=json_decode((string)$row['proof_json'],true);
      if (!is_array($proof) || ($proof['artifact_kind']??null)!=='project_build' || !is_int($proof['job_id']??null)
          || $proof['job_id']<=0 || !is_int($proof['file_count']??null) || $proof['file_count']<=0
          || !is_string($proof['artifact_sha256']??null) || preg_match('/^[a-f0-9]{64}$/D',$proof['artifact_sha256'])!==1) continue;
      $builds[]=['step'=>(int)$row['step_no'],'job_id'=>$proof['job_id'],'file_count'=>$proof['file_count'],
        'artifact_sha256'=>$proof['artifact_sha256']];
    }
    return $builds;
  } catch (Throwable $e) {
    error_log('[CoreAI] task builds: '.get_class($e));
    return [];
  }
}

/**
 * #374 (0.9.22): settles the open file steps of an interrupted run from the project store's own receipt.
 * A claim with the store's marker committed its file: it becomes a verified receipt of that revision and a
 * new checkpoint. A fenced claim without it committed nothing (the write and the marker are one
 * transaction, and a write still in flight holds the lock this waits for): it becomes an error receipt
 * that changed nothing, and that write can never commit later. The checkpoint version only moves with
 * newly verified work, so one checkpoint is still taken over once (no endless paid retries). Unfenced
 * claims (processes, versions, writes from before 0.9.22) stay open and keep blocking any resume.
 * #374 (0.9.28): the plan store's plan steps the same way: a plan claim with the store's marker keeps the versions
 * it committed (confirmed when the last one is complete, else an error receipt of the kept draft, counted in
 * 'drafts'); one without it saved nothing.
 * #374 (0.9.30): a sandbox command from its run's own record: exit code 0 confirms it, another exit code or an end
 * without one is an error receipt (counted in 'failed'), a claim the run store never marked queued nothing
 * ('not_saved'), and a run still queued or running keeps its claim open until a later call. A run whose record is
 * gone stays uncertain and blocks the resume. The command is never run again here.
 * #374 (0.9.33): a process step from its process's own record (coreui_task_journal_proc_outcome): a confirmed start,
 * input or stop is a verified receipt, an ended start, an undelivered input line and a development server whose HTTP
 * check was not confirmed are error receipts (counted in 'failed'), a claim the process store never marked did nothing
 * ('not_saved'), and a process that still decides keeps its claim open. A reading step that did not finish changed
 * nothing: it becomes an error receipt counted in 'not_saved'. Nothing is started, sent, stopped or read again here.
 * #374 (0.9.39): a build step from its project writer's job and files (coreui_task_journal_build_outcome): a build
 * whose finished job kept every requested file, none partial, is a verified receipt that is never built again; one
 * with files missing or partial, or a job ended without a result, is an error receipt (counted in 'failed'); a claim
 * without the job queue's marker, or with its job still queued (withdrawn here), built nothing ('not_saved'); a job
 * that still runs for someone keeps the claim open, and one whose record is gone stays uncertain.
 * Returns the counts, or null when nothing could be settled.
 */
function coreui_task_journal_reconcile_store(PDO $pdo, int $uid, string $session, string $run): ?array {
  if (!coreui_task_journal_valid_ref($uid,$session,$run) || $pdo->inTransaction()) return null;
  $none=['verified'=>0,'not_saved'=>0,'drafts'=>0,'failed'=>0];
  try {
    // #374 (0.9.38): with the browser and research steps bound to their job (coreui_task_jobs_bind, no proof kind),
    // only once the run is interrupted: a waiting run's own collection (coreui_task_jobs_collect) locks its parent
    // first and then these steps, so they are not locked here before the journal while it may still collect.
    $q=$pdo->prepare('SELECT status FROM stu_console_agent_runs WHERE run_id=? AND user_id=? AND session_id=?');
    $q->execute([$run,$uid,$session]);
    $async=$q->fetchColumn()==='interrupted' ? " OR (proof_kind IS NULL AND tool_name IN ('browse','research'))" : '';
    $probe=$pdo->prepare('SELECT 1 FROM stu_console_task_actions WHERE run_id=? AND user_id=? AND session_id=? '
      . "AND state='claimed' AND (proof_kind IN ('store_fence','store_commit','plan_fence','plan_commit','run_fence','run_commit',"
      . "'proc_fence','proc_commit','vcs_fence','vcs_commit','goals_fence','goals_commit','py_fence','py_commit','image_fence','image_commit','build_fence','build_commit','read_claim')"
      . $async . ") LIMIT 1");
    $probe->execute([$run,$uid,$session]);
    if ($probe->fetchColumn()===false) return $none;
    $pdo->beginTransaction();
    $q=$pdo->prepare('SELECT step_no,tool_name,proof_kind,proof_json FROM stu_console_task_actions '
      . "WHERE run_id=? AND user_id=? AND session_id=? AND state='claimed' "
      . "AND (proof_kind IN ('store_fence','store_commit','plan_fence','plan_commit','run_fence','run_commit',"
      . "'proc_fence','proc_commit','vcs_fence','vcs_commit','goals_fence','goals_commit','py_fence','py_commit','image_fence','image_commit',"
      . "'build_fence','build_commit','read_claim')" . $async . ") ORDER BY step_no FOR UPDATE");
    $q->execute([$run,$uid,$session]);
    $open=$q->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $q=$pdo->prepare('SELECT status FROM stu_console_task_journal WHERE run_id=? AND user_id=? AND session_id=? FOR UPDATE');
    $q->execute([$run,$uid,$session]);
    $q2=$pdo->prepare('SELECT status FROM stu_console_agent_runs WHERE run_id=? AND user_id=? AND session_id=?');
    $q2->execute([$run,$uid,$session]);
    // Only a run whose worker is gone: a live run settles its own steps.
    if ($open===[] || $q->fetchColumn()!=='interrupted' || $q2->fetchColumn()!=='interrupted') {
      $pdo->rollBack();
      return $none;
    }
    $settle=$pdo->prepare('UPDATE stu_console_task_actions SET state=?,proof_kind=?,proof_sha256=?,proof_json=?,'
      . "updated_at=NOW(3) WHERE run_id=? AND user_id=? AND session_id=? AND step_no=? AND state='claimed'");
    $counts=$none; $lastStep=0; $lastVerified=0; $summary=null;
    foreach ($open as $row) {
      $step=(int)$row['step_no'];
      $kind=(string)$row['proof_kind'];
      $state=null;
      if ($row['proof_kind']===null) {
        // #374 (0.9.38): a browser or research step is settled from its job's own record (coreui_task_jobs_settlement),
        // never queued, cancelled or run again here. A job that may still run for someone keeps the claim open.
        $outcome=function_exists('coreui_task_jobs_settlement')
          ? coreui_task_jobs_settlement($pdo,$uid,$session,$run,$step,(string)$row['tool_name']) : null;
        if ($outcome===null) continue;
        $state=$outcome['state'];
        $proof=$outcome['proof'];
        $proofKind='async_job';
        $ok=$state==='verified';
        $counter=$ok ? 'verified' : 'failed';
      } elseif ($kind==='run_fence' || $kind==='run_commit') {
        // #374 (0.9.30): a command is settled from its sandbox run, never run again. Without the run store's marker
        // nothing was queued; a run still queued or running keeps the claim open until its record is final.
        $marker=$kind==='run_commit' ? coreui_task_journal_run_marker($row['proof_json']) : null;
        if ($kind==='run_commit' && $marker===null) throw new RuntimeException('task_run_marker_invalid');
        $outcome=$marker!==null ? coreui_task_journal_run_outcome($pdo,$uid,$marker)
          : ['state'=>'error','proof'=>['kind'=>'process','reconciled'=>'run_not_started','verified'=>false]];
        if ($outcome===null) continue;
        $state=$outcome['state'];
        $proof=$outcome['proof'];
        $proofKind='process';
        $ok=$state==='verified';
        $counter=$ok ? 'verified' : ($marker===null ? 'not_saved' : 'failed');
      } elseif ($kind==='proc_fence' || $kind==='proc_commit') {
        // #374 (0.9.33): a process step is settled from its process's record, never repeated. Without the process
        // store's marker nothing was started, sent or stopped; a process that still decides keeps the claim open.
        $tool=(string)$row['tool_name'];
        $marker=$kind==='proc_commit' ? coreui_task_journal_proc_marker($row['proof_json']) : null;
        if ($kind==='proc_commit' && ($marker===null || $marker['action']!==coreui_task_journal_proc_action($tool)))
          throw new RuntimeException('task_proc_marker_invalid');
        $outcome=$marker!==null ? coreui_task_journal_proc_outcome($pdo,$uid,$marker,$tool)
          : ['state'=>'error','proof'=>['kind'=>coreui_task_journal_proof_type($tool),'reconciled'=>'proc_not_started',
            'verified'=>false]];
        if ($outcome===null) continue;
        $state=$outcome['state'];
        $proof=$outcome['proof'];
        $proofKind=(string)$proof['kind'];
        $ok=$state==='verified';
        $counter=$ok ? 'verified' : ($marker===null ? 'not_saved' : 'failed');
      } elseif ($kind==='vcs_fence' || $kind==='vcs_commit') {
        // #374 (0.9.34): the version store changes and writes its marker in one transaction: with the marker the
        // version, the working state or the merge is there, without it nothing changed. Never done again here.
        $tool=(string)$row['tool_name'];
        $marker=$kind==='vcs_commit' ? coreui_task_journal_vcs_marker($row['proof_json']) : null;
        if ($kind==='vcs_commit' && ($marker===null || !in_array($marker['action'],coreui_task_journal_vcs_actions($tool),true)))
          throw new RuntimeException('task_vcs_marker_invalid');
        $ok=$marker!==null;
        $proof=$marker!==null
          ? ['kind'=>'version','reconciled'=>'vcs_commit']+$marker+['verified'=>true]
          : ['kind'=>'version','reconciled'=>'vcs_not_done','verified'=>false];
        $proofKind='version';
        $counter=$ok ? 'verified' : 'not_saved';
      } elseif ($kind==='py_fence' || $kind==='py_commit') {
        // #374 (0.9.36): a Python step is settled from its job's own record, never queued again. Without the job
        // queue's marker no job was queued; a job that may still run for someone keeps the claim open.
        $marker=$kind==='py_commit' ? coreui_task_journal_py_marker($row['proof_json']) : null;
        if ($kind==='py_commit' && $marker===null) throw new RuntimeException('task_py_marker_invalid');
        $outcome=$marker!==null ? coreui_task_journal_py_outcome($pdo,$uid,$session,$marker)
          : ['state'=>'error','proof'=>['kind'=>'tool','reconciled'=>'py_not_started','verified'=>false]];
        if ($outcome===null) continue;
        $state=$outcome['state'];
        $proof=$outcome['proof'];
        $proofKind='tool';
        $ok=$state==='verified';
        $counter=$ok ? 'verified' : (($proof['reconciled'] ?? '')==='py_not_started' ? 'not_saved' : 'failed');
      } elseif ($kind==='image_fence' || $kind==='image_commit') {
        // #374 (0.9.37): the image store keeps each image and writes its marker in one transaction: the marker names
        // the images this step kept, without it the step kept none. No image is made again here.
        $marker=$kind==='image_commit' ? coreui_task_journal_image_marker($row['proof_json']) : null;
        if ($kind==='image_commit' && $marker===null) throw new RuntimeException('task_image_marker_invalid');
        $proof=$marker!==null ? coreui_task_journal_image_outcome($pdo,$uid,$marker)
          : ['kind'=>'artifact','artifact_kind'=>'image','reconciled'=>'image_not_made','image_uuids'=>[],
            'image_count'=>0,'verified'=>false];
        $proofKind='artifact';
        $ok=$proof['verified'];
        $counter=$ok ? 'verified' : ($marker===null ? 'not_saved' : 'failed');
      } elseif ($kind==='build_fence' || $kind==='build_commit') {
        // #374 (0.9.39): a build is settled from its project writer's job and files, never built again. Without the
        // job queue's marker no writer job was queued; a job that may still run for someone keeps the claim open.
        $marker=$kind==='build_commit' ? coreui_task_journal_build_marker($row['proof_json']) : null;
        if ($kind==='build_commit' && $marker===null) throw new RuntimeException('task_build_marker_invalid');
        $outcome=$marker!==null ? coreui_task_journal_build_outcome($pdo,$uid,$session,$marker)
          : ['state'=>'error','proof'=>['kind'=>'artifact','artifact_kind'=>'project_build','reconciled'=>'build_not_started',
            'file_count'=>0,'verified'=>false]];
        if ($outcome===null) continue;
        $state=$outcome['state'];
        $proof=$outcome['proof'];
        $proofKind='artifact';
        $ok=$state==='verified';
        $counter=$ok ? 'verified' : (($proof['reconciled'] ?? '')==='build_not_started' ? 'not_saved' : 'failed');
      } elseif ($kind==='goals_fence' || $kind==='goals_commit') {
        // #374 (0.9.35): the goals store saves the manifest and writes its marker in one transaction: with the marker
        // the run's goals are the ones it names, without it this step fixed none. Never saved again here.
        $marker=$kind==='goals_commit' ? coreui_task_journal_goals_marker($row['proof_json']) : null;
        $stored=$marker!==null && function_exists('coreui_task_goals_load') ? coreui_task_goals_load($pdo,$uid,$session,$run) : null;
        if ($kind==='goals_commit' && ($marker===null || $stored===null
            || !hash_equals((string)$stored['manifest_sha256'],$marker['manifest_sha256'])))
          throw new RuntimeException('task_goals_marker_invalid');
        $ok=$marker!==null;
        $proof=$marker!==null
          ? ['kind'=>'tool','reconciled'=>'goals_commit']+$marker+['verified'=>true]
          : ['kind'=>'tool','reconciled'=>'goals_not_saved','verified'=>false];
        $proofKind='tool';
        $counter=$ok ? 'verified' : 'not_saved';
      } elseif ($kind==='read_claim') {
        // #374 (0.9.33): a read that did not finish changed nothing; the resumed Core reads again if it needs it.
        $proof=['kind'=>coreui_task_journal_proof_type((string)$row['tool_name']),'reconciled'=>'read_not_finished',
          'verified'=>false];
        $proofKind=$proof['kind'];
        $ok=false;
        $counter='not_saved';
      } elseif ($kind==='plan_fence' || $kind==='plan_commit') {
        $plan=$kind==='plan_commit' ? coreui_task_journal_plan_marker($row['proof_json']) : null;
        if ($kind==='plan_commit' && $plan===null) throw new RuntimeException('task_plan_marker_invalid');
        $ok=$plan!==null && $plan['plan_complete'];
        $proof=$plan!==null
          ? ['kind'=>'artifact','artifact_kind'=>'plan','reconciled'=>'plan_commit']+$plan+['verified'=>$ok]
          : ['kind'=>'artifact','artifact_kind'=>'plan','reconciled'=>'plan_not_saved','plan_complete'=>false,'verified'=>false];
        $proofKind='artifact';
        $counter=$ok ? 'verified' : ($plan!==null ? 'drafts' : 'not_saved');
      } else {
        $marker=$kind==='store_commit' ? coreui_task_journal_store_marker($row['proof_json']) : null;
        if ($kind==='store_commit' && $marker===null) throw new RuntimeException('task_store_marker_invalid');
        $ok=$marker!==null;
        $proof=$marker!==null
          ? ['kind'=>'file','reconciled'=>'store_commit']+$marker+['verified'=>true]
          : ['kind'=>'file','reconciled'=>'store_not_committed','verified'=>false];
        $proofKind='file';
        $counter=$ok ? 'verified' : 'not_saved';
      }
      $json=json_encode($proof,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
      $settle->execute([$state ?? ($ok ? 'verified' : 'error'),$proofKind,hash('sha256',$json),$json,$run,$uid,$session,$step]);
      if ($settle->rowCount()!==1) throw new RuntimeException('task_step_already_finalized');
      $counts[$counter]++;
      $lastStep=max($lastStep,$step);
      if ($ok) {
        $lastVerified=max($lastVerified,$step);
        $summary=['step'=>$step,'tool'=>(string)$row['tool_name'],'proof'=>$proof];
      }
    }
    $journal=$pdo->prepare('UPDATE stu_console_task_journal SET last_step=GREATEST(last_step,?),'
      . 'last_verified_step=GREATEST(last_verified_step,?),'
      . 'checkpoint_version=checkpoint_version+?,'
      . 'evidence_json=COALESCE(?,evidence_json),updated_at=NOW(3) '
      . "WHERE run_id=? AND user_id=? AND session_id=? AND status='interrupted'");
    $journal->execute([$lastStep,$lastVerified,$counts['verified']>0 ? 1 : 0,
      $summary!==null ? json_encode($summary,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR) : null,
      $run,$uid,$session]);
    // The journal row is locked above and was 'interrupted', so this update applies (its row count is not
    // used: MariaDB counts changed rows, and a settlement that only records a step leaves the version).
    $pdo->commit();
    return $counts;
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[CoreAI] task store settlement: '.get_class($e));
    return null;
  }
}

/** A prior claimed step with uncertain outcome forbids automatic replay. */
function coreui_task_journal_resume_check(PDO $pdo, int $uid, string $session, string $run): array {
  $state=coreui_task_journal_get($pdo,$uid,$session,$run);
  if ($state===null) return ['safe'=>false,'reason'=>'checkpoint_missing'];
  $s=$pdo->prepare('SELECT step_no,state,tool_name FROM stu_console_task_actions '
    . "WHERE run_id=? AND user_id=? AND session_id=? AND state IN ('claimed','uncertain') "
    . 'ORDER BY step_no ASC LIMIT 1');
  $s->execute([$run,$uid,$session]);
  $row=$s->fetch(PDO::FETCH_ASSOC);
  if (is_array($row)) return ['safe'=>false,'reason'=>'unconfirmed_side_effect',
    'step'=>(int)$row['step_no'],'tool'=>(string)$row['tool_name']];
  if (in_array((string)$state['status'],['cancelled','completed','failed'],true))
    return ['safe'=>false,'reason'=>'already_terminal'];
  if (!in_array((string)$state['status'],['interrupted','blocked'],true))
    return ['safe'=>false,'reason'=>'run_still_active'];
  if ((int)$state['last_verified_step']<=0 || (int)$state['checkpoint_version']<=0)
    return ['safe'=>false,'reason'=>'no_verified_checkpoint'];
  if (($state['resume_checkpoint_version'] ?? null)!==null
      && (int)$state['resume_checkpoint_version']===(int)$state['checkpoint_version'])
    return ['safe'=>false,'reason'=>'checkpoint_already_resumed'];
  return ['safe'=>true,'last_step'=>(int)$state['last_step'],
    'last_verified_step'=>(int)$state['last_verified_step'],
    'checkpoint_version'=>(int)$state['checkpoint_version']];
}

/**
 * #374 (0.9.49): whether the person can continue the interrupted task of this turn with "Fortsetzen". Until
 * 0.9.48 reopening the chat continued it by itself; now it continues only when the person taps (the takeover in
 * api/console_stream.php checks this offer again). Offered when the turn's latest run is its base run, ended as
 * interrupted (its worker is gone), without an answer or a cancel request, the turn is the chat's newest message,
 * no other run of the chat is working, and the journal holds a new verified checkpoint without an unconfirmed
 * step (coreui_task_journal_resume_check, after the steps the lost worker left are settled from their stores).
 * Returns available and, when not, a reason code; nothing is started here.
 */
function coreui_task_resume_offer(PDO $pdo, int $uid, string $session, int $turnId): array {
  $no=static fn(string $reason): array => ['available'=>false,'reason'=>$reason,'run_id'=>null,'checkpoint'=>0];
  if ($uid<=0 || $turnId<=0 || !preg_match('/^[a-z0-9_-]{8,40}$/iD',$session)
      || !coreui_task_journal_schema_ready($pdo)) return $no('checkpoint_unavailable');
  try {
    $q=$pdo->prepare('SELECT run_id,run_key,status,response_message_id,cancel_requested_at,error_code '
      . 'FROM stu_console_agent_runs WHERE user_id=? AND session_id=? AND turn_id=? '
      . 'ORDER BY created_at DESC, updated_at DESC LIMIT 1');
    $q->execute([$uid,$session,$turnId]);
    $run=$q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($run)) return $no('run_missing');
    if ((string)$run['run_key']!=='base' || (string)($run['error_code'] ?? '')==='turn_deleted') return $no('run_not_resumable');
    if ((string)$run['status']!=='interrupted')
      return $no(in_array((string)$run['status'],['queued','running','waiting_tool'],true) ? 'run_still_active' : 'run_not_resumable');
    if (!empty($run['response_message_id']) || !empty($run['cancel_requested_at'])) return $no('run_not_resumable');
    // A later message (an answer, another question) makes this turn history: its answer would land above them.
    $q=$pdo->prepare("SELECT 1 FROM stu_chat_messages WHERE user_id=? AND session_id=? AND channel='console' "
      . 'AND deleted_at IS NULL AND (id>? OR reply_to_id=?) LIMIT 1');
    $q->execute([$uid,$session,$turnId,$turnId]);
    if ($q->fetchColumn()) return $no('turn_not_latest');
    $q=$pdo->prepare("SELECT 1 FROM stu_console_agent_runs WHERE user_id=? AND session_id=? "
      . "AND status IN ('queued','running','waiting_tool') AND run_id<>? LIMIT 1");
    $q->execute([$uid,$session,(string)$run['run_id']]);
    if ($q->fetchColumn()) return $no('chat_busy');
    $id=(string)$run['run_id'];
    if (!coreui_task_journal_valid_ref($uid,$session,$id)) return $no('checkpoint_unavailable');
    coreui_task_journal_reconcile_store($pdo,$uid,$session,$id);
    $safe=coreui_task_journal_resume_check($pdo,$uid,$session,$id);
    if (($safe['safe'] ?? false)!==true) {
      $reason=(string)($safe['reason'] ?? '');
      return $no(preg_match('/^[a-z0-9_]{1,48}$/D',$reason) ? $reason : 'checkpoint_unavailable');
    }
    return ['available'=>true,'reason'=>null,'run_id'=>$id,'checkpoint'=>(int)$safe['checkpoint_version']];
  } catch (Throwable $e) {
    error_log('[CoreAI] task resume offer: '.get_class($e));
    return $no('checkpoint_unavailable');
  }
}

/**
 * Atomic, owner-checked worker takeover. It may be triggered by an
 * authenticated EventSource reconnect, but ONLY when an interrupted run has
 * a new, fully verified checkpoint and no ambiguous in-flight side effect.
 * The single-use resume checkpoint prevents endless paid model retries.
 */
function coreui_task_journal_resume_claim(PDO $pdo,int $uid,string $session,
    string $run): array {
  if (!coreui_task_journal_valid_ref($uid,$session,$run)
      || !coreui_task_journal_schema_ready($pdo))
    return ['ok'=>false,'reason'=>'checkpoint_unavailable'];
  $outer=$pdo->inTransaction();
  if ($outer) return ['ok'=>false,'reason'=>'transaction_in_progress'];
  try {
    $pdo->beginTransaction();
    $q=$pdo->prepare('SELECT run_id,turn_id,run_key,status,response_message_id,'
      . 'cancel_requested_at FROM stu_console_agent_runs WHERE run_id=? '
      . 'AND user_id=? AND session_id=? FOR UPDATE');
    $q->execute([$run,$uid,$session]);
    $owner=$q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($owner) || ($owner['status']??'')!=='interrupted'
        || ($owner['run_key']??'')!=='base'
        || !empty($owner['response_message_id']) || !empty($owner['cancel_requested_at']))
      throw new RuntimeException('run_not_resumable');
    $q=$pdo->prepare('SELECT checkpoint_version,resume_checkpoint_version,'
      . 'last_step,last_verified_step,status FROM stu_console_task_journal '
      . 'WHERE run_id=? AND user_id=? AND session_id=? FOR UPDATE');
    $q->execute([$run,$uid,$session]);
    $task=$q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($task) || ($task['status']??'')!=='interrupted'
        || (int)$task['checkpoint_version']<=0
        || (int)$task['last_verified_step']<=0
        || ($task['resume_checkpoint_version']!==null
          && (int)$task['resume_checkpoint_version']===(int)$task['checkpoint_version']))
      throw new RuntimeException('checkpoint_not_resumable');
    $q=$pdo->prepare("SELECT 1 FROM stu_console_task_actions WHERE run_id=? "
      . "AND user_id=? AND session_id=? AND state IN ('claimed','uncertain') LIMIT 1");
    $q->execute([$run,$uid,$session]);
    if ($q->fetchColumn()) throw new RuntimeException('unconfirmed_side_effect');
    $q=$pdo->prepare("UPDATE stu_console_agent_runs SET status='running', "
      . 'error_code=NULL,finished_at=NULL,updated_at=NOW(3) '
      . "WHERE run_id=? AND user_id=? AND session_id=? "
      . "AND status='interrupted' AND response_message_id IS NULL "
      . 'AND cancel_requested_at IS NULL');
    $q->execute([$run,$uid,$session]);
    if ($q->rowCount()!==1) throw new RuntimeException('run_claim_conflict');
    $q=$pdo->prepare("UPDATE stu_console_task_journal SET status='running',"
      . "phase='execute',last_error_code=NULL,finished_at=NULL,"
      . 'resume_checkpoint_version=checkpoint_version,updated_at=NOW(3) '
      . "WHERE run_id=? AND user_id=? AND session_id=? AND status='interrupted' "
      . 'AND checkpoint_version=?');
    $q->execute([$run,$uid,$session,(int)$task['checkpoint_version']]);
    if ($q->rowCount()!==1) throw new RuntimeException('checkpoint_claim_conflict');
    $pdo->commit();
    return ['ok'=>true,'last_step'=>(int)$task['last_step'],
      'checkpoint_version'=>(int)$task['checkpoint_version'],
      'turn_id'=>(int)$owner['turn_id']];
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    return ['ok'=>false,'reason'=>in_array($e->getMessage(),[
      'run_not_resumable','checkpoint_not_resumable','unconfirmed_side_effect',
      'run_claim_conflict','checkpoint_claim_conflict'],true)
      ? $e->getMessage() : 'checkpoint_claim_failed'];
  }
}

/**
 * Verified receipts only. The next model has the original owned request
 * and the current project file inventory, but cannot mistake stale raw code
 * for a current revision. Read current files using existing scoped tools.
 */
function coreui_task_journal_resume_context(PDO $pdo,int $uid,string $session,
    string $run): string {
  if (!coreui_task_journal_valid_ref($uid,$session,$run)) return '';
  // #374 (0.9.22): with the file steps a lost worker left unsaved (coreui_task_journal_reconcile_store).
  // #374 (0.9.28): and the plan steps that ended as a draft or saved nothing.
  // #374 (0.9.30): and the commands settled from their sandbox run after a lost worker, with their exit code.
  // #374 (0.9.33): and the process steps settled from their process's record, and the reads that did not finish.
  // #374 (0.9.34): and the version steps settled from the version store's marker.
  // #374 (0.9.35): and the goals step settled from the goals store's marker, and the reads outside the project.
  // #374 (0.9.36): and the Python steps settled from their job's record.
  // #374 (0.9.37): and the image steps settled from the image store's marker.
  // #374 (0.9.38): and the browser and research steps settled from their job's record.
  // #374 (0.9.39): and the build steps settled from their project writer's job and files.
  $q=$pdo->prepare("SELECT step_no,tool_name,state,proof_kind,proof_json FROM "
    . "stu_console_task_actions WHERE run_id=? AND user_id=? AND session_id=? "
    . "AND (state='verified' OR (state='error' AND proof_kind='file' "
    . "AND proof_json LIKE '%\"reconciled\":\"store_not_committed\"%') "
    . "OR (state='error' AND tool_name='plan' AND proof_kind='artifact') "
    . "OR (state='error' AND tool_name='prun' AND proof_kind='process' AND proof_json LIKE '%\"reconciled\":\"run_%') "
    . "OR (state='error' AND tool_name IN ('pproc_start','pserver_start','pproc_input','pproc_stop') "
    . "AND proof_json LIKE '%\"reconciled\":\"proc_%') "
    . "OR (state='error' AND tool_name IN ('" . implode("','",COREUI_TASK_JOURNAL_SETTLED_READS) . "') "
    . "AND proof_json LIKE '%\"reconciled\":\"read_not_finished\"%') "
    . "OR (state='error' AND tool_name IN ('pvcs_commit','pvcs_branch','pvcs_merge') "
    . "AND proof_json LIKE '%\"reconciled\":\"vcs_not_done\"%') "
    . "OR (state='error' AND tool_name='task_goals' AND proof_json LIKE '%\"reconciled\":\"goals_not_saved\"%') "
    . "OR (state='error' AND tool_name='python' AND (proof_json LIKE '%\"reconciled\":\"py_not_started\"%' "
    . "OR proof_json LIKE '%\"reconciled\":\"py_record\"%')) "
    . "OR (state='error' AND tool_name='image' AND proof_kind='artifact' AND proof_json LIKE '%\"reconciled\":\"image_%') "
    . "OR (state='error' AND tool_name IN ('browse','research') AND proof_kind='async_job' "
    . "AND proof_json LIKE '%\"reconciled\":\"async_record\"%') "
    . "OR (state='error' AND tool_name='plan_build' AND proof_kind='artifact' AND proof_json LIKE '%\"reconciled\":\"build_%')) "
    . "ORDER BY step_no DESC LIMIT 64");
  $q->execute([$run,$uid,$session]);
  $receipts=array_reverse($q->fetchAll(PDO::FETCH_ASSOC) ?: []);
  $lines=[];
  foreach ($receipts as $receipt) {
    $meta=json_decode((string)($receipt['proof_json']??''),true);
    if (!is_array($meta)) continue;
    $type=(string)($receipt['tool_name']??'');
    if (preg_match('/^[a-z][a-z0-9_]{0,31}$/D',$type)!==1) continue;
    if (($receipt['state']??'')!=='verified') {
      if (($meta['reconciled']??'')==='store_not_committed')
        $lines[]='Schritt '.(int)$receipt['step_no'].': '.$type.' nicht gespeichert (Abbruch vor dem Speichern, '
          . 'Datei unveraendert; bei Bedarf als neuen Schritt ausfuehren)';
      elseif ($type===COREUI_TASK_JOURNAL_PLAN_TOOL && is_int($meta['plan_version']??null) && $meta['plan_version']>0)
        $lines[]='Schritt '.(int)$receipt['step_no'].': plan nur als Entwurf gesichert (Planversion v'
          . $meta['plan_version'].', nicht vollstaendig; den Entwurf fortsetzen statt neu schreiben)';
      elseif ($type===COREUI_TASK_JOURNAL_PLAN_TOOL)
        $lines[]='Schritt '.(int)$receipt['step_no'].': plan nicht gespeichert';
      elseif ($type===COREUI_TASK_JOURNAL_RUN_TOOL && ($meta['reconciled']??'')==='run_not_started')
        $lines[]='Schritt '.(int)$receipt['step_no'].': prun nicht gestartet (Abbruch vor dem Start; '
          . 'bei Bedarf als neuen Schritt ausfuehren)';
      elseif ($type===COREUI_TASK_JOURNAL_RUN_TOOL && ($meta['reconciled']??'')==='run_record'
          && in_array($meta['run_error']??null,['worker_lost','worker_restart'],true) && !is_int($meta['exit_code']??null))
        // #374 (0.9.40): the sandbox worker was lost while the command ran; the restart or the run store ended it.
        $lines[]='Schritt '.(int)$receipt['step_no'].': prun ohne Ergebnis (der Sandbox-Dienst ging waehrend des Laufs verloren, '
          . $meta['run_error'].'; der Befehl kann die Arbeitsumgebung teilweise veraendert haben; bei Bedarf als neuen Schritt '
          . 'ausfuehren)';
      elseif ($type===COREUI_TASK_JOURNAL_RUN_TOOL && ($meta['reconciled']??'')==='run_record' && ($meta['run_error']??null)==='no_worker')
        $lines[]='Schritt '.(int)$receipt['step_no'].': prun nicht gestartet (kein Sandbox-Dienst hat den Lauf uebernommen, '
          . 'no_worker; bei Bedarf als neuen Schritt ausfuehren)';
      elseif ($type===COREUI_TASK_JOURNAL_RUN_TOOL && ($meta['reconciled']??'')==='run_record')
        $lines[]='Schritt '.(int)$receipt['step_no'].': prun beendet '.(is_int($meta['exit_code']??null)
          ? 'mit Exitcode '.$meta['exit_code'] : 'ohne bestaetigten Exitcode')
          . ' (Ergebnis aus dem Sandbox-Lauf; nach einer Korrektur als neuen Schritt ausfuehren)';
      elseif (($meta['reconciled']??'')==='proc_not_started')
        $lines[]='Schritt '.(int)$receipt['step_no'].': '.$type.' nicht ausgefuehrt (Abbruch vor der Ausfuehrung; '
          . 'bei Bedarf als neuen Schritt ausfuehren)';
      elseif (($meta['reconciled']??'')==='proc_record' && is_int($meta['proc_id']??null)) {
        // #374 (0.9.33): what the process's own record says, with the state and exit code it kept.
        $proc='Prozess-ID '.$meta['proc_id'];
        $why=is_string($meta['run_status']??null) && preg_match('/^[a-z_]{1,24}$/D',$meta['run_status'])===1
          ? 'Status '.$meta['run_status'].(is_string($meta['proc_error']??null)
            && preg_match('/^[a-z_]{1,40}$/D',$meta['proc_error'])===1 ? ' ('.$meta['proc_error'].')' : '')
            .(is_int($meta['exit_code']??null) ? ', Exitcode '.$meta['exit_code'] : ', ohne Exitcode') : 'ohne bestaetigten Status';
        if (($meta['action']??'')==='start' && ($meta['run_status']??'')==='running')
          $lines[]='Schritt '.(int)$receipt['step_no'].': '.$type.': Server laeuft ('.$proc
            .(is_int($meta['port']??null) ? ', Port '.$meta['port'] : '').'), HTTP nicht geprueft (aus dem Prozessprotokoll; '
            . 'nicht erneut starten, mit [SERVER_ABRUF: /] pruefen)';
        elseif (($meta['action']??'')==='start')
          $lines[]='Schritt '.(int)$receipt['step_no'].': '.$type.': '.$proc.' laeuft nicht ('.$why
            . '; Ergebnis aus dem Prozessprotokoll; nach einer Korrektur als neuen Schritt ausfuehren)';
        elseif (($meta['action']??'')==='input')
          $lines[]='Schritt '.(int)$receipt['step_no'].': '.$type.' ohne bestaetigte Zustellung ('.$proc.' laeuft nicht mehr; '
            . 'bei Bedarf nach einem neuen Start erneut senden)';
      }
      elseif (($meta['reconciled']??'')==='read_not_finished')
        $lines[]='Schritt '.(int)$receipt['step_no'].': '.$type.' nicht abgeschlossen (nur gelesen, nichts veraendert; '
          . 'bei Bedarf erneut ausfuehren)';
      elseif (($meta['reconciled']??'')==='vcs_not_done')
        $lines[]='Schritt '.(int)$receipt['step_no'].': '.$type.' nicht ausgefuehrt (Abbruch vor der Aenderung, '
          . 'Versionen und Arbeitsstaende unveraendert; bei Bedarf als neuen Schritt ausfuehren)';
      elseif (($meta['reconciled']??'')==='goals_not_saved')
        $lines[]='Schritt '.(int)$receipt['step_no'].': task_goals nicht gespeichert (Abbruch vor dem Speichern, '
          . 'mit diesem Schritt keine Auftragsziele festgelegt; bei Bedarf als neuen Schritt festlegen)';
      // #374 (0.9.36): a Python step settled from its job's record.
      elseif ($type===COREUI_TASK_JOURNAL_PY_TOOL && ($meta['reconciled']??'')==='py_not_started')
        $lines[]='Schritt '.(int)$receipt['step_no'].': python nicht gelaufen (Abbruch vor dem Start der Rechnung; '
          . 'bei Bedarf als neuen Schritt ausfuehren)';
      elseif ($type===COREUI_TASK_JOURNAL_PY_TOOL && ($meta['reconciled']??'')==='py_record' && ($meta['py_error']??'')==='worker_lost')
        $lines[]='Schritt '.(int)$receipt['step_no'].': python ohne Ergebnis beendet (Python-Auftrag '.(int)($meta['py_job_id']??0)
          . ' ohne Antwort im Zeitlimit, ob die Rechnung teilweise lief, ist unbekannt; bei Bedarf als neuen Schritt ausfuehren)';
      elseif ($type===COREUI_TASK_JOURNAL_PY_TOOL && ($meta['reconciled']??'')==='py_record')
        $lines[]='Schritt '.(int)$receipt['step_no'].': python fehlgeschlagen (Python-Auftrag '.(int)($meta['py_job_id']??0)
          . (is_int($meta['exit_code']??null) ? ', Exitcode '.$meta['exit_code'] : ', ohne Exitcode')
          . '; Ergebnis aus dem Python-Auftrag; nach einer Korrektur als neuen Schritt ausfuehren)';
      // #374 (0.9.37): an image step settled from the image store's marker.
      elseif ($type===COREUI_TASK_JOURNAL_IMAGE_TOOL && ($meta['reconciled']??'')==='image_not_made')
        $lines[]='Schritt '.(int)$receipt['step_no'].': image nicht erstellt (Abbruch vor dem Speichern eines Bildes, '
          . 'mit diesem Schritt kein Bild gespeichert; bei Bedarf als neuen Schritt erstellen)';
      elseif ($type===COREUI_TASK_JOURNAL_IMAGE_TOOL && ($meta['reconciled']??'')==='image_commit'
          && is_int($meta['image_count']??null) && is_int($meta['requested_count']??null))
        $lines[]='Schritt '.(int)$receipt['step_no'].': image nur teilweise erstellt (Bilder vorhanden: '.$meta['image_count']
          . ' von '.$meta['requested_count'].($meta['image_count']>0 ? ', sie haengen an der Antwort' : '')
          . '; fehlende Bilder bei Bedarf als neuen Schritt erstellen)';
      // #374 (0.9.38): a browser or research step settled from its job's record after a lost worker.
      elseif (($meta['reconciled']??'')==='async_record' && is_int($meta['job_id']??null)) {
        $job=($type==='browse' ? 'Browser-Aufgabe ' : 'Recherche ').$meta['job_id'];
        $end=match ($meta['job_outcome']??'') {
          'cancelled'=>'abgebrochen', 'failed'=>'fehlgeschlagen', default=>'ohne bestaetigtes Ergebnis beendet',
        };
        $lines[]='Schritt '.(int)$receipt['step_no'].': '.$type.' '.$end.' ('.$job.', ohne Bericht; aus ihrem Auftrag; '
          . 'nicht von selbst erneut starten, die Person entscheidet)';
      }
      // #374 (0.9.39): a build step settled from its project writer's job and files after a lost worker.
      elseif ($type===COREUI_TASK_JOURNAL_BUILD_TOOL && ($meta['reconciled']??'')==='build_not_started')
        $lines[]='Schritt '.(int)$receipt['step_no'].': plan_build nicht gestartet (Abbruch vor dem Start des Projekt-Writers, '
          . 'mit diesem Schritt keine Projektdateien erstellt; bei Bedarf als neuen Schritt bauen)';
      elseif ($type===COREUI_TASK_JOURNAL_BUILD_TOOL && ($meta['reconciled']??'')==='build_record' && is_int($meta['job_id']??null)) {
        $job='Projekt-Writer-Auftrag '.$meta['job_id'];
        if (($meta['build_error']??'')==='worker_lost')
          $why=$job.' ohne Antwort im Zeitlimit, keine Projektdateien bestaetigt';
        elseif (($meta['build_files']??'')==='unavailable')
          $why='die Dateien von '.$job.' sind nicht mehr pruefbar oder gehoeren zu einer geaenderten Nachricht';
        elseif (is_int($meta['missing']??null) && $meta['missing']>0 && is_int($meta['requested_count']??null))
          $why=$job.': '.$meta['missing'].' von '.$meta['requested_count'].' angefragten Dateien fehlen';
        else
          $why=$job.': Dateien nur als Teilergebnis';
        $lines[]='Schritt '.(int)$receipt['step_no'].': plan_build nicht bestaetigt ('.$why.'; nichts zum Download vorgemerkt; '
          . 'bei Bedarf als neuen Schritt bauen)';
      }
      continue;
    }
    $line='Schritt '.(int)$receipt['step_no'].': '.$type.' bestaetigt';
    if (isset($meta['file_revision']))$line.=', Dateirevision '.(int)$meta['file_revision'];
    if (isset($meta['file_sha256']) && preg_match('/^[a-f0-9]{64}$/D',$meta['file_sha256']))
      $line.=', Datei-SHA256 '.$meta['file_sha256'];
    // #374 (0.9.28): the saved plan version, and a build's files that are kept for the answer.
    if ($type===COREUI_TASK_JOURNAL_PLAN_TOOL && is_int($meta['plan_version']??null) && $meta['plan_version']>0)
      $line.=', Planversion v'.$meta['plan_version'].(($meta['plan_complete']??null)===true ? ' (vollstaendig)' : '');
    if ($type===COREUI_TASK_JOURNAL_BUILD_TOOL && is_int($meta['file_count']??null) && $meta['file_count']>0)
      $line.=', '.$meta['file_count'].' Projektdateien zum Download vorgemerkt (nicht erneut bauen)';
    // #374 (0.9.39): a build confirmed by its project writer's job and files after a lost worker.
    if ($type===COREUI_TASK_JOURNAL_BUILD_TOOL && ($meta['reconciled']??'')==='build_record' && is_int($meta['job_id']??null))
      $line.=', aus Projekt-Writer-Auftrag '.$meta['job_id'].' nach einem Abbruch';
    if ($type===COREUI_TASK_JOURNAL_RUN_TOOL && ($meta['reconciled']??'')==='run_record' && ($meta['exit_code']??null)===0)
      $line.=', Exitcode 0 aus dem Sandbox-Lauf (nicht erneut ausfuehren)';
    // #374 (0.9.33): a process step confirmed by its process's record after a lost worker.
    if (($meta['reconciled']??'')==='proc_record' && is_int($meta['proc_id']??null)) {
      if (($meta['action']??'')==='start')
        $line.=', Prozess-ID '.$meta['proc_id'].' laeuft (aus dem Prozessprotokoll; nicht erneut starten)';
      elseif (($meta['action']??'')==='input')
        $line.=', Eingabe an Prozess-ID '.$meta['proc_id'].' zugestellt (aus dem Prozessprotokoll; nicht erneut senden)';
      elseif (($meta['action']??'')==='stop')
        $line.=', Prozess-ID '.$meta['proc_id'].' laeuft nicht mehr (aus dem Prozessprotokoll)';
    }
    // #374 (0.9.34): a version step confirmed by the version store's marker after a lost worker.
    if (($meta['reconciled']??'')==='vcs_commit') {
      if (($meta['action']??'')==='commit' && is_int($meta['commit_id']??null))
        $line.=', Version '.$meta['commit_id'].' gesichert (aus der Versionsgeschichte; nicht erneut sichern)';
      elseif (($meta['action']??'')==='merge' && is_int($meta['commit_id']??null))
        $line.=', zusammengefuehrt als Version '.$meta['commit_id'].' (aus der Versionsgeschichte; nicht erneut zusammenfuehren)';
      elseif (($meta['action']??'')==='branch')
        $line.=', neuer Arbeitsstand angelegt und aktiv (aus der Versionsgeschichte; nicht erneut anlegen)';
      elseif (($meta['action']??'')==='switch')
        $line.=', Arbeitsstand gewechselt (aus der Versionsgeschichte; die Projektdateien sind jetzt seine)';
    }
    // #374 (0.9.36): a Python step confirmed by its job's record after a lost worker, with the end of its output.
    if ($type===COREUI_TASK_JOURNAL_PY_TOOL && ($meta['reconciled']??'')==='py_record' && is_int($meta['py_job_id']??null)) {
      $out=coreui_task_journal_py_output($pdo,$uid,$session,$meta['py_job_id']);
      $line.=', Exitcode 0 aus dem Python-Auftrag '.$meta['py_job_id'].' (nicht erneut ausfuehren)'
        . ($out!=='' ? '; Ausgabe (Ende): '.$out : '; ohne Ausgabe');
    }
    // #374 (0.9.37): an image step confirmed by the image store's marker after a lost worker.
    if ($type===COREUI_TASK_JOURNAL_IMAGE_TOOL && ($meta['reconciled']??'')==='image_commit' && is_int($meta['image_count']??null))
      $line.=', Bilder gespeichert (Anzahl: '.$meta['image_count'].'; aus dem Bildspeicher; sie haengen an der Antwort, '
        . 'nicht erneut erstellen)';
    // #374 (0.9.38): a browser or research step confirmed by its job's record after a lost worker.
    if (($meta['reconciled']??'')==='async_record' && is_int($meta['job_id']??null))
      $line.=', Bericht '.($type==='browse' ? 'der Browser-Aufgabe ' : 'der Recherche ').$meta['job_id']
        . ' gespeichert (aus ihrem Auftrag; nicht erneut starten)';
    // #374 (0.9.35): the goals step confirmed by the goals store's marker after a lost worker.
    if (($meta['reconciled']??'')==='goals_commit' && is_int($meta['goal_count']??null))
      $line.=', Auftragsziele gespeichert (Anzahl: '.$meta['goal_count'].'; aus dem Zielspeicher; nicht erneut festlegen)';
    $lines[]=$line;
  }
  try {
    $goals=coreui_task_goals_progress($pdo,$uid,$session,$run);
    if ($goals===null) return '';
    if (!empty($goals['present'])) {
      $manifest=coreui_task_goals_load($pdo,$uid,$session,$run);
      if ($manifest===null) return '';
      $lines[]='[COREAI_VERIFICATION_GOALS]' . (string)$manifest['manifest_json']
        . "\n" . json_encode($goals,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)
        . '[/COREAI_VERIFICATION_GOALS]';
    } else {
      // #374 (0.9.44): the run already wrote or changed files without a plan. The resumed Core is asked for it here, as a
      // resumed run's first DONE gets no request of its own (the work loop asks once).
      $missing=coreui_task_goals_missing($pdo,$uid,$session,$run);
      if ($missing!==null) $lines[]=trim(coreui_task_goals_missing_repair($missing));
    }
  } catch(Throwable $e) { return ''; }
  return "[COREAI_SERVER_CHECKPOINT]\n"
    . 'Bereits bestaetigte Werkzeugschritte (kein Volltext, keine erneute Ausfuehrung):'
    . "\n" . implode("\n",$lines)
    . "\nDein urspruenglicher Nutzerauftrag gilt weiter. Arbeite nur an offenen "
    . "Teilen weiter. Lese benoetigte aktuelle Dateien erneut, statt Schreibaktionen "
    . "zu wiederholen. Bei blockierter Arbeit einen BLOCKED-Status liefern; "
    . "bei gepruefter Erledigung einen DONE-Status, ansonsten exakt einen "
    . "autorisierten Werkzeugmarker.\n[/COREAI_SERVER_CHECKPOINT]";
}

/**
 * Projection from the real agent-run state. This is safe to call for plan,
 * browse, image and research jobs, even before their specialized adapters
 * report individual proofs.
 */
function coreui_task_journal_sync(PDO $pdo, int $uid, string $session, string $run,
    string $status, ?string $reason = null): void {
  if (!coreui_task_journal_valid_ref($uid,$session,$run)
      || !in_array($status,['queued','running','waiting_tool','completed',
        'interrupted','blocked','failed','cancelled'],true)) return;
  if ($reason!==null && preg_match('/^[a-z0-9_]{1,64}$/D',$reason)!==1) $reason=null;
  $s=$pdo->prepare('UPDATE stu_console_task_journal SET status=?,'
    . "phase=CASE WHEN ?='completed' THEN 'finalize' ELSE phase END,"
    . 'last_error_code=?,updated_at=NOW(3),'
    . "finished_at=CASE WHEN ? IN ('completed','interrupted','blocked','failed','cancelled') "
    . 'THEN NOW(3) ELSE NULL END '
    . 'WHERE run_id=? AND user_id=? AND session_id=?');
  $s->execute([$status,$status,$reason,$status,$run,$uid,$session]);
}

/**
 * #374 (0.8.49): the open checks of a run from its durable receipts (coreui_task_open_checks() on the
 * stored steps: tool, state and input SHA-256 only), so a resumed run cannot finish over a check that
 * failed before the restart. Null when the receipts cannot be read.
 */
function coreui_task_journal_open_checks(PDO $pdo, int $uid, string $session, string $run): ?array {
  if (!coreui_task_journal_valid_ref($uid,$session,$run)) return null;
  try {
    $s=$pdo->prepare('SELECT step_no,tool_name,input_sha256,state FROM stu_console_task_actions '
      . "WHERE run_id=? AND user_id=? AND session_id=? AND tool_name IN ('prun','pserver_fetch','pfile_write','pfile_edit') "
      . 'ORDER BY step_no');
    $s->execute([$run,$uid,$session]);
    $steps=[];
    while (is_array($row=$s->fetch(PDO::FETCH_ASSOC))) {
      $steps[]=['tool'=>(string)($row['tool_name']??''),'state'=>(string)($row['state']??''),
        'key'=>(string)($row['input_sha256']??''),'step'=>(int)($row['step_no']??0)];
    }
    return coreui_task_open_checks($steps);
  } catch (Throwable $e) {
    error_log('[CoreAI] task open checks: '.get_class($e));
    return null;
  }
}

/**
 * #374 (0.9.27): the images the finished image steps of a run kept, in step order (from their proofs). A step
 * that made only some of its images ended as an error and keeps those. With $inputSha only the complete,
 * verified steps of exactly that image request: what a resumed run reuses instead of making it again. An open
 * claim names no image (a run with one is not resumed). The caller checks they are still kept
 * (coreui_image_owned). Empty when there are none or the receipts cannot be read.
 */
function coreui_task_journal_images(PDO $pdo, int $uid, string $session, string $run, ?string $inputSha = null): array {
  if (!coreui_task_journal_valid_ref($uid,$session,$run)
      || ($inputSha!==null && preg_match('/^[a-f0-9]{64}$/D',$inputSha)!==1)) return [];
  try {
    $s=$pdo->prepare('SELECT proof_json FROM stu_console_task_actions '
      . "WHERE run_id=? AND user_id=? AND session_id=? AND tool_name='image' AND proof_kind='artifact' "
      . ($inputSha!==null ? "AND state='verified' AND input_sha256=?" : "AND state IN ('verified','error')")
      . ' ORDER BY step_no');
    $s->execute($inputSha!==null ? [$run,$uid,$session,$inputSha] : [$run,$uid,$session]);
    $uuids=[];
    while (is_string($raw=$s->fetchColumn())) {
      $proof=json_decode($raw,true);
      foreach ((array)(is_array($proof) ? ($proof['image_uuids']??[]) : []) as $uuid)
        if (is_string($uuid) && preg_match('/^[a-f0-9]{32}$/D',$uuid) && !in_array($uuid,$uuids,true)) $uuids[]=$uuid;
    }
    return $uuids;
  } catch (Throwable $e) {
    error_log('[CoreAI] task images: '.get_class($e));
    return [];
  }
}

/** A model statement cannot override incomplete or uncertain tool evidence. */
function coreui_task_journal_can_finish(PDO $pdo, int $uid, string $session, string $run): bool {
  if (!coreui_task_journal_valid_ref($uid,$session,$run)) return false;
  $s=$pdo->prepare('SELECT COUNT(*) AS total,'
    . "COALESCE(SUM(state='verified'),0) AS verified,"
    . "COALESCE(SUM(state IN ('claimed','uncertain')),0) AS pending,"
    . "COALESCE(SUM(tool_name IN ('web','archive','skill','browse','research','python','image')),0) AS research,"
    . "COALESCE(SUM(state='verified' AND tool_name IN ('pfile_write','pfile_edit')),0) AS changed "
    . 'FROM stu_console_task_actions WHERE run_id=? AND user_id=? AND session_id=?');
  $s->execute([$run,$uid,$session]);
  $row=$s->fetch(PDO::FETCH_ASSOC) ?: [];
  if (!((int)($row['total']??0)>0 && (int)($row['verified']??0)>0
      && (int)($row['pending']??0)===0)) return false;
  // #374 (0.8.49): every check that failed in a run that changed files has passed again since.
  if (coreui_task_journal_open_checks($pdo,$uid,$session,$run)!==[]) return false;
  try { $goals = coreui_task_goals_progress($pdo,$uid,$session,$run); }
  catch (Throwable $e) { return false; }
  if ($goals === null || !$goals['complete']) return false;
  // #374 (0.9.44): a run that wrote or changed project files is finished only with registered goals, the plan that maps
  // every part of the request (0.9.43) and whose goals have current proof. Until now such a run without a plan finished
  // on the files named in the request and the checks that failed in it.
  if (empty($goals['present']) && (int)($row['changed']??0)>0) return false;
  // Stabilize 0.8.33: a run that only searched, looked up or loaded a guide made no project files;
  // file names in its question ("Was ist neu in Node.js 24?") are no deliverables of it.
  if ((int)($row['research']??0)===(int)$row['total']) return true;
  $task=coreui_task_journal_get($pdo,$uid,$session,$run);
  if ($task===null) return false;
  $requirements=json_decode((string)($task['requirements_json']??'[]'),true);
  return is_array($requirements)
    && coreui_task_journal_requirements_satisfied($pdo,$uid,$session,$requirements);
}
