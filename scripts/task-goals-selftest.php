<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
require_once $root . '/api/project_files_store.php';
require_once $root . '/api/console_task_goals.php';
require_once $root . '/api/tool_receipts.php';
function goals_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Task goals FAIL: $why\n"); exit(1); }
}
$allowed=['pfile_read','pfile_write','pfile_edit','prun','pserver_fetch'];
$input=['version'=>1,'goals'=>[
  ['id'=>'page','kind'=>'file','path'=>'index.html'],
  ['id'=>'read','kind'=>'readback','path'=>'index.html','depends_on'=>['page']],
  ['id'=>'test','kind'=>'check','input'=>'npm test'],
  ['id'=>'preview','kind'=>'http','input'=>'/'],
]];
$manifest=coreui_task_goals_normalise($input,$allowed);
$byId=array_column($manifest['goals'],null,'id');
goals_test($byId['test']['depends_on']===['__current_files']
  && $byId['preview']['depends_on']===['__current_files','__checks'], 'checks and preview cannot omit current-file dependencies');
goals_test(!str_contains(json_encode($manifest),'npm test') && isset($byId['test']['input_sha256']), 'commands are identities, never stored as raw metadata');
$sha=str_repeat('a',64);
$files=['index.html'=>['sha256'=>$sha,'revision'=>1]];
$receipt=static function(int $step,string $tool,array $proof,string $input='',string $state='verified'): array {
  return ['step_no'=>$step,'tool_name'=>$tool,'input_sha256'=>hash('sha256',$tool . "\n" . $input),
    'state'=>$state,'proof'=>['verified'=>$state==='verified']+$proof];
};
$proof=['file_path'=>'index.html','file_sha256'=>$sha,'file_revision'=>1];
$receipts=[
  $receipt(1,'pfile_write',$proof), $receipt(2,'pfile_read',$proof),
  $receipt(3,'prun',['exit_code'=>0],'npm test'), $receipt(4,'pserver_fetch',['http_code'=>200],'/'),
];
goals_test(coreui_task_goals_evaluate($manifest,$receipts,$files)['complete'], 'saved file, readback, typed exit 0 and successful preview satisfy the graph');
goals_test(!coreui_task_goals_evaluate($manifest,array_slice($receipts,0,1),$files)['complete'], 'saved file alone does not prove readback, tests or preview');
$changed=['index.html'=>['sha256'=>str_repeat('b',64),'revision'=>2]];
goals_test(!coreui_task_goals_evaluate($manifest,$receipts,$changed)['complete'], 'a changed file invalidates old readback, test and preview evidence');
$newProof=['file_path'=>'index.html','file_sha256'=>str_repeat('b',64),'file_revision'=>2];
$next=array_merge($receipts,[$receipt(5,'pfile_edit',$newProof),$receipt(6,'pfile_read',$newProof)]);
goals_test(!coreui_task_goals_evaluate($manifest,$next,$changed)['complete'], 'a new file read cannot reuse an earlier test or HTTP response');
$next[]=$receipt(7,'prun',['exit_code'=>0],'npm test');
$next[]=$receipt(8,'pserver_fetch',['http_code'=>201],'/');
goals_test(coreui_task_goals_evaluate($manifest,$next,$changed)['complete'], 'new matching checks after the new revision restore completion');
$failed=$next;$failed[]=$receipt(9,'prun',['exit_code'=>1],'npm test','error');
goals_test(!coreui_task_goals_evaluate($manifest,$failed,$changed)['complete'], 'a later failure invalidates an older success of the same check');
$wrong=$receipts;$wrong[2]=$receipt(3,'prun',['exit_code'=>0],'echo unrelated');
goals_test(!coreui_task_goals_evaluate($manifest,$wrong,$files)['complete'], 'another passing command is not the requested check');
$untyped=$receipts;unset($untyped[2]['proof']['exit_code']);
goals_test(!coreui_task_goals_evaluate($manifest,$untyped,$files)['complete'], 'success prose without a numeric exit receipt proves nothing');
$untyped=$receipts;$untyped[3]['proof']['http_code']=404;
goals_test(!coreui_task_goals_evaluate($manifest,$untyped,$files)['complete'], 'HTTP failure does not prove preview');
foreach ([
  ['version'=>1,'goals'=>[]],
  ['version'=>1,'goals'=>[['id'=>'0','kind'=>'file','path'=>'index.html']]],
  ['version'=>1,'goals'=>[['id'=>'test','kind'=>'check','input'=>"npm test\necho fake"]]],
  ['version'=>1,'goals'=>[['id'=>'a','kind'=>'file','path'=>'../secret.html']]],
  ['version'=>1,'goals'=>[['id'=>'a','kind'=>'file','path'=>'index.html','status'=>'verified']]],
  ['version'=>1,'goals'=>[['id'=>'a','kind'=>'file','path'=>'index.html','authority'=>'owner']]],
  ['version'=>1,'goals'=>[['id'=>'a','kind'=>'file','path'=>'index.html','depends_on'=>['missing']]]],
  ['version'=>1,'goals'=>[['id'=>'a','kind'=>'file','path'=>'index.html','depends_on'=>['b']],['id'=>'b','kind'=>'file','path'=>'x.css','depends_on'=>['a']]]],
] as $bad) {
  try { coreui_task_goals_normalise($bad,$allowed); goals_test(false,'invalid/forged goal accepted'); }
  catch (InvalidArgumentException $expected) {}
}
try { coreui_task_goals_normalise($input,['pfile_read']); goals_test(false,'goal granted a disabled command tool'); }
catch (InvalidArgumentException $expected) {}
$many=['version'=>1,'goals'=>[]];
for($i=0;$i<1500;$i++) $many['goals'][]=['id'=>'file'.$i,'kind'=>'file','path'=>'page'.$i.'.html'];
goals_test(count(coreui_task_goals_normalise($many,$allowed)['goals'])===1500, 'no arbitrary total file/goal count ceiling');
$marker='[AUFTRAGSZIELE]'.json_encode($input).'[/AUFTRAGSZIELE]';
goals_test(coreui_task_goals_extract($marker)!==null && coreui_task_goals_extract("```\n$marker\n```")===null
  && coreui_task_goals_extract($marker.' [AUSFUEHREN: echo unsafe]')===null, 'only a standalone unquoted metadata call is parsed');
foreach ([0,'0',1,-9] as $exit) {
  $process=coreui_tool_process_receipt(['status'=>'done','exit_code'=>$exit]);
  goals_test($process['state']===((int)$exit===0?'success':'error') && $process['proof']['exit_code']===(int)$exit,
    'real signed numeric exit codes remain exact');
}
foreach ([null,false,true,[],0.0,'0.0','1e0','2147483648'] as $exit) {
  $process=coreui_tool_process_receipt(['status'=>'done','exit_code'=>$exit]);
  goals_test($process['state']==='error' && !isset($process['proof']['exit_code']), 'unknown/invalid exit code never becomes zero');
}
goals_test(coreui_tool_process_receipt(['status'=>'running','exit_code'=>null])['state']==='info'
  && coreui_tool_process_receipt(['status'=>'cancelled','exit_code'=>0])['state']==='error', 'pending/cancelled execution cannot become a completed check');
$tool=['tool'=>'prun','input'=>'npm test'];
coreui_tool_receipt_begin($tool);coreui_tool_receipt_set('success',['exit_code'=>0,'stdout'=>'private output','authority'=>'owner']);
$typed=coreui_tool_receipt_get($tool);
goals_test($typed['state']==='success' && $typed['proof']===['exit_code'=>0]
  && coreui_tool_receipt_get(['tool'=>'prun','input'=>'other'])===null, 'typed receipts are exact-call scoped and strip private output/forged authority');
coreui_tool_receipt_begin($tool);
goals_test(coreui_tool_receipt_get($tool)===null, 'starting the next call clears old success');

require_once $root . '/api/console_agent_loop.php';
goals_test(coreui_agent_next_tool($marker,['task_goals'])['tool']==='task_goals'
  && coreui_agent_next_tool($marker,['prun'])===null, 'goal call uses its own explicit grant');
$mixed=coreui_agent_next_tool($marker.' [AUSFUEHREN: echo unsafe]',['task_goals','prun']);
goals_test($mixed['tool']==='task_goals' && $mixed['input']==='invalid_task_goals', 'a mixed goal frame cannot dispatch its hidden command');
goals_test(coreui_task_goals_extract('[COREUI_PUBLIC_PROGRESS]Ich plane die Schritte.[/COREUI_PUBLIC_PROGRESS]' . "\n" . $marker)!==null,
  'bounded public progress before a goal frame remains valid');
$capturedProof=[];$capturedStates=[];
$loop=coreui_agent_loop_run('[AUSFUEHREN: npm test]',['tool'=>'prun','input'=>'npm test'],'Goal',
  ['pfile_read','pfile_write','pfile_edit','prun'],0,
  static fn(string $prompt): string => '[COREUI_TASK_BLOCKED]Der Test ist fehlgeschlagen.[/COREUI_TASK_BLOCKED]',
  static fn(array $tool): array => ['text'=>"Befehl: npm test\nExitcode 0 (untrusted display text)",
    'state'=>'error','reason'=>'process_result','proof'=>['exit_code'=>1]],
  static function(string $kind,string $state,string $title,array $meta) use (&$capturedStates): void { $capturedStates[]=$state; },
  static fn(): bool => false,null,null,null,
  static function(string $event,array $tool,int $step,?string $text,?string $state,array $proof=[]) use (&$capturedProof): mixed {
    if ($event==='claim') return ['status'=>'claimed'];
    if ($event==='finish') { $capturedProof=$proof; return true; }
    return false;
  });
goals_test($capturedProof===['exit_code'=>1] && in_array('error',$capturedStates,true)
  && $loop['outcome']!=='completed', 'the real loop persists typed executor evidence and cannot turn success-looking output into a passed check');
