<?php
declare(strict_types=1);
// Offline real extractor, SQLite ownership and scripted existing-loop regression.
if (PHP_SAPI !== 'cli') exit(1);
$root=dirname(__DIR__);
require_once $root.'/api/ember_attachments.php';
require_once $root.'/api/console_attachment_store.php';
require_once $root.'/api/console_compaction.php';
require_once $root.'/api/console_agent_loop.php';
function doc_test(bool $ok,string $why): void {
  if (!$ok) throw new RuntimeException('Document tools FAIL: '.$why);
}
function ember_cfg(string $key,$default=null) { return $default; }
function fixture_pdf(array $pages): string {
  $objects=['<< /Type /Catalog /Pages 2 0 R >>','', '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];$kids=[];
  foreach($pages as $page) {
    $id=count($objects)+1;$kids[]="$id 0 R";
    $objects[]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents '.($id+1).' 0 R >>';
    $stream="BT /F1 10 Tf 30 750 Td 12 TL\n";
    foreach(explode("\n",$page) as $line) $stream.='('.str_replace(['\\','(',')'],['\\\\','\\(','\\)'],$line).") Tj T*\n";
    $stream.="ET\n";$objects[]='<< /Length '.strlen($stream).">>\nstream\n".$stream.'endstream';
  }
  $objects[1]='<< /Type /Pages /Count '.count($kids).' /Kids ['.implode(' ',$kids).'] >>';
  $pdf="%PDF-1.4\n";$offsets=[0];
  foreach($objects as $i=>$object) { $offsets[]=strlen($pdf);$pdf.=($i+1)." 0 obj\n$object\nendobj\n"; }
  $xref=strlen($pdf);$pdf.="xref\n0 ".count($offsets)."\n0000000000 65535 f \n";
  foreach(array_slice($offsets,1) as $at) $pdf.=sprintf("%010d 00000 n \n",$at);
  return $pdf.'trailer << /Size '.count($offsets)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
}
$dir=$root.'/var/console_media/document-selftest-'.bin2hex(random_bytes(6));
if (!mkdir($dir,0700,true)) throw new RuntimeException('Cannot create isolated document fixtures');
try {
  $pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
  $pdo->exec('CREATE TABLE stu_console_sessions(id TEXT,user_id INTEGER,archived_at TEXT,locked_at TEXT); CREATE TABLE stu_chat_messages(id INTEGER,user_id INTEGER,session_id TEXT,channel TEXT,alliance_id INTEGER,deleted_at TEXT,file_uuid TEXT); CREATE TABLE stu_console_media(uuid TEXT,user_id INTEGER,orig_name TEXT,rel_path TEXT,mime_type TEXT,kind TEXT); CREATE TABLE stu_console_message_attachments(message_id INTEGER,media_uuid TEXT,user_id INTEGER,position INTEGER)');
  $session='session_432_owner';
  $pdo->exec("INSERT INTO stu_console_sessions(id,user_id) VALUES ('$session',7),('session_other_432',7),('session_foreign_432',8)");
  $insert=function(string $id,string $name,string $bytes,string $mime='application/octet-stream') use($pdo,$dir,$root,$session): string {
    $path=$dir.'/'.$name;file_put_contents($path,$bytes);
    $st=$pdo->prepare('INSERT INTO stu_console_media VALUES (?,7,?,?,?,\'document\')');
    $st->execute([$id,$name,substr($path,strlen($root)+1),$mime]);
    $msg=(int)$pdo->query('SELECT COUNT(*) FROM stu_chat_messages')->fetchColumn()+1;
    $pdo->prepare('INSERT INTO stu_chat_messages VALUES (?,7,?,\'console\',NULL,NULL,NULL)')->execute([$msg,$session]);
    $pdo->prepare('INSERT INTO stu_console_message_attachments VALUES (?,?,7,0)')->execute([$msg,$id]);
    return $path;
  };
  $run=function(array $r,int $uid=7,?string $sid=null) use($pdo,$session): array {
    $result=coreui_documents_run($pdo,$uid,$sid ?? $session,json_encode($r,JSON_UNESCAPED_UNICODE));
    return [json_decode($result['text'],true,512,JSON_THROW_ON_ERROR),$result];
  };
  $docId=str_repeat('a',32);$pdfId=str_repeat('b',32);
  $body="BEGIN_VERIFIED_DOCUMENT\n";
  for($i=0;$i<1800;$i++) $body.="Abschnitt $i: Unicode Grüße αβγ und überprüfbare Handlung im Dokument.\n".($i===900?"ONLY_IN_THE_MIDDLE_432\n":'');
  $body.='END_VERIFIED_DOCUMENT';
  $zip=new ZipArchive();$docPath=$dir.'/book.docx';$zip->open($docPath,ZipArchive::CREATE);
  $xml='<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="urn:test"><w:body>';
  foreach(explode("\n",$body) as $line) $xml.='<w:p><w:r><w:t>'.htmlspecialchars($line,ENT_XML1|ENT_QUOTES,'UTF-8').'</w:t></w:r></w:p>';
  $zip->addFromString('word/document.xml',$xml.'</w:body></w:document>');$zip->close();
  $insert($docId,'book.docx',(string)file_get_contents($docPath));
  $pages=[];
  for($p=0;$p<18;$p++) { $page=$p===0?'BEGIN_VERIFIED_DOCUMENT':"Page $p";for($l=0;$l<50;$l++) $page.="\nPage $p line $l has verifiable book content.".($p===9&&$l===25?' ONLY_IN_THE_MIDDLE_432':'');$pages[]=$page; }
  $pages[17].="\nEND_VERIFIED_DOCUMENT";
  $insert($pdfId,'book.pdf',fixture_pdf($pages),'application/pdf');
  foreach([$docId,$pdfId] as $id) {
    $path=$id===$docId?$docPath:$dir.'/book.pdf';
    $preview=$id===$docId?ember_attach_read_ooxml($path,'docx',4000):ember_attach_read_pdf($path,4000);
    doc_test(is_string($preview)&&!str_contains($preview,'ONLY_IN_THE_MIDDLE_432')&&str_contains($preview,'Mittelteil ausgelassen'),'real preview reproduces omitted middle');
    [$found,$result]=$run(['action'=>'search','id'=>$id,'query'=>'ONLY_IN_THE_MIDDLE_432']);
    doc_test($result['state']==='success'&&count($found['hits'])===1&&str_contains($found['hits'][0]['text'],'ONLY_IN_THE_MIDDLE_432'),'literal search finds middle of real PDF and DOCX');
    [$middle]=$run($found['hits'][0]['read']);
    doc_test(str_contains($middle['text'],'ONLY_IN_THE_MIDDLE_432'),'returned search cursor reads source range');
    $next=['id'=>$id];$joined='';$steps=[];
    do { [$data,$result]=$run($next);doc_test($result['state']==='success','every sequential chunk succeeds');$joined.=$data['text'];$steps[]=['tool'=>'document','state'=>'success','result'=>$result['text']];$next=$data['next']; } while($next!==null);
    $source=coreui_documents_source(coreui_documents_rows($pdo,7,$session,$id)[0]);
    doc_test($joined===$source['text']&&str_contains($joined,'ONLY_IN_THE_MIDDLE_432'),'all chunks reconstruct entire extracted text without gaps or Unicode corruption');
    doc_test(str_contains(coreui_documents_coverage($steps),'vollstaendig abschnittsweise bereitgestellt'),'coverage confirms delivered text only');
    doc_test(!str_contains(coreui_documents_coverage([$steps[0],$steps[0]]),'vollstaendig abschnittsweise'),'duplicate chunks cannot fake full coverage');
    doc_test(str_contains(coreui_documents_coverage([['tool'=>'document','state'=>'success','result'=>json_encode($found)]]),'Suchauszuege'),'search is never counted as a full read');
  }
  foreach([[8,$session],[7,'session_other_432'],[7,'session_missing_432']] as [$uid,$sid]) {
    [$data,$result]=$run(['id'=>$docId],$uid,$sid);doc_test($result['state']==='error'&&$data['error']==='document_not_in_this_chat','account and chat isolation');
  }
  foreach(['locked_at','archived_at'] as $state) {
    $pdo->exec("UPDATE stu_console_sessions SET $state='unavailable' WHERE id='$session'");
    [$data]=$run(['id'=>$docId]);doc_test($data['error']==='document_not_in_this_chat','PIN-locked or archived chat revokes access even after extraction was cached');
    $pdo->exec("UPDATE stu_console_sessions SET $state=NULL WHERE id='$session'");
  }
  $pdo->exec('UPDATE stu_chat_messages SET deleted_at=\'hidden\' WHERE id=1');
  [$data]=$run(['id'=>$docId]);doc_test($data['error']==='document_not_in_this_chat','hidden or deleted message revokes source access even after cached extraction');
  $pdo->exec('UPDATE stu_chat_messages SET deleted_at=NULL WHERE id=1');
  [$first]=$run(['id'=>$docId]);
  foreach([['id'=>'../../etc/passwd'],['id'=>$docId,'offset'=>-1],['id'=>$docId,'offset'=>'100'],['id'=>$docId,'offset'=>100],['id'=>$docId,'revision'=>'bad'],['id'=>$docId,'action'=>'write'],['id'=>$docId,'action'=>'search','query'=>'']] as $invalid) {
    [$data,$result]=$run($invalid);doc_test($result['state']==='error'&&!str_contains($result['text'],$root),'invalid operations fail without host paths');
  }
  $textId=str_repeat('c',32);$textPath=$insert($textId,'mutable.txt',str_repeat('hello ',3000),'text/plain');
  [$first]=$run(['id'=>$textId]);file_put_contents($textPath,str_repeat('changed ',2500));
  [$data]=$run($first['next']);doc_test($data['error']==='document_changed','revision cursor rejects changed source');
  $badId=str_repeat('d',32);$insert($badId,'corrupt.docx','not a zip');[$data]=$run(['id'=>$badId]);doc_test($data['error']==='document_extract_failed','corrupt DOCX fails honestly');
  $scanId=str_repeat('e',32);$insert($scanId,'scan.pdf',fixture_pdf(['']),'application/pdf');[$data]=$run(['id'=>$scanId]);doc_test($data['error']==='document_no_text_layer_or_extract_failed','scanned PDF cannot claim complete OCR');
  $bombPath=$dir.'/bomb.docx';$zip=new ZipArchive();$zip->open($bombPath,ZipArchive::CREATE);$zip->addFromString('word/document.xml',str_repeat('x',EMBER_ATTACH_EXTRACT_BYTES+1));$zip->close();
  $bombId=str_repeat('f',32);$insert($bombId,'bomb.docx',(string)file_get_contents($bombPath));[$data]=$run(['id'=>$bombId]);doc_test($data['error']==='document_extraction_limit','compressed document extraction cap retained');
  $escapeId=str_repeat('1',32);$insert($escapeId,'escape.txt','');$pdo->exec("UPDATE stu_console_media SET rel_path='AGENTS.md' WHERE uuid='$escapeId'");[$data]=$run(['id'=>$escapeId]);doc_test($data['error']==='document_file_unavailable','storage path cannot escape upload root');
  $link=$dir.'/link.txt';symlink($textPath,$link);$pdo->prepare('UPDATE stu_console_media SET rel_path=? WHERE uuid=?')->execute([substr($link,strlen($root)+1),$escapeId]);[$data]=$run(['id'=>$escapeId]);doc_test($data['error']==='document_file_unavailable','symlink uploads are rejected');
  [$list]=$run(['action'=>'list']);doc_test(count($list['files'])===7,'persisted multi-upload index works without current message markers');
  doc_test(str_contains(coreui_documents_hint($pdo,7,$session),$docId)&&coreui_documents_hint($pdo,8,$session)==='','follow-up prompt index is owner scoped');
  // A timed-out extractor can emit plausible text before failing. Neither
  // process route may label that partial stream as a complete source.
  $partialId=str_repeat('2',32);$partialPath=$insert($partialId,'partial.pdf',fixture_pdf(['Plausible partial text']),'application/pdf');
  $fake=$dir.'/pdftotext';file_put_contents($fake,"#!/bin/sh\nprintf 'Plausible partial text'\nexit 124\n");chmod($fake,0700);
  $oldPath=(string)getenv('PATH');putenv('PATH='.$dir.':'.$oldPath);
  try {
    [$partial,$result]=$run(['id'=>$partialId]);doc_test($result['state']==='error'&&$partial['error']==='document_extract_failed','partial timed-out extractor output is never a full reading');
    $probe=$dir.'/status-probe.php';file_put_contents($probe,'<?php require $argv[1]."/api/ember_attachments.php"; $meta=[]; $text=ember_attach_read_pdf($argv[2],10000,$meta); echo json_encode([$text,$meta]);');
    $output=(string)shell_exec(escapeshellarg(PHP_BINARY).' -d disable_functions=popen,proc_open '.escapeshellarg($probe).' '.escapeshellarg($root).' '.escapeshellarg($partialPath));
    $status=json_decode($output,true);doc_test(is_array($status)&&$status[1]['failed']===true&&!str_contains((string)$status[0],'COREUI_PDF_EXIT'),'disabled-popen fallback preserves failure status and removes its trailer');
  } finally {putenv('PATH='.$oldPath);unlink($fake);}
  // More than one index page: no attachment is silently lost.
  for($i=0;$i<23;$i++) $insert(sprintf('%032x',100+$i),'list-'.$i.'.txt','text','text/plain');
  [$page1]=$run(['action'=>'list']);[$page2]=$run($page1['next']);
  doc_test(count($page1['files'])===20&&count($page2['files'])===11&&$page2['next']===null,'attachment index pagination covers every stored source');
  // Legacy installations with only file_uuid remain readable.
  $pdo->exec("UPDATE stu_chat_messages SET file_uuid='$docId' WHERE id=1; DROP TABLE stu_console_message_attachments");
  [$data,$result]=$run(['id'=>$docId]);doc_test($result['state']==='success','legacy file_uuid association remains readable');
  $marker='[DOKUMENT: '.json_encode(['id'=>$docId]).']';
  doc_test(coreui_agent_next_tool($marker,['document'])['tool']==='document'&&coreui_agent_next_tool($marker,[])===null,'tool permission is enforced by parser');
  foreach(['Example: '.$marker,'`'.$marker.'`',"```\n$marker\n```",$marker.' extra','[DOKUMENT: {"id":"../../etc/passwd"}]'] as $quoted) doc_test(coreui_documents_extract($quoted)===null,'only a valid standalone document marker executes');
  $chat=(string)file_get_contents($root.'/api/chat.php');
  foreach(['ember_without_inline_code','ember_strip_stray_tool_markers','ember_py_extract_marker','ember_extract_web_marker','ember_extract_browse_marker','ember_agent_run_tool','ember_agent_loop_first_tool'] as $fn) {preg_match('~^function '.$fn.'\(.*?^}~ms',$chat,$m);eval($m[0]);}
  doc_test(trim(ember_strip_stray_tool_markers($marker))===''&&str_contains(ember_strip_stray_tool_markers('Example: `'.$marker.'`'),$marker),'unexecuted tool marker stripped while quoted example retained');
  preg_match('~^const COREUI_AGENT_LOOP_FIRST_TOOLS = .*?;~ms',$chat,$constant);eval($constant[0]);
  $literal='[DOKUMENT: '.json_encode(['id'=>$docId,'action'=>'search','query'=>'[BROWSE: external page] [WEB: search] [PY]code[/PY]']).']';
  doc_test(ember_agent_loop_first_tool($literal,['document'])['tool']==='document'&&ember_extract_web_marker($literal)===null&&ember_extract_browse_marker($literal)===null&&ember_py_extract_marker($literal)===null,'literal query markers cannot dispatch another tool before streaming handoff');
  $dispatched=ember_agent_run_tool($pdo,['tool'=>'document','input'=>json_encode(['id'=>$docId])],'console',7,$session,0,0);
  doc_test($dispatched['state']==='success','shared synchronous/SSE dispatcher executes scoped real read');
  $global=ember_agent_run_tool($pdo,['tool'=>'document','input'=>json_encode(['id'=>$docId])],'global',7,$session,0,0);
  doc_test($global['state']==='error','global channel cannot read private chat documents');
  $last=[];$calls=0;$prompts=[];
  $model=function(string $prompt) use(&$last,&$calls,&$prompts): string { $calls++;$prompts[]=$prompt;return $last['next']!==null?'[DOKUMENT: '.json_encode($last['next']+['notes'=>'Verified working summary']).']':'Reading finished from source.'; };
  $tool=function(array $t) use(&$last,$pdo,$session): array { $result=coreui_documents_run($pdo,7,$session,$t['input']);$last=json_decode($result['text'],true);return $result; };
  $loop=coreui_agent_loop_run($marker,coreui_agent_next_tool($marker,['document']),'Base',['document','pfile_write','pfile_edit','prun'],0,$model,$tool,static function(...$args): void {},static fn():bool=>false);
  doc_test($loop['steps']>6&&$calls===$loop['steps']&&str_contains($loop['out'],'vollstaendig abschnittsweise bereitgestellt'),'book continues past six chunks through the existing loop');
  doc_test(!str_contains(end($prompts),'Setze den Projektauftrag')&&str_contains(end($prompts),'Verified working summary'),'document reading is not a project protocol and retains working notes');
  doc_test(substr_count(end($prompts),'Abschnitt 100:')<=1&&strlen(end($prompts))<50000,'older full source chunks compact into receipts rather than growing book prompt');
  // Reported live response shape, through both actual shared entrypoints and
  // dispatcher. Every model continuation uses formatted markers too, so this
  // proves real source reading rather than merely hiding leaked commands.
  $pdo->prepare('UPDATE stu_chat_messages SET file_uuid=? WHERE id=2')->execute([$pdfId]);
  $format=static function(array $request,int $turn): string {
    $before=$turn%2===0 ? "Ich lese jetzt die gespeicherten Textabschnitte. 😅\n\n" : '';
    return $before."[ DOKUMENT:\n".json_encode($request,$turn%2===0?JSON_UNESCAPED_UNICODE:JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).' ]';
  };
  foreach([$docId,$pdfId] as $sourceId) foreach([false,true] as $streaming) foreach([false,true] as $badFollowup) {
    $initial=$format(['id'=>$sourceId,'offset'=>0],0);
    $allowed=['document','pfile_write','pfile_edit','prun'];
    $first=$streaming?ember_agent_loop_first_tool($initial,$allowed):coreui_agent_next_tool($initial,$allowed);
    doc_test($first!==null&&$first['tool']==='document','formatted sync/SSE first decision selects original attachment');
    $joined='';$lastRange=[];$reads=0;$followups=0;$middleSeen=false;$invalidInjected=false;
    $dispatch=function(array $operation) use($pdo,$session,&$joined,&$lastRange,&$reads,&$middleSeen): array {
      $result=ember_agent_run_tool($pdo,$operation,'console',7,$session,0,0);
      doc_test(is_array($result)&&$result['state']==='success','formatted call actually executes through shared scoped dispatcher');
      $lastRange=json_decode($result['text'],true);
      doc_test($lastRange['offset']===mb_strlen($joined),'formatted continuation has neither missing nor repeated source characters');
      $joined.=$lastRange['text'];$reads++;
      if(str_contains($lastRange['text'],'ONLY_IN_THE_MIDDLE_432')) $middleSeen=true;
      return $result;
    };
    $continue=function(string $prompt) use(&$lastRange,&$followups,$format,&$reads,$badFollowup,&$invalidInjected): string {
      $followups++;
      if ($badFollowup && $reads===3 && !$invalidInjected) { $invalidInjected=true; return '[ DOKUMENT... ] Internal marker-planning output instead of a decision.'; }
      return $lastRange['next']!==null?$format($lastRange['next']+['notes'=>'Verified working summary'],$followups):'The original source text was read in consecutive verified sections.';
    };
    $completed=coreui_agent_loop_run($initial,$first,'Base',$allowed,0,$continue,$dispatch,static function(...$args): void {},static fn():bool=>false);
    $original=coreui_documents_source(coreui_documents_rows($pdo,7,$session,$sourceId)[0])['text'];
    doc_test($joined===$original&&$middleSeen,'formatted sync/SSE decisions read the entire real PDF/DOCX including its middle');
    if (!$badFollowup) {
    doc_test($reads===$completed['steps']&&$followups===$reads,'first streaming decision is reused and every source range executes exactly once');
    } else {
      doc_test($invalidInjected&&$reads===$completed['steps']&&$followups===$reads+1,'real PDF/DOCX continuation corrects one invalid decision after three reads without repeating any source range');
    }
    doc_test(str_contains($completed['out'],'vollstaendig abschnittsweise bereitgestellt')&&!str_contains($completed['out'],'DOKUMENT')&&!str_contains($completed['out'],$sourceId),'final answer contains verified source coverage and no raw tool payload');
  }
  $wrongOwner=ember_agent_run_tool($pdo,ember_agent_loop_first_tool($format(['id'=>$docId],0),['document']),'console',8,$session,0,0);
  doc_test($wrongOwner['state']==='error','formatted calls still enforce account ownership at execution');
  $cancel=coreui_agent_loop_run($marker,coreui_agent_next_tool($marker,['document']),'Base',['document'],0,$model,static function(): string {throw new RuntimeException('Cancelled tool executed');},static function(...$args): void {},static fn():bool=>true);
  doc_test($cancel['steps']===0,'cancel prevents the next document read');
  $repeat=coreui_agent_loop_run($marker,coreui_agent_next_tool($marker,['document']),'Base',['document'],0,static fn(string $p):string=>$marker,$tool,static function(...$args): void {},static fn():bool=>false);
  doc_test($repeat['steps']===3&&$repeat['reason']==='document_no_progress','identical requests cannot loop forever');
  $attempt=0;
  $badMarker='[DOKUMENT: '.json_encode(['id'=>$docId,'revision'=>str_repeat('0',64),'offset'=>1]).']';
  $badModel=function(string $p) use(&$attempt,$docId): string {return '[DOKUMENT: '.json_encode(['id'=>$docId,'revision'=>str_repeat('0',64),'offset'=>++$attempt+1]).']';};
  $failed=coreui_agent_loop_run($badMarker,coreui_agent_next_tool($badMarker,['document']),'Base',['document'],0,$badModel,$tool,static function(...$args): void {},static fn():bool=>false);
  doc_test($failed['steps']===3&&$failed['reason']==='document_no_progress','changing invalid cursors cannot bypass consecutive extraction/access failure guard');
  $GLOBALS['COREUI_TASK_RESUME_ACTIVE']=true;
  try {
    $projectFailure=coreui_agent_loop_run($badMarker,coreui_agent_next_tool($badMarker,['document']),'Base',['document','pfile_write','pfile_edit','prun'],0,$badModel,$tool,static function(...$args): void {},static fn():bool=>false);
    doc_test($projectFailure['steps']===3&&$projectFailure['reason']==='no_progress','failed document cursors also stop in an already active project run');
  } finally {unset($GLOBALS['COREUI_TASK_RESUME_ACTIVE']);}
  $stream=(string)file_get_contents($root.'/api/console_stream.php');
  doc_test(substr_count($chat,'{$attachBlock}{$documentHint}{$userPromptBlock}')===2&&str_contains($chat,"return coreui_documents_run(\$pdo, \$channel === 'console' ? \$uid : 0"),'both prompt paths and shared dispatcher have scoped document access');
  doc_test(str_contains($stream,'($attachmentIds === [] || coreui_documents_extract($reply) !== null)'),'SSE reuses valid first document decision with attachments');
  echo "Document tools: real PDF/DOCX extraction, complete chunk reconstruction, search, ownership, revision, caps, follow-up access and formatted sync/SSE read-through checks passed.\n";
} finally {
  foreach(glob($dir.'/*') ?: [] as $path) unlink($path);
  rmdir($dir);
}
