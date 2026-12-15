<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
// 0.9.9 (#453): the restore ledger of this test lives in a temporary folder.
require_once $root . '/scripts/lib/erasure-ledger-test-dir.php';
require_once $root.'/api/helpers.php';
require_once $root.'/api/account_delete.php';
function file_erasure_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR,"Account file erasure FAIL: {$why}\n"); exit(1); }
}
$fixture = ['artifact_keys'=>['7/'.str_repeat('a',32)],
  'media_paths'=>['var/console_media/a.pdf','var/console_media/images/'.str_repeat('b',32).'.png',
    'assets/chat_media/c.jpg','uploads/ember_browse/job_7.png'],
  'knowledge_files'=>['d.pdf'],'profile_files'=>[str_repeat('c',32).'.png'],
  'photo_paths'=>['assets/profile_photos/pending/e.jpg','assets/profile_photos/approved/f.jpg']];
$compiled = coreui_account_file_erasure_manifest(42,$fixture);
if (($argv[1] ?? '') === '--manifest-fixture') {
  echo json_encode($compiled,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),"\n";
  exit(0);
}
file_erasure_test(count($compiled['entries'])===15,'every storage category and derived sidecar included');
$expected = json_decode((string)file_get_contents($root.'/scripts/fixtures/account-file-erasure-v1.json'),true);
file_erasure_test($compiled===$expected,'PHP compiler agrees with the worker contract fixture');
foreach ([['media_paths'=>['../../keep']],['media_paths'=>['var/console_media/../keep']],
    ['knowledge_files'=>['../keep']],['profile_files'=>['a\\keep']],
    ['photo_paths'=>['assets/profile_photos/pending/../keep']],['artifact_keys'=>['7/../../keep']]] as $bad) {
  try { coreui_account_file_erasure_manifest(42,$bad); file_erasure_test(false,'unsafe reference accepted'); }
  catch (RuntimeException $e) { file_erasure_test($e->getMessage()==='account_file_reference_invalid','specific reference refusal'); }
}
$d = new class extends PDO {
  public function __construct() {
    parent::__construct('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $this->sqliteCreateFunction('NOW',static fn(): string=>'2026-12-11 00:00:00');
    $this->exec('PRAGMA foreign_keys=ON');
    $this->exec("CREATE TABLE stu_users (id INTEGER PRIMARY KEY,username TEXT,permission_level INTEGER,root_entity_granted_by_user_id INTEGER,created_at TEXT DEFAULT '2026-01-01 00:00:00')");
    $this->exec('CREATE TABLE stu_console_sessions (id TEXT,user_id INTEGER,archived_at TEXT)');
    $this->exec('CREATE TABLE stu_console_media (user_id INTEGER,rel_path TEXT)');
    $this->exec('CREATE TABLE stu_chat_media (uploader_user_id INTEGER,filename TEXT)');
    $this->exec('CREATE TABLE stu_account_file_erasures (id TEXT PRIMARY KEY,subject_id INTEGER,manifest_json TEXT,attempts INTEGER DEFAULT 0,next_attempt_ts INTEGER DEFAULT 0,last_error TEXT)');
  }
  public function prepare(string $sql,array $options=[]): PDOStatement|false {
    return parent::prepare(str_replace(' FOR UPDATE','',$sql),$options);
  }
};
$d->exec("INSERT INTO stu_users (id,username,permission_level) VALUES (42,'private-account-name',4),(43,'other-account-name',4)");
$d->exec("INSERT INTO stu_console_media VALUES (42,'var/console_media/mine.pdf'),(43,'var/console_media/other.pdf')");
$d->exec("INSERT INTO stu_chat_media VALUES (42,'legacy-mine.jpg'),(43,'legacy-other.jpg')");
try { coreui_account_file_erasure_request($d,42,[]); file_erasure_test(false,'request without transaction'); }
catch (LogicException $e) { file_erasure_test($e->getMessage()==='delete_transaction_required','transaction required'); }
$d->beginTransaction();
$out = coreui_account_delete_tx($d,42);
$q = $d->query('SELECT * FROM stu_account_file_erasures')->fetchAll(PDO::FETCH_ASSOC);
file_erasure_test(count($q)===1 && (int)$q[0]['subject_id']===42 && $q[0]['id']===$out['file_erasure_id'],'one own durable intent');
$json = $q[0]['manifest_json'];
$intent = json_decode($json,true,512,JSON_THROW_ON_ERROR);
file_erasure_test(array_values(array_filter($intent['entries'],static fn(array $entry): bool=>$entry['space']==='voice'))
  === [['space'=>'voice','path'=>'42']],'the real deletion transaction queues exactly the deleted account voice directory');
file_erasure_test(str_contains($json,'mine.pdf') && str_contains($json,'legacy-mine.jpg')
  && !str_contains($json,'other') && !str_contains($json,'private-account-name'),'only own internal references, legacy uploads included, no account name');
file_erasure_test((int)$d->query('SELECT COUNT(*) FROM stu_users WHERE id=42')->fetchColumn()===0,'account gone in the same transaction');
$d->rollBack();
coreui_erasure_ledger_rollback();
file_erasure_test((int)$d->query('SELECT COUNT(*) FROM stu_users WHERE id=42')->fetchColumn()===1
  && (int)$d->query('SELECT COUNT(*) FROM stu_account_file_erasures')->fetchColumn()===0,'rollback restores account and removes intent');
$d->exec("CREATE TRIGGER refuse_erasure BEFORE INSERT ON stu_account_file_erasures BEGIN SELECT RAISE(ABORT,'fixture queue failure'); END");
try { coreui_account_delete($d,42); file_erasure_test(false,'deletion without durable request'); }
catch (PDOException $e) { file_erasure_test(str_contains($e->getMessage(),'fixture queue failure'),'injected write failure reached'); }
file_erasure_test(!$d->inTransaction() && (int)$d->query('SELECT COUNT(*) FROM stu_users WHERE id=42')->fetchColumn()===1
  && (int)$d->query('SELECT COUNT(*) FROM stu_console_media WHERE user_id=42')->fetchColumn()===1,'failed queue write rolls back all deletion');
$d->exec('DROP TRIGGER refuse_erasure');
$out = coreui_account_delete($d,42);
file_erasure_test($out['files_queued']===true && $out['files_deleted']===0 && !isset($out['media_paths']),
  'response reports queued cleanup, without file references or invented physical deletion');
file_erasure_test((int)$d->query('SELECT COUNT(*) FROM stu_account_file_erasures')->fetchColumn()===1
  && (int)$d->query('SELECT COUNT(*) FROM stu_users WHERE id=43')->fetchColumn()===1,'committed intent outlives account; other account intact');
$d->exec("UPDATE stu_account_file_erasures SET last_error='permission_denied'");
file_erasure_test(coreui_account_file_erasure_failure_count($d)===1,'operator diagnostics surface a retained failed attempt');
$d->exec('DROP TABLE stu_account_file_erasures');
try { coreui_account_delete($d,43); file_erasure_test(false,'missing migration allowed deletion'); }
catch (RuntimeException $e) { file_erasure_test($e->getMessage()==='account_file_erasure_migration_required','missing schema refuses safely'); }
file_erasure_test((int)$d->query('SELECT COUNT(*) FROM stu_users WHERE id=43')->fetchColumn()===1,'missing schema preserves account');

if (is_file($root.'/api/config.local.php') || getenv('COREUI_SELFTEST_DB')==='1') {
  $db=stu_pdo();
  file_erasure_test(coreui_account_file_erasure_ready($db),'migration 070 applied');
  $db->beginTransaction();
  try {
    $uid=random_int(1500000000,1900000000);$tag=bin2hex(random_bytes(5));
    $db->prepare('INSERT INTO stu_users (id,username,password_hash,is_guest,permission_level,created_at) VALUES (?,?,NULL,0,4,NOW())')->execute([$uid,"erasure-{$tag}@coreui.invalid"]);
    $result=coreui_account_delete_tx($db,$uid);
    $st=$db->prepare('SELECT manifest_json FROM stu_account_file_erasures WHERE id=? AND subject_id=?');
    $st->execute([$result['file_erasure_id'],$uid]);
    file_erasure_test(json_decode((string)$st->fetchColumn(),true)===coreui_account_file_erasure_manifest($uid,[]),'native transaction preserves exact intent');
    file_erasure_test($db->inTransaction(),'no implicit commit');
  } finally { if ($db->inTransaction()) $db->rollBack(); }
  $st->execute([$result['file_erasure_id'],$uid]);
  file_erasure_test($st->fetchColumn()===false,'native rollback leaves no cleanup request');
}
echo "CoreAI account file erasure: own references, sidecars, transaction rollback, queue failure, committed intent and missing migration verified\n";