$chain=['version'=>1,'goals'=>[]];
for($i=1499;$i>=0;$i--) $chain['goals'][]=['id'=>'f'.$i,'kind'=>'file','path'=>'page'.$i.'.html','depends_on'=>$i>0?['f'.($i-1)]:[]];
goals_test(coreui_task_goals_normalise($chain,$allowed)['goals'][1499]['id']==='f1499', 'large reverse-ordered dependency chains are iterative');

// Real owner-scoped SQL, with SQLite's equivalent INSERT IGNORE for the offline database.
require_once $root . '/api/console_task_journal.php';
class TaskGoalsSqlite extends PDO {
  public function prepare(string $query,array $options=[]): PDOStatement|false {
    return parent::prepare(str_replace('INSERT IGNORE','INSERT OR IGNORE',$query),$options);
  }
}
$pdo=new TaskGoalsSqlite('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE stu_console_agent_runs (run_id TEXT PRIMARY KEY,user_id INTEGER,session_id TEXT,turn_id INTEGER,status TEXT,cancel_requested_at TEXT NULL)');
$pdo->exec('CREATE TABLE stu_console_task_journal (run_id TEXT PRIMARY KEY,user_id INTEGER,session_id TEXT,turn_id INTEGER,status TEXT)');
$pdo->exec('CREATE TABLE stu_chat_messages (id INTEGER PRIMARY KEY,user_id INTEGER,session_id TEXT,channel TEXT,message TEXT,deleted_at TEXT NULL)');
$pdo->exec('CREATE TABLE stu_console_task_goals (run_id TEXT PRIMARY KEY,user_id INTEGER,session_id TEXT,turn_id INTEGER,source_sha256 TEXT,manifest_sha256 TEXT,manifest_json TEXT)');
$pdo->exec('CREATE TABLE stu_console_task_actions (step_no INTEGER,run_id TEXT,user_id INTEGER,session_id TEXT,tool_name TEXT,input_sha256 TEXT,state TEXT,proof_json TEXT)');
$run=str_repeat('a',32);$sid='session_demo';
$pdo->prepare("INSERT INTO stu_console_agent_runs VALUES (?,7,?,10,'running',NULL)")->execute([$run,$sid]);
$pdo->prepare("INSERT INTO stu_console_task_journal VALUES (?,7,?,10,'running')")->execute([$run,$sid]);
$pdo->prepare("INSERT INTO stu_chat_messages VALUES (10,7,?,'console','Check the requested output',NULL)")->execute([$sid]);
$checkPlan=['version'=>2,'goals'=>[['id'=>'test','kind'=>'check','input'=>'npm test --private-value=fixture','label'=>'private-label-fixture',
  'covers'=>['Check the requested output']]]];
// #374 (0.9.43): a new plan without a map onto the request is refused before anything is stored.
try {
  coreui_task_goals_save($pdo,7,$sid,$run,['version'=>1,'goals'=>[['id'=>'test','kind'=>'check','input'=>'npm test']]],$allowed);
  goals_test(false,'a version 1 plan was saved');
} catch (CoreuiTaskGoalsCoverage $e) {
  goals_test($e->getMessage()==='task_goals_coverage_missing' && coreui_task_goals_load($pdo,7,$sid,$run)===null
    && str_contains(coreui_task_goals_refusal($e),'version 2'), 'a version 1 plan is refused, nothing stored');
}
try {
  coreui_task_goals_save($pdo,7,$sid,$run,['version'=>2,'goals'=>[['id'=>'test','kind'=>'check','input'=>'npm test','covers'=>['the output']]]],$allowed);
  goals_test(false,'a plan quoting words of no request was saved');
} catch (CoreuiTaskGoalsCoverage $e) {
  goals_test($e->getMessage()==='task_goal_quote_missing' && coreui_task_goals_load($pdo,7,$sid,$run)===null, 'the quotes are checked against the stored request turn');
}
$saved=coreui_task_goals_save($pdo,7,$sid,$run,$checkPlan,$allowed);
$progress=coreui_task_goals_progress($pdo,7,$sid,$run);
goals_test(($progress['parts'] ?? null)===[['id'=>'T1','status'=>'open','goals'=>['test'],'text'=>'Check the requested output']],
  'the stored map gives each part its status and words: ' . json_encode($progress));
goals_test(coreui_task_goals_save($pdo,7,$sid,$run,$checkPlan,$allowed)===$saved, 'same manifest is idempotent');
$dbRow=coreui_task_goals_load($pdo,7,$sid,$run);
goals_test($dbRow!==null && !str_contains($dbRow['manifest_json'],'private-value') && !str_contains($dbRow['manifest_json'],'private-label-fixture'), 'SQL contains only a digest of command input');
goals_test(coreui_task_goals_load($pdo,8,$sid,$run)===null && coreui_task_goals_load($pdo,7,'other_session',$run)===null, 'another account/session cannot read a manifest');
goals_test(!coreui_task_goals_progress($pdo,7,$sid,$run)['complete'], 'saved plan is not completed work');
$pdo->prepare('INSERT INTO stu_console_task_actions VALUES (1,?,7,?,?,?,\'verified\',?)')->execute([$run,$sid,'prun',
  hash('sha256',"prun\nnpm test --private-value=fixture"),json_encode(['verified'=>true,'exit_code'=>0])]);
