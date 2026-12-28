<?php
declare(strict_types=1);

/** No fallback file or runtime DDL: an absent/invalid policy never authorizes erasure. */
function coreui_audit_retention_decode(mixed $raw): ?array {
  if (!is_string($raw)) return null;
  $p = json_decode($raw,true);
  if (!is_array($p) || ($p['version'] ?? null) !== 1 || !in_array($p['days'] ?? null,[0,30,90,180,365],true)
      || !is_int($p['selected_at'] ?? null) || $p['selected_at'] <= 0 || !is_int($p['next_run'] ?? null)) return null;
  return $p;
}

function coreui_audit_retention_state(PDO $pdo): array {
  $st=$pdo->prepare('SELECT value FROM stu_app_settings WHERE k=?');
  $st->execute(['audit_retention_policy']);
  $p=coreui_audit_retention_decode($st->fetchColumn());
  return ['configured'=>$p!==null,'days'=>$p['days'] ?? null,'selected_at'=>$p['selected_at'] ?? null,'recommended_days'=>90];
}

/** Caller already supplies authenticated identity; role is verified again here. */
function coreui_audit_retention_save_tx(PDO $pdo,int $actorId,int $level,mixed $days,mixed $confirm,int $now): void {
  if ($level!==0 || $actorId<=0) throw new RuntimeException('owner_only');
  if (!in_array($days,['0','30','90','180','365'],true)) throw new RuntimeException('invalid_audit_retention');
  if ($confirm!=='apply') throw new RuntimeException('audit_retention_confirmation_required');
  if (!$pdo->inTransaction()) throw new LogicException('transaction_required');
  if ($now<=0) throw new InvalidArgumentException('invalid_time');
  $p=['version'=>1,'days'=>(int)$days,'selected_at'=>$now,'next_run'=>0];
  $sqlite=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';
  $st=$pdo->prepare($sqlite
    ? 'INSERT INTO stu_app_settings (k,value) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET value=excluded.value'
    : 'INSERT INTO stu_app_settings (k,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)');
  $st->execute(['audit_retention_policy',json_encode($p,JSON_THROW_ON_ERROR)]);
  $st=$pdo->prepare("INSERT INTO stu_admin_audit (actor_user_id,action_name,target_type,target_id,detail_json) VALUES (?,'audit_retention_save','app_settings','audit_retention',?)");
  $st->execute([$actorId,json_encode(['days'=>(int)$days],JSON_THROW_ON_ERROR)]);
}

function coreui_audit_retention_save(PDO $pdo,int $actorId,int $level,mixed $days,mixed $confirm,int $now): array {
  if ($pdo->inTransaction()) throw new LogicException('nested_transaction');
  $pdo->beginTransaction();
  try { coreui_audit_retention_save_tx($pdo,$actorId,$level,$days,$confirm,$now);$pdo->commit(); }
  catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack();throw $e; }
  return coreui_audit_retention_state($pdo);
}

/** One server-wide bounded round per five minutes of authenticated site use. */
function coreui_audit_retention_run_tx(PDO $pdo,int $now): int {
  if (!$pdo->inTransaction()) throw new LogicException('transaction_required');
  $st=$pdo->prepare('SELECT value FROM stu_app_settings WHERE k=? FOR UPDATE');
  $st->execute(['audit_retention_policy']);
  $p=coreui_audit_retention_decode($st->fetchColumn());
  if ($p===null || $p['days']===0 || $p['next_run']>$now) { return 0; }
  $cutoff=$now-$p['days']*86400;
  $st=$pdo->prepare('SELECT id FROM stu_admin_audit WHERE created_at<FROM_UNIXTIME(?) ORDER BY created_at,id LIMIT 500 FOR UPDATE');
  $st->execute([$cutoff]);
  $ids=$st->fetchAll(PDO::FETCH_COLUMN);
  $count=0;
  if ($ids) {
    $st=$pdo->prepare('DELETE FROM stu_admin_audit WHERE created_at<FROM_UNIXTIME(?) AND id IN ('.implode(',',array_fill(0,count($ids),'?')).')');
    $st->execute(array_merge([$cutoff],$ids));$count=$st->rowCount();
  }
  $count+=coreui_audit_retention_bridge_tx($pdo,$cutoff);
  $p['next_run']=$now+300;
  $st=$pdo->prepare('UPDATE stu_app_settings SET value=? WHERE k=?');
  $st->execute([json_encode($p,JSON_THROW_ON_ERROR),'audit_retention_policy']);
  return $count;
}

/**
 * 0.9.52: the team bridge's log (migration 072) follows the same choice, in its own round of at most 500
 * rows. Without that table (migration 072 not applied yet) there is nothing to remove.
 */
function coreui_audit_retention_bridge_tx(PDO $pdo,int $cutoff): int {
  try {
    $st=$pdo->prepare('SELECT id FROM stu_team_bridge_audit WHERE occurred_at<FROM_UNIXTIME(?) ORDER BY occurred_at,id LIMIT 500 FOR UPDATE');
    $st->execute([$cutoff]);
  } catch (PDOException $e) {
    if (($e->errorInfo[1] ?? null)===1146) return 0;
    throw $e;
  }
  $ids=$st->fetchAll(PDO::FETCH_COLUMN);
  if (!$ids) return 0;
  $st=$pdo->prepare('DELETE FROM stu_team_bridge_audit WHERE occurred_at<FROM_UNIXTIME(?) AND id IN ('.implode(',',array_fill(0,count($ids),'?')).')');
  $st->execute(array_merge([$cutoff],$ids));
  return $st->rowCount();
}

function coreui_audit_retention_run(PDO $pdo,int $now): int {
  if ($pdo->inTransaction()) return 0;
  $pdo->beginTransaction();
  try { $count=coreui_audit_retention_run_tx($pdo,$now);$pdo->commit();return $count; }
  catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack();throw $e; }
}

function coreui_audit_retention_schedule(PDO $pdo): void {
  // Read only. Viewing settings and saving unrelated runtime controls never activates a policy.
  $state=coreui_audit_retention_state($pdo);
  if (!$state['configured'] || $state['days']===0) return;
  register_shutdown_function(static function() use ($pdo): void {
    if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    try { coreui_audit_retention_run($pdo,time()); }
    catch (Throwable $e) { if(function_exists('stu__log_error')) stu__log_error(['type'=>'audit_retention_failed','error'=>'cleanup_failed']); }
  });
}
