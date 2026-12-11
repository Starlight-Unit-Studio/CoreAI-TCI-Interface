<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit(1);
require_once dirname(__DIR__).'/api/legal_notice_store.php';
require_once dirname(__DIR__).'/api/privacy_notice_view.php';
function legal_check(bool $ok,string $why): void {if(!$ok) throw new RuntimeException('Legal notices FAIL: '.$why);}
function legal_refuses(callable $fn,string $why): void {try {$fn();}catch(RuntimeException $e){return;}throw new RuntimeException('Legal notices FAIL: '.$why);}
$dir=sys_get_temp_dir().'/coreai-legal-'.bin2hex(random_bytes(6));
mkdir($dir,0700);$store=$dir.'/legal_notices';
try {
 $empty=coreui_legal_notice_load($store);
 legal_check($empty['source']==='configuration' && $empty['texts']===coreui_legal_notice_empty(),'no shared controller on new install');
 define('STU_PRIVACY_NOTICE_DE','Local operator privacy');
 define('STU_IMPRINT_NOTICE_EN','Local operator legal notice');
 $local=coreui_legal_notice_load($store);
 legal_check($local['texts']['privacy']['de']==='Local operator privacy' && $local['texts']['imprint']['en']==='Local operator legal notice','existing local configuration remains fallback');
 $texts=['privacy'=>['de'=>"Privat & <script>throw 1</script>\nZeile",'en'=>'Privacy notice ?lang=de'],
  'imprint'=>['de'=>'Impressum & Betreiber','en'=>'Privacy notice in operator text ?lang=de']];
 foreach([1,4] as $role) legal_refuses(fn()=>coreui_legal_notice_publish(7,$role,$texts,'publish',coreui_legal_notice_load($store)['revision'],$store),'non-owner publication');
 legal_refuses(fn()=>coreui_legal_notice_publish(7,0,$texts,'',coreui_legal_notice_load($store)['revision'],$store),'explicit publish confirmation');
 legal_check(!is_dir($store),'refusals never create publication storage');
 $saved=coreui_legal_notice_publish(7,0,$texts,'publish',coreui_legal_notice_load($store)['revision'],$store);
 legal_check(coreui_legal_notice_load($store)===$saved,'all four notices round trip without database');
 legal_check((fileperms($store.'/published.json') & 0777)===0640,'publication file permission');
 foreach(['privacy','imprint'] as $kind) foreach(['de','en'] as $lang) {
  $page=coreui_legal_notice_render($kind,$lang,$texts[$kind][$lang]);
  legal_check(str_contains($page,htmlspecialchars($texts[$kind][$lang],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')),'operator text preserved and escaped');
  legal_check(!str_contains($page,'<script>') && !str_contains($page,'Starlight Unit Studios'),'no executable markup or forced Studio controller');
  if($kind==='imprint') legal_check(str_contains($page,'?document=imprint&amp;lang=en'),'language switch preserves document kind');
 }
 $before=file_get_contents($store.'/published.json');
 legal_refuses(fn()=>coreui_legal_notice_publish(7,0,$texts,'publish',$local['revision'],$store),'stale editor cannot overwrite newer publication');
 legal_check(file_get_contents($store.'/published.json')===$before,'stale publication preserves current text');
 $invalid=[];$bad=$texts;$bad['privacy']['de']=str_repeat('x',COREUI_LEGAL_TEXT_MAX_BYTES+1);$invalid[]=$bad;
 $bad=$texts;$bad['imprint']['en']="invalid\x00text";$invalid[]=$bad;
 $bad=$texts;$bad['privacy']['en']="\xFF";$invalid[]=$bad;
 $bad=$texts;unset($bad['imprint']['en']);$invalid[]=$bad;
 $bad=$texts;$bad['extra']='bad';$invalid[]=$bad;
 foreach($invalid as $bad) {
  legal_refuses(fn()=>coreui_legal_notice_publish(7,0,$bad,'publish',coreui_legal_notice_load($store)['revision'],$store),'invalid payload');
  legal_check(file_get_contents($store.'/published.json')===$before,'rejected publication preserves previous document');
 }
 unlink($store.'/publish.lock');mkdir($store.'/publish.lock');
 legal_refuses(fn()=>coreui_legal_notice_publish(7,0,$texts,'publish',coreui_legal_notice_load($store)['revision'],$store),'real lock-file IO failure');
 legal_check(file_get_contents($store.'/published.json')===$before,'IO refusal preserves prior publication');
 rmdir($store.'/publish.lock');
 $reversed=['imprint'=>['en'=>$texts['imprint']['en'],'de'=>$texts['imprint']['de']],'privacy'=>$texts['privacy']];
 legal_check(coreui_legal_notice_publish(7,0,$reversed,'publish',coreui_legal_notice_load($store)['revision'],$store)['texts']===$texts,'JSON object key order is irrelevant');
 $blank=coreui_legal_notice_empty();coreui_legal_notice_publish(7,0,$blank,'publish',coreui_legal_notice_load($store)['revision'],$store);
 legal_check(coreui_legal_notice_load($store)['texts']['privacy']['de']==='','explicit blank never resurrects an old config notice');
 legal_check(str_contains(coreui_imprint_notice_render('en',''),'has not provided a legal notice'),'missing imprint is explicit');
 file_put_contents($store.'/published.json','broken');legal_refuses(fn()=>coreui_legal_notice_load($store),'corrupt publication fails closed');
 unlink($store.'/published.json');$foreign=$dir.'/sentinel';file_put_contents($foreign,'keep');
 symlink($foreign,$store.'/published.json');legal_refuses(fn()=>coreui_legal_notice_load($store),'symlink read refused');
 legal_refuses(fn()=>coreui_legal_notice_publish(7,0,$texts,'publish',str_repeat('a',64),$store),'symlink write refused');
 legal_check(file_get_contents($foreign)==='keep','foreign target untouched');unlink($store.'/published.json');
 link($foreign,$store.'/published.json');legal_refuses(fn()=>coreui_legal_notice_load($store),'hardlink read refused');unlink($store.'/published.json');
 unlink($store.'/publish.lock');rmdir($store);symlink($dir,$store);
 legal_refuses(fn()=>coreui_legal_notice_publish(7,0,$texts,'publish',str_repeat('a',64),$store),'symlink directory refused');unlink($store);
 $api=file_get_contents(dirname(__DIR__).'/api/admin.php');$csrf=strpos($api,'stu_require_csrf();');$action=strpos($api,"if (\$action === 'legal_notices_publish')");
 legal_check($csrf!==false && $action!==false && $csrf<$action,'CSRF before publication endpoint');
 legal_check(!str_contains(file_get_contents(dirname(__DIR__).'/api/privacy_notice.php'),'stu_pdo'),'public notices remain independent of DB and sessions');
 echo "Legal notices: four installation-owned texts, owner/confirmation gates, real atomic filesystem round trips, validation, config fallback, safe escaping, corrupt and link refusals verified\n";
} finally {
 // Only the disposable test directory, with no followed links.
 $remove=static function(string $p) use (&$remove):void {
  if(is_link($p) || is_file($p)) {unlink($p);return;}
  if(is_dir($p)) {foreach(scandir($p) as $n) if($n!=='.' && $n!=='..') $remove($p.'/'.$n);rmdir($p);}
 };
 $remove($dir);
}
