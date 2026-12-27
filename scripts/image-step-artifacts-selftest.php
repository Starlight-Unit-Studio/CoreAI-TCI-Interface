<?php
declare(strict_types=1);
// CoreAI 0.9.27 (#374, media adapter): an image step of the work loop says what it really left behind.
//   php scripts/image-step-artifacts-selftest.php
// Before, an image step always counted as a success, also when no image was made ("Ich konnte kein Bild
// erstellen."), and its journal receipt was the hash of that sentence. The images of a turn lived only in the
// worker's memory until the answer was saved: a worker lost after the image left it in the account but in no
// chat, a resumed run lost it from its answer, and a resumed run could make the same image again.
// Offline: the batch, the step result, the journal proof, the reuse after a resume and the wiring. With a
// database (api/config.local.php, or COREUI_SELFTEST_DB=1 with COREUI_DB_* set, as in the CI job): owned
// images, the journal's image receipts and the images of a turn without an answer on real rows inside a
// transaction that is rolled back.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
$imageDir = sys_get_temp_dir() . '/coreai-isa-' . bin2hex(random_bytes(6));
define('COREUI_IMAGE_DIR', $imageDir);
define('STU_CHAT_LIB', 1);
require $root . '/api/chat.php';

function isa_test(bool $ok, string $why): void {
  if (!$ok) { fwrite(STDERR, "Image step artifacts FAIL: {$why}\n"); exit(1); }
}

$u = static fn(int $n): string => str_repeat(dechex($n % 16), 32);
$h = static fn(int $n): string => hash('sha256', 'image ' . $n);

// 1. The batch says what it made; its text stays the text the work loop always had.
$ok = static fn(int $n): array => ['ok'=>true, 'uuid'=>$u($n), 'sha256'=>$h($n), 'width'=>512, 'height'=>512];
$calls = 0;
$two = coreui_image_batch(2, static function () use (&$calls, $ok): array { return $ok(++$calls); }, static fn(): bool => false);
isa_test($two['requested'] === 2 && count($two['made']) === 2 && $two['error'] === '' && $two['text'] === 'Ich habe 2 Bilder erstellt.',
  'two images made: ' . json_encode($two));
$calls = 0;
$partial = coreui_image_batch(4, static function () use (&$calls, $ok): array {
  return ++$calls === 2 ? ['ok'=>false, 'error'=>'image_timeout', 'detail'=>''] : $ok($calls);
}, static fn(): bool => false);
isa_test($partial['requested'] === 4 && count($partial['made']) === 1 && $partial['error'] === 'image_timeout'
  && str_contains($partial['text'], 'Fertig sind 1 von 4.') && str_contains($partial['text'], 'zu lange gedauert'),
  'a batch stops at the first failure and keeps its code: ' . json_encode($partial));
$cancelled = coreui_image_batch(1, static fn(): array => $ok(1), static fn(): bool => true);
isa_test($cancelled['made'] === [] && $cancelled['error'] === 'cancelled' && str_starts_with($cancelled['text'], 'Ich konnte kein Bild erstellen.'),
  'a cancelled batch made nothing');
$odd = coreui_image_batch(1, static fn(): array => ['ok'=>false, 'error'=>'Bad Code!'], static fn(): bool => false);
isa_test($odd['error'] === 'image_failed', 'a code that is no plain code becomes image_failed');
$calls = 0;
isa_test(coreui_image_batch_run(4, static function () use (&$calls, $ok): array {
  return ++$calls === 2 ? ['ok'=>false, 'error'=>'image_timeout', 'detail'=>''] : $ok($calls);
}, static fn(): bool => false) === $partial['text'], 'coreui_image_batch_run keeps its text-only contract');

// 2. The step result: a success only when every requested image is kept for the account.
$all = coreui_image_step_result($two, [$u(1), $u(2)]);
isa_test($all['state'] === 'success' && $all['reason'] === 'verified_tool_result' && $all['text'] === $two['text'],
  'every requested image kept: a verified step');
