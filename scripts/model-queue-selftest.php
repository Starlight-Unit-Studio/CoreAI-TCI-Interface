<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/api/console_model_queue.php';

/** No DB driver required. Checks the FIFO/lock contract, not MariaDB itself. */
class CoreuiQueueFakeStatement extends PDOStatement {
  private mixed $value = false;
  private array $rows = [];
  private int $changed = 0;
  public function __construct(private CoreuiQueueFakePDO $db, private string $sql) {}
  public function execute(?array $params = null): bool {
    $p = $params ?? [];
    $this->value = false;
    $this->rows = [];
    $this->changed = 0;
    $ticketLock = isset($p[0]) && is_string($p[0]) && str_starts_with($p[0], COREUI_MODEL_QUEUE_TICKET_LOCK);
    if (str_contains($this->sql,'INSERT INTO stu_console_model_queue')) {
      $id = (string)$p[0];
      // 0.9.24: no ticket exists without its worker's lock.
      $this->db->log[] = isset($this->db->ticketLocks[$id]) ? 'insert_locked' : 'insert_unlocked';
      $this->db->tickets[$id] = ['status'=>'queued','seq'=>++$this->db->seq];
      $this->changed = 1;
    } elseif (str_contains($this->sql,'SELECT GET_LOCK') && $ticketLock) {
      $this->db->ticketLocks[substr($p[0], strlen(COREUI_MODEL_QUEUE_TICKET_LOCK))] = true;
      $this->value = 1;
    } elseif (str_contains($this->sql,'SELECT RELEASE_LOCK') && $ticketLock) {
      $id = substr($p[0], strlen(COREUI_MODEL_QUEUE_TICKET_LOCK));
      $this->db->log[] = 'ticket_unlock ' . ($this->db->tickets[$id]['status'] ?? '?');
      $this->value = isset($this->db->ticketLocks[$id]) ? 1 : 0;
      unset($this->db->ticketLocks[$id]);
    } elseif (str_contains($this->sql,'SELECT GET_LOCK')) {
      $this->db->holderFinishes();
      $this->value = $this->db->lockOwner === null && !$this->db->forceBusy ? 1 : 0;
      if ($this->value === 1) $this->db->lockOwner = 'model';
    } elseif (str_contains($this->sql,'SELECT RELEASE_LOCK')) {
      $this->db->log[] = 'model_unlock';
      $this->value = $this->db->lockOwner === null ? 0 : 1;
      $this->db->lockOwner = null;
    } elseif (str_contains($this->sql,'IS_USED_LOCK(CONCAT(?,ticket_id)) IS NULL')) {
      $this->db->settles++;
      foreach ($this->db->tickets as $id=>$ticket) {
        if (in_array($ticket['status'], ['queued','running'], true) && !isset($this->db->ticketLocks[$id])) {
          $this->rows[] = ['ticket_id'=>$id,'status'=>$ticket['status']];
        }
      }
    } elseif (str_contains($this->sql,'ORDER BY queue_id ASC LIMIT 1')) {
      // The first waiting ticket and whether its worker still holds its lock.
      $oldest = null;
      foreach ($this->db->tickets as $id=>$ticket) {
        if ($ticket['status'] !== 'queued') continue;
        if ($oldest === null || $ticket['seq'] < $oldest['seq']) $oldest = ['id'=>$id,'seq'=>$ticket['seq']];
      }
      if ($oldest !== null) $this->rows = [['ticket_id'=>$oldest['id'],'live'=>isset($this->db->ticketLocks[$oldest['id']]) ? 1 : 0]];
    } elseif (str_contains($this->sql,"SET status='interrupted'")) {
      [$id,$status] = $p;
      if (($this->db->tickets[$id]['status'] ?? '') === $status) {
        $this->db->tickets[$id]['status'] = 'interrupted';
        $this->changed = 1;
      }
    } elseif (str_contains($this->sql,'SELECT IS_USED_LOCK')) {
      $this->db->holderFinishes();
      $this->value = $this->db->lockOwner === null ? null : 1;
    } elseif (str_contains($this->sql,"SET status='running'")) {
      $id = (string)$p[0];
      if (($this->db->tickets[$id]['status'] ?? '') === 'queued') {
        $this->db->tickets[$id]['status'] = 'running';
        $this->changed = 1;
      }
    } elseif (str_contains($this->sql,"SET status='completed'")) {
      $id = (string)$p[0];
      if (($this->db->tickets[$id]['status'] ?? '') === 'running') {
        $this->db->tickets[$id]['status'] = 'completed';
        $this->changed = 1;
      }
    } elseif (str_contains($this->sql,'SET status=?,finished_at=')) {
      [$status,$id] = $p;
      if (($this->db->tickets[$id]['status'] ?? '') === 'queued') {
        $this->db->tickets[$id]['status'] = $status;
        $this->changed = 1;
      }
    } elseif (str_contains($this->sql,'SET updated_at=NOW(3)')) {
      $id = (string)$p[0];
      if (($this->db->tickets[$id]['status'] ?? '') === 'queued') $this->changed = 1;
    }
    return true;
  }
  public function fetchColumn(int $column = 0): mixed { return $this->value; }
  public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
    return array_shift($this->rows) ?? false;
  }
  public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
    $rows = $this->rows;
    $this->rows = [];
    return $rows;
  }
  public function closeCursor(): bool { return true; }
  public function rowCount(): int { return $this->changed; }
}
class CoreuiQueueFakePDO extends PDO {
  public array $tickets = [];
  /** 0.9.24: the ticket locks held by live workers (a killed worker's lock is gone). */
  public array $ticketLocks = [];
  public array $log = [];
  public int $settles = 0;
  public int $seq = 0;
  public ?string $lockOwner = null;
  public bool $forceBusy = false;
  /** 0.8.34: a live worker that holds the model until this time, then releases it. */
  public ?float $releaseAt = null;
  public function __construct() {}
  public function holderFinishes(): void {
    if ($this->releaseAt !== null && microtime(true) >= $this->releaseAt) {
      $this->lockOwner = null;
      $this->releaseAt = null;
    }
  }
  public function prepare(string $query, array $options = []): PDOStatement|false {
    return new CoreuiQueueFakeStatement($this,$query);
  }
  public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false {
    return new CoreuiQueueFakeStatement($this,$query);
  }
  public function exec(string $statement): int|false { return 0; }
}
function queue_check(bool $ok, string $message): void {
  if (!$ok) { fwrite(STDERR,"FAIL: $message\n"); exit(1); }
}
$db = new CoreuiQueueFakePDO();
queue_check(coreui_model_queue_schema_ready($db),'schema probe');
$first = coreui_model_queue_acquire($db,'test_ollama',1);
queue_check(is_string($first) && strlen($first)===32,'first ticket claimed');
queue_check($db->tickets[$first]['status']==='running','ticket running');
queue_check($db->lockOwner !== null,'DB lock acquired');
$db->forceBusy = true;
$second = coreui_model_queue_acquire($db,'test_ollama',0);
queue_check($second===false,'busy call timed out');
queue_check(count(array_filter($db->tickets,static fn($r)=>$r['status']==='timed_out'))===1,
  'timed out ticket persisted');
