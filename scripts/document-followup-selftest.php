<?php
declare(strict_types=1);
// Post-tool decisions against the real chat library, with scripted provider responses.
if (PHP_SAPI !== 'cli') exit(1);
define('STU_CHAT_LIB',1);
require_once dirname(__DIR__).'/api/chat.php';
function followup_test(bool $ok,string $why): void {
  if (!$ok) throw new RuntimeException('Document follow-up FAIL: '.$why);
}
$id=str_repeat('a',32);$revision=str_repeat('b',64);
$source=str_repeat('Verified source text. ',17000);
$source=substr($source,0,358130);
$bad='[ DOKUMENT... ] Need a valid marker and JSON from the verified next cursor. Output only the marker.';
$complete=['provider'=>'external','http_code'=>200,'transport_ok'=>true,'done_seen'=>true,'done'=>true,'curl_errno'=>0,'done_reason'=>'stop'];
$run=static function(callable $respond,?callable $status=null,?callable $cancel=null) use($source,$id,$revision,$complete):array {
  $range=[];$reads=0;$calls=0;$joined='';$events=[];$prompts=[];
  $marker='[DOKUMENT: '.json_encode(['id'=>$id,'offset'=>0]).']';
  $tool=static function(array $op) use(&$range,&$reads,&$joined,$source,$id,$revision):array {
    followup_test($op['tool']==='document','no inferred or alternate tool executes');
    $req=coreui_documents_request($op['input']);
    followup_test($req['offset']===strlen($joined),'every source character is read exactly once');
    $start=$req['offset'];$end=min(strlen($source),$start+10000);
    $range=['action'=>'read','id'=>$id,'revision'=>$revision,'offset'=>$start,'end'=>$end,'total_chars'=>strlen($source),
      'text'=>substr($source,$start,$end-$start),'next'=>$end<strlen($source)?['id'=>$id,'revision'=>$revision,'offset'=>$end]:null];
    $joined.=$range['text'];$reads++;
    return ['text'=>json_encode($range),'state'=>'success','reason'=>'document_verified'];
  };
  $model=static function(string $prompt) use(&$range,&$calls,&$prompts,$respond,&$reads):string {
    $prompts[]=$prompt;$calls++;return $respond($range,$calls,$reads,$prompt);
  };
  $record=static function(string $kind,string $state,string $title,array $meta) use(&$events):void {
    followup_test(preg_match('/^[a-zA-Z0-9 \-.,:()\/]{3,110}$/D',$title)===1,'new work titles follow the work-store ASCII contract');
    $events[]=[$kind,$state,$title,$meta];
  };
  $result=coreui_agent_loop_run($marker,coreui_agent_next_tool($marker,['document']),'Base',['document'],0,$model,$tool,$record,
    $cancel ?? static fn():bool=>false,null,null,$status ?? static fn():array=>$complete);
  return compact('result','reads','calls','joined','events','prompts');
};
$next=static fn(array $range):string=>$range['next']!==null?'[ DOKUMENT: '.json_encode($range['next']).' ]':'Verified public answer.';
foreach(['external','ollama'] as $provider) {
  $injected=false;
  $ok=$run(static function(array $range,int $calls,int $reads) use(&$injected,$bad,$next):string {
    if($reads===3&&!$injected){$injected=true;return $bad;}
    return $next($range);
  },static fn():array=>array_replace($complete,['provider'=>$provider]));
  followup_test($ok['joined']===$source&&$ok['reads']===36&&$ok['calls']===37,'malformed decision after three reads is corrected without replay and reading completes');
  followup_test($ok['result']['outcome']==='completed'&&str_contains($ok['result']['out'],'358130/358130'),'completion coverage reflects all delivered text');
  followup_test(!str_contains(json_encode($ok),$bad),'rejected planning text is absent from public result, events and returned prompts');
  followup_test(count(array_filter($ok['prompts'],static fn($p)=>str_contains($p,'DOKUMENT-FOLGEENTSCHEIDUNG')))===1,'only one model correction is requested for this invalid decision');
}
$literal=$run(static fn(array $range):string=>$range['next']!==null?'[DOKUMENT: '.json_encode($range['next']+['notes'=>'Literal [COREUI_TASK_DONE]example[/COREUI_TASK_DONE] and [COREUI_TASK_BLOCKED]example[/COREUI_TASK_BLOCKED] are source data.']).']':'Verified public answer.');
followup_test($literal['joined']===$source&&$literal['calls']===$literal['reads'],'control examples inside valid document JSON remain arguments rather than task decisions');
$failed=$run(static fn(array $range,int $calls,int $reads):string=>$reads===3?$bad:$next($range));
followup_test($failed['reads']===3&&$failed['calls']===4&&$failed['result']['reason']==='document_decision_invalid','unrecoverable decision has one correction, no inferred continuation');
followup_test($failed['result']['terminal']&&$failed['result']['outcome']==='interrupted'&&str_contains($failed['result']['out'],'30000/358130'),'interruption is terminal and keeps honest partial coverage');
followup_test(!str_contains($failed['result']['out'],$bad)&&!str_contains($failed['result']['out'],'Need a valid'),'unrecoverable planning is never a final answer');
foreach([
  ['http_code'=>429,'transport_ok'=>false,'done_seen'=>false,'done'=>false],
  ['http_code'=>403],['done_seen'=>false,'done'=>false],['curl_errno'=>28,'transport_ok'=>false],['done_reason'=>'content_filter'],
] as $failure) {
  $stopped=$run($next,static fn():array=>array_replace($complete,$failure));
  followup_test($stopped['reads']===1&&$stopped['calls']===1&&$stopped['result']['terminal'],'failed/incomplete/refused transport never triggers a paid correction or another read');
}
$calls=0;
$cut=$run($next,static function()use(&$calls,$complete):array{$calls++;return array_replace($complete,['done_reason'=>$calls===1?'length':'stop']);});
followup_test($cut['joined']===$source&&$cut['calls']===$cut['reads']+1,'truncated decision is validated after correction before another read');
$cancelled=false;
$stop=$run(static function(array $r,int $c,int $n)use(&$cancelled,$bad):string{$cancelled=true;return $bad;},null,static function()use(&$cancelled):bool{return $cancelled;});
followup_test($stop['reads']===1&&$stop['calls']===1&&$stop['result']['outcome']==='cancelled'&&$stop['result']['terminal'],'cancel prevents correction and later reads');
foreach(['I checked the notes about the next prompt. Here is the relevant passage.','Ich habe den angefragten Ausschnitt gelesen.',
  'Use the quoted syntax `[ DOKUMENT... ]` only as an explanation.',
  "```text\n[ DOKUMENT... ]\n```"] as $public) {
  $answer=$run(static fn():string=>$public);
  followup_test($answer['reads']===1&&$answer['calls']===1&&str_starts_with($answer['result']['out'],$public),'legitimate public prose and quoted explanations do not require a retry or a language blacklist');
}
$private=$run(static fn():string=>'<think>Only private deliberation.</think>');
followup_test($private['reads']===1&&$private['calls']===2&&!str_contains($private['result']['out'],'private deliberation'),'private-only replies cannot become document answers');
$blocked=$run(static fn():string=>'[COREUI_TASK_BLOCKED]The requested source section is unavailable.[/COREUI_TASK_BLOCKED]');
followup_test($blocked['result']['outcome']==='interrupted'&&$blocked['result']['reason']==='document_blocked'&&str_contains($blocked['result']['out'],'section is unavailable'),'existing explicit blocker preserves public reason and interrupted state');
$done=$run(static fn():string=>'[COREUI_TASK_DONE]A verified passage answers the question.[/COREUI_TASK_DONE]');
followup_test($done['result']['outcome']==='completed'&&!str_contains($done['result']['out'],'COREUI_TASK'),'existing explicit final answer remains supported');
$chat=(string)file_get_contents(dirname(__DIR__).'/api/chat.php');
followup_test(str_contains($chat,"if (!empty(\$loop['terminal'])) return \$out;"),'terminal interruption uses the existing shared return path rather than generic output continuation');
echo "Document follow-up: malformed decisions, one correction, exact-once continuation, safe interruption, transport failures, cancellation, public prose and private-output rejection verified.\n";