isa_test($all['proof'] === ['artifact_kind'=>'image', 'image_count'=>2, 'requested_count'=>2, 'image_uuids'=>[$u(1), $u(2)],
  'artifact_sha256'=>hash('sha256', $u(1) . ':' . $h(1) . "\n" . $u(2) . ':' . $h(2))],
  'its proof names the kept images and one hash over them, nothing else: ' . json_encode($all['proof']));
$short = coreui_image_step_result($partial, [$u(1)]);
isa_test($short['state'] === 'error' && $short['reason'] === 'tool_result_error' && $short['proof']['image_count'] === 1
  && $short['proof']['requested_count'] === 4 && $short['proof']['image_uuids'] === [$u(1)], 'one of four images: not a success, the one kept is named');
$none = coreui_image_step_result($cancelled, []);
isa_test($none['state'] === 'error' && $none['proof']['image_count'] === 0 && !isset($none['proof']['artifact_sha256']),
  'no image: an error without an artifact hash');
$gone = coreui_image_step_result($two, [$u(2)]);
isa_test($gone['state'] === 'error' && $gone['proof']['image_uuids'] === [$u(2)], 'an image the store did not keep does not count');
$forged = coreui_image_step_result(['text'=>'x', 'requested'=>1, 'made'=>[['uuid'=>$u(3), 'sha256'=>'not-a-hash'],
  ['uuid'=>$u(3), 'sha256'=>$h(3)], ['uuid'=>$u(3), 'sha256'=>$h(3)]], 'error'=>''], [$u(3)]);
isa_test($forged['state'] === 'success' && $forged['proof']['image_uuids'] === [$u(3)], 'a bad hash and a repeated image do not count twice');

// 3. The journal keeps the typed proof of an image step, and only of an image step.
$image = ['tool'=>'image', 'input'=>'a red bicycle'];
$proof = coreui_task_journal_proof($all['text'], 'success', $image, $all['proof']);
isa_test($proof['kind'] === 'artifact' && $proof['artifact_kind'] === 'image' && $proof['image_uuids'] === [$u(1), $u(2)]
  && $proof['image_count'] === 2 && $proof['requested_count'] === 2 && $proof['artifact_sha256'] === $all['proof']['artifact_sha256']
  && $proof['verified'] === true && $proof['result_sha256'] === hash('sha256', $all['text']), 'the receipt of a verified image step');
$hostile = coreui_task_journal_proof('x', 'error', $image, ['artifact_kind'=>'image', 'image_uuids'=>[$u(1), 'nope', $u(1), $u(2), $u(3), $u(4), $u(5)],
  'requested_count'=>9, 'artifact_sha256'=>'short', 'verified'=>true, 'prompt'=>'secret', 'file_path'=>'../x']);
isa_test($hostile['image_uuids'] === [$u(1), $u(2), $u(3), $u(4)] && $hostile['image_count'] === 4 && !isset($hostile['requested_count'])
  && !isset($hostile['artifact_sha256']) && $hostile['verified'] === false && !isset($hostile['prompt']),
  'forged fields are dropped and a failed step is never verified: ' . json_encode($hostile));
isa_test(coreui_task_journal_proof('x', 'success', ['tool'=>'web', 'input'=>'q'], $all['proof'])['kind'] === 'tool',
  'another tool cannot claim an image proof');
isa_test(coreui_task_journal_proof_state($image, 'success', 'x') === 'verified' && coreui_task_journal_proof_state($image, 'error', 'x') === 'error',
  'an image step is verified only as a success');

// 4. After a resume the same request reuses the images it had made; nothing is generated again.
@mkdir($imageDir, 0700, true);
file_put_contents($imageDir . '/' . $u(1) . '.png', 'png one');
file_put_contents($imageDir . '/' . $u(2) . '.png', 'png two');
unset($GLOBALS['COREUI_PENDING_IMAGES'], $GLOBALS['COREUI_WORK_CONTEXT']);
$sqlite = new PDO('sqlite::memory:');
$reused = ember_image_step_reused($sqlite, [$u(1), $u(2)]);
isa_test($reused['state'] === 'success' && $reused['proof']['image_uuids'] === [$u(1), $u(2)]
  && $reused['proof']['artifact_sha256'] === hash('sha256', $u(1) . ':' . hash('sha256', 'png one') . "\n" . $u(2) . ':' . hash('sha256', 'png two'))
  && str_contains($reused['text'], 'nicht noch einmal erzeugt') && coreui_image_pending_take() === [$u(1), $u(2)],
  'the kept images are attached again, with the hash of their files as kept now');
