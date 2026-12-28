<?php
declare(strict_types=1);
// CoreAI 0.9.28 (#374, plan and build adapter): Mara's native plan and build tools are journaled steps.
//   php scripts/plan-step-journal-selftest.php
// Before, PLAN_SAVE, PLAN_APPEND, PLAN_CONTINUE, PLAN_AND_BUILD and PROJECT_BUILD ran outside the task journal:
// a plan that stayed a draft and a build without its files ended the run as completed, a lost worker left no
// receipt of the versions it had saved, and a resumed run could build the same plan a second time.
// Offline: the typed receipts of a plan and a build step, the plan store's marker, the build receipt, the
// run's end reasons and the wiring. With a database (api/config.local.php, or COREUI_SELFTEST_DB=1 with COREUI_DB_*
// set, as in the CI job): fenced plan versions, the tools themselves with fake Cores and a fake project writer
// whose files are real Python job outputs, the reuse and the restore of a verified build, a refused claim and
// the plan versions of a turn without an answer, on real rows inside a transaction that is rolled back.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
$work = sys_get_temp_dir() . '/coreai-psj-' . bin2hex(random_bytes(6));
mkdir($work . '/artifacts', 0700, true);
define('STU_EMBER_PY_WORKDIR', $work);
define('STU_CHAT_LIB', 1);
require $root . '/api/chat.php';
require_once $root . '/api/console_agent_runs.php';
register_shutdown_function(static function () use ($work): void { exec('rm -rf ' . escapeshellarg($work)); });

/** The plan store's marker for a step that saved $first and then $last (test helper). */
function psj_marker(array $last, array $first): array {
  return ['plan_first_version'=>(int)$first['version'], 'plan_version'=>(int)$last['version'], 'plan_saves'=>2,
    'plan_id'=>(string)$last['id'], 'plan_sha256'=>(string)$last['sha256'], 'plan_bytes'=>(int)$last['byte_size'], 'plan_complete'=>true];
}

function psj_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Plan step journal FAIL: {$why}\n"); exit(1); }
}

// 1. The receipt of a plan step names the versions the plan store kept, never their Markdown.
$plan = ['tool'=>'plan', 'input'=>"PLAN_SAVE\n# Homepage"];
$marker = ['plan_first_version'=>3, 'plan_version'=>5, 'plan_saves'=>3, 'plan_id'=>str_repeat('a', 32),
  'plan_sha256'=>str_repeat('b', 64), 'plan_bytes'=>900, 'plan_complete'=>true];
$proof = coreui_task_journal_proof('plan v5 complete', 'success', $plan, ['artifact_kind'=>'plan', 'plan_stop'=>'completed'] + $marker);
psj_test($proof['kind'] === 'artifact' && $proof['artifact_kind'] === 'plan' && $proof['plan_first_version'] === 3
  && $proof['plan_version'] === 5 && $proof['plan_saves'] === 3 && $proof['plan_id'] === $marker['plan_id']
  && $proof['plan_sha256'] === $marker['plan_sha256'] && $proof['plan_bytes'] === 900 && $proof['plan_complete'] === true
  && $proof['plan_stop'] === 'completed' && $proof['verified'] === true && $proof['result_sha256'] === hash('sha256', 'plan v5 complete'),
  'the receipt of a complete plan step: ' . json_encode($proof));
$hostile = coreui_task_journal_proof('x', 'error', $plan, ['artifact_kind'=>'plan', 'plan_version'=>0, 'plan_saves'=>'2',
  'plan_id'=>'short', 'plan_sha256'=>strtoupper(str_repeat('b', 64)), 'plan_complete'=>'yes', 'plan_stop'=>'Bad Stop!',
  'markdown'=>'# secret', 'verified'=>true]);
psj_test(!isset($hostile['plan_version'], $hostile['plan_saves'], $hostile['plan_id'], $hostile['plan_sha256'], $hostile['plan_stop'], $hostile['markdown'])
  && $hostile['plan_complete'] === false && $hostile['verified'] === false && $hostile['kind'] === 'artifact',
  'forged plan fields are dropped and a failed step is never verified: ' . json_encode($hostile));
psj_test(coreui_task_journal_proof('x', 'success', ['tool'=>'web', 'input'=>'q'], ['artifact_kind'=>'plan'] + $marker)['kind'] === 'tool'
  && coreui_task_journal_proof('x', 'success', $plan, ['artifact_kind'=>'image'] + $marker)['kind'] === 'tool',
  'only a plan step carries a plan receipt');
psj_test(coreui_task_journal_proof_state($plan, 'success', 'x') === 'verified' && coreui_task_journal_proof_state($plan, 'error', 'x') === 'error',
  'a plan step is verified only as a success');

// 2. The receipt of a build step names the writer's job and one hash over its files.
$build = ['tool'=>'plan_build', 'input'=>'Erstelle die folgenden Projektdateien'];
$sha = str_repeat('c', 64);
$bproof = coreui_task_journal_proof('build verified 4 files', 'success', $build, ['artifact_kind'=>'project_build', 'job_id'=>7,
  'file_count'=>4, 'requested_count'=>3, 'missing'=>0, 'artifact_sha256'=>$sha, 'partial'=>false]);
psj_test($bproof['kind'] === 'artifact' && $bproof['artifact_kind'] === 'project_build' && $bproof['job_id'] === 7 && $bproof['file_count'] === 4
  && $bproof['requested_count'] === 3 && $bproof['artifact_sha256'] === $sha && $bproof['partial'] === false && $bproof['verified'] === true
  && !isset($bproof['missing']), 'the receipt of a verified build step: ' . json_encode($bproof));
$bhostile = coreui_task_journal_proof('x', 'error', $build, ['artifact_kind'=>'project_build', 'job_id'=>-3, 'file_count'=>10001,
  'requested_count'=>'3', 'artifact_sha256'=>'nope', 'partial'=>'no', 'file_path'=>'../etc/passwd', 'source'=>'<?php']);
psj_test(!isset($bhostile['job_id'], $bhostile['file_count'], $bhostile['requested_count'], $bhostile['artifact_sha256'], $bhostile['source'], $bhostile['file_path'])
  && $bhostile['partial'] === false && $bhostile['verified'] === false, 'forged build fields are dropped: ' . json_encode($bhostile));
psj_test(coreui_task_journal_proof('x', 'success', $plan, ['artifact_kind'=>'project_build', 'job_id'=>7])['kind'] === 'tool'
  && !isset(coreui_task_journal_proof('x', 'success', ['tool'=>'prun', 'input'=>'x'], ['artifact_kind'=>'project_build', 'job_id'=>7])['job_id']),
  'only a build step carries a build receipt');
psj_test(COREUI_TASK_JOURNAL_PLAN_TOOL === 'plan' && COREUI_TASK_JOURNAL_BUILD_TOOL === 'plan_build'
  && !in_array('plan', COREUI_TASK_JOURNAL_STORE_TOOLS, true) && !in_array('plan_build', COREUI_TASK_JOURNAL_READ_ONLY, true),
  'the plan and build tool names; a build is never a read-only step');

// 3. The plan store's marker on a plan claim: only a valid one is read.
$markerJson = json_encode(['plan'=>$marker + ['markdown'=>'# secret']]);
psj_test(coreui_task_journal_plan_marker($markerJson) === $marker, 'a valid marker, without anything else it carries');
foreach ([
  'later first version' => ['plan_first_version'=>6] + $marker,
  'too large' => ['plan_bytes'=>262145] + $marker,
  'no saves' => ['plan_saves'=>0] + $marker,
  'short id' => ['plan_id'=>'abc'] + $marker,
  'upper-case hash' => ['plan_sha256'=>strtoupper($marker['plan_sha256'])] + $marker,
  'complete as text' => ['plan_complete'=>'true'] + $marker,
  'version as text' => ['plan_version'=>'5'] + $marker,
] as $why => $bad) {
  psj_test(coreui_task_journal_plan_marker(json_encode(['plan'=>$bad])) === null, 'an invalid marker is refused: ' . $why);
}
psj_test(coreui_task_journal_plan_marker(null) === null && coreui_task_journal_plan_marker('{') === null
  && coreui_task_journal_plan_marker(json_encode($marker)) === null, 'no marker without its plan object');

