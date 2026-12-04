<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__).'/api/helpers.php';
require_once dirname(__DIR__).'/api/appearance_store.php';
function appearance_test(bool $ok,string $why): void { if (!$ok) throw new RuntimeException('Appearance FAIL: '.$why); }
function appearance_reject(callable $fn,string $why): void {
  try { $fn(); } catch (RuntimeException $e) { appearance_test($e->getMessage()===$why,$why.': '.$e->getMessage()); return; }
  throw new RuntimeException('Appearance FAIL: expected '.$why);
}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
stu_app_settings_install($db);
$db->exec('CREATE TABLE stu_admin_audit (actor_user_id INTEGER,action_name TEXT,target_type TEXT,target_id TEXT,detail_json TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
stu_start_session(); $_SERVER['REQUEST_METHOD']='POST'; $_SERVER['HTTP_X_COREUI_CSRF']=stu_csrf_token();
appearance_test(coreui_appearance_load($db)===['login_layout'=>'stage','welcome_greeting'=>''],'existing defaults');
appearance_test(coreui_appearance_public($db)===['login_layout'=>'stage'],'minimal public data');
$body=['login_layout'=>'classic','welcome_greeting'=>'<img src=x onerror=alert(1)> Willkommen.'];
appearance_reject(fn()=>coreui_appearance_save($db,2,1,$body),'owner_only');
appearance_reject(fn()=>coreui_appearance_save($db,3,4,$body),'insufficient_permissions');
appearance_reject(fn()=>coreui_appearance_save($db,0,0,$body),'insufficient_permissions');
$_SERVER['REQUEST_METHOD']='GET'; appearance_reject(fn()=>coreui_appearance_save($db,1,0,$body),'method_not_allowed');
$_SERVER['REQUEST_METHOD']='POST'; $_SERVER['HTTP_X_COREUI_CSRF']='wrong';
appearance_reject(fn()=>coreui_appearance_save($db,1,0,$body),'csrf_failed'); $_SERVER['HTTP_X_COREUI_CSRF']=stu_csrf_token();
appearance_test(coreui_appearance_save($db,1,0,$body)===$body && coreui_appearance_load($db)===$body,'plain text and classic persisted');
appearance_test(coreui_appearance_public($db)===['login_layout'=>'classic'],'greeting never public');
foreach ([['login_layout'=>'<script>','welcome_greeting'=>'x'],['login_layout'=>'stage','welcome_greeting'=>str_repeat('x',501)],
  ['login_layout'=>'stage','welcome_greeting'=>"bad\0text"],['login_layout'=>'stage','welcome_greeting'=>[]]] as $bad) {
  appearance_reject(fn()=>coreui_appearance_save($db,1,0,$bad),'invalid_appearance');
}
$db->exec("CREATE TRIGGER audit_fail BEFORE INSERT ON stu_admin_audit BEGIN SELECT RAISE(ABORT,'audit failure'); END");
try {coreui_appearance_save($db,1,0,['login_layout'=>'stage','welcome_greeting'=>'']);}catch(PDOException $e){}
appearance_test(coreui_appearance_load($db)===$body,'failed audit rolls back both defaults'); $db->exec('DROP TRIGGER audit_fail');
appearance_test(coreui_appearance_save($db,1,0,['login_layout'=>'stage','welcome_greeting'=>'   '])===['login_layout'=>'stage','welcome_greeting'=>''],'reset restores stage and default greeting');
$rows=$db->query('SELECT * FROM stu_admin_audit')->fetchAll(PDO::FETCH_ASSOC);
appearance_test(count($rows)===2 && $rows[0]['actor_user_id']===1 && $rows[0]['created_at']!==''
  && !str_contains(json_encode($rows),'onerror'),'audited actor/time without arbitrary content');
coreui_operations_setting($db,'owner_appearance','{"login_layout":"unknown","welcome_greeting":null,"secret":"hidden"}');
appearance_test(coreui_appearance_public($db)===['login_layout'=>'stage'],'invalid stored layout safely defaults, no private keys');
$file=tempnam(sys_get_temp_dir(),'coreai-look-');
try {
  $a=new PDO('sqlite:'.$file);$a->exec('CREATE TABLE stu_app_settings (k TEXT PRIMARY KEY,value TEXT)');
  coreui_operations_setting($a,'owner_appearance',json_encode($body));unset($a);$b=new PDO('sqlite:'.$file);
  appearance_test(coreui_appearance_load($b)===$body,'restart and new client retain owner settings'); unset($b);
}finally{unlink($file);}
$root=dirname(__DIR__);$admin=file_get_contents($root.'/api/admin.php');
appearance_test(strpos($admin,'stu_require_csrf();') < strpos($admin,"if (\$action === 'appearance_save')"),'POST change behind CSRF');
appearance_test(str_contains($admin,"if (\$actorLevel !== 0) stu_json(['ok'=>false,'error'=>'owner_only'],403);"),'GET and POST owner boundary');
$auth=file_get_contents($root.'/api/auth.php');
appearance_test(str_contains($auth,"'welcome_greeting' => coreui_appearance_load(\$pdo)['welcome_greeting']"),'authenticated accounts including guests receive greeting');
echo "CoreAI owner appearance: defaults, owner/admin/user denial, POST, CSRF, safe text, public minimization, audit rollback and persistence verified\n";
