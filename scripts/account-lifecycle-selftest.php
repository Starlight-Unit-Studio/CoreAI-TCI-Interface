<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
// 0.9.9 (#453): the restore ledger of this test lives in a temporary folder.
require_once $root . '/scripts/lib/erasure-ledger-test-dir.php';
require_once $root . '/api/helpers.php';
require_once $root . '/api/account_self_delete.php';
require_once $root . '/api/guest_retention.php';

function lifecycle_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR,"Account lifecycle FAIL: {$why}\n"); exit(1); }
}

final class LifecyclePdo extends PDO {
  public function __construct() {
    parent::__construct('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $this->sqliteCreateFunction('NOW',static fn(): string => '2026-12-10 12:00:00');
    $this->sqliteCreateFunction('UNIX_TIMESTAMP',static fn(string $s): int => (int)strtotime($s . ' UTC'));
    $this->exec('PRAGMA foreign_keys=ON');
    $this->exec('CREATE TABLE stu_users (id INTEGER PRIMARY KEY,username TEXT,password_hash TEXT,is_guest INTEGER,
      permission_level INTEGER,created_at TEXT,guest_last_active_ts INTEGER DEFAULT 0,root_entity_granted_by_user_id INTEGER)');
    $this->exec('CREATE TABLE stu_admin_audit (id INTEGER PRIMARY KEY,actor_user_id INTEGER,action_name TEXT,target_type TEXT,target_id TEXT,detail_json TEXT,created_at TEXT)');
    $this->exec('CREATE TABLE stu_console_sessions (id TEXT PRIMARY KEY,user_id INTEGER,archived_at TEXT)');
    $this->exec('CREATE TABLE stu_account_file_erasures (id TEXT PRIMARY KEY,subject_id INTEGER,manifest_json TEXT,attempts INTEGER DEFAULT 0,next_attempt_ts INTEGER DEFAULT 0,last_error TEXT)');
    $this->exec('CREATE TABLE stu_ember_browse_jobs (id INTEGER PRIMARY KEY,recipient_uid INTEGER,status TEXT,trigger_user_id INTEGER)');
    $this->exec('CREATE TABLE stu_auth_sessions (id INTEGER PRIMARY KEY,user_id INTEGER REFERENCES stu_users(id) ON DELETE CASCADE)');
    $this->exec('CREATE TABLE stu_user_core_contexts (user_id INTEGER REFERENCES stu_users(id) ON DELETE CASCADE,core_name TEXT,num_ctx INTEGER)');
    stu_app_settings_install($this);
  }
  public function prepare(string $query, array $options=[]): PDOStatement|false {
    return parent::prepare(str_replace(' FOR UPDATE','',$query),$options);
  }
  public function exec(string $statement): int|false {
    if (str_contains($statement,'ON DUPLICATE KEY UPDATE k=VALUES(k)')) {
      $statement = str_replace('ON DUPLICATE KEY UPDATE k=VALUES(k)','ON CONFLICT(k) DO NOTHING',$statement);
    }
    return parent::exec($statement);
  }
}
$pdo = new LifecyclePdo();
$password = 'fixture-password-only';
$hash = password_hash($password,PASSWORD_DEFAULT);
$put = $pdo->prepare('INSERT INTO stu_users (id,username,password_hash,is_guest,permission_level,created_at,guest_last_active_ts) VALUES (?,?,?,?,?,?,?)');
foreach ([[1,'system',0,4],[10,'owner',0,0],[17,'mine',0,4],[18,'guest',1,4],[19,'other',0,4]] as [$id,$name,$guest,$level]) {
  $put->execute([$id,$name,$guest ? null : $hash,$guest,$level,'2026-01-01 00:00:00',0]);
}
$pdo->exec("INSERT INTO stu_auth_sessions VALUES (1,17),(2,19)");
$pdo->exec("INSERT INTO stu_user_core_contexts VALUES (17,'qwen3.5:35b',32768),(19,'other',8192)");
$exists = static function (int $id) use ($pdo): bool {
  $st=$pdo->prepare('SELECT id FROM stu_users WHERE id=?');$st->execute([$id]);return $st->fetchColumn()!==false;
};
foreach ([1,10,18] as $id) lifecycle_test(!coreui_account_self_delete_state($pdo,$id)['allowed'],'protected or passwordless self-deletion refused');
lifecycle_test(coreui_account_self_delete_state($pdo,17)['allowed'],'ordinary password account offered self-deletion');
foreach ([[17,$password,'wrong','account_delete_confirmation_required'],[17,'bad','DELETE','invalid_current_password'],
    [1,$password,'DELETE','protected_account'],[10,$password,'DELETE','protected_account'],[18,'','DELETE','password_required']] as [$id,$pw,$word,$error]) {
  $pdo->beginTransaction();
  try { coreui_account_self_delete_tx($pdo,$id,$pw,$word); lifecycle_test(false,'refusal expected'); }
  catch (Throwable $e) { lifecycle_test($e->getMessage()===$error,'specific refusal: '.$e->getMessage()); }
  $pdo->rollBack();
  lifecycle_test($exists($id),'refusal keeps the account');
}
$pdo->beginTransaction();
coreui_account_self_delete_tx($pdo,17,$password,'LÖSCHEN');
lifecycle_test(!$exists(17) && $exists(19) && $exists(10),'own account only; owner and other account stay');
lifecycle_test((int)$pdo->query('SELECT COUNT(*) FROM stu_auth_sessions WHERE user_id=17')->fetchColumn()===0
  && (int)$pdo->query('SELECT COUNT(*) FROM stu_user_core_contexts WHERE user_id=17')->fetchColumn()===0,'sign-ins and context choices cascade');
$audit=$pdo->query("SELECT detail_json FROM stu_admin_audit WHERE action_name='account.self_deleted'")->fetchColumn();
lifecycle_test(json_decode((string)$audit,true)===['permission_level'=>4],'audit holds role only, no name or password');
lifecycle_test($pdo->inTransaction(),'test deletion retains caller transaction');$pdo->rollBack();
lifecycle_test($exists(17),'rollback restores account');

foreach (['0'=>0,'7'=>7,'14'=>14,'30'=>30,'90'=>90,'-1'=>30,'all'=>30] as $in=>$out) lifecycle_test(coreui_guest_retention_days($in)===$out,'retention policy values');
$now=(int)strtotime('2026-12-10 12:00:00 UTC');$cutoff=$now-30*86400;
lifecycle_test(coreui_guest_activity($pdo,18,$now),'guest activity recorded');
$pdo->beginTransaction();$out=coreui_guest_retention_delete_tx($pdo,18,$cutoff);$pdo->rollBack();
lifecycle_test(!$out['deleted'] && $exists(18),'renewed activity wins over a stale deletion candidate');
$pdo->exec('UPDATE stu_users SET guest_last_active_ts=0 WHERE id=18');
$pdo->beginTransaction();$out=coreui_guest_retention_delete_tx($pdo,18,$cutoff);
lifecycle_test($out['deleted'] && !$exists(18) && $exists(19),'only expired guest removed');$pdo->rollBack();
$pdo->beginTransaction();$pdo->exec("INSERT INTO stu_ember_browse_jobs VALUES (1,18,'running',18)");
try { coreui_guest_retention_delete_tx($pdo,18,$cutoff); lifecycle_test(false,'running work must block erasure'); }
catch (RuntimeException $e) { lifecycle_test($e->getMessage()==='account_busy','running guest job refused'); }
$pdo->rollBack();lifecycle_test($exists(18),'busy guest retained');
foreach ([1,10,17,19] as $id) {
  $pdo->beginTransaction();$out=coreui_guest_retention_delete_tx($pdo,$id,$cutoff);$pdo->rollBack();
  lifecycle_test(!$out['deleted'] && $exists($id),'registered, owner and system accounts never expire');
}
stu_app_setting_set($pdo,'guest_retention_days','0');
lifecycle_test(!coreui_guest_retention_claim($pdo,$now),'never policy schedules nothing');
stu_app_setting_set($pdo,'guest_retention_days','30');
lifecycle_test(coreui_guest_retention_claim($pdo,$now) && !coreui_guest_retention_claim($pdo,$now+1)
  && coreui_guest_retention_claim($pdo,$now+300),'one atomic server-wide claim per five minutes');
lifecycle_test(!coreui_guest_activity($pdo,999,$now),'a deleted guest cannot re-use its identity');
$source=(string)file_get_contents($root.'/api/console_sessions.php');
lifecycle_test(preg_match('~in_array\(\$action, \[([^]]+)\], true\)\) stu_require_csrf~',$source,$m)===1
  && str_contains($m[1],"'account_delete'"),'self-deletion is in the existing CSRF guard');
$action=substr($source,(int)strpos($source,"if (\$method === 'POST' && \$action === 'account_delete')"));
$action=substr($action,0,(int)strpos($action,"  if (\$method === 'POST' && \$action === 'archive_all')"));
lifecycle_test(str_contains($action,'coreui_account_self_delete($pdo,(int)$uid,')
  && !str_contains($action,"\$body['user_id']") && str_contains($action,'stu_logout(false)'),
  'HTTP uses authenticated identity only and ends its session after deletion');

if (is_file($root.'/api/config.local.php') || getenv('COREUI_SELFTEST_DB')==='1') {
  $db=stu_pdo();
  lifecycle_test(coreui_guest_retention_ready($db),'migration 069 applied');
  $db->beginTransaction();
  try {
    $u=random_int(1500000000,1900000000);$g=$u+1;$other=$u+2;$tag=bin2hex(random_bytes(5));
    $insert=$db->prepare('INSERT INTO stu_users (id,username,password_hash,is_guest,permission_level,created_at,guest_last_active_ts) VALUES (?,?,?,?,4,?,?)');
    $insert->execute([$u,"life-user-{$tag}@coreui.invalid",$hash,0,'2026-01-01 00:00:00',0]);
    $insert->execute([$g,"life-guest-{$tag}@coreui.invalid",null,1,'2026-01-01 00:00:00',0]);
    $insert->execute([$other,"life-other-{$tag}@coreui.invalid",$hash,0,'2026-01-01 00:00:00',0]);
    coreui_guest_activity($db,$g,$now);
    lifecycle_test(!coreui_guest_retention_delete_tx($db,$g,$cutoff)['deleted'],'MariaDB: fresh activity refuses stale candidate');
    $db->prepare('UPDATE stu_users SET guest_last_active_ts=0 WHERE id=?')->execute([$g]);
    lifecycle_test(coreui_guest_retention_delete_tx($db,$g,$cutoff)['deleted'],'MariaDB: expired guest removed');
    lifecycle_test(coreui_account_self_delete_tx($db,$u,$password,'DELETE')['permission_level']===4,'MariaDB: self-delete with current password');
    $count=$db->prepare('SELECT COUNT(*) FROM stu_users WHERE id IN (?,?,?)');$count->execute([$u,$g,$other]);
    lifecycle_test((int)$count->fetchColumn()===1 && $db->inTransaction(),'MariaDB: other account survives; caller transaction open');
  } finally { if ($db->inTransaction()) $db->rollBack(); }
  $count->execute([$u,$g,$other]);lifecycle_test((int)$count->fetchColumn()===0,'MariaDB: no test accounts remain');
  echo "CoreAI account lifecycle: native database self-deletion, guest activity, expiry and rollback OK\n";
}
echo "CoreAI account lifecycle: self-delete password and word, protected accounts, own data, rollback, sign-in revocation, guest activity, retention and scheduler OK\n";