$db->forceBusy = false;
coreui_model_queue_release($db,'test_ollama',$first);
queue_check($db->tickets[$first]['status']==='completed','ticket completed');
queue_check($db->lockOwner===null,'DB lock released');
try {
  coreui_model_queue_acquire($db,'test_ollama',1,static fn(): bool => true);
  queue_check(false,'cancel must interrupt');
} catch (RuntimeException $e) {
  queue_check($e->getMessage()==='agent_cancelled','typed cancellation');
}
queue_check(count(array_filter($db->tickets,static fn($r)=>$r['status']==='cancelled'))===1,
  'cancelled ticket persisted');
queue_check($db->lockOwner===null,'cancel does not leak lock');
$third = coreui_model_queue_acquire($db,'test_ollama',1);
queue_check(is_string($third) && $db->tickets[$third]['status']==='running',
  'new ticket can acquire after release');
coreui_model_queue_release($db,'test_ollama',$third);
queue_check($db->lockOwner===null,'final release');
// 0.8.34: a generation may hold the model for many minutes. A call behind a live holder keeps its
// place instead of failing with model_queue_timeout after its short wait (scaled: a 1 s wait behind
// a holder that needs 2.5 s); a holder that is gone does not extend the wait.
$holder = coreui_model_queue_acquire($db,'test_ollama',1);
queue_check(is_string($holder) && $db->lockOwner !== null,'a long generation holds the model');
$db->releaseAt = microtime(true) + 2.5;
$waitStarted = microtime(true);
$behind = coreui_model_queue_acquire($db,'test_ollama',1,null,null,30);
queue_check(is_string($behind) && $db->tickets[$behind]['status']==='running'
  && microtime(true) - $waitStarted >= 2.0,'a call behind a live holder is not timed out');
$db->tickets[$holder]['status'] = 'completed';
coreui_model_queue_release($db,'test_ollama',$behind);
$db->forceBusy = true; // the lock cannot be taken, but nobody holds it: no live holder
$waitStarted = microtime(true);
queue_check(coreui_model_queue_acquire($db,'test_ollama',1,null,null,30)===false
  && microtime(true) - $waitStarted < 5.0,'without a live holder the wait stays bounded');
