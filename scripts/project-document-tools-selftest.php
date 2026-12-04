<?php
declare(strict_types=1);
// Original project sources with no editable files: real readers, SQLite scope and existing loop.
if(PHP_SAPI!=='cli')exit(1);
define('STU_CHAT_LIB',1);
require_once dirname(__DIR__).'/api/chat.php';
function project_doc_test(bool $ok,string $why):void{if(!$ok)throw new RuntimeException('Project documents FAIL: '.$why);}
function project_doc_pdf(array $pages):string{
  $objs=['<< /Type /Catalog /Pages 2 0 R >>','', '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];$kids=[];
  foreach($pages as $page){$id=count($objs)+1;$kids[]="$id 0 R";$objs[]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents '.($id+1).' 0 R >>';$body="BT /F1 10 Tf 30 750 Td 12 TL\n";foreach(explode("\n",$page)as$line)$body.='('.str_replace(['\\','(',')'],['\\\\','\\(','\\)'],$line).") Tj T*\n";$body.="ET\n";$objs[]='<< /Length '.strlen($body).">>\nstream\n".$body.'endstream';}
  $objs[1]='<< /Type /Pages /Count '.count($kids).' /Kids ['.implode(' ',$kids).'] >>';$pdf="%PDF-1.4\n";$offsets=[0];foreach($objs as$i=>$obj){$offsets[]=strlen($pdf);$pdf.=($i+1)." 0 obj\n$obj\nendobj\n";}$xref=strlen($pdf);$pdf.="xref\n0 ".count($offsets)."\n0000000000 65535 f \n";foreach(array_slice($offsets,1)as$off)$pdf.=sprintf("%010d 00000 n \n",$off);return$pdf.'trailer << /Size '.count($offsets)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
}
$root=dirname(__DIR__);$files=[];$dir=coreui_knowledge_upload_dir();if(!is_dir($dir))mkdir($dir,0750,true);
try{
  $pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
  $pdo->exec('CREATE TABLE stu_console_projects(id TEXT,user_id INTEGER,name TEXT,description TEXT,context_mode TEXT,instructions_md TEXT,pinned_at TEXT,created_at TEXT,workspace_session_id TEXT);
    CREATE TABLE stu_console_sessions(id TEXT,user_id INTEGER,project_id TEXT,title TEXT,since_id INTEGER,last_message_id INTEGER,last_read_message_id INTEGER,created_at TEXT,updated_at TEXT,archived_at TEXT,locked_at TEXT);
    CREATE TABLE stu_user_knowledge_sources(uuid TEXT,user_id INTEGER,project_id TEXT,title TEXT,original_name TEXT,stored_name TEXT,mime_type TEXT,file_size INTEGER,char_count INTEGER,chunk_count INTEGER,status TEXT,error_message TEXT,created_at TEXT,updated_at TEXT);
    CREATE TABLE stu_user_knowledge_chunks(id INTEGER PRIMARY KEY,source_uuid TEXT,user_id INTEGER,title TEXT,chunk_no INTEGER,chunk_text TEXT,created_at TEXT);
    CREATE TABLE stu_console_project_files(id INTEGER,project_id TEXT,user_id INTEGER,path TEXT,content TEXT,size_bytes INTEGER,sha256 TEXT,revision INTEGER,updated_at TEXT);
    CREATE TABLE stu_console_project_file_revisions(file_id INTEGER,revision INTEGER,path TEXT,content TEXT,size_bytes INTEGER,sha256 TEXT,source TEXT,session_id TEXT,message_id INTEGER,created_at TEXT);
    CREATE TABLE stu_console_media(uuid TEXT,user_id INTEGER,orig_name TEXT,rel_path TEXT,mime_type TEXT,kind TEXT);
    CREATE TABLE stu_chat_messages(id INTEGER,user_id INTEGER,session_id TEXT,channel TEXT,alliance_id INTEGER,deleted_at TEXT,file_uuid TEXT)');
  $a=str_repeat('1',32);$b=str_repeat('2',32);$foreign=str_repeat('3',32);$sid='project_source_chat';
  $q=$pdo->prepare('INSERT INTO stu_console_projects(id,user_id,name,description,context_mode,instructions_md,created_at) VALUES (?,?,?,\'\',\'open\',\'\',\'2026-01-01\')');
  foreach([[$a,7,'Reference project'],[$b,7,'Other project'],[$foreign,8,'Foreign project']]as$r)$q->execute($r);
  $q=$pdo->prepare('INSERT INTO stu_console_sessions(id,user_id,project_id,title) VALUES (?,?,?,\'Test\')');foreach([[$sid,7,$a],['other_source_chat',7,$b],['foreign_source_chat',8,$foreign],['normal_source_chat',7,null]]as$r)$q->execute($r);
  $create=static function(string $name,string $bytes,string $mime,string $project,int $uid=7)use($pdo,$dir,&$files):string{
    $id=bin2hex(random_bytes(16));$stored=$id.'.'.strtolower(pathinfo($name,PATHINFO_EXTENSION));$path=$dir.'/'.$stored;project_doc_test(!file_exists($path),'isolated fixture path');file_put_contents($path,$bytes);$files[]=$path;
    $pdo->prepare('INSERT INTO stu_user_knowledge_sources VALUES (?,?,?,?,?,?,?,?,?,?,\'ready\',NULL,\'2026-01-01\',\'2026-01-01\')')->execute([$id,$uid,$project,$name,$name,$stored,$mime,strlen($bytes),mb_strlen('Small indexed excerpt without the unique middle marker.'),1]);
    // Intentionally only a small indexed excerpt: the middle must come from the original.
    $pdo->prepare('INSERT INTO stu_user_knowledge_chunks(source_uuid,user_id,title,chunk_no,chunk_text) VALUES (?,?,?,0,?)')->execute([$id,$uid,$name,'Small indexed excerpt without the unique middle marker.']);return$id;
  };
  $text="BEGIN_REFERENCE\n";for($i=0;$i<1700;$i++)$text.="Section $i contains verified Unicode Grüße αβγ reference content.\n".($i===850?"PROJECT_MIDDLE_438\n":'');$text.='END_REFERENCE';
  $txt=$create('Reference_Alpha.txt',$text,'text/plain',$a);
  $temporary=$dir.'/'.bin2hex(random_bytes(16)).'.docx';$files[]=$temporary;$zip=new ZipArchive();$zip->open($temporary,ZipArchive::CREATE);$xml='<w:document xmlns:w="urn:test"><w:body>';foreach(explode("\n",$text)as$line)$xml.='<w:p><w:r><w:t>'.htmlspecialchars($line,ENT_QUOTES|ENT_XML1,'UTF-8').'</w:t></w:r></w:p>';$zip->addFromString('word/document.xml',$xml.'</w:body></w:document>');$zip->close();
  $docx=$create('Reference_Beta.docx',(string)file_get_contents($temporary),'application/vnd.openxmlformats-officedocument.wordprocessingml.document',$a);
  $pages=[];for($p=0;$p<18;$p++){$page="Reference page $p";for($l=0;$l<50;$l++)$page.="\nPage $p line $l has verified source content.".($p===9&&$l===25?' PROJECT_MIDDLE_438':'');$pages[]=$page;}
  $pdf=$create('Reference_Gamma.pdf',project_doc_pdf($pages),'application/pdf',$a);
  $other=$create('Other_Project_Secret.txt','Other project secret','text/plain',$b);$external=$create('Foreign_Account_Secret.txt','Foreign account secret','text/plain',$foreign,8);
  $personal=$create('Account_Only_Secret.txt','Account-wide knowledge','text/plain',$a);$pdo->prepare('UPDATE stu_user_knowledge_sources SET project_id=NULL WHERE uuid=?')->execute([$personal]);
  $run=static function(array $request,int $uid=7,?string $session=null)use($pdo,$sid):array{$r=ember_agent_run_tool($pdo,['tool'=>'document','input'=>json_encode($request)],'console',$uid,$session??$sid,0,0);return[json_decode($r['text'],true),$r];};
  project_doc_test(coreui_pfiles_list($pdo,7,$a)['count']===0,'editable workspace is empty in the reproduction');
  $workspace=coreui_pftools_hint($pdo,7,$sid,true,false);
  project_doc_test(str_contains($workspace,'bearbeitbaren Arbeitsdateien')&&str_contains($workspace,'Quellen-Register')&&!str_contains($workspace,'Das Projekt hat noch keine Dateien.'),'workspace hint states its actual scope');
  foreach(['open','isolated']as$mode){$pdo->prepare('UPDATE stu_console_projects SET context_mode=? WHERE id=?')->execute([$mode,$a]);
    $hint=coreui_documents_hint($pdo,7,$sid);
    foreach(['Reference_Alpha.txt','Reference_Beta.docx','Reference_Gamma.pdf']as$name)project_doc_test(str_contains($hint,$name),'all current project source names are offered');
    foreach(['Other_Project_Secret','Foreign_Account_Secret','Account_Only_Secret']as$name)project_doc_test(!str_contains($hint,$name),'unrelated source names never enter the prompt');
    project_doc_test(coreui_project_knowledge_block($pdo,7,$a,'zzNoMatchingQueryTerm',3600)===''&&coreui_documents_available($pdo,7,$sid),'inventory and reader availability do not depend on RAG hits or chat uploads');
    [$catalog]=$run(['source'=>'project','action'=>'list']);project_doc_test(count($catalog['files'])===3&&$catalog['source']==='project','project list contains all three indexed originals');
    [$chatCatalog]=$run(['action'=>'list']);project_doc_test($chatCatalog['files']===[]&&$chatCatalog['project_sources']===['source'=>'project','action'=>'list'],'empty chat catalog exposes the separate project-source list');
    foreach([$txt,$docx,$pdf]as$id){[$search,$out]=$run(['source'=>'project','action'=>'search','id'=>$id,'query'=>'PROJECT_MIDDLE_438']);project_doc_test($out['state']==='success'&&count($search['hits'])===1&&$search['hits'][0]['read']['source']==='project','search finds original middle missing from indexed excerpt');[$middle]=$run($search['hits'][0]['read']);project_doc_test(str_contains($middle['text'],'PROJECT_MIDDLE_438'),'search read cursor keeps the source store');
      foreach([false,true]as$streaming){$request=['source'=>'project','id'=>$id,'offset'=>0];$initial="Ich lese die Projektquelle.\n[ DOKUMENT:\n".json_encode($request).' ]';$allowed=['document'];$first=$streaming?ember_agent_loop_first_tool(ember_sanitize_public_reply($initial),$allowed):coreui_agent_next_tool($initial,$allowed);project_doc_test($first!==null,'both first-decision paths select project source reading');$joined='';$last=[];$steps=0;
        $tool=static function(array $op)use($pdo,$sid,&$joined,&$last,&$steps):array{$r=ember_agent_run_tool($pdo,$op,'console',7,$sid,0,0);project_doc_test($r['state']==='success','original project source actually read');$last=json_decode($r['text'],true);project_doc_test($last['source']==='project'&&$last['offset']===mb_strlen($joined),'source identity and ranges stay exact');$joined.=$last['text'];$steps++;return$r;};
        $model=static function(string $prompt)use(&$last):string{return$last['next']!==null?'[ DOKUMENT: '.json_encode($last['next']+['notes'=>'Verified working summary']).' ]':'Verified project source answer.';};
        $done=coreui_agent_loop_run($initial,$first,'Base',$allowed,0,$model,$tool,static function(...$args):void{},static fn():bool=>false);
        $original=coreui_documents_source(coreui_project_documents_rows($pdo,7,$sid,$id)[0]);project_doc_test($joined===$original['text']&&str_contains($joined,'PROJECT_MIDDLE_438')&&$steps===$done['steps'],'full real source reconstructed without omitted or duplicated ranges');project_doc_test(str_contains($done['out'],'Projektquelle')&&str_contains($done['out'],'vollstaendig abschnittsweise bereitgestellt'),'project-source coverage remains distinct from editable files');
      }
    }
  }
  foreach([['id'=>$other],['id'=>$external],['id'=>$personal],['id'=>$other,'project_id'=>$b]]as$wrong){[$data,$out]=$run(['source'=>'project']+$wrong);project_doc_test($out['state']==='error'&&$data['error']==='document_not_in_this_project','foreign source scopes and caller-supplied project IDs cannot override chat binding');}
  [$data]=$run(['source'=>'project','id'=>$txt],8);project_doc_test($data['error']==='document_not_in_this_project','foreign account denied');
  project_doc_test(coreui_documents_hint($pdo,7,'normal_source_chat')===''&&!coreui_documents_available($pdo,7,'normal_source_chat'),'normal chat cannot inherit project sources');
  [$data]=$run(['id'=>$txt]);project_doc_test($data['error']==='document_not_in_this_chat','unqualified IDs do not silently cross source stores');
  $pdo->prepare("UPDATE stu_console_projects SET context_mode='corrupt' WHERE id=?")->execute([$a]);[$data]=$run(['source'=>'project','id'=>$txt]);project_doc_test($data['error']==='document_not_in_this_project','corrupt project binding fails closed');$pdo->prepare("UPDATE stu_console_projects SET context_mode='isolated' WHERE id=?")->execute([$a]);
  [$start]=$run(['source'=>'project','id'=>$txt]);
  foreach(['archived_at','locked_at']as$column){$pdo->exec("UPDATE stu_console_sessions SET $column='blocked' WHERE id='$sid'");[$data]=$run($start['next']);project_doc_test($data['error']==='document_not_in_this_project','lock/archive revokes cached source access');$pdo->exec("UPDATE stu_console_sessions SET $column=NULL WHERE id='$sid'");}
  $pdo->prepare('UPDATE stu_console_sessions SET project_id=? WHERE id=?')->execute([$b,$sid]);[$data]=$run($start['next']);project_doc_test($data['error']==='document_not_in_this_project','moving a chat revokes its previous project cursor');$pdo->prepare('UPDATE stu_console_sessions SET project_id=? WHERE id=?')->execute([$a,$sid]);
  $pdo->prepare('UPDATE stu_user_knowledge_sources SET status=\'error\' WHERE uuid=?')->execute([$txt]);[$data]=$run(['source'=>'project','id'=>$txt]);project_doc_test($data['error']==='document_source_not_ready','unready source cannot be presented as read');$pdo->prepare('UPDATE stu_user_knowledge_sources SET status=\'ready\' WHERE uuid=?')->execute([$txt]);
  $row=coreui_project_documents_rows($pdo,7,$sid,$txt)[0];$path=$dir.'/'.$row['stored_name'];
  $pdo->prepare('UPDATE stu_user_knowledge_sources SET stored_name=? WHERE uuid=?')->execute(['../outside.txt',$txt]);[$data]=$run(['source'=>'project','id'=>$txt]);project_doc_test($data['error']==='document_file_unavailable','stored path traversal denied');$pdo->prepare('UPDATE stu_user_knowledge_sources SET stored_name=? WHERE uuid=?')->execute([$row['stored_name'],$txt]);
  unlink($path);symlink($root.'/AGENTS.md',$path);[$data]=$run(['source'=>'project','id'=>$txt]);project_doc_test($data['error']==='document_file_unavailable','symlink source denied');unlink($path);file_put_contents($path,$text);
  [$start]=$run(['source'=>'project','id'=>$txt]);file_put_contents($path,$text."\nChanged source");[$data]=$run($start['next']);project_doc_test($data['error']==='document_changed','source changes invalidate revision cursors');file_put_contents($path,$text);
  $missingPath=$dir.'/'.$docx.'.docx';$savedDocx=(string)file_get_contents($missingPath);unlink($missingPath);[$data]=$run(['source'=>'project','id'=>$docx]);project_doc_test($data['error']==='document_file_unavailable','missing original is not replaced with indexed excerpts or cached text');file_put_contents($missingPath,$savedDocx);
  // Deliberate UUID/content collision across stores: selectors and receipts stay distinct.
  $mediaDir=$root.'/var/console_media';if(!is_dir($mediaDir))mkdir($mediaDir,0750,true);$mediaPath=$mediaDir.'/project-source-test-'.bin2hex(random_bytes(8)).'.txt';$files[]=$mediaPath;file_put_contents($mediaPath,$text);
  $pdo->prepare('INSERT INTO stu_console_media VALUES (?,7,\'Collision.txt\',?,\'text/plain\',\'document\')')->execute([$txt,substr($mediaPath,strlen($root)+1)]);$pdo->prepare('INSERT INTO stu_chat_messages VALUES (1,7,?,\'console\',NULL,NULL,?)')->execute([$sid,$txt]);
  [$projectRange,$projectResult]=$run(['source'=>'project','id'=>$txt]);[$chatRange]=$run(['id'=>$txt]);project_doc_test($projectRange['source']==='project'&&$chatRange['source']==='chat'&&$projectRange['name']!==$chatRange['name'],'identical UUIDs remain explicitly store scoped');[$secondChat,$chatResult]=$run($chatRange['next']);
  $coverage=coreui_documents_coverage([['tool'=>'document','state'=>'success','result'=>$projectResult['text']],['tool'=>'document','state'=>'success','result'=>$chatResult['text']]]);project_doc_test(substr_count($coverage,'10000/')===2,'range coverage never merges different source stores');
  for($i=0;$i<22;$i++)$create('Extra_'.$i.'.txt','Extra source text','text/plain',$a);[$one]=$run(['source'=>'project','action'=>'list']);[$two]=$run($one['next']);project_doc_test(count($one['files'])===20&&count($two['files'])===5&&$one['next']['source']==='project','pagination preserves project scope and lists every source');
  $bombPath=$dir.'/'.bin2hex(random_bytes(16)).'.docx';$files[]=$bombPath;$zip=new ZipArchive();$zip->open($bombPath,ZipArchive::CREATE);$zip->addFromString('word/document.xml',str_repeat('x',EMBER_ATTACH_EXTRACT_BYTES+1));$zip->close();$bombId=$create('Oversized_Reference.docx',(string)file_get_contents($bombPath),'application/vnd.openxmlformats-officedocument.wordprocessingml.document',$a);[$data]=$run(['source'=>'project','id'=>$bombId]);project_doc_test($data['error']==='document_extraction_limit','project source reading retains the compressed Office extraction cap');
  $pdo->prepare('DELETE FROM stu_user_knowledge_sources WHERE uuid=?')->execute([$txt]);[$data]=$run(['source'=>'project','id'=>$txt]);project_doc_test($data['error']==='document_not_in_this_project','deleted source revokes cached original access');
  $hidden=str_repeat('4',32);$pdo->prepare("INSERT INTO stu_console_projects(id,user_id,name,context_mode,workspace_session_id) VALUES (?,7,'Hidden workspace','open',?)")->execute([$hidden,$sid]);
  $pdo->prepare("INSERT INTO stu_console_sessions(id,user_id,project_id) VALUES ('aliased_hidden_chat',7,?)")->execute([$hidden]);
  $hiddenSource=$create('Hidden_Workspace_Secret.txt','Hidden workspace source','text/plain',$hidden);
  [$data]=$run(['source'=>'project','id'=>$hiddenSource],7,'aliased_hidden_chat');project_doc_test($data['error']==='document_not_in_this_project','hidden chat workspaces cannot be opened through a project alias');
  [$data]=$run(['source'=>'all','id'=>$docx]);project_doc_test($data['error']==='invalid_document_source','unknown source selector is rejected');
  echo "Project documents: complete inventory without workspace files or RAG hits, real PDF/DOCX/text reading, source selectors, current-project ownership, revocation, revisions and coverage verified.\n";
}finally{foreach(array_unique($files)as$path)if(is_file($path)||is_link($path))unlink($path);}
