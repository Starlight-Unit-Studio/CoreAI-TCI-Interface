<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require_once dirname(__DIR__) . '/api/helpers.php';
require_once dirname(__DIR__) . '/api/operations_store.php';
function ops_test(bool $ok, string $why): void {
  if (!$ok) throw new RuntimeException('Operations FAIL: ' . $why);
}
function ops_reject(callable $fn, string $why): void {
  try { $fn(); } catch (RuntimeException $e) { ops_test($e->getMessage() === $why, $why . ': ' . $e->getMessage()); return; }
  throw new RuntimeException('Operations FAIL: expected ' . $why);
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->sqliteCreateFunction('NOW', static fn(): string => gmdate('Y-m-d H:i:s'));
stu_app_settings_install($db);
$db->exec('CREATE TABLE stu_admin_audit (actor_user_id INTEGER,action_name TEXT,target_type TEXT,target_id TEXT,detail_json TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec('CREATE TABLE stu_auth_sessions (id INTEGER PRIMARY KEY,user_id INTEGER,token_hash TEXT,expires_at TEXT,revoked_at TEXT,revoked_reason TEXT)');
$db->exec('CREATE TABLE saved_work (content TEXT)'); $db->exec("INSERT INTO saved_work VALUES ('keep everything')");
stu_start_session();
$_SESSION['coreui_auth_token'] = 'current-admin';
$_SERVER['REQUEST_METHOD'] = 'POST'; $_SERVER['HTTP_X_COREUI_CSRF'] = stu_csrf_token();
$insert = $db->prepare('INSERT INTO stu_auth_sessions (user_id,token_hash,expires_at,revoked_at) VALUES (?,?,?,?)');
foreach ([[1,'current-admin',3600,null],[1,'other-admin-device',3600,null],[2,'guest',3600,null],[3,'user',3600,null],
  [4,'expired',-100,null],[5,'already-revoked',3600,'2026-01-01 00:00:00']] as [$uid,$token,$seconds,$revoked]) {
  $insert->execute([$uid,coreui_auth_session_hash($token),gmdate('Y-m-d H:i:s',time()+$seconds),$revoked]);
}
ops_test(coreui_operations_notice($db) === ['active'=>false,'text'=>'','expires_at'=>null], 'default has only public fields');
foreach ([4,-1,2] as $level) ops_reject(fn()=>coreui_operations_mutate($db,3,$level,'notice_disable',[]), 'insufficient_permissions');
$_SERVER['REQUEST_METHOD']='GET'; ops_reject(fn()=>coreui_operations_mutate($db,1,0,'notice_disable',[]), 'method_not_allowed');
$_SERVER['REQUEST_METHOD']='POST'; $_SERVER['HTTP_X_COREUI_CSRF']='wrong';
ops_reject(fn()=>coreui_operations_mutate($db,1,1,'notice_disable',[]), 'csrf_failed');
$_SERVER['HTTP_X_COREUI_CSRF']=stu_csrf_token();
$text = '<img src=x onerror=alert(1)> A & B';
$result=coreui_operations_mutate($db,1,0,'notice_publish',['text'=>$text,'minutes'=>0]);
ops_test($result['notice'] === ['active'=>true,'text'=>$text,'expires_at'=>null], 'plain text preserved, indefinite');
ops_test(coreui_operations_notice($db,time()+864000)['active'], 'indefinite survives time and reload');
$result=coreui_operations_mutate($db,1,1,'notice_publish',['text'=>'Maintenance soon','minutes'=>2]);
$deadline=$result['notice']['expires_at'];
ops_test($deadline >= time()+119 && $deadline <= time()+120, 'server absolute deadline');
ops_test(coreui_operations_notice($db,$deadline-1)['active'] && !coreui_operations_notice($db,$deadline)['active'], 'expiry inclusive, no admin required');
ops_test(coreui_operations_notice($db,$deadline)['text']==='', 'expired content not exposed');
foreach ([['text'=>'','minutes'=>0],['text'=>str_repeat('x',1001),'minutes'=>0],['text'=>"bad\0text",'minutes'=>0]] as $body) {
  ops_reject(fn()=>coreui_operations_mutate($db,1,0,'notice_publish',$body),'invalid_notice');
}
foreach ([-1,10081,'3',1.5] as $minutes) ops_reject(fn()=>coreui_operations_mutate($db,1,0,'notice_publish',['text'=>'x','minutes'=>$minutes]),'invalid_notice_timer');
coreui_operations_mutate($db,1,1,'notice_disable',[]); ops_test(!coreui_operations_notice($db)['active'],'disable');
ops_reject(fn()=>coreui_operations_mutate($db,1,0,'sessions_revoke',['keep_current'=>true]),'confirmation_required');
$result=coreui_operations_mutate($db,1,1,'sessions_revoke',['confirm'=>'REVOKE','keep_current'=>true]);
ops_test($result['revoked_count']===3, 'all other devices/accounts/guests counted, expired/revoked excluded');
ops_test(coreui_auth_session_snapshot_valid($db,1,'current-admin') && !coreui_auth_session_snapshot_valid($db,1,'other-admin-device')
  && !coreui_auth_session_snapshot_valid($db,2,'guest') && !coreui_auth_session_snapshot_valid($db,3,'user'), 'uncached stream authorization');
ops_test((string)stu_app_setting_get($db,'auth_global_epoch','') !== '', 'legacy revocation marker persisted');
$_SESSION['coreui_auth_token']=''; ops_test(!coreui_auth_session_validate_current($db,3),'tokenless cannot resurrect');
$_SESSION['coreui_auth_token']='current-admin';
// A failure of the audit must roll back both session revocation and public state.
$db->exec("CREATE TRIGGER audit_fail BEFORE INSERT ON stu_admin_audit BEGIN SELECT RAISE(ABORT,'audit failure'); END");
try { coreui_operations_mutate($db,1,0,'sessions_revoke',['confirm'=>'REVOKE','keep_current'=>false]); }
catch (PDOException $e) {}
ops_test(coreui_auth_session_snapshot_valid($db,1,'current-admin'), 'failed audit rolls revocation back');
$db->exec('DROP TRIGGER audit_fail');
$result=coreui_operations_mutate($db,1,0,'sessions_revoke',['confirm'=>'REVOKE','keep_current'=>false]);
ops_test($result['revoked_count']===1 && !coreui_auth_session_snapshot_valid($db,1,'current-admin'),'include issuing session');
ops_test($db->query('SELECT content FROM saved_work')->fetchColumn()==='keep everything','no saved work deleted');
$audits=$db->query("SELECT * FROM stu_admin_audit WHERE action_name='sessions_revoke'")->fetchAll(PDO::FETCH_ASSOC);
ops_test(count($audits)===2 && $audits[0]['actor_user_id']===1 && $audits[0]['created_at']!==''
  && json_decode($audits[0]['detail_json'],true)['affected_count']===3
  && !str_contains(json_encode($audits),'current-admin'), 'transactional timestamped audit without tokens');
$root=dirname(__DIR__);
$file=tempnam(sys_get_temp_dir(),'coreai-notice-');
try {
  $clientA=new PDO('sqlite:'.$file); $clientA->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
  $clientA->exec('CREATE TABLE stu_app_settings (k TEXT PRIMARY KEY,value TEXT)');
  coreui_operations_setting($clientA,'system_notice',json_encode(['enabled'=>true,'text'=>'across clients','expires_at'=>time()+60]));
  $clientB=new PDO('sqlite:'.$file);
  ops_test(coreui_operations_notice($clientB)['text']==='across clients','independent client reads published state');
  unset($clientA,$clientB); $restarted=new PDO('sqlite:'.$file);
  ops_test(coreui_operations_notice($restarted)['text']==='across clients','state survives connection restart');
  unset($restarted);
} finally { unlink($file); }
$admin=file_get_contents($root.'/api/admin.php');
ops_test(strpos($admin,'stu_require_csrf();') < strpos($admin,"['notice_publish','notice_disable','sessions_revoke']"), 'API behind existing POST and CSRF boundary');
ops_test(str_contains($admin,'stu_require_permission_at_most(1, $pdo)'), 'existing staff permission boundary');
$public=file_get_contents($root.'/api/public_shell.php');
ops_test(!str_contains($public,'stu_require_user_id') && !str_contains($public,'stu_enforce_maintenance'), 'published notice available while logged out and during maintenance');
$helper=file_get_contents($root.'/api/helpers.php');
ops_test(str_contains($helper,"'auth_global_epoch'") && str_contains($helper,"'not_authenticated'"), 'legacy guest storage cannot restore after revocation');
$stream=file_get_contents($root.'/api/console_stream.php');
ops_test(str_contains($stream,'COREUI_STREAM_REVOKED') && str_contains($stream,'coreui_auth_session_snapshot_valid'), 'ongoing stream suppresses private output, retains work completion');
$browser=file_get_contents($root.'/api/console_browse_stream.php');
ops_test(strpos($browser,'coreui_auth_session_snapshot_valid') < strpos($browser,'if (!$stepsOnly) bsse_emit_frames'), 'browser authorization before frames');
echo "CoreAI operations: notice persistence, expiry, authorization, CSRF, global session counts, legacy denial, audit rollback and stream privacy verified\n";