$missing = ember_image_step_reused($sqlite, [$u(7)]);
isa_test($missing['state'] === 'error' && $missing['proof']['image_count'] === 0 && coreui_image_pending_take() === [],
  'an image whose file is gone is not reused');
array_map('unlink', glob($imageDir . '/*') ?: []);
@rmdir($imageDir);

// 5. The wiring.
$read = static fn(string $f): string => (string)file_get_contents($root . '/' . $f);
$chat = $read('api/chat.php');
$branch = substr($chat, (int)strpos($chat, "  if (\$tool['tool'] === 'image') {\n    if (\$channel !== 'console'"), 1400);
isa_test(str_contains($branch, 'coreui_task_journal_images($pdo, $uid, $sessionId, $run, coreui_task_journal_tool_sha($tool))')
  && ($reuseAt = strpos($branch, 'if ($earlier !== []) return ember_image_step_reused($pdo, $earlier);')) !== false
  && ($makeAt = strpos($branch, 'coreui_image_batch($imageCount,')) !== false && $reuseAt < $makeAt
  && str_contains($branch, 'return coreui_image_step_result($batch, coreui_image_owned($pdo, $uid,')
  && !str_contains($branch, 'coreui_image_batch_run('), 'the image step reuses first, then makes and checks what the store kept');
$stream = $read('api/console_stream.php');
$takeover = substr($stream, (int)strpos($stream, "\$GLOBALS['COREUI_TASK_RESUME_STEP']=(int)\$takeover['last_step'];"), 600);
isa_test(str_contains($takeover, 'coreui_task_journal_images($pdo,(int)$uid,$sessionId,$agentRunId)')
  && str_contains($takeover, 'coreui_image_pending_add($keptImage);'), 'a resumed run attaches the images of its lost worker');
$store = $read('api/console_work_store.php');
isa_test(str_contains($store, "'images'=>coreui_work_kept_images(\$pdo, \$uid, \$steps),"), 'a turn without an answer returns its kept images');
$journal = $read('api/console_task_journal.php');
isa_test(str_contains($journal, "AND tool_name='image' AND proof_kind='artifact' ")
  && str_contains($journal, "(\$inputSha!==null ? \"AND state='verified' AND input_sha256=?\" : \"AND state IN ('verified','error')\")")
  && str_contains($journal, "if (\$kind==='image' && (\$actual['artifact_kind']??null)==='image') {"),
  'the journal reads the image receipts of finished steps, and reuses only verified ones');
// 0.9.37: the hash is taken once, before the store's transaction, of the same bytes it writes.
$gen = $read('api/image_gen.php');
isa_test(str_contains($gen, "  \$sha256 = hash('sha256', \$png);\n")
  && str_contains($gen, "if (@file_put_contents(\$file, \$png, LOCK_EX) !== strlen(\$png)) throw new RuntimeException('image_write_failed');")
  && str_contains($gen, "return ['ok' => true, 'uuid' => \$uuid, 'sha256' => \$sha256] + \$meta;"),
  'the store returns the hash of the bytes it kept');