// 3b. 0.9.39: the requested names a build claim records, and the job queue's marker with the writer's job.
$bmarker = ['job_id'=>9, 'requested'=>['index.html', 'style.css', 'main.js']];
psj_test(coreui_task_journal_build_marker(json_encode(['build'=>$bmarker + ['source'=>'<html>']])) === $bmarker,
  'a valid build marker, without anything else it carries');
$many = static fn(int $count): array => array_map(static fn(int $n): string => 'a' . str_repeat('b', 87) . sprintf('%03d', $n) . '.json',
  range(1, $count));
foreach ([
  'no job' => ['job_id'=>0] + $bmarker,
  'job as text' => ['job_id'=>'9'] + $bmarker,
  'no names' => ['requested'=>[]] + $bmarker,
  'a path' => ['requested'=>['../index.html']] + $bmarker,
  'a server file' => ['requested'=>['index.php']] + $bmarker,
  'names as a map' => ['requested'=>['a'=>'index.html']] + $bmarker,
  'a name as a number' => ['requested'=>[7]] + $bmarker,
  'too many names' => ['requested'=>$many(COREUI_TASK_JOURNAL_BUILD_MAX_FILES + 1)] + $bmarker,
] as $why => $bad) {
  psj_test(coreui_task_journal_build_marker(json_encode(['build'=>array_replace($bmarker, $bad)])) === null,
    'an invalid build marker is refused: ' . $why);
}
psj_test(coreui_task_journal_build_marker(null) === null && coreui_task_journal_build_marker(json_encode($bmarker)) === null,
  'no build marker without its build object');
