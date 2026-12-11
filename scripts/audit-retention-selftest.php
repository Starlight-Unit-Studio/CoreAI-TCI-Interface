<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require_once dirname(__DIR__).'/api/helpers.php';
require_once dirname(__DIR__).'/api/audit_retention.php';
function audit_test(bool $ok,string $why): void { if(!$ok) { fwrite(STDERR,"Audit retention FAIL: {$why}\n");exit(1); } }
final class AuditTestPdo extends PDO {
  public function __construct() {
    parent::__construct('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $this->sqliteCreateFunction('FROM_UNIXTIME',static fn(int $t):string=>gmdate('Y-m-d H:i:s',$t));
    $this->exec('CREATE TABLE stu_app_settings(k TEXT PRIMARY KEY,value TEXT)');
    $this->exec('CREATE TABLE stu_admin_audit(id INTEGER PRIMARY KEY,actor_user_id INTEGER,action_name TEXT,target_type TEXT,target_id TEXT,detail_json TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
  }
  public function prepare(string $sql,array $options=[]):PDOStatement|false { return parent::prepare(str_replace(' FOR UPDATE','',$sql),$options); }
}
$pdo=new AuditTestPdo();$now=strtotime('2026-12-11 12:00:00 UTC');
$old=gmdate('Y-m-d H:i:s',$now-91*86400);$edge=gmdate('Y-m-d H:i:s',$now-90*86400);$fresh=gmdate('Y-m-d H:i:s',$now);
$put=$pdo->prepare("INSERT INTO stu_admin_audit(actor_user_id,action_name,created_at) VALUES (?,'fixture',?)");
foreach([[3,$old],[4,$edge],[5,$fresh]] as $v) $put->execute($v);
audit_test(coreui_audit_retention_state($pdo)===['configured'=>false,'days'=>null,'selected_at'=>null,'recommended_days'=>90],'absent policy recommends without activating');
audit_test(coreui_audit_retention_run($pdo,$now)===0 && (int)$pdo->query('SELECT COUNT(*) FROM stu_admin_audit')->fetchColumn()===3,'upgrade/read does not prune old records');
foreach(['broken','{}','{"version":1,"days":-1,"selected_at":1,"next_run":0}','{"version":1,"days":"90","selected_at":1,"next_run":0}'] as $raw) audit_test(coreui_audit_retention_decode($raw)===null,'corrupt policy fails closed');
foreach([[1,'90','apply','owner_only'],[4,'90','apply','owner_only'],[0,'45','apply','invalid_audit_retention'],[0,'90','','audit_retention_confirmation_required']] as [$level,$days,$word,$error]) {
 try { coreui_audit_retention_save($pdo,10,$level,$days,$word,$now);audit_test(false,'invalid save accepted'); }
 catch(RuntimeException $e) { audit_test($e->getMessage()===$error,'specific save rejection'); }
 audit_test(!coreui_audit_retention_state($pdo)['configured'],'refusal leaves policy absent');
}
$p=coreui_audit_retention_save($pdo,10,0,'90','apply',$now);
audit_test($p['configured'] && $p['days']===90,'explicit owner policy saved');
audit_test(coreui_audit_retention_run($pdo,$now)===1,'only strictly older record removed');
audit_test((int)$pdo->query("SELECT COUNT(*) FROM stu_admin_audit WHERE action_name='fixture'")->fetchColumn()===2,'boundary and recent accounts preserved');
audit_test(coreui_audit_retention_run($pdo,$now+1)===0,'round throttled');
coreui_audit_retention_save($pdo,10,0,'0','apply',$now);
$put->execute([3,$old]);audit_test(coreui_audit_retention_run($pdo,$now+1000)===0,'explicit never refuses cleanup');
coreui_audit_retention_save($pdo,10,0,'30','apply',$now);
for($i=0;$i<505;$i++) $put->execute([3,$old]);
audit_test(coreui_audit_retention_run($pdo,$now)===500,'bounded to 500 records across actors');
audit_test(coreui_audit_retention_run($pdo,$now+1)===0,'bounded backlog waits next round');
audit_test(coreui_audit_retention_run($pdo,$now+300)===7,'next round completes old backlog, keeps recent audit');
$pdo->exec("CREATE TRIGGER reject_audit BEFORE INSERT ON stu_admin_audit BEGIN SELECT RAISE(ABORT,'fixture failure'); END");
try {coreui_audit_retention_save($pdo,10,0,'365','apply',$now);audit_test(false,'audit failure must refuse policy save');}catch(PDOException $e){}
audit_test(coreui_audit_retention_state($pdo)['days']===30,'failed policy audit rolls back settings');
$pdo->exec('DROP TRIGGER reject_audit');
$put->execute([3,$old]);$before=(int)$pdo->query('SELECT COUNT(*) FROM stu_admin_audit')->fetchColumn();
$pdo->exec("CREATE TRIGGER reject_checkpoint BEFORE UPDATE ON stu_app_settings BEGIN SELECT RAISE(ABORT,'fixture failure'); END");
try {coreui_audit_retention_run($pdo,$now+600);audit_test(false,'checkpoint failure must fail round');}catch(PDOException $e){}
audit_test((int)$pdo->query('SELECT COUNT(*) FROM stu_admin_audit')->fetchColumn()===$before,'checkpoint failure rolls back deletions');
// The production entry point must be behind authenticated identity and CSRF, never general settings saves.
$api=file_get_contents(dirname(__DIR__).'/api/admin.php');$helpers=file_get_contents(dirname(__DIR__).'/api/helpers.php');
$csrfAt=strpos($api,"stu_require_csrf();");$actionAt=strpos($api,"if (\$action === 'audit_retention_save')");
audit_test($csrfAt!==false && $actionAt!==false && $csrfAt<$actionAt,'API CSRF precedes mutation');
audit_test(str_contains($helpers,'coreui_audit_retention_schedule(stu_pdo())') && str_contains($helpers,"PHP_SAPI !== 'cli'"),'authenticated request hook');
if(is_file(dirname(__DIR__).'/api/config.local.php') || getenv('COREUI_SELFTEST_DB')==='1') {
 require_once dirname(__DIR__).'/api/db.php';$db=stu_pdo();
 audit_test((bool)$db->query("SHOW INDEX FROM stu_admin_audit WHERE Key_name='idx_admin_audit_retention'")->fetch(),'migration 071 retention index applied');
 $db->beginTransaction();
 try {
  // Every production write stays inside this outer transaction and is rolled back.
  coreui_audit_retention_save_tx($db,1,0,'90','apply',time());
  audit_test(coreui_audit_retention_state($db)['days']===90,'native settings and audit write');
  $tag='audit-retention-test-'.bin2hex(random_bytes(6));
  $st=$db->prepare('INSERT INTO stu_admin_audit(actor_user_id,action_name,created_at) VALUES (0,?,FROM_UNIXTIME(?))');
  $st->execute([$tag,time()-91*86400]);$id=(int)$db->lastInsertId();
  coreui_audit_retention_run_tx($db,time());
  $st=$db->prepare('SELECT id FROM stu_admin_audit WHERE id=?');$st->execute([$id]);
  audit_test($st->fetchColumn()===false,'native lock, cutoff and deletion SQL');
 } finally {$db->rollBack();}
 echo "Audit retention: native database transactions and rollback verified\n";
}
echo "Audit retention: explicit owner choice, no upgrade pruning, strict cutoff, never, bounded retries, atomic policy/audit and rollback verified\n";