$dbWanted = is_file($root . '/api/config.local.php') || getenv('COREUI_SELFTEST_DB') === '1';
if (!$dbWanted) {
  echo "CoreAI image step artifacts: batch, step result, journal proof, reuse after a resume and wiring OK (no database here)\n";
  exit(0);
}
require_once $root . '/api/config.php';
require_once $root . '/api/helpers.php';
require_once $root . '/api/db.php';
$pdo = stu_pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
isa_test(coreui_agent_run_schema_ready($pdo) && coreui_work_schema_ready($pdo) && coreui_task_journal_schema_ready($pdo),
  'migrations for runs, work events and the task journal applied');
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
$pdo->beginTransaction();
try {
  $uid = random_int(1500000000, 1900000000);
  $session = 'isa' . bin2hex(random_bytes(6));
  $media = static function (string $uuid, int $owner, string $kind = 'image', string $dir = 'var/console_media/images/') use ($pdo): void {
    $pdo->prepare('INSERT INTO stu_console_media (uuid,user_id,kind,orig_name,stored_name,rel_path,mime_type,file_size) VALUES (?,?,?,?,?,?,?,?)')
      ->execute([$uuid, $owner, $kind, 'Mara-Bild.png', $uuid . '.png', $dir . $uuid . '.png', 'image/png', 1234]);
  };
  $mine = [bin2hex(random_bytes(16)), bin2hex(random_bytes(16)), bin2hex(random_bytes(16))];
  $media($mine[0], $uid);
  $media($mine[1], $uid);
  $media($mine[2], $uid);
  $foreign = bin2hex(random_bytes(16));
  $media($foreign, $uid + 1);
  $upload = bin2hex(random_bytes(16));
  $media($upload, $uid, 'image', 'var/console_media/uploads/');
  $document = bin2hex(random_bytes(16));
  $media($document, $uid, 'document');

  // Only this account's generated images that are still kept, in the asked order.
  isa_test(coreui_image_owned($pdo, $uid, [$mine[1], $foreign, $upload, $document, 'zz', $mine[0], $mine[1]]) === [$mine[1], $mine[0]],
    'owned generated images only: ' . json_encode(coreui_image_owned($pdo, $uid, [$mine[1], $foreign, $upload, $document, $mine[0]])));
  $pdo->prepare('DELETE FROM stu_console_media WHERE uuid=?')->execute([$mine[2]]);
  isa_test(coreui_image_owned($pdo, $uid, [$mine[2]]) === [], 'a deleted image is not kept');

  // A run with a real journal: claim and finish an image step with its typed proof.
  $question = static function () use ($pdo, $uid, $session): int {
    $pdo->prepare("INSERT INTO stu_chat_messages (channel,session_id,user_id,character_id,character_name,message) "
      . "VALUES ('console',?,?,'user','Tester','Mal ein Bild')")->execute([$session, $uid]);
    return (int)$pdo->lastInsertId();
  };
  $turn = $question();
  $run = bin2hex(random_bytes(16));
  $pdo->prepare("INSERT INTO stu_console_agent_runs (run_id,user_id,session_id,turn_id,run_key,status) VALUES (?,?,?,?,'base','running')")
    ->execute([$run, $uid, $session, $turn]);
  isa_test(coreui_task_journal_begin($pdo, $uid, $session, $run, $turn, 'chat'), 'the journal of the run begins');
  $result = coreui_image_step_result(['text'=>'Ich habe 2 Bilder erstellt.', 'requested'=>2,
    'made'=>[['uuid'=>$mine[0], 'sha256'=>$h(1)], ['uuid'=>$mine[1], 'sha256'=>$h(2)]], 'error'=>''],
    coreui_image_owned($pdo, $uid, [$mine[0], $mine[1]]));
  isa_test((coreui_task_journal_claim($pdo, $uid, $session, $run, 1, $image))['status'] === 'claimed', 'the image step is claimed');
  isa_test(coreui_task_journal_finish($pdo, $uid, $session, $run, 1, $image, $result['state'], $result['text'], $result['proof']),
    'and finished with its proof');
  $row = $pdo->prepare('SELECT state,proof_kind,proof_json FROM stu_console_task_actions WHERE run_id=? AND step_no=1');
  $row->execute([$run]);
  $stored = $row->fetch(PDO::FETCH_ASSOC);
  $json = json_decode((string)$stored['proof_json'], true);
  isa_test($stored['state'] === 'verified' && $stored['proof_kind'] === 'artifact' && $json['image_uuids'] === [$mine[0], $mine[1]]
    && !str_contains((string)$stored['proof_json'], 'a red bicycle'), 'the receipt names the images, not the request: ' . (string)$stored['proof_json']);
  $sha = coreui_task_journal_tool_sha($image);
  isa_test(coreui_task_journal_images($pdo, $uid, $session, $run) === [$mine[0], $mine[1]]
    && coreui_task_journal_images($pdo, $uid, $session, $run, $sha) === [$mine[0], $mine[1]]
    && coreui_task_journal_images($pdo, $uid, $session, $run, coreui_task_journal_tool_sha(['tool'=>'image', 'input'=>'a blue car'])) === [],
    'the images of the run, and of exactly this request');
  isa_test(coreui_task_journal_images($pdo, $uid + 1, $session, $run) === [] && coreui_task_journal_images($pdo, $uid, 'isaother000000', $run) === [],
    'scoped by account and session');
  // A step that made one of two images ended as an error. Its image belongs to the run (a resumed run attaches
  // it, as the live answer would have), but it is never reused for its request. A step that made nothing and
  // an open claim name no image.
  $halfImage = bin2hex(random_bytes(16));
  $media($halfImage, $uid);
  $other = ['tool'=>'image', 'input'=>'a blue car'];
  $half = coreui_image_step_result(['text'=>'Ich konnte nicht alle Bilder erstellen.', 'requested'=>2,
    'made'=>[['uuid'=>$halfImage, 'sha256'=>$h(5)]], 'error'=>'image_timeout'], coreui_image_owned($pdo, $uid, [$halfImage]));
  isa_test($half['state'] === 'error' && $half['proof']['image_uuids'] === [$halfImage], 'one of two images: an error that names its image');
  coreui_task_journal_claim($pdo, $uid, $session, $run, 2, $other);
  coreui_task_journal_finish($pdo, $uid, $session, $run, 2, $other, $half['state'], $half['text'], $half['proof']);
  $row = $pdo->prepare('SELECT state,proof_kind FROM stu_console_task_actions WHERE run_id=? AND step_no=2');
  $row->execute([$run]);
  isa_test($row->fetch(PDO::FETCH_ASSOC) === ['state'=>'error', 'proof_kind'=>'artifact'], 'the partial step is an error with an image receipt');
  $nothing = coreui_image_step_result(['text'=>'Ich konnte kein Bild erstellen.', 'requested'=>1, 'made'=>[], 'error'=>'image_unreachable'], []);
  $kite = ['tool'=>'image', 'input'=>'a yellow kite'];
  coreui_task_journal_claim($pdo, $uid, $session, $run, 3, $kite);
  coreui_task_journal_finish($pdo, $uid, $session, $run, 3, $kite, $nothing['state'], $nothing['text'], $nothing['proof']);
  coreui_task_journal_claim($pdo, $uid, $session, $run, 4, ['tool'=>'image', 'input'=>'a green tree']);
  isa_test(coreui_task_journal_images($pdo, $uid, $session, $run) === [$mine[0], $mine[1], $halfImage],
    'the run keeps the images of its finished steps, also of a partial one; nothing made and an open claim add none');
  isa_test(coreui_task_journal_images($pdo, $uid, $session, $run, coreui_task_journal_tool_sha($other)) === []
    && coreui_task_journal_images($pdo, $uid, $session, $run, $sha) === [$mine[0], $mine[1]], 'only a complete, verified step is reused');

  // The work loop's image step itself: the same request in the resumed run reuses the two images. No image
  // is made (the image service is never asked), they are attached to the answer and the reuse is a step.
  @mkdir($imageDir, 0700, true);
  file_put_contents($imageDir . '/' . $mine[0] . '.png', 'png zero');
  file_put_contents($imageDir . '/' . $mine[1] . '.png', 'png one');
  unset($GLOBALS['COREUI_PENDING_IMAGES']);
  $GLOBALS['COREUI_WORK_CONTEXT'] = ['user_id'=>$uid, 'session_id'=>$session, 'turn_id'=>$turn, 'run_key'=>'base', 'agent_run_id'=>$run];
  $step = ember_agent_run_tool($pdo, $image, 'console', $uid, $session, $turn, 0, 2);
  $attached = coreui_image_pending_take();
  array_map('unlink', glob($imageDir . '/*') ?: []);
  @rmdir($imageDir);
  isa_test(is_array($step) && $step['state'] === 'success' && str_contains($step['text'], 'Ich hatte diese 2 Bilder in diesem Auftrag schon erstellt')
    && $step['proof']['image_uuids'] === [$mine[0], $mine[1]] && $attached === [$mine[0], $mine[1]],
    'the image step of the same request reuses its images: ' . json_encode($step));
  $reuseSteps = $pdo->prepare("SELECT COUNT(*) FROM stu_console_work_events WHERE user_id=? AND session_id=? AND turn_id=? AND title='Bild bereits erstellt'");
  $reuseSteps->execute([$uid, $session, $turn]);
  isa_test((int)$reuseSteps->fetchColumn() === 2, 'each reused image is a step of the timeline');
  unset($GLOBALS['COREUI_WORK_CONTEXT']);

  // A turn whose run ended without an answer shows the images it made; a deleted or foreign one is left out.
  $lostTurn = $question();
  $pdo->prepare("INSERT INTO stu_console_agent_runs (run_id,user_id,session_id,turn_id,run_key,status,error_code) "
    . "VALUES (?,?,?,?,'base','interrupted','worker_lost')")->execute([bin2hex(random_bytes(16)), $uid, $session, $lostTurn]);
  $GLOBALS['COREUI_WORK_CONTEXT'] = ['user_id'=>$uid, 'session_id'=>$session, 'turn_id'=>$lostTurn, 'run_key'=>'base'];
  coreui_work_record($pdo, 'tool', 'running', 'Bild wird vorbereitet', ['source'=>'image', 'reason'=>'image_start']);
  coreui_work_record($pdo, 'artifact', 'success', 'Bild erzeugt', ['source'=>'image', 'image_uuid'=>$mine[0], 'image_px'=>512]);
  coreui_work_record($pdo, 'artifact', 'success', 'Bild erzeugt', ['source'=>'image', 'image_uuid'=>$foreign, 'image_px'=>512]);
  coreui_work_record($pdo, 'artifact', 'success', 'Bild erzeugt', ['source'=>'image', 'image_uuid'=>$mine[2], 'image_px'=>512]);
  coreui_work_record($pdo, 'tool', 'info', 'Bild erzeugt', ['source'=>'image', 'image_uuid'=>$mine[1]]);
  // After a resume: the reused image is recorded as such and counts too.
  @mkdir($imageDir, 0700, true);
  file_put_contents($imageDir . '/' . $mine[1] . '.png', 'png kept');
  ember_image_step_reused($pdo, [$mine[1]]);
  coreui_image_pending_take();
  array_map('unlink', glob($imageDir . '/*') ?: []);
  @rmdir($imageDir);
  unset($GLOBALS['COREUI_WORK_CONTEXT']);
  $map = coreui_work_failed_turns($pdo, $uid, $session, [$lostTurn]);
  $images = $map[$lostTurn]['images'] ?? null;
  isa_test(is_array($images) && array_column($images, 'uuid') === [$mine[0], $mine[1]],
    'the lost turn shows its kept images in order, without a foreign or deleted one: ' . json_encode($images));
  isa_test($images[0]['kind'] === 'image' && $images[0]['generated'] === true && $images[0]['mime'] === 'image/png'
    && $images[0]['size'] === 1234 && str_contains($images[0]['url'], 'console_media.php?uuid=' . $mine[0]),
    'in the shape of an answer\'s attachment');
  $titles = array_column($map[$lostTurn]['work_events'], 'title');
  isa_test(in_array('Bild bereits erstellt', $titles, true), 'the reuse is a step of its own: ' . json_encode($titles));
  isa_test(coreui_work_failed_turns($pdo, $uid + 1, $session, [$lostTurn]) === [], 'another account sees nothing');
  // Once the turn has an answer, there is no failed row and so no images in it.
  $pdo->prepare("INSERT INTO stu_chat_messages (channel,session_id,user_id,character_id,character_name,message,reply_to_id) "
    . "VALUES ('console',?,?,'ember','Mara','Hier ist dein Bild.',?)")->execute([$session, $uid, $lostTurn]);
  isa_test(coreui_work_failed_turns($pdo, $uid, $session, [$lostTurn]) === [], 'an answered turn has no failed row');
} finally {
  if ($pdo->inTransaction()) $pdo->rollBack();
  $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
}
echo "CoreAI image step artifacts: a truthful image step, its typed receipt, owned images, reuse after a resume and the images of a turn without an answer OK (database)\n";