$db->forceBusy = false;
// 0.9.24 (#374): every ticket's worker holds the ticket's own lock from before the ticket exists until its end,
// so a ticket whose lock is free has no live worker (MariaDB frees it when a killed worker's connection ends).
$db->ticketLocks = []; // the simulated holders above are gone (their tickets were ended by hand)
$db->log = [];
$own = coreui_model_queue_acquire($db,'test_ollama',1);
queue_check(($db->log[0] ?? '') === 'insert_locked' && isset($db->ticketLocks[$own]),
  'a ticket exists only with its lock, and the call keeps it while it runs');
coreui_model_queue_release($db,'test_ollama',$own);
queue_check(!isset($db->ticketLocks[$own]) && array_slice($db->log, -2) === ['model_unlock', 'ticket_unlock completed'],
  'the ticket lock goes after the ticket\'s last status and after the model');
$db->forceBusy = true;
$db->log = [];
queue_check(coreui_model_queue_acquire($db,'test_ollama',0) === false && end($db->log) === 'ticket_unlock timed_out'
  && $db->ticketLocks === [], 'a waiter that gives up frees its lock after its status');
$db->forceBusy = false;
$dead = coreui_model_queue_acquire($db,'test_ollama',1);
unset($db->ticketLocks[$dead]); // SIGKILL during the Core call: MariaDB frees both locks, the ticket says running
$db->lockOwner = null;
$next = coreui_model_queue_acquire($db,'test_ollama',1);
queue_check(is_string($next) && $db->tickets[$dead]['status'] === 'interrupted' && $db->tickets[$next]['status'] === 'running',
  'the next call that takes the model ends the killed call\'s ticket');
coreui_model_queue_release($db,'test_ollama',$next);
$deadHead = 'f' . str_repeat('0', 31);
$db->tickets[$deadHead] = ['status'=>'queued','seq'=>++$db->seq]; // killed while it waited at the head of the queue
$waitStarted = microtime(true);
$behind = coreui_model_queue_acquire($db,'test_ollama',5);
queue_check(is_string($behind) && $db->tickets[$deadHead]['status'] === 'interrupted' && microtime(true) - $waitStarted < 1.0,
  'a dead waiter at the head does not hold the calls behind it');
coreui_model_queue_release($db,'test_ollama',$behind);
$liveHead = 'e' . str_repeat('0', 31);
$db->tickets[$liveHead] = ['status'=>'queued','seq'=>++$db->seq];
$db->ticketLocks[$liveHead] = true;
queue_check(coreui_model_queue_acquire($db,'test_ollama',1) === false && $db->tickets[$liveHead]['status'] === 'queued',
  'a live waiter ahead keeps its place');
$db->tickets[$liveHead]['status'] = 'cancelled';
unset($db->ticketLocks[$liveHead]);
queue_check($db->lockOwner === null && $db->ticketLocks === [], 'no lock is left behind');
$queueSource = (string)file_get_contents(dirname(__DIR__) . '/api/console_model_queue.php');
queue_check(str_contains($queueSource, "\$claimed = true;\n              // 0.9.24: the ticket of a worker that died during its Core call ends now, not at a later call's look.\n              coreui_model_queue_settle(\$pdo);\n              return \$ticketId;")
  && substr_count($queueSource, 'coreui_model_queue_settle($pdo)') === 3, 'settled at the claim, at a dead head and at the regular look');
$deleteSource = (string)file_get_contents(dirname(__DIR__) . '/api/account_delete.php');
queue_check(str_contains($deleteSource, "AND IS_USED_LOCK(CONCAT(?, ticket_id)) IS NOT NULL LIMIT 1\", [\$uid, COREUI_MODEL_QUEUE_TICKET_LOCK]));")
  && str_contains($deleteSource, "require_once __DIR__ . '/console_model_queue.php';"), 'an account deletion waits only for a live worker\'s Core call');
queue_check(str_contains($queueSource,'&& coreui_model_queue_holder_alive($pdo, $lockName)) {'),'holder wait wired');
$schema = file_get_contents(dirname(__DIR__) . '/database/migrations/013_console_agent_runs.sql');
queue_check(is_string($schema) && str_contains($schema,'KEY idx_model_fifo (status,queue_id)'),
  'FIFO index');
queue_check(str_contains($schema,'cancel_requested_at DATETIME(3)'), 'cancel metadata');
echo "CoreUI P05 model queue offline selftest: OK\n";