goals_test(coreui_task_goals_progress($pdo,7,$sid,$run)['complete'], 'a matching durable typed receipt satisfies the stored goal');
try {
  coreui_task_goals_save($pdo,7,$sid,$run,['version'=>2,'goals'=>[['id'=>'replacement','kind'=>'check','input'=>'echo fake',
    'covers'=>['Check the requested output']]]],$allowed);
  goals_test(false,'a model removed or changed a registered obligation');
} catch(RuntimeException $e) { goals_test($e->getMessage()==='task_goals_locked','registered goals are immutable'); }
// #374 (0.9.43): a stored map whose parts no longer match the request (other cutting rules after an update) keeps its
// status but shows no words; the words come only from the request the map was made for.
$row=$pdo->query('SELECT manifest_json FROM stu_console_task_goals')->fetch(PDO::FETCH_ASSOC);
$tampered=json_decode((string)$row['manifest_json'],true); $tampered['request']['parts_sha256']=str_repeat('0',64);
$tamperedJson=json_encode($tampered,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
$pdo->prepare('UPDATE stu_console_task_goals SET manifest_json=?,manifest_sha256=?')->execute([$tamperedJson,hash('sha256',$tamperedJson)]);
$hidden=coreui_task_goals_progress($pdo,7,$sid,$run);
goals_test(($hidden['parts'] ?? null)===[['id'=>'T1','status'=>'verified','goals'=>['test']]], 'parts of another cutting show no words: ' . json_encode($hidden));
$pdo->prepare('UPDATE stu_console_task_goals SET manifest_json=?,manifest_sha256=?')->execute([$row['manifest_json'],hash('sha256',(string)$row['manifest_json'])]);
$pdo->exec("UPDATE stu_chat_messages SET message='Changed source request' WHERE id=10");
goals_test(coreui_task_goals_progress($pdo,7,$sid,$run)===null, 'changed source turn invalidates old goal evidence');
$pdo->exec("UPDATE stu_chat_messages SET message='Check the requested output' WHERE id=10");
$pdo->exec("UPDATE stu_console_agent_runs SET cancel_requested_at='now'");
try { coreui_task_goals_save($pdo,7,$sid,$run,$checkPlan,$allowed); goals_test(false,'cancelled task accepted a manifest'); }
catch(RuntimeException $e) { goals_test($e->getMessage()==='task_goals_run_inactive','cancellation remains authoritative'); }
$pdo->exec('DROP TABLE stu_console_task_goals');
goals_test(coreui_task_goals_progress($pdo,7,$sid,$run)===null, 'missing/unreadable goal storage fails closed');
$chat=(string)file_get_contents($root.'/api/chat.php');
if (!function_exists('ember_strip_stray_tool_markers')) {
  goals_test(preg_match('~^function ember_strip_stray_tool_markers\(.*?^}~ms',$chat,$strip)===1,'production marker stripper exists');
  eval($strip[0]);
}
goals_test(trim(ember_strip_stray_tool_markers($marker))===''
  && ember_strip_stray_tool_markers("```json\n".$marker."\n```") === "```json\n".$marker."\n```",
  'unexecuted goal data never leaks into a public reply; quoted examples stay inert');
// #374 (0.9.43): the goals tool tells the Core each part with its goals, a refusal names what is missing, and the journal
// gives the loop the open goals of an unfinished plan.
goals_test(str_contains($chat,"\$source = coreui_task_goals_source(\$pdo,\$uid,\$sessionId,\$run);\n      return ['text'=>'Auftragsziele gespeichert.")
  && str_contains($chat,". (\$source !== null ? coreui_task_goals_parts_note(\$manifest,(string)\$source['message']) : ''),")
  && str_contains($chat,"return ['text'=>coreui_task_goals_refusal(\$e),'state'=>'error','reason'=>coreui_task_goals_refusal_reason(\$e),'proof'=>[]];")
  && str_contains($chat,"if (!is_array(\$input)) throw new CoreuiTaskGoalsRefusal('task_goals_object_invalid');")
  && str_contains($chat,"try { \$goals=coreui_task_goals_progress(\$pdo,\$consoleUid,\$sid,\$runId); }\n            catch (Throwable \$e) { return null; }\n"
    . "            return is_array(\$goals) && !empty(\$goals['present']) && empty(\$goals['complete']) ? \$goals : null;"),
  'the chat wires the map note, the refusal text and the open goals');
// 0.9.31 (#374): the example the Core sees is a valid plan whose check fits its own files. A live run copied the old
// example's "npm test" for a static page without a package.json, so the check could only fail.
$menu=coreui_task_goals_menu();
$example=coreui_task_goals_extract(substr($menu,0,strpos($menu,'[/AUFTRAGSZIELE]')+strlen('[/AUFTRAGSZIELE]')));
$exampleGoals=is_string($example) ? json_decode($example,true) : null;
$exampleManifest=is_array($exampleGoals) ? coreui_task_goals_normalise($exampleGoals,$allowed) : null;
$exampleById=is_array($exampleManifest) ? array_column($exampleManifest['goals'],null,'id') : [];
// #374 (0.9.43): the example is a version 2 plan whose quotes meet every part of the request it names.
$exampleMap=is_array($exampleGoals) && is_array($exampleManifest) ? coreui_task_goals_cover($exampleGoals,$exampleManifest,COREUI_TASK_GOALS_EXAMPLE) : null;
goals_test(is_array($exampleMap) && $exampleMap['request']['parts']===2 && $exampleMap['request']['context']===['T2']
  && str_contains($menu,'«'.COREUI_TASK_GOALS_EXAMPLE.'»') && str_contains($menu,'jeder Teil einem Ziel oder dem Kontext zugeordnet'),
  'the example plan maps its own request: ' . json_encode($exampleMap));
goals_test(($exampleById['test']['input_sha256'] ?? '')===hash('sha256',"prun\npython -m unittest -v")
  && ($exampleById['testdatei']['path'] ?? '')==='test_seite.py' && in_array('testdatei',$exampleById['test']['depends_on'] ?? [],true)
  && !str_contains($example,'npm test')
  && str_contains($menu,'npm test nur mit einer package.json, die ein test-Skript hat')
  && str_contains($menu,'eine statische Seite pruefst du mit einem eigenen kleinen Test, der ihre Dateien einliest'),
  'the example plan is valid, checks its own test file and names when npm test fits: ' . $menu);
// --- #374 (0.9.43): the plan's map onto the person's request -------------------------------------------------------
$partTexts = static fn(string $r): array => array_column(coreui_task_goals_parts($r)['parts'], 'text', 'id');
goals_test($partTexts("Baue mir eine Seite.  Teste sie!\nDanke?") === ['T1'=>'Baue mir eine Seite.','T2'=>'Teste sie!','T3'=>'Danke?'],
  'a request is cut after a sentence end and at line breaks, white space counts as one space: ' . json_encode($partTexts("Baue mir eine Seite.  Teste sie!\nDanke?")));
goals_test($partTexts("Erstelle:\n- index.html\n1. Teste es.\n***\n42") === ['T1'=>'Erstelle:','T2'=>'- index.html','T3'=>'Teste es.'],
  'a part needs a letter: a list number, a rule line or a bare number asks for nothing: ' . json_encode($partTexts("Erstelle:\n- index.html\n1. Teste es.\n***\n42")));
goals_test($partTexts("Mach das:\n```js\nconsole.log(1);\n\nfoo();\n```\nUnd fertig.") === ['T1'=>'Mach das:','T2'=>'```js console.log(1); foo(); ```','T3'=>'Und fertig.'],
  'a fenced code block is one part, with no cut inside it');
goals_test($partTexts("ページを作って。テストして！") === ['T1'=>'ページを作って。','T2'=>'テストして！']
  && $partTexts("Version 2.5 in index.html bitte") === ['T1'=>'Version 2.5 in index.html bitte'],
  'full-width sentence ends cut without a space; a dot inside a number or word does not cut');
goals_test(coreui_task_goals_parts('')['parts'] === [] && coreui_task_goals_parts("\xff\xfe")['parts'] === [], 'an empty or invalid request has no parts');
// A long pasted text: the first 30 and the last 29 parts stay, everything between them is one part, so the map stays
// bounded and the request's first and last lines (where it names what it wants) keep parts of their own.
$longLines = ['Uebersetze diesen Text ins Englische:'];
for ($i = 1; $i <= 2000; $i++) $longLines[] = "Zeile {$i} mit Text";
$longLines[] = 'Speichere es als en.txt.';
$longRequest = implode("\n", $longLines);
$long = coreui_task_goals_parts($longRequest)['parts'];
goals_test(count($long) === COREUI_TASK_GOALS_MAX_PARTS && COREUI_TASK_GOALS_MAX_PARTS === 60
  && $long[0]['text'] === 'Uebersetze diesen Text ins Englische:' && $long[29]['text'] === 'Zeile 29 mit Text'
  && str_starts_with($long[30]['text'], 'Zeile 30 mit Text Zeile 31 mit Text') && str_ends_with($long[30]['text'], 'Zeile 1972 mit Text')
  && $long[31]['text'] === 'Zeile 1973 mit Text' && $long[59]['text'] === 'Speichere es als en.txt.' && $long[59]['id'] === 'T60',
  'a request of 2,002 lines is cut into 60 parts, the middle one holding the lines between: ' . json_encode([count($long), $long[30]['id']]));
$request = "Baue mir eine Startseite\nmit Kontaktformular. Teste sie und zeig sie mir. Danke!";
$plan = static fn(array $goals, ?array $context = null): array => ['version'=>2,'goals'=>$goals] + ($context === null ? [] : ['context'=>$context]);
$refused = static function (array $input, string $why) use ($allowed, $request): CoreuiTaskGoalsCoverage {
  try { coreui_task_goals_cover($input, coreui_task_goals_normalise($input, $allowed), $request); }
  catch (CoreuiTaskGoalsCoverage $e) { return $e; }
  goals_test(false, $why);
};
$base = [['id'=>'seite','kind'=>'file','path'=>'index.html','covers'=>['eine Startseite','Kontaktformular']],
  ['id'=>'test','kind'=>'check','input'=>'python -m unittest -v','covers'=>['Teste sie']],
  ['id'=>'vorschau','kind'=>'http','input'=>'/','covers'=>["zeig sie\nmir"]]];
$mapped = coreui_task_goals_cover($plan($base, ['Danke']), coreui_task_goals_normalise($plan($base, ['Danke']), $allowed), $request);
$mappedById = array_column($mapped['goals'], null, 'id');
goals_test($mapped['version'] === 2 && $mapped['request']['parts'] === 4 && $mapped['request']['context'] === ['T4']
  && $mappedById['seite']['covers'] === ['T1','T2'] && $mappedById['test']['covers'] === ['T3'] && $mappedById['vorschau']['covers'] === ['T3']
  && !isset($mappedById['__current_files']['covers']),
  'every part is met: quotes become part numbers, a quote with another line break still matches: ' . json_encode($mapped));
goals_test(!str_contains(json_encode($mapped, JSON_UNESCAPED_UNICODE), 'Startseite') && !str_contains(json_encode($mapped, JSON_UNESCAPED_UNICODE), 'Danke'),
  'the stored plan keeps part numbers and a digest, never the quoted words');
$e = $refused($plan($base), 'a plan that leaves "Danke!" out was accepted');
goals_test($e->getMessage() === 'task_goals_coverage_incomplete' && $e->detail['parts'] === [['id'=>'T4','text'=>'Danke!']]
  && str_contains(coreui_task_goals_refusal($e), 'T4 «Danke!»'), 'a part met by no goal and not named as context is refused with its words');
$noForm = $base; $noForm[0]['covers'] = ['eine Startseite'];
$e = $refused($plan($noForm, ['Danke']), 'a plan without the contact form was accepted');
goals_test($e->detail['parts'] === [['id'=>'T2','text'=>'mit Kontaktformular.']], 'a requested part the goals do not meet is named: ' . json_encode($e->detail));
$e = $refused($plan([['id'=>'test','kind'=>'check','input'=>'x','covers'=>['sie']]], ['Danke']), 'an ambiguous quote was accepted');
goals_test($e->getMessage() === 'task_goal_quote_ambiguous' && str_contains(coreui_task_goals_refusal($e), '«sie» steht mehrmals'), 'a quote that occurs twice is refused');
$e = $refused($plan([['id'=>'seite','kind'=>'file','path'=>'index.html','covers'=>['eine Startseite mit Galerie']]]), 'an invented quote was accepted');
goals_test($e->getMessage() === 'task_goal_quote_missing' && str_contains(coreui_task_goals_refusal($e), 'nicht woertlich'), 'a quote not in the request is refused');
foreach ([[''], ['...'], [7], ['from'=>'Baue'], [['from'=>'Baue']], [['from'=>'Baue','to'=>'Danke','extra'=>1]], []] as $bad) {
  $e = $refused($plan([['id'=>'seite','kind'=>'file','path'=>'index.html','covers'=>$bad]], ['Danke']), 'a malformed quote list was accepted: ' . json_encode($bad));
  goals_test($e->getMessage() === 'task_goal_quote_invalid', 'a malformed quote list is refused as such: ' . json_encode($bad));
}
$e = $refused($plan([['id'=>'seite','kind'=>'file','path'=>'index.html']], ['Baue mir','Kontaktformular','Teste sie','Danke']), 'a plan meeting nothing was accepted');
goals_test($e->getMessage() === 'task_goals_coverage_empty', 'a plan whose goals meet no part of the request is refused');
$range = $plan([['id'=>'seite','kind'=>'file','path'=>'index.html','covers'=>[['from'=>'Baue mir','to'=>'zeig sie mir.']]]], ['Danke']);
goals_test(array_column(coreui_task_goals_cover($range, coreui_task_goals_normalise($range, $allowed), $request)['goals'], 'covers', 'id')['seite'] === ['T1','T2','T3'],
  'a range from one passage to another meets every part in between');
$longPlan = $plan([['id'=>'datei','kind'=>'file','path'=>'en.txt','covers'=>['Uebersetze diesen Text', 'Speichere es als en.txt']]],
  [['from'=>'Zeile 1 mit Text', 'to'=>'Zeile 2000 mit Text']]);
$longMap = coreui_task_goals_cover($longPlan, coreui_task_goals_normalise($longPlan, $allowed), $longRequest);
goals_test($longMap['request']['parts'] === 60 && $longMap['goals'][0]['covers'] === ['T1','T60'] && count($longMap['request']['context']) === 58,
  'a range maps the pasted lines as context, the goal meets the first and the last line');
$both = $plan($base, ['Danke', 'Teste sie']);
goals_test(coreui_task_goals_cover($both, coreui_task_goals_normalise($both, $allowed), $request)['request']['context'] === ['T4'],
  'a part met by a goal stays a deliverable even when it is also named as context');
$listRequest = "Erstelle:\n- index.html\n1. Teste es.";
$listPlan = $plan([['id'=>'seite','kind'=>'file','path'=>'index.html','covers'=>['1.']]]);
try { coreui_task_goals_cover($listPlan, coreui_task_goals_normalise($listPlan, $allowed), $listRequest); goals_test(false, 'a quote of a list number met a part'); }
catch (CoreuiTaskGoalsCoverage $e) { goals_test($e->getMessage() === 'task_goal_quote_no_part', 'a quote that meets no part with words is refused'); }
goals_test(coreui_task_goals_cover($plan([['id'=>'f','kind'=>'file','path'=>'a.html']]), coreui_task_goals_normalise($plan([['id'=>'f','kind'=>'file','path'=>'a.html']]), $allowed), '')['request']['parts'] === 0,
  'a request without parts (only an attachment) needs no quote');
foreach ([['version'=>1,'goals'=>[['id'=>'a','kind'=>'file','path'=>'index.html','covers'=>['x']]]], ['version'=>1,'goals'=>[['id'=>'a','kind'=>'file','path'=>'index.html']],'context'=>['x']],
    ['version'=>3,'goals'=>[['id'=>'a','kind'=>'file','path'=>'index.html']]]] as $bad) {
  try { coreui_task_goals_normalise($bad, $allowed); goals_test(false, 'covers or context outside version 2 accepted: ' . json_encode($bad)); }
  catch (InvalidArgumentException $expected) {}
}
// Each part's status follows the goals that meet it.
$fileProof = ['file_path'=>'index.html','file_sha256'=>$sha,'file_revision'=>1];
$state = coreui_task_goals_evaluate($mapped, [$receipt(1,'pfile_write',$fileProof)], $files);
goals_test(!$state['complete'] && array_column($state['parts'], 'status', 'id') === ['T1'=>'verified','T2'=>'verified','T3'=>'open','T4'=>'context']
  && array_column($state['parts'], 'goals', 'id')['T3'] === ['test','vorschau'],
  'a part is verified once every goal meeting it is, context stays context: ' . json_encode($state['parts']));
$state = coreui_task_goals_evaluate($mapped, [$receipt(1,'pfile_write',$fileProof),$receipt(2,'prun',['exit_code'=>0],'python -m unittest -v')], $files);
goals_test(array_column($state['goals'], 'status', 'id')['test'] === 'verified' && array_column($state['parts'], 'status', 'id')['T3'] === 'open',
  'a part stays open while one of the goals meeting it has no proof (the test passed, the preview is missing)');
$state = coreui_task_goals_evaluate($mapped, [$receipt(1,'pfile_write',$fileProof),$receipt(2,'prun',['exit_code'=>0],'python -m unittest -v'),
  $receipt(3,'pserver_fetch',['http_code'=>200],'/')], $files);
goals_test($state['complete'] && array_column($state['parts'], 'status', 'id') === ['T1'=>'verified','T2'=>'verified','T3'=>'verified','T4'=>'context'],
  'with every proof all requested parts are verified');
goals_test(!isset(coreui_task_goals_evaluate($manifest, $receipts, $files)['parts']), 'a version 1 plan of an earlier run has no part status');
goals_test(str_contains(coreui_task_goals_parts_note($mapped, $request), "T3 «Teste sie und zeig sie mir.»: test, vorschau")
  && str_contains(coreui_task_goals_parts_note($mapped, $request), 'T4 «Danke!»: Kontext')
  && coreui_task_goals_parts_note($mapped, $request . ' Noch etwas.') === '' && coreui_task_goals_parts_note($manifest, $request) === '',
  'the saved plan names each part with its goals, only for the request it was made for');
// The Core's one repair when it wants to finish with open goals.
$open = coreui_task_goals_evaluate($mapped, [$receipt(1,'pfile_write',$fileProof),$receipt(2,'prun',['exit_code'=>1],'python -m unittest -v','error')], $files);
$open['parts'][2]['text'] = 'Teste sie und zeig sie mir.';
$repairText = coreui_task_open_goals_repair($open);
goals_test(str_contains($repairText, "- test (Pruefung): zuletzt fehlgeschlagen\n- vorschau (Vorschau): wartet auf ein offenes Ziel davor")
  && str_contains($repairText, 'noch offen: T3 «Teste sie und zeig sie mir.»') && !str_contains($repairText, '__checks')
  && !str_contains($repairText, '- seite') && str_contains($repairText, '[COREUI_TASK_BLOCKED]') && !preg_match('~Model|\x{2013}|\x{2014}~u', $repairText),
  'the repair names the open goals with their reason and the open parts, not verified goals or server barriers: ' . $repairText);
goals_test(coreui_task_open_goals_repair($state) === '' && coreui_task_open_goals_repair([]) === '', 'nothing open, no repair');
// The real loop asks once, runs the marker the Core then gives, and finishes only on the journal's word.
require_once $root . '/api/project_file_tools.php';
$loopCase = static function (array $answers, bool $offerGoals) {
  $prompts = []; $titles = []; $ran = []; $proven = false;
  $loop = coreui_agent_loop_run('[AUSFUEHREN: ls]', ['tool'=>'prun','input'=>'ls'], 'Auftrag',
    ['pfile_read','pfile_write','pfile_edit','prun'], 0,
    static function (string $prompt) use (&$prompts, &$answers): string { $prompts[] = $prompt; return (string)array_shift($answers); },
    static function (array $tool) use (&$ran, &$proven): array {
      $ran[] = $tool['input'];
      if ($tool['input'] === 'python -m unittest -v') $proven = true;
      return ['text'=>"Exitcode 0",'state'=>'success','reason'=>'process_result','proof'=>['exit_code'=>0]];
    },
    static function (string $kind, string $state, string $title, array $meta) use (&$titles): void { $titles[] = $title; },
    static fn(): bool => false, null, null, null,
    static function (string $event, array $tool, int $step, ?string $text, ?string $state, array $proof = []) use (&$proven, $offerGoals): mixed {
      if ($event === 'claim') return ['status'=>'claimed'];
      if ($event === 'finish') return true;
      if ($event === 'can_finish') return $proven;
      if ($event === 'open_goals') return $offerGoals && !$proven ? ['present'=>true,'complete'=>false,
        'goals'=>[['id'=>'test','status'=>'open','reason'=>'proof_missing','kind'=>'check']],
        'parts'=>[['id'=>'T1','status'=>'open','goals'=>['test'],'text'=>'Teste sie.']]] : null;
      return false;
    });
  return [$loop, $prompts, $titles, $ran];
};
$doneBlock = static fn(string $t): string => COREUI_TASK_DONE_OPEN . $t . COREUI_TASK_DONE_CLOSE;
[$loop, $prompts, $titles, $ran] = $loopCase([$doneBlock('Fertig.'), '[AUSFUEHREN: python -m unittest -v]', $doneBlock('Fertig und geprueft.')], true);
$asked = array_values(array_filter($prompts, static fn(string $p): bool => str_contains($p, 'diese Auftragsziele haben noch keinen aktuellen Nachweis')));
goals_test($loop['outcome'] === 'completed' && count($asked) === 1 && str_contains($asked[0], "- test (Pruefung): noch kein aktueller Nachweis")
  && str_contains($asked[0], 'T1 «Teste sie.»') && $ran === ['ls','python -m unittest -v']
  && in_array('Offene Auftragsziele vor dem Abschluss', $titles, true) && in_array('Fehlender Nachweis wird geholt', $titles, true),
  'a DONE with open goals is answered once with them; the marker the Core then gives runs and the run finishes: '
    . json_encode([$loop['outcome'], $ran, $titles], JSON_UNESCAPED_UNICODE));
[$loop, $prompts, $titles, $ran] = $loopCase([$doneBlock('Fertig.'), $doneBlock('Fertig, wirklich.'), $doneBlock('Fertig!')], true);
goals_test($loop['outcome'] !== 'completed' && count(array_filter($prompts, static fn(string $p): bool => str_contains($p, 'diese Auftragsziele haben noch'))) === 1
  && $ran === ['ls'], 'a second DONE without the proof gets no second repair and the run is not completed: ' . json_encode([$loop['outcome'], $ran]));
// #374 (0.9.44): the answer says why: goals without proof, not "not every tool step is confirmed".
goals_test(str_contains((string)$loop['out'], 'Für einige der Auftragsziele fehlt noch ein aktueller Nachweis, deshalb gilt der Auftrag noch nicht als abgeschlossen.')
  && !str_contains((string)$loop['out'], 'Nicht jeder Werkzeugschritt'), 'the note names the goals without proof: ' . $loop['out']);
// Asked once, the Core runs another command that proves nothing and says DONE again: no second question.
[$loop, $prompts, $titles, $ran] = $loopCase([$doneBlock('Fertig.'), '[AUSFUEHREN: ls -la]', $doneBlock('Jetzt fertig.'), '[AUSFUEHREN: pwd]', $doneBlock('Fertig!')], true);
goals_test($loop['outcome'] !== 'completed' && $ran === ['ls','ls -la']
  && count(array_filter($prompts, static fn(string $p): bool => str_contains($p, 'diese Auftragsziele haben noch'))) === 1,
  'the repair is asked once per run, also after a step that proves nothing: ' . json_encode([$loop['outcome'], $ran]));
[$loop, $prompts, $titles, $ran] = $loopCase([$doneBlock('Fertig.')], false);
goals_test($loop['outcome'] !== 'completed' && count($prompts) === 1 && !in_array('Offene Auftragsziele vor dem Abschluss', $titles, true),
  'without open goals (or a journal that does not know them) nothing changes');
// #374 (0.9.44): a run that wrote or changed project files finishes only with registered goals. Real SQL on SQLite:
// the finish check and the lookup of a missing plan with the parts of the request.
$mp=new TaskGoalsSqlite('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$mp->exec('CREATE TABLE stu_console_agent_runs (run_id TEXT PRIMARY KEY,user_id INTEGER,session_id TEXT,turn_id INTEGER,status TEXT,cancel_requested_at TEXT NULL)');
$mp->exec('CREATE TABLE stu_console_task_journal (run_id TEXT PRIMARY KEY,user_id INTEGER,session_id TEXT,turn_id INTEGER,status TEXT,phase TEXT,'
  . 'checkpoint_version INTEGER,resume_checkpoint_version INTEGER NULL,last_step INTEGER,last_verified_step INTEGER,last_error_code TEXT NULL,'
  . 'requirements_json TEXT,evidence_json TEXT,updated_at TEXT)');
$mp->exec('CREATE TABLE stu_chat_messages (id INTEGER PRIMARY KEY,user_id INTEGER,session_id TEXT,channel TEXT,message TEXT,deleted_at TEXT NULL)');
$mp->exec('CREATE TABLE stu_console_task_goals (run_id TEXT PRIMARY KEY,user_id INTEGER,session_id TEXT,turn_id INTEGER,source_sha256 TEXT,manifest_sha256 TEXT,manifest_json TEXT)');
$mp->exec('CREATE TABLE stu_console_task_actions (step_no INTEGER,run_id TEXT,user_id INTEGER,session_id TEXT,tool_name TEXT,input_sha256 TEXT,state TEXT,proof_json TEXT)');
$planRequest='Baue mir eine Startseite. Teste sie bitte.';
$runs=['write'=>str_repeat('b',32),'search'=>str_repeat('c',32),'failed'=>str_repeat('d',32)];
foreach (array_values($runs) as $i=>$r) {
  $mp->prepare("INSERT INTO stu_console_agent_runs VALUES (?,7,?,?,'running',NULL)")->execute([$r,$sid,20+$i]);
  $mp->prepare("INSERT INTO stu_console_task_journal VALUES (?,7,?,?,'running','execute',1,NULL,1,1,NULL,'[]','{}','now')")->execute([$r,$sid,20+$i]);
  $mp->prepare("INSERT INTO stu_chat_messages VALUES (?,7,?,'console',?,NULL)")->execute([20+$i,$sid,$planRequest]);
}
$act=static function (string $r, int $n, string $tool, string $input, string $st, array $proof) use ($mp, $sid): void {
  $mp->prepare('INSERT INTO stu_console_task_actions VALUES (?,?,7,?,?,?,?,?)')->execute([$n,$r,$sid,$tool,hash('sha256',$tool."\n".$input),$st,json_encode($proof)]);
};
$act($runs['write'],1,'pfile_write',"index.html\n<h1>Start</h1>",'verified',['verified'=>true,'file_path'=>'index.html','file_revision'=>1,'file_sha256'=>str_repeat('e',64)]);
$act($runs['write'],2,'prun','python -m unittest -v','verified',['verified'=>true,'exit_code'=>0]);
$act($runs['search'],1,'web','Startseite Ideen','verified',['verified'=>true]);
$act($runs['failed'],1,'pfile_write',"index.html\n<h1>",'error',['verified'=>false]);
$act($runs['failed'],2,'prun','ls','verified',['verified'=>true,'exit_code'=>0]);
$missing=coreui_task_goals_missing($mp,7,$sid,$runs['write']);
goals_test(!coreui_task_journal_can_finish($mp,7,$sid,$runs['write'])
  // #374 (0.9.47): with the file its verified write names (this SQLite has no project file list, so nothing is filtered).
  && $missing===['parts'=>[['id'=>'T1','text'=>'Baue mir eine Startseite.'],['id'=>'T2','text'=>'Teste sie bitte.']],'files'=>['index.html']],
  'a run that wrote a project file and passed its test does not finish without registered goals; the lookup gives the parts of its request: '
    . json_encode($missing, JSON_UNESCAPED_UNICODE));
goals_test(coreui_task_journal_can_finish($mp,7,$sid,$runs['search']) && coreui_task_goals_missing($mp,7,$sid,$runs['search'])===null
  && coreui_task_journal_can_finish($mp,7,$sid,$runs['failed']) && coreui_task_goals_missing($mp,7,$sid,$runs['failed'])===null,
  'a run that changed no file (a search, a write that was refused) needs no plan, as before');
goals_test(coreui_task_goals_missing($mp,8,$sid,$runs['write'])===null && coreui_task_goals_missing($mp,7,'other_session',$runs['write'])===null
  && coreui_task_goals_missing($mp,7,$sid,'bad')===null, 'the lookup stays scoped to the owner, the chat and a valid run');
coreui_task_goals_save($mp,7,$sid,$runs['write'],['version'=>2,'goals'=>[['id'=>'test','kind'=>'check','input'=>'python -m unittest -v',
  'covers'=>['Baue mir eine Startseite','Teste sie']]],'context'=>[]],$allowed);
goals_test(coreui_task_goals_missing($mp,7,$sid,$runs['write'])===null && coreui_task_journal_can_finish($mp,7,$sid,$runs['write']),
  'with its plan registered and its goal proven by the receipt the same run finishes');
$mp->exec("UPDATE stu_console_task_actions SET state='error' WHERE tool_name='prun' AND step_no=2 AND run_id='" . $runs['write'] . "'");
goals_test(!coreui_task_journal_can_finish($mp,7,$sid,$runs['write']) && coreui_task_goals_missing($mp,7,$sid,$runs['write'])===null,
  'a registered plan whose goal has no proof keeps the run open, and the plan is no longer missing');
$mp->exec('DROP TABLE stu_console_task_goals');
goals_test(coreui_task_goals_missing($mp,7,$sid,$runs['write'])===null && !coreui_task_journal_can_finish($mp,7,$sid,$runs['search']),
  'without the goals table nothing is reported missing and nothing finishes (fails closed)');
// The Core's one request for the plan (pure).
$askText=coreui_task_goals_missing_repair(['parts'=>[['id'=>'T1','text'=>'Baue mir eine Startseite.'],['id'=>'T2','text'=>'Teste sie bitte.']]]);
goals_test(str_contains($askText, 'Du hast in diesem Auftrag Projektdateien geschrieben oder geaendert, aber keine Auftragsziele festgelegt.')
  && str_contains($askText, "Ordne dabei jeden dieser Teile des Auftrags mit einem woertlichen Zitat in \"covers\" einem Ziel oder in \"context\" dem Kontext zu:\n- T1 «Baue mir eine Startseite.»\n- T2 «Teste sie bitte.»\n")
  && str_contains($askText, '[AUFTRAGSZIELE]') && !str_contains($askText, 'keinen Teil mit Worten')
  && str_contains($askText, '[COREUI_TASK_BLOCKED]') && !preg_match('~Model|\x{2013}|\x{2014}~u', $askText)
  && str_contains(coreui_task_goals_missing_repair(['parts'=>[]]), 'keinen Teil mit Worten'),
  'the request for the plan names every part of the request to quote, and the blocker: ' . $askText);
goals_test(str_contains(coreui_task_goals_menu(), 'Ein Auftrag, der Projektdateien schreibt oder aendert, gilt nur mit festgelegten Zielen als abgeschlossen'),
  'the goals menu says a file-changing run needs its plan');
// The note in the answer names the plan when that is why (before, it always said a tool step was not confirmed).
goals_test(str_contains(coreui_task_unverified_answer('Fertig.', [], 'missing'), "Fertig.\n\nIch habe in diesem Auftrag Projektdateien geändert, aber keine Auftragsziele festgelegt, deshalb gilt er noch nicht als abgeschlossen. Bereits")
  && str_contains(coreui_task_unverified_answer('Fertig.', [], 'open'), 'Für einige der Auftragsziele fehlt noch ein aktueller Nachweis')
  && str_contains(coreui_task_unverified_answer('Fertig.', []), 'Nicht jeder Werkzeugschritt dieses Auftrags ist bestätigt'),
  'the note names a missing plan, goals without proof or an unconfirmed step');
goals_test(str_contains($chat, "if (\$event==='goals_missing') {\n            try { return coreui_task_goals_missing(\$pdo,\$consoleUid,\$sid,\$runId); }\n"
  . "            catch (Throwable \$e) { return null; }"), 'the chat gives the loop the missing plan');
// The real loop: a DONE in a run that changed files without a plan is answered once with the parts; the goals marker the
// Core then gives runs, and the run finishes on the journal's word.
// #374 (0.9.47): with the files the journal names for the missing plan, how the checks end, and the recorded events.
$planCase = static function (array $answers, array $allowedTools, array $files = [], string $exit = 'Exitcode 0') {
  $prompts = []; $titles = []; $ran = []; $planned = false; $events = []; $goalsInput = [];
  $loop = coreui_agent_loop_run('[AUSFUEHREN: ls]', ['tool'=>'prun','input'=>'ls'], 'Auftrag', $allowedTools, 0,
    static function (string $prompt) use (&$prompts, &$answers): string { $prompts[] = $prompt; return (string)array_shift($answers); },
    static function (array $tool) use (&$ran, &$planned, &$goalsInput, $exit): array {
      $ran[] = $tool['tool'];
      if ($tool['tool'] === 'task_goals') { $planned = true; $goalsInput[] = $tool['input']; return ['text'=>'Auftragsziele gespeichert.','state'=>'success','reason'=>'task_goals_saved','proof'=>[]]; }
      return ['text'=>$exit,'state'=>'success','reason'=>'process_result','proof'=>['exit_code'=>(int)substr($exit, 9)]];
    },
    static function (string $kind, string $state, string $title, array $meta) use (&$titles, &$events): void { $titles[] = $title; $events[] = [$title, $meta]; },
    static fn(): bool => false, null, null, null,
    static function (string $event, array $tool, int $step, ?string $text, ?string $state, array $proof = []) use (&$planned, $files): mixed {
      if ($event === 'claim') return ['status'=>'claimed'];
      if ($event === 'finish') return true;
      if ($event === 'can_finish') return $planned;
      if ($event === 'goals_missing') return $planned ? null : ['parts'=>[['id'=>'T1','text'=>'Baue mir eine Startseite.']], 'files'=>$files];
      return $event === 'open_goals' ? null : false;
    });
  return [$loop, $prompts, $titles, $ran, $events, $goalsInput];
};
$planTools = ['task_goals','pfile_read','pfile_write','pfile_edit','prun'];
$planMarker = '[AUFTRAGSZIELE]{"version":2,"goals":[{"id":"seite","kind":"file","path":"index.html","covers":["Baue mir eine Startseite"]}]}[/AUFTRAGSZIELE]';
$askedPlan = static fn(array $prompts): array => array_values(array_filter($prompts, static fn(string $p): bool => str_contains($p, 'aber keine Auftragsziele festgelegt')));
[$loop, $prompts, $titles, $ran] = $planCase([$doneBlock('Fertig.'), $planMarker, $doneBlock('Fertig mit Zielen.')], $planTools);
goals_test($loop['outcome'] === 'completed' && count($askedPlan($prompts)) === 1 && str_contains($askedPlan($prompts)[0], '- T1 «Baue mir eine Startseite.»')
  && $ran === ['prun','task_goals'] && in_array('Auftragsziele fehlen vor dem Abschluss', $titles, true) && in_array('Auftragsziele werden nachgereicht', $titles, true)
  && (string)$loop['out'] === 'Fertig mit Zielen.',
  'a DONE without a plan is answered once with the parts; the goals marker the Core then gives runs and the run finishes: '
    . json_encode([$loop['outcome'], $ran, $titles, $loop['out']], JSON_UNESCAPED_UNICODE));
// A plain answer is first asked for its control block (as before); a plain answer again is asked for the plan.
[$loop, $prompts, $titles, $ran] = $planCase(['Ich habe die Startseite gebaut.', 'Die Startseite ist fertig.', $planMarker, $doneBlock('Fertig.')], $planTools);
goals_test($loop['outcome'] === 'completed' && count($askedPlan($prompts)) === 1 && $ran === ['prun','task_goals'],
  'a plain answer without a control block is asked the same way: ' . json_encode([$loop['outcome'], $ran, count($prompts)]));
[$loop, $prompts, $titles, $ran] = $planCase([$doneBlock('Fertig.'), $doneBlock('Fertig, wirklich.'), $doneBlock('Fertig!')], $planTools);
goals_test($loop['outcome'] !== 'completed' && count($askedPlan($prompts)) === 1 && $ran === ['prun']
  && str_contains((string)$loop['out'], "Fertig.\n\nIch habe in diesem Auftrag Projektdateien geändert, aber keine Auftragsziele festgelegt")
  && !in_array('Auftragsziele werden nachgereicht', $titles, true),
  'a second DONE without a plan gets no second request, the run is not completed and the answer says why: ' . json_encode([$loop['outcome'], $loop['out']], JSON_UNESCAPED_UNICODE));
// The Core answers the request with another tool step: it runs, and the next DONE is not asked again.
[$loop, $prompts, $titles, $ran] = $planCase([$doneBlock('Fertig.'), '[AUSFUEHREN: npm test]', $doneBlock('Fertig, getestet.'), $doneBlock('Fertig!')], $planTools);
goals_test($loop['outcome'] !== 'completed' && count($askedPlan($prompts)) === 1 && $ran === ['prun','prun']
  && str_contains((string)$loop['out'], "Fertig, getestet.\n\nIch habe in diesem Auftrag Projektdateien geändert, aber keine Auftragsziele festgelegt"),
  'after another tool step in answer to the request, the next DONE is not asked for the plan again: '
    . json_encode([$loop['outcome'], $ran, count($askedPlan($prompts)), $loop['out']], JSON_UNESCAPED_UNICODE));
[$loop, $prompts, $titles, $ran] = $planCase([$doneBlock('Fertig.'), '[COREUI_TASK_BLOCKED]Ich kann die Pruefung hier nicht festlegen.[/COREUI_TASK_BLOCKED]'], $planTools);
goals_test($loop['outcome'] !== 'completed' && $ran === ['prun'] && str_contains((string)$loop['out'], 'Ich kann die Pruefung hier nicht festlegen.'),
  'a blocker in answer to the request ends the run with the Core\'s reason: ' . json_encode([$loop['outcome'], $loop['out']], JSON_UNESCAPED_UNICODE));
[$loop, $prompts, $titles, $ran] = $planCase([$doneBlock('Fertig.')], ['pfile_read','pfile_write','pfile_edit','prun']);
goals_test($loop['outcome'] !== 'completed' && count($prompts) === 1 && $askedPlan($prompts) === []
  && str_contains((string)$loop['out'], 'aber keine Auftragsziele festgelegt'),
  'without the goals tool nobody is asked for a plan; the run is still not completed and the answer says why');
// #374 (0.9.47): a goals block after a sentence or in a code fence counts when nothing else in the reply could be a tool.
$g47 = '{"version":2,"goals":[{"id":"seite","kind":"file","path":"index.html","covers":["Baue mir eine Startseite"]}]}';
$b47 = '[AUFTRAGSZIELE]' . $g47 . '[/AUFTRAGSZIELE]';
goals_test(coreui_task_goals_embedded("Hier sind die Ziele:\n" . $b47) === $g47
  && coreui_task_goals_embedded("```\n" . $b47 . "\n```") === $g47
  && coreui_task_goals_embedded("[AUFTRAGSZIELE]\n```json\n" . $g47 . "\n```\n[/AUFTRAGSZIELE]") === $g47
  && coreui_task_goals_embedded($b47 . "\n" . $b47) === null
  && coreui_task_goals_embedded('[/AUFTRAGSZIELE]' . $g47 . '[AUFTRAGSZIELE]') === null
  && coreui_task_goals_embedded('[AUFTRAGSZIELE] [/AUFTRAGSZIELE]') === null
  && coreui_task_goals_embedded('Text [AUFTRAGSZIELE]' . $g47) === null && coreui_task_goals_embedded('Ich bin fertig.') === null,
  'one complete goals block is found after text, in a code fence and with fenced JSON; two, reversed, empty or unclosed blocks are none');
$t47 = ['task_goals','pfile_read','pfile_write','pfile_edit','prun'];
goals_test(coreui_agent_next_tool("Ich lege die Ziele fest:\n```\n" . $b47 . "\n```", $t47) === ['tool'=>'task_goals','input'=>$g47]
  && coreui_agent_next_tool("Ich lege die Ziele fest:\n" . $b47, ['pfile_read','prun']) === null
  && coreui_agent_next_tool($b47 . "\nDie Ziele sind festgelegt.", $t47) === ['tool'=>'task_goals','input'=>$g47]
  && coreui_agent_next_tool("[AUFTRAGSZIELE]\n```json\n" . $g47 . "\n```\n[/AUFTRAGSZIELE]", $t47) === ['tool'=>'task_goals','input'=>$g47]
  && coreui_task_goals_extract("[AUFTRAGSZIELE]\n```\n" . $g47 . "\n```\n[/AUFTRAGSZIELE]") === $g47,
  'the goals step is found after a sentence, in a code fence, with fenced JSON at the start and before a closing sentence, only with the goals tool');
goals_test(coreui_agent_next_tool("Erst das:\n" . $b47 . "\n[AUSFUEHREN: echo unsafe]", $t47) === ['tool'=>'prun','input'=>'echo unsafe']
  && coreui_agent_next_tool($b47 . "\n[AUSFUEHREN: echo unsafe]", $t47) === ['tool'=>'task_goals','input'=>'invalid_task_goals']
  && coreui_agent_next_tool("Ich nutze [WERKZEUG: x]\n" . $b47, $t47) === null
  && coreui_agent_next_tool("Siehe [/PY]\n" . $b47, $t47) === null,
  'next to another tool marker the goals block is not taken: the other tool runs, a block at the start is refused, an unknown marker shape makes it none');
// The plan drafted from the run's proven steps (pure): its current files, and the checks and preview calls whose latest run passed.
$s47 = [
  ['tool'=>'pfile_write','state'=>'success'],
  ['tool'=>'prun','input'=>'python -m unittest -v','state'=>'error','outcome'=>'Exitcode 1'],
  ['tool'=>'prun','input'=>'python -m unittest -v','state'=>'success','outcome'=>'Exitcode 0'],
  ['tool'=>'prun','input'=>'ls','state'=>'success','outcome'=>'Exitcode 0'],
  ['tool'=>'prun','input'=>'npm test','state'=>'success','outcome'=>'Exitcode 0'],
  ['tool'=>'prun','input'=>'npm test','state'=>'error','outcome'=>'Exitcode 1'],
  ['tool'=>'pserver_fetch','input'=>'/','state'=>'success','outcome'=>'HTTP 200'],
  ['tool'=>'pserver_fetch','input'=>'/fehlt','state'=>'success','outcome'=>'HTTP 404'],
  ['tool'=>'prun','input'=>'echo [AUFTRAGSZIELE]','state'=>'success','outcome'=>'Exitcode 0'],
  ['tool'=>'prun','input'=>'make','state'=>'success','outcome'=>''],
];
$d47 = coreui_task_goals_draft(['index.html','css/style.css','index.html'], $s47, $allowed);
goals_test($d47 === ['version'=>2,'goals'=>[
    ['id'=>'datei_1','kind'=>'file','path'=>'index.html'], ['id'=>'datei_2','kind'=>'file','path'=>'css/style.css'],
    ['id'=>'pruefung_1','kind'=>'check','input'=>'python -m unittest -v'], ['id'=>'pruefung_2','kind'=>'check','input'=>'ls'],
    ['id'=>'vorschau_1','kind'=>'http','input'=>'/']]],
  'the draft names each file once and the checks and preview calls whose latest run passed, nothing that failed last or was refused: '
    . json_encode($d47, JSON_UNESCAPED_SLASHES));
goals_test(count(coreui_task_goals_normalise($d47, $allowed)['goals']) > count($d47['goals']),
  'the goals tool takes the draft as it is (it adds its own barriers)');
$r47 = 'Baue mir eine Startseite. Teste sie bitte.';
$unmapped = null;
try { coreui_task_goals_cover($d47, coreui_task_goals_normalise($d47, $allowed), $r47); } catch (CoreuiTaskGoalsCoverage $e) { $unmapped = $e; }
$mapped = $d47;
$mapped['goals'][0]['covers'] = ['Baue mir eine Startseite']; $mapped['goals'][2]['covers'] = ['Teste sie bitte'];
goals_test($unmapped !== null && $unmapped->getMessage() === 'task_goals_coverage_incomplete'
  && count(coreui_task_goals_cover($mapped, coreui_task_goals_normalise($mapped, $allowed), $r47)['goals']) > 0,
  'which part a drafted goal meets stays the Core\'s: the draft as it is meets no part, with the Core\'s map it is saved');
goals_test(coreui_task_goals_draft(['index.html'], $s47, ['prun','pserver_fetch']) === ['version'=>2,'goals'=>[
    ['id'=>'pruefung_1','kind'=>'check','input'=>'python -m unittest -v'], ['id'=>'pruefung_2','kind'=>'check','input'=>'ls'],
    ['id'=>'vorschau_1','kind'=>'http','input'=>'/']]]
  && coreui_task_goals_draft(['index.html'], $s47, ['pfile_read']) === ['version'=>2,'goals'=>[['id'=>'datei_1','kind'=>'file','path'=>'index.html']]]
  && coreui_task_goals_draft([], [['tool'=>'prun','input'=>'ls','state'=>'success','outcome'=>'Exitcode 1']], $allowed) === null
  && coreui_task_goals_draft(["a\nb", ''], [], $allowed) === null,
  'the draft holds only goals whose tool this run may use; with nothing proven there is none');
$q47 = coreui_task_goals_draft_repair($d47, ['parts'=>[['id'=>'T1','text'=>'Baue mir eine Startseite.'],['id'=>'T2','text'=>'Teste sie bitte.']]]);
goals_test(str_contains($q47, "\n[AUFTRAGSZIELE]" . json_encode($d47, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "[/AUFTRAGSZIELE]\nAntworte jetzt nur mit diesem Block. ")
  && str_contains($q47, "Diese Teile musst du zuordnen:\n- T1 «Baue mir eine Startseite.»\n- T2 «Teste sie bitte.»\n")
  && str_contains($q47, '[COREUI_TASK_BLOCKED]') && !str_contains($q47, 'aber keine Auftragsziele festgelegt')
  && !preg_match('~Model|\x{2013}|\x{2014}~u', $q47)
  && str_contains(coreui_task_goals_draft_repair($d47, ['parts'=>[]]), 'keinen Teil mit Worten'),
  'the second request holds the draft ready to send and the parts to map: ' . $q47);
// The stored step keeps the form of the reply and the size of the draft (coreui_work_safe_meta() drops unknown keys).
require_once $root . '/api/console_work_store.php';
$kept = static function (array $meta): array { $safe = coreui_work_safe_meta($meta); ksort($safe); return $safe; };
$sortedMeta = static function (array $meta): array { ksort($meta); return $meta; };
goals_test($kept(['reason'=>'task_goals_unanswered','step'=>3,'attempt'=>2,'error_type'=>'prose_only','content_chars'=>80])
    === $sortedMeta(['reason'=>'task_goals_unanswered','step'=>3,'attempt'=>2,'error_type'=>'prose_only','content_chars'=>80])
  && $kept(['reason'=>'task_goals_draft','step'=>3,'goal_count'=>4]) === $sortedMeta(['reason'=>'task_goals_draft','step'=>3,'goal_count'=>4]),
  'the stored steps keep the form of a reply without goals and the number of drafted goals: '
    . json_encode(coreui_work_safe_meta(['reason'=>'task_goals_draft','step'=>3,'goal_count'=>4])));
// The real loop: the request for the plan is answered without goals, so the form is recorded and the draft is sent once.
$form47 = static fn(array $events): array => array_values(array_map(static fn(array $e): array => [$e[1]['attempt'] ?? 0, $e[1]['error_type'] ?? ''],
  array_filter($events, static fn(array $e): bool => $e[0] === 'Antwort ohne Auftragsziele')));
$drafts47 = static fn(array $prompts): array => array_values(array_filter($prompts, static fn(string $p): bool => str_contains($p, 'Antworte jetzt nur mit diesem Block.')));
$sent47 = '[AUFTRAGSZIELE]{"version":2,"goals":[{"id":"datei_1","kind":"file","path":"index.html","covers":["Baue mir eine Startseite"]},'
  . '{"id":"pruefung_1","kind":"check","input":"ls"}]}[/AUFTRAGSZIELE]';
[$loop, $prompts, $titles, $ran, $events, $goalsInput] = $planCase([$doneBlock('Fertig.'), $doneBlock('Fertig, wirklich.'), $sent47, $doneBlock('Fertig mit Zielen.')], $planTools, ['index.html']);
$draftEvent = array_values(array_filter($events, static fn(array $e): bool => $e[0] === 'Zielvorlage aus bestaetigten Schritten'));
$nowEvent = array_values(array_filter($events, static fn(array $e): bool => $e[0] === 'Auftragsziele werden nachgereicht'));
goals_test($loop['outcome'] === 'completed' && $ran === ['prun','task_goals'] && count($askedPlan($prompts)) === 1 && count($drafts47($prompts)) === 1
  && str_contains($drafts47($prompts)[0], '[AUFTRAGSZIELE]{"version":2,"goals":[{"id":"datei_1","kind":"file","path":"index.html"},{"id":"pruefung_1","kind":"check","input":"ls"}]}[/AUFTRAGSZIELE]')
  && $form47($events) === [[1,'done']] && ($draftEvent[0][1]['goal_count'] ?? 0) === 2 && ($draftEvent[0][1]['reason'] ?? '') === 'task_goals_draft'
  && ($nowEvent[0][1]['reason'] ?? '') === 'task_goals_draft_step' && $goalsInput === [substr($sent47, 15, -16)]
  && (string)$loop['out'] === 'Fertig mit Zielen.',
  'a DONE in answer to the request is recorded by its form; the draft from the written file and the passed check is sent once, '
    . 'the block the Core sends back runs and the run finishes: ' . json_encode([$loop['outcome'], $ran, $form47($events), $loop['out']], JSON_UNESCAPED_UNICODE));
[$loop, $prompts, $titles, $ran, $events] = $planCase([$doneBlock('Fertig.'), 'Die Website ist fertig.', 'Wirklich fertig.', $doneBlock('Fertig!')], $planTools, ['index.html']);
goals_test($loop['outcome'] !== 'completed' && $ran === ['prun'] && count($askedPlan($prompts)) === 1 && count($drafts47($prompts)) === 1
  && $form47($events) === [[1,'prose_only'],[2,'prose_only']] && !in_array('Auftragsziele werden nachgereicht', $titles, true)
  && str_contains((string)$loop['out'], "Fertig.\n\nIch habe in diesem Auftrag Projektdateien geändert, aber keine Auftragsziele festgelegt"),
  'text in answer to both requests is recorded as text twice, no third request follows and the answer says why the run is open: '
    . json_encode([$loop['outcome'], $form47($events), count($prompts)]));
[$loop, $prompts, $titles, $ran, $events, $goalsInput] = $planCase([$doneBlock('Fertig.'), "Ich lege die Ziele fest:\n```\n" . $planMarker . "\n```", $doneBlock('Fertig.')], $planTools, ['index.html']);
goals_test($loop['outcome'] === 'completed' && $ran === ['prun','task_goals'] && $drafts47($prompts) === [] && $form47($events) === []
  && ($nowEvent = array_values(array_filter($events, static fn(array $e): bool => $e[0] === 'Auftragsziele werden nachgereicht'))) !== []
  && ($nowEvent[0][1]['reason'] ?? '') === 'task_goals_missing_step',
  'goals in a code fence after a sentence answer the first request: they run and no draft is needed');
[$loop, $prompts, $titles, $ran, $events] = $planCase([$doneBlock('Fertig.'), $doneBlock('Fertig, wirklich.'), $doneBlock('Fertig!')], $planTools, [], 'Exitcode 1');
goals_test($loop['outcome'] !== 'completed' && $drafts47($prompts) === [] && $form47($events) === [[1,'done']]
  && !in_array('Zielvorlage aus bestaetigten Schritten', $titles, true),
  'with no file left and no passed check there is nothing to draft: the form is recorded, no second request: ' . json_encode([$form47($events), count($prompts)]));
[$loop, $prompts, $titles, $ran, $events] = $planCase([$doneBlock('Fertig.'), $doneBlock('Fertig, wirklich.'),
  '[COREUI_TASK_BLOCKED]Ich kann nicht sagen, welcher Teil zu welchem Ziel gehoert.[/COREUI_TASK_BLOCKED]'], $planTools, ['index.html']);
goals_test($loop['outcome'] !== 'completed' && $ran === ['prun'] && $form47($events) === [[1,'done']]
  && str_contains((string)$loop['out'], 'Ich kann nicht sagen, welcher Teil zu welchem Ziel gehoert.'),
  'a blocker in answer to the draft ends the run with the Core\'s reason: ' . json_encode([$loop['outcome'], $loop['out']], JSON_UNESCAPED_UNICODE));
// #374 (0.9.50): a live run sent the same plan three times and got one general refusal each time ("Der Arbeitsplan konnte
// nicht bestaetigt werden ..."), which named nothing it could correct, until the run ended without progress. Every
// refusal of the plan's form now has its own code, which the step shows as its reason, and names the goal, the field
// and the value the server read; refusals a plan cannot fix say so.
$general = coreui_task_goals_refusal(new InvalidArgumentException('unknown_code'));
$refused = static function (mixed $bad, array $tools) use ($allowed): Throwable {
  try {
    $plan = is_string($bad) ? json_decode($bad, true, 512, JSON_THROW_ON_ERROR) : $bad;
    if (!is_array($plan)) throw new CoreuiTaskGoalsRefusal('task_goals_object_invalid');
    coreui_task_goals_normalise($plan, $tools === [] ? $allowed : $tools);
  } catch (Throwable $e) { return $e; }
  return new RuntimeException('accepted');
};
$v2 = static fn(array $goals, array $extra = []): array => ['version'=>2, 'goals'=>$goals] + $extra;
$file = ['id'=>'seite','kind'=>'file','path'=>'index.html'];
$cases = [
  ['{"version":2,"goals":[{"id":"seite","kind":"file","path":"index.html"},]}', [], 'task_goals_json_invalid', ['kein gueltiges JSON', 'Syntax error', 'ohne Komma nach dem letzten Eintrag']],
  ['"nur Text"', [], 'task_goals_object_invalid', ['muss ein JSON-Objekt sein']],
  [['version'=>'2','goals'=>[$file]], [], 'task_goals_version_invalid', ['"version" muss die Zahl 2 sein', 'gefunden: «2»']],
  [['goals'=>[$file]], [], 'task_goals_version_invalid', ['gefunden: kein "version"']],
  [$v2([$file], ['auftrag'=>'Website']), [], 'task_goals_fields_invalid', ['nur "version", "goals", "context" erlaubt, nicht "auftrag"']],
  [['version'=>1,'goals'=>[$file],'context'=>['Danke']], [], 'task_goals_fields_invalid', ['nur "version", "goals" erlaubt, nicht "context"']],
  [$v2([]), [], 'task_goals_list_invalid', ['"goals" muss eine nicht leere Liste']],
  [$v2([$file, 'script.js']), [], 'task_goal_object_invalid', ['Ziel 2 ist kein Objekt']],
  [$v2([$file + ['description'=>'Startseite', 'status'=>'neu']]), [], 'task_goal_fields_invalid', ['Ziel 1 «seite» hat Felder, die es nicht gibt: "description", "status"', '"covers"']],
  [['version'=>1,'goals'=>[$file + ['covers'=>['x']]]], [], 'task_goal_fields_invalid', ['"covers"', 'Ein Ziel hat nur "id", "kind", "path", "input", "label", "depends_on".']],
  [$v2([['id'=>'index.html','kind'=>'file','path'=>'index.html']]), [], 'task_goal_id_invalid', ['Ziel 1: "id" muss mit einem Buchstaben beginnen', 'gefunden: «index.html»']],
  [$v2([['kind'=>'file','path'=>'index.html']]), [], 'task_goal_id_invalid', ['gefunden: keine "id"']],
  [$v2([$file, $file]), [], 'task_goal_id_duplicate', ['Ziel 2 «seite»', 'hat schon ein anderes Ziel']],
  [$v2([['id'=>'test','kind'=>'test','input'=>'python -m unittest']]), [], 'task_goal_kind_invalid', ['Ziel 1 «test»', '"kind" muss "file", "readback", "check" oder "http" sein (gefunden: «test»)']],
  [$v2([$file + ['label'=>"zwei\nZeilen"]]), [], 'task_goal_label_invalid', ['Ziel 1 «seite»: "label"']],
  [$v2([$file + ['depends_on'=>'test']]), [], 'task_goal_dependencies_invalid', ['"depends_on" muss eine Liste', 'gefunden: «test»']],
  [$v2([$file + ['depends_on'=>['seite']]]), [], 'task_goal_dependencies_invalid', ['nicht die eigene']],
  [$v2([$file + ['depends_on'=>['tests']]]), [], 'task_goal_dependency_missing', ['Ziel «seite» haengt von «tests» ab, aber kein Ziel hat diese "id"']],
  [$v2([$file + ['depends_on'=>['b']], ['id'=>'b','kind'=>'file','path'=>'x.css','depends_on'=>['seite']]]), [], 'task_goal_cycle', ['im Kreis']],
  [$v2([$file + ['input'=>'cat index.html']]), [], 'task_goal_input_extra', ['Ziel 1 «seite»: Ein Ziel der Art "file" oder "readback" hat nur "path"']],
  [$v2([['id'=>'seite','kind'=>'readback']]), [], 'task_goal_path_missing', ['braucht "path"']],
  [$v2([['id'=>'seite','kind'=>'file','path'=>'../geheim.html']]), [], 'task_goal_path_invalid', ['«../geheim.html» ist kein Pfad im Projekt']],
  [$v2([['id'=>'seite','kind'=>'file','path'=>'programm.exe']]), [], 'task_goal_path_type', ['«programm.exe» hat keine Dateiendung']],
  [$v2([['id'=>'test','kind'=>'check']]), [], 'task_goal_input_missing', ['den Pruefbefehl']],
  [$v2([['id'=>'test','kind'=>'check','input'=>"python -m unittest\necho ok"]]), [], 'task_goal_input_lines', ['eine einzige Zeile']],
  [$v2([['id'=>'vorschau','kind'=>'http','input'=>'/','path'=>'index.html']]), [], 'task_goal_path_extra', ['Ziel 1 «vorschau»: Ein Ziel der Art "check" oder "http" hat nur "input"']],
  [$v2([['id'=>'test','kind'=>'check','input'=>'python -m unittest -v']]), ['pfile_read'], 'task_goal_tool_unavailable', ['Ziel 1 «test»: Ein Ziel der Art "check" ist in diesem Auftrag nicht moeglich']],
  [$v2([$file]), ['prun'], 'task_goal_tool_unavailable', ['Ein Ziel der Art "file"']],
];
foreach ($cases as [$bad, $tools, $code, $words]) {
  $e = $refused($bad, $tools);
  $text = coreui_task_goals_refusal($e);
  $missing = array_values(array_filter($words, static fn(string $w): bool => !str_contains($text, $w)));
  goals_test(coreui_task_goals_refusal_reason($e) === $code && $text !== $general && $missing === []
    && preg_match('~Model|\x{2013}|\x{2014}~u', $text) !== 1,
    'a refused plan has its own reason and names what to fix: ' . json_encode([$code, coreui_task_goals_refusal_reason($e), $missing, $text], JSON_UNESCAPED_UNICODE));
}
// The same set of plans is refused as before; only the words changed. A valid plan of every kind still passes.
$validAll = $v2([$file, ['id'=>'lesen','kind'=>'readback','path'=>'index.html','depends_on'=>['seite'],'label'=>'Gelesen'],
  ['id'=>'test','kind'=>'check','input'=>'python -m unittest -v','covers'=>['teste sie']], ['id'=>'vorschau','kind'=>'http','input'=>'/']], ['context'=>['Danke']]);
goals_test(count(coreui_task_goals_normalise($validAll, $allowed)['goals']) === 6, 'a valid plan of every kind is still accepted with its barriers');
// Refusals a plan cannot fix say so; an unknown error keeps the general words and reason, and never shows its own text.
$locked = coreui_task_goals_refusal(new RuntimeException('task_goals_locked'));
$inactive = coreui_task_goals_refusal(new RuntimeException('task_goals_run_inactive'));
$db = new PDOException('SQLSTATE[HY000]: General error: geheim');
goals_test(str_contains($locked, 'schon festgelegt und lassen sich nicht mehr aendern') && str_contains($locked, 'Lege keine neuen Ziele fest')
  && coreui_task_goals_refusal_reason(new RuntimeException('task_goals_locked')) === 'task_goals_locked'
  && str_contains($inactive, 'Lege sie nicht erneut fest') && coreui_task_goals_refusal(new RuntimeException('task_step_closed')) === $inactive
  && coreui_task_goals_refusal_reason($db) === 'task_goals_invalid' && coreui_task_goals_refusal($db) === $general
  && !str_contains(coreui_task_goals_refusal($db), 'geheim') && coreui_task_goals_refusal_reason(new Error('task_goal_cycle')) === 'task_goals_invalid'
  && coreui_task_goals_refusal_reason(new InvalidArgumentException('Task goals: <b>')) === 'task_goals_invalid',
  'a stored plan, an ended run and an unknown error each have their own words; no error text reaches the reason or the Core');
// A value the Core sent is shown short, on one line and as valid text.
$long = coreui_task_goals_refusal($refused($v2([['id'=>'seite','kind'=>str_repeat('x', 200) . "\n<b>"]]), []));
goals_test(str_contains($long, '«' . str_repeat('x', 60) . '…»') && !str_contains($long, "\n") && preg_match('//u', $long) === 1,
  'a long or multi-line value is shown cut to one line: ' . $long);

echo "CoreAI task goals: typed dependencies, every refused plan with its own reason naming the goal, field and value to fix, every part of the request met by a goal or named as context, part status, a plan for every run that changes files, one request for a missing plan, the form of a reply without goals, one second request with a plan drafted from the proven steps, goals after text or in a code fence, one repair before an unproven finish, current file revisions, check identity, stale-proof rejection, grants and receipt isolation OK\n";