$most = $many(COREUI_TASK_JOURNAL_BUILD_MAX_FILES);
$mostJson = json_encode(['build'=>['job_id'=>PHP_INT_MAX, 'requested'=>$most]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
psj_test(COREUI_TASK_JOURNAL_BUILD_MAX_FILES === 256 && strlen($most[0]) === 96 && coreui_task_journal_build_names($most) === $most
  && coreui_task_journal_build_marker($mostJson) === ['job_id'=>PHP_INT_MAX, 'requested'=>$most] && strlen($mostJson) < 65535,
  'the most and longest names a build may name are all kept on its claim (' . strlen($mostJson) . ' bytes of 65535)');
$GLOBALS['COREUI_TASK_BUILD_FENCE'] = ['uid'=>5, 'session'=>str_repeat('a', 32), 'run'=>str_repeat('b', 32), 'step'=>3,
  'sha256'=>coreui_task_journal_tool_sha($build)];
psj_test(coreui_task_journal_build_fence(5, str_repeat('a', 32), $build) === null, 'a build claim without its names gives no fence');
psj_test(!coreui_task_journal_build_request(5, str_repeat('a', 32), $build, $many(COREUI_TASK_JOURNAL_BUILD_MAX_FILES + 1))
  && !coreui_task_journal_build_request(6, str_repeat('a', 32), $build, $requestedNames = ['index.html', 'main.js'])
  && !coreui_task_journal_build_request(5, str_repeat('a', 32), ['tool'=>'plan_build', 'input'=>'anders'], $requestedNames)
  && !coreui_task_journal_build_request(5, str_repeat('a', 32), ['tool'=>'python', 'input'=>$build['input']], $requestedNames)
  && coreui_task_journal_build_fence(5, str_repeat('a', 32), $build) === null,
  'names are recorded only for the claim of exactly this build, and never more than it may name');
psj_test(coreui_task_journal_build_request(5, str_repeat('a', 32), $build, ['x'=>'index.html', 'y'=>'main.js'])
  && coreui_task_journal_build_fence(5, str_repeat('a', 32), $build) === ['kind'=>'build'] + $GLOBALS['COREUI_TASK_BUILD_FENCE']
  && $GLOBALS['COREUI_TASK_BUILD_FENCE']['requested'] === ['index.html', 'main.js']
  && coreui_task_journal_build_fence(6, str_repeat('a', 32), $build) === null
  && coreui_task_journal_build_fence(5, str_repeat('a', 32), ['tool'=>'plan_build', 'input'=>'anders']) === null
  && coreui_task_journal_py_fence(5, str_repeat('a', 32), ['tool'=>'python', 'input'=>$build['input']]) === null,
  'with its names the build claim gives its fence, only to exactly this build');
unset($GLOBALS['COREUI_TASK_BUILD_FENCE']);

// 4. What a build delivered, and when it counts as verified.
$file = static fn(string $name, string $hash, bool $partial = false): array => ['storage_key'=>'7/' . str_repeat('d', 32), 'name'=>$name,
  'size_bytes'=>10, 'sha256'=>$hash, 'mime_type'=>'text/plain', 'partial'=>$partial];
$hashes = array_map(static fn(int $n): string => hash('sha256', 'file ' . $n), [1, 2, 3, 4]);
$four = [$file('index.html', $hashes[0]), $file('Style.css', $hashes[1]), $file('main.js', $hashes[2]), $file('projekt.zip', $hashes[3])];
$requested = ['index.html', 'style.css', 'main.js'];
$receipt = coreui_native_build_files_receipt(7, $four, $requested);
psj_test($receipt === ['artifact_kind'=>'project_build', 'job_id'=>7, 'file_count'=>4, 'requested_count'=>3, 'missing'=>0,
  'artifact_sha256'=>hash('sha256', "index.html:{$hashes[0]}\nStyle.css:{$hashes[1]}\nmain.js:{$hashes[2]}\nprojekt.zip:{$hashes[3]}"), 'partial'=>false]
  && coreui_native_build_verified($receipt), 'every requested file (names without case) and the ZIP: verified ' . json_encode($receipt));
$short = coreui_native_build_files_receipt(7, array_slice($four, 0, 2), $requested);
psj_test($short['missing'] === 1 && $short['file_count'] === 2 && !coreui_native_build_verified($short), 'a missing requested file: not verified');
$partial = coreui_native_build_files_receipt(7, [$file('index.html', $hashes[0], true)] + $four, $requested);
psj_test($partial['partial'] === true && !coreui_native_build_verified($partial), 'a partial file: not verified');
$empty = coreui_native_build_files_receipt(0, [], $requested);
psj_test($empty['file_count'] === 0 && $empty['artifact_sha256'] === '' && $empty['missing'] === 3 && !coreui_native_build_verified($empty)
  && !coreui_native_build_verified(['job_id'=>0] + $receipt) && !coreui_native_build_verified(['artifact_sha256'=>'x'] + $receipt),
  'no files, no job or no hash: not verified');

// 5. A build's receipt reads only the files of its own request, never the kept files of a resumed run.
$GLOBALS['COREUI_PENDING_ARTIFACTS'] = ['uid'=>5, 'session_id'=>'cs_psj_000000', 'trigger_id'=>9, 'revision'=>0, 'job_id'=>7, 'files'=>$four];
psj_test(coreui_native_build_receipt(5, 'cs_psj_000000', 9, $requested) === $receipt
  && coreui_native_build_receipt(5, 'cs_psj_000000', 10, $requested)['file_count'] === 0
  && coreui_native_build_receipt(6, 'cs_psj_000000', 9, $requested)['file_count'] === 0, 'the pending files of this turn and account');
$GLOBALS['COREUI_RESUMED_ARTIFACTS'] = $GLOBALS['COREUI_PENDING_ARTIFACTS'];
unset($GLOBALS['COREUI_PENDING_ARTIFACTS']);
psj_test(coreui_native_build_receipt(5, 'cs_psj_000000', 9, $requested)['file_count'] === 0
  && coreui_console_artifact_resumed(5, 'cs_psj_000000', 9)['job_id'] === 7 && coreui_console_artifact_resumed(5, 'cs_psj_000000', 10) === null
  && coreui_console_artifact_resumed(6, 'cs_psj_000000', 9) === null && coreui_console_artifact_pending(5, 'cs_psj_000000', 9) === null,
  'kept files are no build result of this request, and only for their own turn');
unset($GLOBALS['COREUI_RESUMED_ARTIFACTS']);

// 6. The run's end: open work with its own reason; a request without a journal claims nothing.
unset($GLOBALS['COREUI_AGENT_TASK_OUTCOME'], $GLOBALS['COREUI_AGENT_TASK_REASON'], $GLOBALS['COREUI_WORK_CONTEXT']);
coreui_native_task_open('plan_incomplete');
psj_test(($GLOBALS['COREUI_AGENT_TASK_OUTCOME'] ?? '') === 'interrupted' && ($GLOBALS['COREUI_AGENT_TASK_REASON'] ?? '') === 'plan_incomplete',
  'an unfinished plan leaves the work open');
unset($GLOBALS['COREUI_AGENT_TASK_OUTCOME'], $GLOBALS['COREUI_AGENT_TASK_REASON']);
foreach (['plan_incomplete', 'build_incomplete'] as $code) {
  psj_test((COREUI_AGENT_RUN_ANSWER_RECEIPTS[$code] ?? null) === ['interrupted', $code] && coreui_agent_run_receipt_code(true, $code) === $code,
    'the run receipt of ' . $code);
}
psj_test(COREUI_AGENT_RUN_ANSWER_RECEIPTS['answer_saved'] === ['completed', null] && coreui_agent_run_receipt_code(false, 'plan_incomplete') === 'answer_saved',
  'only a complete answer completes a run');
$sqlite = new PDO('sqlite::memory:');
psj_test(coreui_native_journal_run($sqlite, 5, 'cs_psj_000000') === '' && coreui_native_step_claim($sqlite, 5, 'cs_psj_000000', 'plan', 'x') === null,
  'without a run of this request no step is claimed (the tools work as before)');

// 7. The wiring.
$read = static fn(string $f): string => (string)file_get_contents($root . '/' . $f);
$native = $read('api/console_native_tools.php');
$apply = substr($native, (int)strpos($native, 'function coreui_native_tool_apply('));
$at = static function (string $needle) use ($apply): int {
  $pos = strpos($apply, $needle);
  psj_test($pos !== false, 'coreui_native_tool_apply has: ' . $needle);
  return (int)$pos;
};
psj_test($at("\$planStep = coreui_native_step_claim(\$pdo,\$uid,\$sessionId,'plan',\$kind . \"\\n\" . \$planText);")
  < $at('$saved = coreui_plan_save($pdo,$uid,$sessionId,$turnId,$planText,$planAppend);'),
  'the plan step is claimed right before its first version');
psj_test($at('if ($planStep === false) return coreui_native_step_refused();') < $at('$saved = coreui_plan_save($pdo,$uid,$sessionId,$turnId,$planText,$planAppend);'),
  'a refused claim saves nothing');
psj_test($at("coreui_native_plan_step_finish(\$pdo,\$uid,\$sessionId,\$planStep,'save_failed');") < $at("    coreui_native_task_open('plan_incomplete');\n      return 'Ich konnte den Markdown-Projektplan"),
  'a failed save finishes the step and leaves the work open');
psj_test($at('$progress = coreui_plan_autorun(') < $at("    coreui_native_plan_step_finish(\$pdo,\$uid,\$sessionId,\$planStep,\n      !\$planDraft ? 'completed'")
  && $at("    coreui_native_plan_step_finish(\$pdo,\$uid,\$sessionId,\$planStep,\n      !\$planDraft ? 'completed'") < $at('coreui_build_intent_select_for_plan('),
  'the plan step ends with the plan (after its continuation), before a build is decided');
psj_test($at("        coreui_native_task_open('plan_incomplete');\n        return 'Ich habe den Projektplan als UNVOLLSTAENDIGEN") > 0,
  'a draft plan leaves the work open');
psj_test($at('$reused = coreui_native_build_reuse($pdo,$uid,$sessionId,$turnId,$request);')
  < $at("\$buildStep = coreui_native_step_claim(\$pdo,\$uid,\$sessionId,'plan_build',\$request);")
  && $at("\$buildStep = coreui_native_step_claim(\$pdo,\$uid,\$sessionId,'plan_build',\$request);") < $at('$response = $build($request);')
  && $at('$response = $build($request);') < $at('$receipt = coreui_native_build_receipt($uid,$sessionId,$turnId,$requestedFiles);')
  && $at('$built = $answered && coreui_native_build_verified($receipt);') < $at("if (!\$built) coreui_native_task_open('build_incomplete');"),
  'a build reuses first, then is claimed, runs, and is verified from its own files');
// 0.9.39: the requested names go on the build claim's fence after the claim and before the writer; without them
// nothing is built, and the project writer's job is queued under that fence (one job, no repair job after it).
psj_test($at("\$buildStep = coreui_native_step_claim(\$pdo,\$uid,\$sessionId,'plan_build',\$request);")
    < $at("if (is_array(\$buildStep) && !coreui_task_journal_build_request(\$uid,\$sessionId,\$buildStep['tool'],\$requestedFiles)) {")
  && $at("if (is_array(\$buildStep) && !coreui_task_journal_build_request(\$uid,\$sessionId,\$buildStep['tool'],\$requestedFiles)) {")
    < $at("      'build not started 0 files',coreui_native_build_files_receipt(0,[],\$requestedFiles));\n    return coreui_native_step_refused();")
  && $at("      'build not started 0 files',coreui_native_build_files_receipt(0,[],\$requestedFiles));\n    return coreui_native_step_refused();")
    < $at('$response = $build($request);')
  && $at("    unset(\$GLOBALS['COREUI_TASK_BUILD_FENCE']); // no job of this request goes under the claim after its receipt")
    > $at('$built = $answered && coreui_native_build_verified($receipt);'),
  'a build records its requested names on the claim before the writer runs, and drops the fence after its receipt');
psj_test(substr_count($apply, "coreui_native_task_open('build_incomplete');") === 3 && substr_count($apply, "coreui_native_task_open('plan_incomplete');") === 3,
  'every unbuilt and every unfinished end leaves the work open');
$store = $read('api/console_plan_store.php');
$save = substr($store, (int)strpos($store, 'function coreui_plan_save('), 2600);
psj_test(($lock = strpos($save, '$prior = coreui_task_journal_plan_lock($pdo,$fence);')) !== false
  && ($insert = strpos($save, '$saved = coreui_plan_insert($pdo,$uid,$sessionId,$turnId,$markdown,$append);')) !== false
  && ($commit = strpos($save, 'coreui_task_journal_plan_commit($pdo,$fence,$prior,$saved,!coreui_plan_is_draft_markdown($saved[\'markdown\']));')) !== false
  && $lock < $insert && $insert < $commit && str_contains($save, "if (\$outer) \$pdo->exec('SAVEPOINT coreui_plan_save');"),
  'a fenced version: lock, insert and marker in one transaction');
$stream = $read('api/console_stream.php');
$takeover = substr($stream, (int)strpos($stream, "\$GLOBALS['COREUI_TASK_RESUME_STEP']=(int)\$takeover['last_step'];"), 900);
psj_test(str_contains($takeover, 'coreui_native_build_restore($pdo,(int)$uid,$sessionId,$agentRunId,$afterId);'),
  'a resumed run attaches the files of its lost worker\'s verified build');
psj_test(str_contains($stream, "if (\$reply === '' && (coreui_console_artifact_pending((int)\$uid, \$sessionId, \$afterId)\n      || coreui_console_artifact_resumed((int)\$uid, \$sessionId, \$afterId))) {"),
  'an empty reply with kept files still names its downloads');
$chat = $read('api/chat.php');
psj_test(str_contains($chat, "      \$buildFence = \$nativeSourceProject && function_exists('coreui_task_journal_build_fence')\n"
    . "        ? coreui_task_journal_build_fence(\$consoleUid, (string)\$consoleSessionId, ['tool'=>'plan_build','input'=>\$userMsg]) : null;\n"
    . "      \$pyRes = ember_py_run(\$pdo, \$pyCode, \$channel, (int)(\$senderChar['user_id'] ?? 0), \$consoleSessionId, \$triggerMessageId,\n"
    . "        \$triggerRevision, \$buildFence);")
  && substr_count($chat, 'coreui_task_journal_build_fence(') === 1
  && str_contains($read('api/console_artifact_store.php'), "    if (\$build) coreui_task_journal_build_commit(\$pdo, \$fence, \$jobId);\n"
    . "    elseif (\$fence !== null) coreui_task_journal_py_commit(\$pdo, \$fence, \$jobId);"),
  'only the native build\'s project writer is queued under the build claim, and the queue records it there');
// 0.9.48: each checked source file of a build is saved in the chat's project at once (the local per-file loop and the
// cloud replies), and a refused step stops the saves of that build. The helper itself: scripts/task-journal-crash-selftest.php.
$localLoop = substr($chat, (int)strpos($chat, '    $sourceSpec = coreui_console_project_request_spec($sourceProjectRequest);'), 30000);
$chatAt = static function (string $hay, string $needle): int {
  $pos = strpos($hay, $needle);
  psj_test($pos !== false, 'api/chat.php has: ' . $needle);
  return (int)$pos;
};
psj_test($chatAt($localLoop, "    \$buildSaves = \$channel === 'console';") < $chatAt($localLoop, '      $sourceFiles[strtolower((string)$name)] = $accepted;')
  && $chatAt($localLoop, '      $sourceFiles[strtolower((string)$name)] = $accepted;')
    < $chatAt($localLoop, "      if (\$buildSaves && \$consoleUid > 0 && is_string(\$consoleSessionId) && \$consoleSessionId !== '') {\n"
      . "        \$saved = coreui_native_build_source_save(\$pdo, \$consoleUid, \$consoleSessionId,\n"
      . "          (string)(\$accepted['name'] ?? \$name), (string)(\$accepted['bytes'] ?? ''));\n"
      . "        if (\$saved['status'] === 'refused') \$buildSaves = false;")
  && substr_count($chat, 'coreui_native_build_source_save(') === 2,
  'a checked file of the local build is saved right after its check; a refused step stops the saves');
$cloud = substr($chat, (int)strpos($chat, '  if ($sourceFirst) {'), 9000);
psj_test(substr_count($cloud, "ember_py_max_code_chars());\n    \$saveSources(\$progress);") === 1
  && substr_count($cloud, "ember_py_max_code_chars());\n      \$saveSources(\$progress);") === 1
  && str_contains($cloud, "if (\$bytes === '' || (\$sourceSaved[\$key] ?? null) === hash('sha256', \$bytes)) continue;")
  && str_contains($cloud, "if (\$saved['status'] === 'refused') { \$sourceSaves = false; return; }")
  && str_contains($cloud, "\$sourceSaves = \$channel === 'console' && \$consoleUid > 0"),
  'each source the cloud replies hold is saved once per content after each reply; a refused step stops the saves');
$saveFn = substr($native, (int)strpos($native, 'function coreui_native_build_source_write('), 4200);
$fnAt = static function (string $needle) use ($saveFn): int {
  $pos = strpos($saveFn, $needle);
  psj_test($pos !== false, 'coreui_native_build_source_write has: ' . $needle);
  return (int)$pos;
};
psj_test($fnAt("\$projectId = coreui_chat_workspace_id(\$pdo, \$uid, \$sessionId);") < $fnAt("\$claim = coreui_native_step_claim(\$pdo, \$uid, \$sessionId, 'pfile_write', \$path . \"\\n\" . \$text);")
  && $fnAt("if (\$claim === null && \$ownRun) return ['status'=>'refused', 'path'=>\$path, 'reason'=>'no_checkpoint'];")
    < $fnAt("\$written = coreui_pfiles_write(\$pdo, \$uid, \$projectId, \$path, \$text, 'build',")
  && $fnAt("['session_id'=>\$sessionId] + (\$fence !== null ? ['task_fence'=>\$fence] : []));")
    < $fnAt('$receipt = coreui_task_journal_store_receipt($pdo, $uid, $sessionId, $claim[\'run\'], $claim[\'step\']);'),
  'a project, then a claim of the running journal, a fenced write as Mara\'s build, then the step ends with the store\'s receipt');
psj_test(coreui_native_build_source_save($sqlite, 5, 'cs_psj_000000', 'index.html', '<p>x</p>') === ['status'=>'skipped', 'reason'=>'no_project'],
  'without a project nothing is saved and no step is claimed');
psj_test(!str_contains($saveFn, 'coreui_pftools_project(') && !str_contains($saveFn, 'coreui_chat_workspace_ensure('),
  'a build saves where the import with the answer does and never creates a chat workspace');
psj_test(str_contains($chat, "?? coreui_console_artifact_resumed(\$uid, (string)\$sessionId, (int)\$replyToId)) : null;")
  && str_contains($chat, "if (\$pendingArtifacts !== null) unset(\$GLOBALS['COREUI_PENDING_ARTIFACTS'], \$GLOBALS['COREUI_RESUMED_ARTIFACTS']);")
  && str_contains($chat, "  // work-loop tool it chose. The loop starts from it; the same first call is not made again.\n  unset(\$GLOBALS['COREUI_PENDING_ARTIFACTS']);\n"),
  'the answer takes kept files only without files of its own; each reply starts without pending files');
$journal = $read('api/console_task_journal.php');
// 0.9.30: the same lines also carry the sandbox command's fence (scripts/task-journal-crash-selftest.php).
// 0.9.33: and the process steps' fence and the reading steps' claim; the claim's kind is a bound parameter.
// 0.9.34: and the version steps' fence.
// 0.9.35: and the goals step's fence.
// 0.9.36: and the Python step's fence.
// 0.9.37: and the image step's fence.
// 0.9.38: and, once the run is interrupted, the browser and research steps bound to their job.
// 0.9.39: and the build step's fence.
psj_test(str_contains($journal, "AND state='claimed' AND (proof_kind IN ('store_fence','store_commit','plan_fence','plan_commit','run_fence','run_commit',\"\n"
    . "      . \"'proc_fence','proc_commit','vcs_fence','vcs_commit','goals_fence','goals_commit','py_fence','py_commit','image_fence','image_commit','build_fence','build_commit','read_claim')\"\n"
    . "      . \$async . \") LIMIT 1\");")
  && str_contains($journal, "\$async=\$q->fetchColumn()==='interrupted' ? \" OR (proof_kind IS NULL AND tool_name IN ('browse','research'))\" : '';")
  && str_contains($journal, "OR (state='error' AND tool_name='plan' AND proof_kind='artifact') \"\n")
  && str_contains($journal, "\"ORDER BY step_no DESC LIMIT 64\");")
  && str_contains($journal, "\$claimKind=\$fenced ? 'store_fence' : (\$planFenced ? 'plan_fence' : (\$runFenced ? 'run_fence'\n"
    . "    : (\$procFenced ? 'proc_fence' : (\$vcsFenced ? 'vcs_fence' : (\$goalsFenced ? 'goals_fence'\n"
    . "    : (\$pyFenced ? 'py_fence' : (\$imageFenced ? 'image_fence' : (\$buildFenced ? 'build_fence'\n"
    . "    : (\$readClaim ? 'read_claim' : null)))))))));")
  && str_contains($journal, "\"SELECT j.run_id,j.user_id,j.session_id,?,?,?,'claimed',? \"")
  && str_contains($journal, '$insert->execute([$step,$tool[\'tool\'],$hash,$claimKind,$run,$uid,$session]);'),
  'the journal fences plan claims, settles them and names them at a resume');
psj_test(str_contains($read('api/console_work_store.php'), "'plans'=>coreui_work_kept_plans(\$pdo, \$uid, \$sessionId, (int)\$turnId),"),
  'a turn without an answer returns its kept plan versions');
$app = $read('js/console-app.js');
psj_test(str_contains($app, "plan_incomplete:'Der Projektplan ist noch nicht vollständig',")
  && str_contains($app, "build_incomplete:'Der Projektbau hat nicht alle Dateien vollständig geliefert'")
  && str_contains($app, '? window.CoreUIArtifacts.render(plans, 0) : null;'), 'the chat shows the reasons and the kept plans');
$events = $read('js/coreui-work-events.js');
psj_test(str_contains($events, "case 'Projektdateien bereits erstellt':") && str_contains($events, "'Projektdateien bereits erstellt':1,"),
  'the reuse is narrated in the first person and folds with the routine steps');
$en = $read('js/coreui-ui-lang-en.js');
foreach (['Der Projektplan ist noch nicht vollständig', 'Der Projektbau hat nicht alle Dateien vollständig geliefert', 'Projektdateien bereits erstellt',
  'Der gesicherte Projektplan bleibt erhalten.', 'Die gesicherten Planversionen bleiben erhalten.',
  'Diese Projektdateien hatte ich in diesem Auftrag schon erstellt. Ich baue sie nicht noch einmal; sie hängen an meiner Antwort.'] as $text) {
  psj_test(str_contains($en, "'" . $text . "':"), 'English: ' . $text);
}

$dbWanted = is_file($root . '/api/config.local.php') || getenv('COREUI_SELFTEST_DB') === '1';
if (!$dbWanted) {
  echo "CoreAI plan step journal: plan and build receipts, the plan store's marker, the build receipt, the run's end and wiring OK (no database here)\n";
  exit(0);
}
require_once $root . '/api/config.php';
require_once $root . '/api/helpers.php';
require_once $root . '/api/db.php';
$pdo = stu_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
psj_test(coreui_agent_run_schema_ready($pdo) && coreui_work_schema_ready($pdo) && coreui_task_journal_schema_ready($pdo)
  && coreui_plan_schema_ready($pdo) && coreui_console_artifact_schema_ready($pdo),
  'migrations for runs, work events, the task journal, plans and artifacts applied');
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
$pdo->beginTransaction();
try {
  $uid = random_int(1500000000, 1900000000);
  $session = 'psj' . bin2hex(random_bytes(6));
  $pdo->prepare('INSERT INTO stu_console_sessions (id,user_id,title,created_at,updated_at) VALUES (?,?,?,NOW(),NOW())')
    ->execute([$session, $uid, 'Plan und Bau']);
  $question = static function (string $text) use ($pdo, $uid, $session): int {
    $pdo->prepare("INSERT INTO stu_chat_messages (channel,session_id,user_id,character_id,character_name,message) "
      . "VALUES ('console',?,?,'user','Tester',?)")->execute([$session, $uid, $text]);
    return (int)$pdo->lastInsertId();
  };
  $newRun = static function (int $turn) use ($pdo, $uid, $session): string {
    $run = bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO stu_console_agent_runs (run_id,user_id,session_id,turn_id,run_key,status) VALUES (?,?,?,?,'base','running')")
      ->execute([$run, $uid, $session, $turn]);
    psj_test(coreui_task_journal_begin($pdo, $uid, $session, $run, $turn, 'chat'), 'the journal of the run begins');
    return $run;
  };
  $context = static function (int $turn, string $run) use ($uid, $session): void {
    $GLOBALS['COREUI_WORK_CONTEXT'] = ['user_id'=>$uid, 'session_id'=>$session, 'turn_id'=>$turn, 'run_key'=>'base', 'agent_run_id'=>$run];
    unset($GLOBALS['COREUI_TASK_RESUME_STEP'], $GLOBALS['COREUI_TASK_PLAN_FENCE'], $GLOBALS['COREUI_AGENT_TASK_OUTCOME'],
      $GLOBALS['COREUI_AGENT_TASK_REASON'], $GLOBALS['COREUI_PENDING_ARTIFACTS'], $GLOBALS['COREUI_RESUMED_ARTIFACTS']);
  };
  $action = static function (string $run, int $step) use ($pdo): array {
    $q = $pdo->prepare('SELECT tool_name,state,proof_kind,proof_json FROM stu_console_task_actions WHERE run_id=? AND step_no=?');
    $q->execute([$run, $step]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row + ['proof'=>json_decode((string)$row['proof_json'], true)] : [];
  };
  $versions = static function () use ($pdo, $uid, $session): int {
    $q = $pdo->prepare('SELECT COUNT(*) FROM stu_console_project_plans WHERE user_id=? AND session_id=?');
    $q->execute([$uid, $session]);
    return (int)$q->fetchColumn();
  };
  $workTitles = static function (int $turn) use ($pdo, $uid, $session): array {
    $q = $pdo->prepare('SELECT title,details_json FROM stu_console_work_events WHERE user_id=? AND session_id=? AND turn_id=? ORDER BY id');
    $q->execute([$uid, $session, $turn]);
    return $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
  };
  $outcome = static fn(): string => (string)($GLOBALS['COREUI_AGENT_TASK_OUTCOME'] ?? '') . '/' . (string)($GLOBALS['COREUI_AGENT_TASK_REASON'] ?? '');

  $turn = $question('Plane und baue meine Homepage');
  $run = $newRun($turn);
  $context($turn, $run);
  psj_test(coreui_native_journal_run($pdo, $uid, $session) === $run && coreui_native_journal_run($pdo, $uid + 1, $session) === ''
    && coreui_native_journal_run($pdo, $uid, 'psjother0000') === '', 'the journal of exactly this request\'s run');

  // A. Fenced versions: each one and the claim's marker are one write; the step is finished from that marker.
  $claim = coreui_native_step_claim($pdo, $uid, $session, 'plan', "PLAN_SAVE\n# Direkt");
  $fence = coreui_task_journal_plan_fence($uid, $session);
  psj_test(is_array($claim) && $claim['step'] === 1 && $claim['run'] === $run && ($GLOBALS['COREUI_TASK_RESUME_STEP'] ?? 0) === 1
    && is_array($fence) && $fence['step'] === 1 && coreui_task_journal_plan_fence($uid + 1, $session) === null
    && ($action($run, 1)['proof_kind'] ?? '') === 'plan_fence', 'the plan step is claimed with a fence');
  $draftMd = COREUI_PLAN_DRAFT_MARKER . "\n\n# Homepage Nordlicht\n\n## Dateien\n- index.html\n- style.css\n- main.js\n";
  $v1 = coreui_plan_save($pdo, $uid, $session, $turn, $draftMd);
  psj_test(coreui_task_journal_plan_receipt($pdo, $uid, $session, $run, 1) === ['plan_first_version'=>$v1['version'], 'plan_version'=>$v1['version'],
    'plan_saves'=>1, 'plan_id'=>$v1['id'], 'plan_sha256'=>$v1['sha256'], 'plan_bytes'=>$v1['byte_size'], 'plan_complete'=>false]
    && $action($run, 1)['proof_kind'] === 'plan_commit' && $action($run, 1)['state'] === 'claimed', 'the first version and its marker');
  $completeMd = "# Homepage Nordlicht\n\n## Dateien\n- index.html\n- style.css\n- main.js\n\n## Abschluss\nFertig geplant.";
  $v2 = coreui_plan_save($pdo, $uid, $session, $turn, $completeMd);
  psj_test(coreui_task_journal_plan_receipt($pdo, $uid, $session, $run, 1) === ['plan_first_version'=>$v1['version'], 'plan_version'=>$v2['version'],
    'plan_saves'=>2, 'plan_id'=>$v2['id'], 'plan_sha256'=>$v2['sha256'], 'plan_bytes'=>$v2['byte_size'], 'plan_complete'=>true]
    && !str_contains((string)$action($run, 1)['proof_json'], 'Nordlicht'), 'the second version moves the marker on; no Markdown in it');
  psj_test(coreui_native_plan_step_finish($pdo, $uid, $session, $claim, 'completed') && !isset($GLOBALS['COREUI_TASK_PLAN_FENCE']), 'the step finishes');
  $done = $action($run, 1);
  psj_test($done['state'] === 'verified' && $done['proof_kind'] === 'artifact' && $done['proof']['artifact_kind'] === 'plan'
    && $done['proof']['plan_version'] === $v2['version'] && $done['proof']['plan_saves'] === 2 && $done['proof']['plan_complete'] === true
    && $done['proof']['plan_stop'] === 'completed' && !str_contains((string)$done['proof_json'], 'Nordlicht'),
    'a complete plan is a verified step: ' . (string)$done['proof_json']);
  psj_test((int)coreui_task_journal_get($pdo, $uid, $session, $run)['last_verified_step'] === 1, 'and a checkpoint');
  $before = $versions();
  $late = '';
  try { coreui_plan_save($pdo, $uid, $session, $turn, '# Zu spaet', false, $fence); } catch (Throwable $e) { $late = $e->getMessage(); }
  psj_test($late === 'task_step_closed' && $versions() === $before, 'a late version of a finished step is refused and leaves nothing');
  $foreign = '';
  try { coreui_plan_save($pdo, $uid, $session, $turn, '# Fremd', false, ['uid'=>$uid + 1] + $fence); } catch (Throwable $e) { $foreign = $e->getMessage(); }
  psj_test($foreign === 'task_step_closed' && $versions() === $before, 'another account\'s fence is refused');
  // Only an open claim takes a version, whatever its proof says: a finished step that carried the store's marker
  // (no path writes one today) is refused as well.
  $pdo->prepare("UPDATE stu_console_task_actions SET proof_kind='plan_commit',proof_json=? WHERE run_id=? AND step_no=1")
    ->execute([json_encode(['plan'=>psj_marker($v2, $v1)]), $run]);
  $closed = '';
  try { coreui_plan_save($pdo, $uid, $session, $turn, '# Zu spaet', false, $fence); } catch (Throwable $e) { $closed = $e->getMessage(); }
  psj_test($closed === 'task_step_closed' && $versions() === $before && $action($run, 1)['state'] === 'verified',
    'a finished step never takes a version, also with the marker on it');
  $pdo->prepare("UPDATE stu_console_task_actions SET proof_kind='artifact',proof_json=? WHERE run_id=? AND step_no=1")
    ->execute([(string)$done['proof_json'], $run]);

  // B. A step that kept only a draft, and one that saved nothing: errors that name what is there.
  $claim2 = coreui_native_step_claim($pdo, $uid, $session, 'plan', "PLAN_SAVE\n# Entwurf");
  $v3 = coreui_plan_save($pdo, $uid, $session, $turn, $draftMd . "\n## Seiten\nStart, Galerie");
  coreui_native_plan_step_finish($pdo, $uid, $session, $claim2, 'model_incomplete');
  $draftStep = $action($run, 2);
  psj_test(is_array($claim2) && $claim2['step'] === 2 && $draftStep['state'] === 'error' && $draftStep['proof']['plan_complete'] === false
    && $draftStep['proof']['plan_version'] === $v3['version'] && $draftStep['proof']['plan_stop'] === 'model_incomplete',
    'a draft is an error receipt of the kept version: ' . (string)$draftStep['proof_json']);
  $claim3 = coreui_native_step_claim($pdo, $uid, $session, 'plan', "PLAN_SAVE\n# Nichts");
  coreui_native_plan_step_finish($pdo, $uid, $session, $claim3, 'save_failed');
  $nothing = $action($run, 3);
  psj_test($nothing['state'] === 'error' && !isset($nothing['proof']['plan_version']) && $nothing['proof']['plan_stop'] === 'save_failed',
    'a step that saved nothing names no version');
  psj_test((int)coreui_task_journal_get($pdo, $uid, $session, $run)['last_verified_step'] === 1, 'neither is a checkpoint');
  $resume = coreui_task_journal_resume_context($pdo, $uid, $session, $run);
  psj_test(str_contains($resume, 'Schritt 1: plan bestaetigt, Planversion v' . $v2['version'] . ' (vollstaendig)')
    && str_contains($resume, 'Schritt 2: plan nur als Entwurf gesichert (Planversion v' . $v3['version'] . ', nicht vollstaendig;')
    && str_contains($resume, 'Schritt 3: plan nicht gespeichert') && !str_contains($resume, 'Nordlicht'),
    'a resumed run reads what the plan steps left: ' . $resume);
  psj_test(coreui_task_journal_next_step($pdo, $uid, $session, $run) === 4 && coreui_task_journal_next_step($pdo, $uid + 1, $session, $run) === 1,
    'the next free step of the run');

  // C. The plan tools themselves, with fake Cores.
  $noBuild = static function (string $task): string { psj_test(false, 'no build may run here'); return ''; };
  $planMd = "# Homepage Polarlicht\n\n## Ziel\nEine ruhige Seite fuer ein Fotostudio mit klarer Struktur und schnellen Ladezeiten.\n\n"
    . "## Dateien\n- index.html\n- style.css\n- main.js\n";
  $answer = coreui_native_tool_apply($pdo, $uid, $session, $turn, "[COREUI_PLAN_SAVE]\n" . $planMd . "\n[/COREUI_PLAN_SAVE]", $noBuild);
  $saved = $action($run, 4);
  psj_test(is_string($answer) && str_contains($answer, 'abgeschlossene Markdown-Version v') && $saved['tool_name'] === 'plan'
    && $saved['state'] === 'verified' && $saved['proof']['plan_saves'] === 1 && $outcome() === '/', 'PLAN_SAVE: one verified step, the run stays complete');
  $calls = 0;
  $failing = static function (string $prompt) use (&$calls): array { $calls++; return ['text'=>'', 'ok'=>false]; };
  $answer = coreui_native_tool_apply($pdo, $uid, $session, $turn, "[COREUI_PLAN_SAVE]\n" . $planMd . "\n## Seiten\nStart\n[/COREUI_PLAN_SAVE]",
    $noBuild, true, $failing, '');
  $cut = $action($run, 5);
  psj_test(is_string($answer) && str_contains($answer, 'UNVOLLSTAENDIGEN Markdown-Entwurf') && $calls >= 1 && $cut['state'] === 'error'
    && $cut['proof']['plan_complete'] === false && preg_match('/^[a-z_]{1,40}$/D', (string)$cut['proof']['plan_stop']) === 1
    && $cut['proof']['plan_stop'] !== 'completed' && $outcome() === 'interrupted/plan_incomplete',
    'a cut-off plan: an error step that keeps its draft, the run ends as open work: ' . (string)$cut['proof_json']);
  $context($turn, $run);
  // A plan is complete with an outline of at least 300 bytes (coreui_plan_has_outline).
  $completing = static fn(string $prompt): array => ['text'=>"## Abschluss\nDie Seite bekommt eine Galerie mit zwoelf Bildern, ein "
    . "Kontaktformular mit Pflichtfeldern, eine kurze Anfahrt mit Karte und eine Seite fuer Preise und Pakete.\n[COREUI_PLAN_COMPLETE]", 'ok'=>true];
  $answer = coreui_native_tool_apply($pdo, $uid, $session, $turn, "[COREUI_PLAN_CONTINUE]\nGespeicherten Entwurf fortsetzen\n[/COREUI_PLAN_CONTINUE]",
    $noBuild, false, $completing, '');
  $continued = $action($run, 6);
  $latest = coreui_plan_latest($pdo, $uid, $session);
  psj_test(is_string($answer) && str_contains($answer, 'abgeschlossene Markdown-Version v') && $continued['state'] === 'verified'
    && $continued['proof']['plan_saves'] === 2 && $continued['proof']['plan_version'] === (int)$latest['version']
    && $continued['proof']['plan_first_version'] === (int)$latest['version'] - 1 && !coreui_plan_is_draft_markdown((string)$latest['markdown'])
    && $outcome() === '/', 'PLAN_CONTINUE: the copy and the completion are one verified step: ' . (string)$continued['proof_json']);
  $answer = coreui_native_tool_apply($pdo, $uid, $session, $turn, "[COREUI_PLAN_CONTINUE]\nGespeicherten Entwurf fortsetzen\n[/COREUI_PLAN_CONTINUE]",
    $noBuild, false, $completing, '');
  psj_test(is_string($answer) && coreui_task_journal_next_step($pdo, $uid, $session, $run) === 7, 'continuing a complete plan saves nothing and claims nothing');

  // D. The build: claimed, verified from the writer's own files, reused and restored, never built twice.
  $makeJob = static function (array $files) use ($pdo, $uid, $session, $turn, $work): int {
    $pdo->prepare("INSERT INTO stu_ember_py_jobs (status,code,channel,recipient_uid,session_id,trigger_message_id,trigger_revision) "
      . "VALUES ('done','print(1)','console',?,?,?,0)")->execute([$uid, $session, $turn]);
    $job = (int)$pdo->lastInsertId();
    mkdir($work . '/artifacts/' . $job, 0700, true);
    $manifest = [];
    foreach ($files as $name => $bytes) {
      $key = $job . '/' . bin2hex(random_bytes(16));
      file_put_contents($work . '/artifacts/' . $key, $bytes);
      $manifest[] = ['storage_key'=>$key, 'name'=>$name, 'size_bytes'=>strlen($bytes), 'sha256'=>hash('sha256', $bytes),
        'mime_type'=>'text/plain', 'partial'=>false];
    }
    $pdo->prepare('UPDATE stu_ember_py_jobs SET artifacts_json=? WHERE id=?')->execute([json_encode(['version'=>1, 'files'=>$manifest]), $job]);
    return $job;
  };
  $writer = ['calls'=>0, 'files'=>[], 'throw'=>false, 'jobs'=>[]];
  $builder = static function (string $task) use (&$writer, $makeJob, $pdo, $uid, $session, $turn): string {
    $writer['calls']++;
    psj_test(str_contains($task, '[COREUI_PLANUNGSKONTEXT]') && str_contains($task, 'index.html, style.css, main.js'), 'the writer gets the plan\'s files');
    if ($writer['throw']) throw new RuntimeException('writer_failed');
    $job = $makeJob($writer['files']);
    $writer['jobs'][] = $job;
    $GLOBALS['COREUI_PENDING_ARTIFACTS'] = coreui_console_artifact_prepare_job($pdo, $uid, $session, $turn, 0, $job);
    return 'Die Datei ist erstellt und steht unten als echter Download bereit.';
  };
  $buildCall = "[COREUI_PROJECT_BUILD]\nSetze den gespeicherten Plan um.\n[/COREUI_PROJECT_BUILD]";
  $sources = ['index.html'=>'<!doctype html><title>Polarlicht</title>', 'style.css'=>'body{margin:0}', 'main.js'=>'console.log(1);',
    'projekt.zip'=>'PK zip bytes'];
  $requestedFiles = [];
  coreui_native_tool_build_request($pdo, $uid, $session, 'Setze den gespeicherten Plan um.', $requestedFiles);
  psj_test($requestedFiles === ['index.html', 'style.css', 'main.js'], 'the build request names the plan\'s files: ' . json_encode($requestedFiles));
  $context($turn, $run);
  $writer['files'] = array_diff_key($sources, ['main.js'=>1]);
  $answer = coreui_native_tool_apply($pdo, $uid, $session, $turn, $buildCall, $builder);
  $incomplete = $action($run, 7);
  psj_test($writer['calls'] === 1 && $incomplete['tool_name'] === 'plan_build' && $incomplete['state'] === 'error'
    && $incomplete['proof']['file_count'] === 3 && $incomplete['proof']['requested_count'] === 3 && $outcome() === 'interrupted/build_incomplete',
    'a build without main.js: an error step, the run ends as open work: ' . (string)$incomplete['proof_json'] . ' ' . (string)$answer);
  $context($turn, $run);
  $writer['files'] = $sources;
  $answer = coreui_native_tool_apply($pdo, $uid, $session, $turn, $buildCall, $builder);
  $verified = $action($run, 8);
  $firstJob = end($writer['jobs']);
  $firstFiles = coreui_console_artifact_pending($uid, $session, $turn)['files'] ?? [];
  psj_test($writer['calls'] === 2 && $answer === 'Die Datei ist erstellt und steht unten als echter Download bereit.' && $verified['state'] === 'verified'
    && $verified['proof']['job_id'] === $firstJob && $verified['proof']['file_count'] === 4 && $verified['proof']['partial'] === false
    && $verified['proof']['artifact_sha256'] === coreui_native_build_files_receipt($firstJob, $firstFiles, [])['artifact_sha256'] && $outcome() === '/',
    'a complete build: a verified step with its job and files: ' . (string)$verified['proof_json']);
  psj_test(coreui_task_journal_builds($pdo, $uid, $session, $run) === [['step'=>8, 'job_id'=>$firstJob, 'file_count'=>4,
    'artifact_sha256'=>$verified['proof']['artifact_sha256']]] && coreui_task_journal_builds($pdo, $uid + 1, $session, $run) === [],
    'the run\'s verified builds, of this account only');
  $context($turn, $run);
  $answer = coreui_native_tool_apply($pdo, $uid, $session, $turn, $buildCall, $builder);
  $kept = coreui_console_artifact_resumed($uid, $session, $turn);
  $reuse = array_values(array_filter($workTitles($turn), static fn(array $e): bool => $e['title'] === 'Projektdateien bereits erstellt'));
  psj_test($writer['calls'] === 2 && is_string($answer) && str_contains($answer, 'Ich stelle dieselben 4 Dateien erneut zum Download bereit')
    && is_array($kept) && $kept['job_id'] === $firstJob && $kept['files'] === $firstFiles && coreui_console_artifact_pending($uid, $session, $turn) === null
    && coreui_task_journal_next_step($pdo, $uid, $session, $run) === 9 && count($reuse) === 1
    && (json_decode((string)$reuse[0]['details_json'], true)['reason'] ?? '') === 'build_reused' && $outcome() === '/',
    'the same build request again: its verified files are reused, nothing is built or claimed');
  $context($turn, $run);
  $answer = coreui_native_tool_apply($pdo, $uid, $session, $turn, "[COREUI_PROJECT_BUILD]\nBitte jetzt umsetzen.\n[/COREUI_PROJECT_BUILD]", $builder);
  $secondJob = end($writer['jobs']);
  psj_test($writer['calls'] === 3 && $action($run, 9)['state'] === 'verified' && $secondJob !== $firstJob, 'another build request is built (reuse is per request)');
  unset($GLOBALS['COREUI_PENDING_ARTIFACTS'], $GLOBALS['COREUI_RESUMED_ARTIFACTS']);
  psj_test(coreui_native_build_restore($pdo, $uid, $session, $run, $turn) === 4
    && coreui_console_artifact_resumed($uid, $session, $turn)['job_id'] === $secondJob, 'a resume restores the files of the last verified build');
  $tamper = static function (int $job) use ($pdo, $work): void {
    $q = $pdo->prepare('SELECT artifacts_json FROM stu_ember_py_jobs WHERE id=?');
    $q->execute([$job]);
    $key = json_decode((string)$q->fetchColumn(), true)['files'][0]['storage_key'];
    file_put_contents($work . '/artifacts/' . $key, 'changed bytes');
  };
  // A job that ended as an error delivers partial files only: they are no verified build.
  $pdo->prepare("UPDATE stu_ember_py_jobs SET status='error' WHERE id=?")->execute([$secondJob]);
  unset($GLOBALS['COREUI_RESUMED_ARTIFACTS']);
  psj_test(coreui_native_build_restore($pdo, $uid, $session, $run, $turn) === 4
    && coreui_console_artifact_resumed($uid, $session, $turn)['job_id'] === $firstJob, 'partial files: the earlier build is restored');
  $pdo->prepare("UPDATE stu_ember_py_jobs SET status='done' WHERE id=?")->execute([$secondJob]);
  // The job's manifest now names another file in place of one it delivered (its bytes match the manifest):
  // the files no longer match the build's receipt, so the earlier verified build is restored.
  $q = $pdo->prepare('SELECT artifacts_json FROM stu_ember_py_jobs WHERE id=?');
  $q->execute([$secondJob]);
  $manifest = json_decode((string)$q->fetchColumn(), true);
  $other = $secondJob . '/' . bin2hex(random_bytes(16));
  file_put_contents($work . '/artifacts/' . $other, 'other bytes');
  $manifest['files'][0] = ['storage_key'=>$other, 'size_bytes'=>11, 'sha256'=>hash('sha256', 'other bytes')] + $manifest['files'][0];
  $pdo->prepare('UPDATE stu_ember_py_jobs SET artifacts_json=? WHERE id=?')->execute([json_encode($manifest), $secondJob]);
  unset($GLOBALS['COREUI_RESUMED_ARTIFACTS']);
  psj_test(coreui_native_build_restore($pdo, $uid, $session, $run, $turn) === 4
    && coreui_console_artifact_resumed($uid, $session, $turn)['job_id'] === $firstJob, 'other files than the receipt names: the earlier build is restored');
  $tamper($firstJob);
  unset($GLOBALS['COREUI_RESUMED_ARTIFACTS']);
  // A changed file of the earlier one (its bytes no longer match its manifest) leaves none.
  psj_test(coreui_native_build_restore($pdo, $uid, $session, $run, $turn) === 0 && coreui_console_artifact_resumed($uid, $session, $turn) === null
    && coreui_native_build_restore($pdo, $uid + 1, $session, $run, $turn) === 0, 'no kept build matches its receipt: nothing is restored');
  $context($turn, $run);
  $writer['throw'] = true;
  $log = ini_set('error_log', '/dev/null');
  $answer = coreui_native_tool_apply($pdo, $uid, $session, $turn, $buildCall, $builder);
  ini_set('error_log', is_string($log) ? $log : '');
  psj_test($writer['calls'] === 4 && is_string($answer) && str_contains($answer, 'Es wird kein Download vorgetaeuscht.')
    && $action($run, 10)['state'] === 'error' && $outcome() === 'interrupted/build_incomplete',
    'a changed build is not reused; a failing writer: an error step and open work');
  $writer['throw'] = false;

  // E. A claim that is refused saves nothing and builds nothing.
  $turn2 = $question('Plane meine Seite');
  $run2 = $newRun($turn2);
  $pdo->prepare('UPDATE stu_console_agent_runs SET cancel_requested_at=NOW(3) WHERE run_id=?')->execute([$run2]);
  $context($turn2, $run2);
  $before = $versions();
  $answer = coreui_native_tool_apply($pdo, $uid, $session, $turn2, "[COREUI_PLAN_SAVE]\n" . $planMd . "\n[/COREUI_PLAN_SAVE]", $noBuild);
  psj_test(is_string($answer) && str_contains($answer, 'nicht sicher im Auftragsjournal vormerken') && $versions() === $before
    && $outcome() === 'interrupted/task_incomplete'
    && in_array('Projektwerkzeug ohne sicheren Checkpoint gestoppt', array_column($workTitles($turn2), 'title'), true),
    'a refused plan claim: no version, the run ends as open work');
  $context($turn2, $run2);
  $answer = coreui_native_tool_apply($pdo, $uid, $session, $turn2, $buildCall, $builder);
  psj_test($writer['calls'] === 4 && is_string($answer) && str_contains($answer, 'nichts gebaut') && $outcome() === 'interrupted/task_incomplete',
    'a refused build claim: the writer never runs');
  // Without a run of this request the tools work as before (no receipt, no claim).
  unset($GLOBALS['COREUI_WORK_CONTEXT'], $GLOBALS['COREUI_TASK_PLAN_FENCE']);
  $answer = coreui_native_tool_apply($pdo, $uid, $session, $turn2, "[COREUI_PLAN_SAVE]\n" . $planMd . "\n[/COREUI_PLAN_SAVE]", $noBuild);
  $count = $pdo->prepare('SELECT COUNT(*) FROM stu_console_task_actions WHERE run_id=?');
  $count->execute([$run2]);
  psj_test(is_string($answer) && str_contains($answer, 'abgeschlossene Markdown-Version') && $versions() === $before + 1 && (int)$count->fetchColumn() === 0,
    'without a journal the plan is saved as before');

  // F. A turn whose run ended without an answer keeps its plan versions as downloads.
  $lostTurn = $question('Plane meine Seite neu');
  $pdo->prepare("INSERT INTO stu_console_agent_runs (run_id,user_id,session_id,turn_id,run_key,status,error_code) "
    . "VALUES (?,?,?,?,'base','interrupted','plan_incomplete')")->execute([bin2hex(random_bytes(16)), $uid, $session, $lostTurn]);
  $p1 = coreui_plan_save($pdo, $uid, $session, $lostTurn, $draftMd);
  $p2 = coreui_plan_save($pdo, $uid, $session, $lostTurn, $draftMd . "\n## Seiten\nStart");
  $plans = coreui_work_failed_turns($pdo, $uid, $session, [$lostTurn])[$lostTurn]['plans'] ?? null;
  psj_test(is_array($plans) && array_column($plans, 'id') === [$p1['id'], $p2['id']], 'the lost turn shows its versions oldest first: ' . json_encode($plans));
  psj_test($plans[1] === ['id'=>$p2['id'], 'name'=>'projektplan-v' . $p2['version'] . '.md', 'mime_type'=>'text/markdown',
    'size_bytes'=>$p2['byte_size'], 'sha256'=>$p2['sha256'], 'partial'=>false, 'available'=>true, 'kind'=>'plan'],
    'in the shape of an answer\'s plan download');
  $pdo->prepare('UPDATE stu_console_project_plans SET response_message_id=? WHERE id=?')->execute([999999999, $p1['id']]);
  psj_test(array_column(coreui_work_failed_turns($pdo, $uid, $session, [$lostTurn])[$lostTurn]['plans'], 'id') === [$p2['id']],
    'a version an answer took is not shown again');
  psj_test(coreui_work_failed_turns($pdo, $uid + 1, $session, [$lostTurn]) === [] && coreui_work_kept_plans($pdo, $uid + 1, $session, $lostTurn) === []
    && coreui_work_kept_plans($pdo, $uid, $session, $turn2) !== [] && coreui_work_kept_plans($pdo, $uid, $session, 0) === [],
    'scoped by account and turn');
  $pdo->prepare("INSERT INTO stu_chat_messages (channel,session_id,user_id,character_id,character_name,message,reply_to_id) "
    . "VALUES ('console',?,?,'ember','Mara','Hier ist dein Plan.',?)")->execute([$session, $uid, $lostTurn]);
  psj_test(coreui_work_failed_turns($pdo, $uid, $session, [$lostTurn]) === [], 'an answered turn has no failed row');
} finally {
  if ($pdo->inTransaction()) $pdo->rollBack();
  $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
  unset($GLOBALS['COREUI_WORK_CONTEXT']);
}
echo "CoreAI plan step journal: fenced plan versions, journaled plan and build steps, a verified build reused and restored, "
  . "a refused claim and the plans of a turn without an answer OK (database)\n";
