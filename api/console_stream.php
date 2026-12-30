<?php
declare(strict_types=1);
// ─────────────────────────────────────────────────────────────────────────────
// CoreAI: TCI Interface SSE Stream-Endpunkt mit sicherem Denkstatus
//
// Generiert Embers Antwort im Console-Channel mit Ollama stream:true. Rohe
// message.thinking-Deltas bleiben strikt serverintern. An die Console gehen nur
// deterministische Fortschrittsstufen. Die Antwort wird erst nach vollstaendiger
// Generierung und serverseitiger Pruefung als ein finales Ereignis ausgeliefert.
// Spiegelt exakt den synchronen send-Hintergrund-Flow aus chat.php - nur gestreamt.
//
// WICHTIG: rein additiv. Faellt etwas aus, generiert dieser Endpunkt die Antwort
// serverseitig trotzdem zu Ende (ignore_user_abort) und legt sie in der DB ab -
// die Console kann sie dann per normalem Poll abholen (Fallback).
//
// stream:true und think:true/false sind getrennte Ollama-Felder. Der Stream
// bleibt aktiv, waehrend der Benutzer Thinking kontobezogen schalten kann.
// ─────────────────────────────────────────────────────────────────────────────

// chat.php als Funktionsbibliothek einbinden (Dispatch wird per STU_CHAT_LIB uebersprungen).
define('STU_CHAT_LIB', 1);
require __DIR__ . '/chat.php';
require_once __DIR__ . '/console_action_store.php';
require_once __DIR__ . '/console_agent_runs.php';

// ── SSE-Ausgabe vorbereiten: jegliches Buffering AUS, lange Laufzeit erlauben ──
@ini_set('zlib.output_compression', '0');
@ini_set('output_buffering', '0');
@ini_set('implicit_flush', '1');
while (ob_get_level() > 0) { @ob_end_flush(); }
ignore_user_abort(true);
@set_time_limit(0);

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('X-Accel-Buffering: no'); // verhindert Proxy-/Nginx-Pufferung
header('Connection: keep-alive');

function sse_send(string $event, $data): void {
  // Revocation closes the private delivery channel, not the durable server job.
  // Let existing save/finally paths finish and release only their own model lock.
  $auth = $GLOBALS['COREUI_STREAM_AUTH'] ?? null;
  if (is_array($auth) && !coreui_auth_session_snapshot_valid($auth['pdo'], $auth['uid'], $auth['token'])) {
    if (!empty($GLOBALS['COREUI_STREAM_REVOKED'])) return;
    $GLOBALS['COREUI_STREAM_REVOKED'] = true;
    $event = 'error';
    $data = ['error'=>'not_authenticated'];
  }
  // 0.8.34: invalid UTF-8 (a cut multibyte character in a partial answer) made json_encode
  // return false, so the client got "data: " without a payload and lost the event.
  $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  if ($json === false) $json = '{"error":"event_encoding_failed"}';
  echo 'event: ' . $event . "\n";
  echo 'data: ' . $json . "\n\n";
  @flush();
}
function sse_comment(string $c): void { echo ': ' . $c . "\n\n"; @flush(); }
function console_stream_saved_work_events(PDO $pdo, int $uid, string $sessionId,
                                          int $turnId, int $responseId): array {
  try {
    return coreui_work_list($pdo, $uid, $sessionId, $turnId, $responseId);
  } catch (Throwable $e) {
    error_log('[CoreUI] Work timeline recovery unavailable: ' . get_class($e));
    return [];
  }
}
function console_stream_progress(bool $enabled, string $stage): void {
  if (!$enabled) return;
  sse_send('progress', [
    'stage' => $stage,
    'text' => ember_public_thinking_status($stage),
  ]);
}

// ── Auth + PDO (liest Session) ──
try {
  $uid = stu_require_user_id();
  $pdo = stu_pdo();
  stu_enforce_maintenance($pdo, (int)$uid);
  if (function_exists('coreui_ai_runtime_apply')) coreui_ai_runtime_apply($pdo, (int)$uid);
  $GLOBALS['COREUI_GENERAL_SETTINGS'] = coreui_general_load($pdo, (int)$uid);
  $thinkingEnabled = ember_thinking_enabled();
} catch (Throwable $e) {
  sse_send('error', ['error' => 'auth']);
  exit;
}

// ── Turn-Referenz (EventSource => GET) ──
$GLOBALS['COREUI_STREAM_AUTH'] = ['pdo'=>$pdo, 'uid'=>(int)$uid, 'token'=>coreui_auth_session_token()];
$character_id = (string)($_GET['character_id'] ?? '');
$generationRequestId = strtolower(trim((string)($_GET['generation_request'] ?? '')));
$generationRequest = null;
$generationMode = '';
$sourceResponseId = 0;
$afterId = (int)($_GET['after_id'] ?? 0);
// #374 (0.9.49): "Fortsetzen" in the row of an interrupted task (only for a turn, never with an action).
$resumeRequested = (string)($_GET['resume'] ?? '') === '1' && $generationRequestId === '';
$sessionId = coreui_console_session_normalize_id($_GET['session_id'] ?? '');
$channel = 'console';
$GLOBALS['COREUI_CONSOLE_DATE_AWARE'] = true;
// EventSource has no JSON body. Validate the browser zone on each stream.
coreui_console_timezone_set($_GET['client_tz'] ?? null);

if ($generationRequestId !== '') {
  try {
    if (!coreui_console_actions_schema_ready($pdo)) throw new RuntimeException('message_actions_migration_required');
    $generationRequest = coreui_console_generation_mark_running(
      $pdo,
      (int)$uid,
      $generationRequestId
    );
    $sessionId = coreui_console_session_normalize_id($generationRequest['session_id'] ?? '');
    $afterId = (int)($generationRequest['trigger_message_id'] ?? 0);
    $generationMode = (string)($generationRequest['mode'] ?? '');
    $sourceResponseId = (int)($generationRequest['source_response_id'] ?? 0);
    $requestStatus = (string)($generationRequest['status'] ?? '');
    if ($requestStatus === 'done' && (int)($generationRequest['response_message_id'] ?? 0) > 0) {
      $doneId = (int)$generationRequest['response_message_id'];
      $doneRow = coreui_console_action_message($pdo, (int)$uid, $sessionId, $doneId, true);
      sse_send('done', [
        'work_events' => console_stream_saved_work_events($pdo,(int)$uid,$sessionId,$afterId,$doneId),
        'text' => ember_sanitize_public_reply((string)($doneRow['message'] ?? ''), ''),
        'thinking' => '',
        'elapsed' => 0,
        'id' => $doneId,
        'artifacts' => coreui_console_artifact_for_message($pdo, (int)$uid, $doneId),
        'attachments' => coreui_image_message_attachments($pdo, (int)$uid, $doneId),
        'session_id' => $sessionId,
        'reply_to_id' => $afterId,
        'generation_request' => $generationRequestId,
        'generation_mode' => $generationMode,
        'source_response_id' => $sourceResponseId,
      ]);
      exit;
    }
    if ($requestStatus === 'running' && (int)($generationRequest['browse_job_id'] ?? 0) > 0) {
      sse_send('done', [
        'text' => '',
        'thinking' => '',
        'elapsed' => 0,
        'id' => 0,
        'browse_job_id' => (int)$generationRequest['browse_job_id'],
        'browse_show_live' => coreui_agent_run_live_browser_selected($pdo,(int)$uid,$sessionId,$afterId),
        'session_id' => $sessionId,
        'reply_to_id' => $afterId,
        'generation_request' => $generationRequestId,
        'generation_mode' => $generationMode,
        'source_response_id' => $sourceResponseId,
      ]);
      exit;
    }
    if (in_array($requestStatus, ['error', 'expired'], true)) {
      sse_send('error', ['error'=>(string)($generationRequest['error_code'] ?? $requestStatus)]);
      exit;
    }
  } catch (Throwable $eRequest) {
    sse_send('error', ['error'=>$eRequest->getMessage()]);
    exit;
  }
}

// Die eigentliche Nachricht liegt bereits durch den authentifizierten POST in
// der CoreAI: TCI Interface-Datenbank. Sie wird nicht noch einmal in die EventSource-URL
// geschrieben. Dadurch bleiben lange Eingaben unter den Proxy-Headergrenzen
// und vertraulicher Text landet nicht in Apache- oder Nginx-Zugriffslogs.
if ($afterId <= 0 || trim($character_id) === '' || $sessionId === '') {
  sse_send('error', ['error' => 'invalid_turn']);
  exit;
}
try {
  coreui_console_session_require($pdo, (int)$uid, $sessionId, true);
  // 0.9.64: a paused personal TCI (or one switched off by the owner) does not answer.
  $tciRefusal = function_exists('coreui_tci_current') ? coreui_tci_turn_refusal($pdo, coreui_tci_current()) : '';
  if ($tciRefusal !== '') {
    sse_send('error', ['error' => $tciRefusal]);
    exit;
  }
  // 0.8.52: memories noted in this turn record this chat; the memory block marks its own entries.
  ember_mem_chat_session_set($sessionId);
  $projectScope = coreui_project_session_scope($pdo,(int)$uid,$sessionId);
  $GLOBALS['COREUI_PROJECT_ISOLATED'] = (($projectScope['mode'] ?? '') === 'isolated' && !empty($projectScope['id']));
  $stTurn = $pdo->prepare(
    "SELECT id, message, file_uuid, image_url,
       (SELECT COALESCE(MAX(r.revision_no),0) FROM stu_console_message_revisions r WHERE r.message_id=stu_chat_messages.id) AS trigger_revision
     FROM stu_chat_messages
     WHERE id = ? AND channel = 'console' AND user_id = ? AND character_id = ?
       AND session_id = ? AND deleted_at IS NULL
     LIMIT 1"
  );
  $stTurn->execute([$afterId, (int)$uid, $character_id, $sessionId]);
  $turnRow = $stTurn->fetch(PDO::FETCH_ASSOC);
  $userMsgRaw = is_array($turnRow) ? ($turnRow['message'] ?? null) : null;
} catch (Throwable $eTurn) {
  sse_send('error', ['error' => 'turn_lookup_failed']);
  exit;
}
if (!is_string($userMsgRaw)) {
  sse_send('error', ['error' => 'turn_not_found']);
  exit;
}
$triggerRevision = (int)($turnRow['trigger_revision'] ?? 0);
$message = trim(chat_clean_console_message($userMsgRaw));
$attachmentIds = coreui_console_attachment_ids_for_message(
  $pdo,
  $afterId,
  (int)$uid,
  is_array($turnRow) ? (string)($turnRow['file_uuid'] ?? '') : null
);
if ($attachmentIds !== []) {
  $message .= ($message !== '' ? ' ' : '') . coreui_console_attachment_marker_text($attachmentIds);
}

// v1.1.1.94: Bild-Marker aus der Nachricht ziehen. Die Console hatte bisher KEINEN
// Vision-Pfad: an ember_build_chat_prompt() und ember_generate_reply() wurde beide Male
// hart null uebergeben, und der [img:...]-Marker blieb unentfernt im Prompt stehen.
// Ember sah dadurch nur den Marker und meldete "das bild wird nicht angezeigt".
$imageUrl = null;
if (preg_match('~\[img:([^\]]{1,512})\]~i', $message, $im)) {
  $cand = trim((string)$im[1]);
  // Nur lokale Medienpfade zulassen. Eine untergeschobene fremde URL wuerde den
  // Server sonst dazu bringen, ein beliebiges Ziel abzurufen (SSRF).
  if (preg_match('~^/(?:[^/]+/)*assets/chat_media/[A-Za-z0-9._-]+$~', $cand)) {
    $imageUrl = $cand;
  }
  $message = trim(str_replace((string)$im[0], '', $message));
}
if ($imageUrl === null && $attachmentIds === [] && is_array($turnRow)) {
  $legacyImage = trim((string)($turnRow['image_url'] ?? ''));
  if (preg_match('~^/(?:[^/]+/)*assets/chat_media/[A-Za-z0-9._-]+$~', $legacyImage)) {
    $imageUrl = $legacyImage;
  }
}

$promptMessage = $message;
// 0.6.43: a tool chosen in the + menu ([[bild]], [[websuche]], [[recherche]]) goes straight to the
// tool path; the prompt builders take the mark out of the text themselves.
$composerIntentStream = coreui_composer_intent_peek($promptMessage);
$excludeReplyToId = null;
$projectContinuation = false;
if ($generationRequest !== null) {
  if ($generationMode === 'regenerate' || $generationMode === 'edit') {
    // Eine Alternative darf nicht die bereits gespeicherte Antwort desselben
    // Turns aus dem Kontext abschreiben. Bei einer echten Bearbeitung wurden
    // die nachfolgenden Nachrichten bereits ausgeblendet. Andere vorherige
    // Turns bleiben in beiden Faellen erhalten.
    $excludeReplyToId = $afterId;
  } elseif ($generationMode === 'continue') {
    try {
      $sourceResponse = coreui_console_action_message(
        $pdo,
        (int)$uid,
        $sessionId,
        $sourceResponseId,
        true
      );
      $sourceText = ember_sanitize_public_reply((string)($sourceResponse['message'] ?? ''), '');
      // A saved interrupted run with verified project steps is an open
      // task. The visible interruption text never determines permissions.
      if ($composerIntentStream === null
          && coreui_pftools_has_saved_sources($pdo,(int)$uid,$sessionId) === true
          && coreui_agent_run_schema_ready($pdo)) {
        $sourceRun = coreui_agent_run_map_for_responses($pdo,(int)$uid,$sessionId,[$sourceResponseId])[$sourceResponseId] ?? [];
        if (in_array($sourceRun['status'] ?? '', ['interrupted','blocked'], true)
            && (int)($sourceRun['task']['last_verified_step'] ?? 0) > 0) {
          $sourceCheckpoint = coreui_task_journal_resume_check($pdo,(int)$uid,$sessionId,(string)$sourceRun['id']);
          $receipt = !empty($sourceCheckpoint['safe'])
            ? coreui_task_journal_resume_context($pdo,(int)$uid,$sessionId,(string)$sourceRun['id']) : '';
          if ($receipt !== '') {
            $projectContinuation = true;
            $excludeReplyToId = $afterId;
            $promptMessage .= "\n\n" . $receipt . coreui_task_protocol_prompt()
              . "\nWaehle den naechsten offenen Projektschritt aus der aktuellen Werkzeugliste. "
              . "Ist nur die Verifikation offen, fuehre sie mit dem freigegebenen Werkzeug aus.";
          }
        }
      }
      if (!$projectContinuation) {
        $promptMessage .= "\n\n[INTERNE EMBER-COREUI-AKTION: Setze die folgende eigene Antwort direkt fort. "
          . "Wiederhole den vorhandenen Text nicht und beginne ohne neue Begruessung.]\n"
          . "BISHERIGE ANTWORT:\n" . $sourceText;
      }
    } catch (Throwable $eSource) {
      coreui_console_generation_finish(
        $pdo,
        (int)$uid,
        $generationRequestId,
        0,
        'source_response_missing'
      );
      sse_send('error', ['error'=>'source_response_missing']);
      exit;
    }
  }
}

// Ein Bild ohne Begleittext ist eine gueltige Nachricht.
if ($message === '' && $imageUrl === null) { sse_send('error', ['error' => 'empty']); exit; }

// Video-Anhaenge und Scan-PDFs benoetigen den Vision-Pfad. Das muss VOR der
// Generierung feststehen, weil der Streaming-Pfad kein images-Feld sendet.
// PDFs mit Textebene werden im synchronen Pfad weiterhin direkt als Text gelesen.
$isVisionTurn = ($imageUrl !== null);
if (!$isVisionTurn && function_exists('ember_attach_needs_vision_path')) {
  foreach ($attachmentIds as $attachmentId) {
    if (ember_attach_needs_vision_path($pdo, $attachmentId, (int)$uid)) {
      $isVisionTurn = true;
      break;
    }
  }
}

// Automatic higher Core only for private plain-text turns. A selected
// alternative is local to this PHP request; all work stays on the single
// serial model queue, and the account's Core choice remains unchanged.
$GLOBALS['COREUI_GENERAL_AUTO_DECIDED'] = true;
coreui_general_select_auto_core(
  $pdo, (int)$uid, $message,
  $isVisionTurn || $attachmentIds !== [] || $generationMode === 'continue'
);

// ── Charakter laden (Eigentuemer-Pruefung wie im send-Handler) ──
try {
  $char = chat_require_character($pdo, (int)$uid, $character_id);
} catch (Throwable $e) {
  sse_send('error', ['error' => 'character']);
  exit;
}

// Session-Lock JETZT freigeben - der Stream laeuft minutenlang. Sonst blockiert jeder
// andere Request dieses Users (Poll/Presence/Senden) bis Stream-Ende (PHP session lock).
if (session_status() === PHP_SESSION_ACTIVE) { @session_write_close(); }

sse_comment('open');

// ── Generierung (gespiegelt vom send-Hintergrund-Flow in chat.php) ──
$start = microtime(true);

// Per-Turn-Lock (Datei-Lock, Dedup) - identisch zum synchronen Pfad.
$turnLock = ember_generation_lock_acquire(
  $channel . ($generationRequestId !== '' ? ':action:' . $generationRequestId : ''),
  $afterId,
  $char,
  $promptMessage
);
if ($turnLock === false) {
  // Es laeuft bereits eine Generierung fuer diesen Turn (Doppel-Trigger) - Client pollt.
  sse_send('busy', ['note' => 'generation_in_progress']);
  exit;
}

$emberMsgId  = 0;
$replyFinal  = '';
$thinkingAll = '';
$thinkingPublic = '';
$browseJobId = 0;
$agentRunId = '';
$preselectedBuildHandled = false;
// #374 (0.9.29): the report of its own browser task a resumed run continues after (0 = none).
$asyncContinuedFrom = 0;
$asyncResearchContinued = false;

try {
  // Idempotenz: Hat ein frueherer Request fuer GENAU diesen Turn schon geantwortet?
  // EventSource reconnectet bei Verbindungsabbruch automatisch -> sonst zweite Generierung
  // = doppelte Antwort. Nur eine Antwort mit derselben Sitzung und derselben
  // Turn-Referenz darf diesen Request als bereits abgeschlossen markieren.
  if ($afterId > 0 && $generationRequest === null) {
    try {
      $emberCid = ember_character_id();
      $stExist = $pdo->prepare(
        "SELECT id, message, thinking_content FROM stu_chat_messages
         WHERE channel = 'console' AND user_id = ? AND character_id = ?
           AND session_id = ? AND reply_to_id = ? AND deleted_at IS NULL
         ORDER BY id DESC LIMIT 1"
      );
      $stExist->execute([(int)$uid, $emberCid, $sessionId, $afterId]);
      $existing = $stExist->fetch(PDO::FETCH_ASSOC);
      // #374 (0.9.29): the report of this turn's own browser task is no answer while its run has none and has not
      // ended for good; the takeover below decides whether the run continues after it (one verified checkpoint).
      if ($existing && isset($existing['id']) && is_resource($turnLock)
          && coreui_task_jobs_is_result_reply($pdo, (int)$uid, $sessionId, $afterId, (int)$existing['id'])) {
        $existing = false;
      }
      if ($existing && isset($existing['id'])) {
        $existingText = ember_sanitize_public_reply((string)($existing['message'] ?? ''), '');
        if ($existingText === '') {
          $existingText = 'Diese ältere Antwort wurde vom CoreAI: TCI Interface-Sicherheitsfilter ausgeblendet.';
        }
        // #374 (0.9.23): this request holds the turn lock, so the stream worker of this turn is gone. A base run
        // that saved this answer and died before ending it is ended from the answer's receipt now, not only after
        // the reaper's limit. Its own try: a failure here must never reach the catch below, which would generate
        // the answer again.
        if (is_resource($turnLock)) {
          try {
            if (coreui_agent_run_schema_ready($pdo)) coreui_agent_run_settle_answers($pdo, (int)$uid, $sessionId, 0, $afterId);
          } catch (Throwable $eSettle) {
            error_log('[CoreAI] answer receipt on reconnect: ' . get_class($eSettle));
          }
        }
        // #374 (0.9.29): an answer that continued its run after a browser report is sent as that continuation.
        $continuedAs = coreui_task_jobs_continued_map($pdo, (int)$uid, $sessionId, [(int)$existing['id']])[(int)$existing['id']] ?? null;
        sse_send('done', [
          'work_events' => console_stream_saved_work_events($pdo,(int)$uid,$sessionId,
            $afterId,(int)$existing['id']),
          'text'     => $existingText,
          'thinking' => $thinkingEnabled
            ? ember_public_thinking_from_storage(isset($existing['thinking_content']) ? (string)$existing['thinking_content'] : null)
            : '',
          'elapsed'  => 0,
          'id'       => (int)$existing['id'],
          'artifacts' => coreui_console_artifact_for_message($pdo, (int)$uid, (int)$existing['id']),
          'session_id' => $sessionId,
          'reply_to_id' => $afterId,
          'generation_mode' => $continuedAs['mode'] ?? null,
          'source_response_id' => $continuedAs['source_response_id'] ?? null,
        ]);
        ember_generation_lock_release($turnLock);
        exit;
      }
    } catch (Throwable $eIdem) {
      // z.B. Spalte thinking_content fehlt -> Idempotenz ueberspringen, normal generieren.
    }
  }

  // P05: an action/turn is never replayed merely because SSE reconnected.
  // The per-turn lock was acquired above, so an existing "running" row
  // means the prior worker disappeared or its outcome is uncertain.
  if (!coreui_agent_run_schema_ready($pdo)) {
    if ($generationRequest !== null) {
      coreui_console_generation_finish($pdo, (int)$uid, $generationRequestId,
        0, 'agent_runs_migration_required');
    }
    sse_send('error', ['error'=>'agent_runs_migration_required']);
    ember_generation_lock_release($turnLock);
    exit;
  }
  // #374 (0.9.49): a tap on "Fortsetzen" continues the interrupted task of this turn and nothing else. Its offer
  // is checked again here, before any run is touched: a refused tap starts nothing (no new run, no Core call).
  if ($resumeRequested) {
    $resumeOffer = function_exists('coreui_task_resume_offer')
      ? coreui_task_resume_offer($pdo, (int)$uid, $sessionId, $afterId) : ['available'=>false];
    if (($resumeOffer['available'] ?? false) !== true) {
      $resumeReason = (string)($resumeOffer['reason'] ?? '');
      sse_send('error', ['error'=>'resume_unavailable',
        'reason'=>preg_match('/^[a-z0-9_]{1,48}$/D', $resumeReason) ? $resumeReason : 'checkpoint_unavailable']);
      ember_generation_lock_release($turnLock);
      exit;
    }
  }
  $workRunKey = $generationRequestId !== '' ? $generationRequestId : 'base';
  $agentRun = coreui_agent_run_ensure($pdo, (int)$uid, $sessionId, $afterId, $workRunKey);
  $agentRunId = (string)$agentRun['run_id'];
  $priorState = (string)$agentRun['status'];
  if ($priorState === 'running') {
    coreui_agent_run_transition($pdo, (int)$uid, $sessionId, $agentRunId,
      'running', 'interrupted', 'unconfirmed_restart');
    $priorState = 'interrupted';
  }
  // The only automatic restart permitted after a worker loss is a
  // server-verified checkpoint with NO unconfirmed side effects. The DB
  // claim and one-use checkpoint fence occur before any fresh model call.
  $resumedFromCheckpoint = false;
  // #374 (0.9.49): only after a tap on "Fortsetzen" (resume=1), or as the next step after the report of the run's own
  // browser task (0.9.29, coreui_task_jobs_continuation). Reopening the chat or a reconnect continues nothing.
  if ($priorState === 'interrupted'
      && $generationRequest === null && $workRunKey === 'base'
      && empty($agentRun['response_message_id'])
      && coreui_task_journal_schema_ready($pdo)
      && ($resumeRequested || coreui_task_jobs_continuation($pdo, (int)$uid, $sessionId, $afterId) !== null)) {
    // #374 (0.9.22): a file step of the lost worker is settled from the project store's own receipt first.
    coreui_task_journal_reconcile_store($pdo,(int)$uid,$sessionId,$agentRunId);
    $safe=coreui_task_journal_resume_check($pdo,(int)$uid,$sessionId,$agentRunId);
    if (($safe['safe']??false)===true) {
      try {
        $receiptContext=coreui_task_journal_resume_context($pdo,(int)$uid,$sessionId,$agentRunId);
      } catch (Throwable $e) { $receiptContext=''; }
      if ($receiptContext!=='') {
        $takeover=coreui_task_journal_resume_claim($pdo,(int)$uid,$sessionId,$agentRunId);
        if (($takeover['ok']??false)===true) {
          $resumedFromCheckpoint=true;
          $priorState='running';
          $GLOBALS['COREUI_TASK_RESUME_ACTIVE']=true;
          $GLOBALS['COREUI_TASK_RESUME_STEP']=(int)$takeover['last_step'];
          // #374 (0.9.27): the images the lost worker's finished image steps kept are attached to the
          // resumed run's answer; they lived only in the lost worker's memory until the answer was saved.
          foreach (coreui_image_owned($pdo,(int)$uid,
              coreui_task_journal_images($pdo,(int)$uid,$sessionId,$agentRunId)) as $keptImage)
            coreui_image_pending_add($keptImage);
          // #374 (0.9.28): and the files of its last verified build (api/console_native_tools.php), never built again.
          coreui_native_build_restore($pdo,(int)$uid,$sessionId,$agentRunId,$afterId);
          // #374 (0.9.29): and the verified results of its browser and research jobs, read from their own stores.
          // A run that continues after the report of its own browser task answers as its continuation.
          $asyncHandoff = coreui_task_jobs_handoff($pdo,(int)$uid,$sessionId,$agentRunId);
          foreach (coreui_task_jobs_results($pdo,(int)$uid,$sessionId,$agentRunId) as $asyncResult) {
            $asyncContinuedFrom = max($asyncContinuedFrom, (int)$asyncResult['message_id']);
            if ($asyncResult['kind'] === 'research' && (int)$asyncResult['message_id'] > 0) $asyncResearchContinued = true;
          }
          // #374 (0.9.45): after its own Deep Research the run answers the request itself. The Deep Research choice of
          // the + menu is not made again (no second plan), and no browser task is opened: the research is done.
          if ($asyncResearchContinued) {
            $promptMessage = coreui_composer_intent_strip($promptMessage);
            $composerIntentStream = null;
            $GLOBALS['COREUI_TASK_RESEARCH_CONTINUED'] = true;
          }
          $promptMessage .= "\n\n" . $receiptContext . $asyncHandoff . coreui_task_protocol_prompt();
        }
      }
    }
  }
  if ($priorState !== 'queued' && !$resumedFromCheckpoint) {
    // 0.8.34: this action's run already ended (its worker is gone or it finished without an
    // answer). Close the action too: it stayed "running" for 40 minutes and blocked a new
    // variant, an edit, the branch and deleting the chat. A browser job keeps it open.
    if ($generationRequest !== null && $priorState !== 'waiting_tool') {
      try {
        coreui_console_generation_finish($pdo, (int)$uid, $generationRequestId, 0,
          $priorState === 'cancelled' ? 'agent_cancelled' : 'agent_run_' . $priorState);
      } catch (Throwable $eFinish) {
        error_log('[CoreAI] Generation request could not be closed: ' . get_class($eFinish));
      }
    }
    if ($resumeRequested) {
      // The offer held a moment ago; another tab or the checkpoint's single use took it first.
      sse_send('error', ['error'=>'resume_unavailable','reason'=>'checkpoint_claim_failed']);
    } elseif ($priorState === 'cancelled') {
      sse_send('cancelled', ['agent_run_id'=>$agentRunId,'status'=>'cancelled']);
    } elseif ($priorState === 'waiting_tool') {
      sse_send('busy', ['note'=>'agent_waiting_tool']);
    } else {
      sse_send('error', ['error'=>'agent_run_' . $priorState]);
    }
    ember_generation_lock_release($turnLock);
    exit;
  }
  if (!$resumedFromCheckpoint
      && !coreui_agent_run_transition($pdo, (int)$uid, $sessionId, $agentRunId,
      'queued', 'running')) {
    sse_send('busy', ['note'=>'agent_run_claimed']);
    ember_generation_lock_release($turnLock);
    exit;
  }
  // Fatal errors can leave the provider outcome uncertain. Never auto-retry.
  register_shutdown_function(static function () use ($pdo, $uid, $sessionId, $agentRunId, $generationRequestId): void {
    try {
      $lost = coreui_agent_run_transition($pdo, (int)$uid, $sessionId, $agentRunId,
        'running', 'interrupted', 'worker_exit');
      // 0.8.34: the action of a run that ended here without an answer ends with it (only while
      // it is still open; a saved answer is never overwritten).
      if ($lost && $generationRequestId !== '') {
        coreui_console_generation_finish($pdo, (int)$uid, $generationRequestId, 0, 'worker_exit');
      }
    } catch (Throwable $ignored) {}
  });

  // P06: publish only real, server-observed operations.
  $GLOBALS['COREUI_WORK_CONTEXT'] = [
    'user_id'=>(int)$uid, 'session_id'=>$sessionId, 'turn_id'=>$afterId,
    'run_key'=>$workRunKey
  ];
  $GLOBALS['COREUI_WORK_CONTEXT']['agent_run_id'] = $agentRunId;
  // The canonical goal remains the already owned user turn, not a model
  // paraphrase. A missing migration does not break ordinary Q&A, but a
  // project action cannot be dispatched without its durable claim.
  $taskJournalReady = coreui_task_journal_begin($pdo, (int)$uid,
    $sessionId, $agentRunId, $afterId, 'chat');
  $GLOBALS['COREUI_TASK_JOURNAL_READY'] = $taskJournalReady;
  if ($taskJournalReady && !$resumedFromCheckpoint) {
    // The signed-in user's ORIGINAL turn is the only source of explicit
    // deliverables. A model-authored plan never silently expands this scope.
    $requirements = coreui_task_journal_requirements_from_goal($message);
    if (!coreui_task_journal_seed_requirements($pdo, (int)$uid,
        $sessionId, $agentRunId, $requirements)) {
      error_log('[CoreAI] Task deliverables could not be seeded');
    }
  }
  $GLOBALS['COREUI_WORK_PDO'] = $pdo;
  sse_send('agent_run', ['id'=>$agentRunId,'status'=>'running']);
  $GLOBALS['COREUI_WORK_PUBLISH'] = static function (array $event): void {
    sse_send('work', $event);
  };
  $GLOBALS['COREUI_SOURCE_PREVIEW_PUBLISH'] = static function (array $preview): void {
    sse_send('source_preview',$preview);
  };
  // #374 (0.9.29): a run that continues after the report of its own browser task says so (0.9.45: or of its research).
  coreui_work_record($pdo, 'run', 'running',
    $resumedFromCheckpoint ? ($asyncResearchContinued ? 'Arbeit mit dem bestaetigten Recherche-Ergebnis wird fortgesetzt'
      : ($asyncContinuedFrom > 0 ? 'Arbeit mit dem bestaetigten Browser-Ergebnis wird fortgesetzt'
      : 'Bestaetigter Projektstand wird fortgesetzt')) : 'Auftrag gestartet',
    $resumedFromCheckpoint ? ['reason'=>$asyncContinuedFrom > 0 ? 'async_result_continued' : 'task_checkpoint_resumed',
      'step'=>(int)($GLOBALS['COREUI_TASK_RESUME_STEP']??0)] : []);
  ember_record_external_unavailable($pdo);

  $exactCalculation = (!$isVisionTurn && $attachmentIds === [] && $generationMode !== 'continue' && $composerIntentStream === null)
    ? ember_exact_integer_calculation($promptMessage)
    : null;
  console_stream_progress($thinkingEnabled, 'request');
  // Old explicit file orders retain the fast path; model-selected tools
  // handle the other requests without matching user keywords.
  $fileTaskPrompt = $promptMessage;
  // The existing sandbox is selected by the resolved project request, not
  // just by download keywords in the short follow-up message.
  $fileTaskHandled = !$isVisionTurn && $attachmentIds === [] && $composerIntentStream === null
    && $generationMode !== 'continue' && ember_py_enabled()
    && coreui_console_download_requested($fileTaskPrompt)
    && (ember_console_file_tool_is_local(ember_model())
      || coreui_console_multifile_source_directive($fileTaskPrompt) !== null);

  // v1.1.1.94: Vision-Turns nehmen NICHT den Streaming-Pfad. console_stream_ollama()
  // baut den Payload ohne images-Feld, ein Bild kaeme dort gar nicht an. Stattdessen
  // faellt der Turn unten in den Sync-Pfad, der den fertigen Vision-Zweig hat.
  // Der Prompt-Aufbau wird dann ebenfalls uebersprungen: er waere ungenutzt und
  // wuerde nur eine RAG-Abfrage kosten.
  if ($exactCalculation !== null) {
    ember_exact_calculation_mark_complete();
    $acc = [
      'thinking' => '',
      'content' => $exactCalculation,
      'ok' => true,
      'done' => true,
      'truncated' => false,
    ];
  } elseif ($fileTaskHandled) {
    // Exactly one initial file-code request. The shared reply function checks
    // the real worker manifest and permits only one compact protocol retry.
    // Keep the SSE response/DB/run/artifact binding identical to text turns.
    ember_prepare_background_runtime();
    coreui_work_record($pdo, 'run', 'info', 'Datei-Auftrag an Werkzeugpfad');
    console_stream_progress($thinkingEnabled, 'tool');
    $fileReply = ember_generate_reply(
      $pdo, $char, $fileTaskPrompt, null, 'console', (int)$uid,
      $sessionId, $excludeReplyToId, $afterId, $triggerRevision
    );
    $acc = [
      'thinking'=>'',
      'content'=>is_string($fileReply) && trim($fileReply) !== ''
        ? trim($fileReply) : 'Die Dateierstellung konnte nicht bestaetigt werden.',
      'ok'=>true,'done'=>true,'truncated'=>false,
    ];
  } elseif ($isVisionTurn || $composerIntentStream !== null) {
    ember_prepare_background_runtime();
    sse_comment($isVisionTurn ? 'vision-sync' : 'tool-sync');
    console_stream_progress($thinkingEnabled, 'context');
    $acc = ['thinking' => '', 'content' => ''];
  } else {
    ember_prepare_background_runtime();
    // Prompt bauen - identische Ember-Stimme wie ueberall (shared builder).
    $built = ember_build_chat_prompt(
      $pdo,
      $char,
      $promptMessage,
      null,
      'console',
      (int)$uid,
      $sessionId,
      $excludeReplyToId
    );
    $sys   = (string)($built['sys'] ?? '');
    $u     = (string)($built['u'] ?? '');
    $model = (string)($built['model'] ?? ember_model());
    coreui_work_record($pdo, 'run', 'success', 'Kontext vorbereitet');
    console_stream_progress($thinkingEnabled, 'context');
    console_stream_progress($thinkingEnabled, 'compose');

    // A short, MODEL-selected tool choice is more reliable on small local
    // reasoning models than asking their giant conversational prompt to
    // decide and then emit a long build marker. No user keyword classifier.
    $selectedBuildResult = null;
    // "Neu generieren" or an edited "setz den Plan um" deserves the same
    // decision as the first send; only a continuation of text is excluded.
    if (($generationRequest === null || in_array($generationMode, ['regenerate','edit'], true))
        && $attachmentIds === []
        && ember_py_enabled() && !ember_agent_cancel_requested()) {
      $choice = coreui_build_intent_select_for_plan(
        $pdo, (int)$uid, $sessionId, $afterId, $message,
        static function (string $decisionPrompt) use ($model): array {
          $decision = console_stream_ollama($model, '', $decisionPrompt,
            false, 90, false, false);
          return [
            'text'=>trim((string)($decision['content'] ?? '')),
            'ok'=>!empty($decision['ok']) && !empty($decision['done'])
              && empty($decision['truncated']),
          ];
        }
      );
      if (($choice['status'] ?? '') === 'build' && is_string($choice['tool'])) {
        coreui_work_record($pdo,'tool','info',
          'Mara hat die Umsetzung des gespeicherten Plans gewaehlt',
          ['reason'=>'model_selected_saved_plan_build',
           'plan_version'=>(int)$choice['plan_version']]);
        console_stream_progress($thinkingEnabled, 'tool');
        $selectedBuildResult = coreui_native_tool_apply(
          $pdo,(int)$uid,$sessionId,$afterId,$choice['tool'],
          static function (string $task) use ($pdo,$char,$uid,$sessionId,
            $excludeReplyToId,$afterId,$triggerRevision): ?string {
            return ember_generate_reply($pdo,$char,$task,null,'console',
              (int)$uid,$sessionId,$excludeReplyToId,$afterId,$triggerRevision);
          },false,null,$message
        );
      } elseif (in_array(($choice['status'] ?? ''),['decision_invalid','model_incomplete'],true)) {
        coreui_work_record($pdo,'model','info','Kurze Werkzeugentscheidung nicht bestaetigt',
          ['reason'=>(string)$choice['status']]);
      }
    }
    // Only a successful, verified decision invokes the build. Otherwise the
    // regular chat remains intact with its original model and options.
    if (is_string($selectedBuildResult)) {
      $preselectedBuildHandled = true;
      $acc = ['thinking'=>'','content'=>$selectedBuildResult,
        'ok'=>true,'done'=>true,'truncated'=>false,
        'done_reason'=>'tool_dispatch'];
    } else {
      $acc = console_stream_ollama($model, $sys, $u);
    }
  }
  if (ember_agent_cancel_requested(true)) throw new RuntimeException('agent_cancelled');
  if (($acc['error'] ?? '') === 'model_queue_timeout') {
    throw new RuntimeException('model_queue_timeout');
  }
  $thinkingAll = (string)($acc['thinking'] ?? '');
  $contentAll  = (string)($acc['content'] ?? '');

  // Inline-<think> (aeltere Modelle) beruecksichtigen, falls message.thinking leer war.
  if ($thinkingAll === '' && (str_contains($contentAll, '<think>') || str_contains($contentAll, '</think>'))) {
    if (preg_match('~<think>(.*?)</think>~si', $contentAll, $tm)) {
      $thinkingAll = trim((string)$tm[1]);
    }
  }
  console_stream_progress($thinkingEnabled, 'validate');
  $reply = ember_sanitize_public_reply($contentAll, $thinkingAll);

  // The fast SSE stream must pass project file, process and version markers
  // to the SAME scoped tool dispatcher as the synchronous reply path.
  // Otherwise DATEI requests (or an explicit promise to read one file) were
  // mistaken for completed prose and silently ended the project run.
  $projectToolAllowed = [];
  if (!$isVisionTurn && !$fileTaskHandled && !$preselectedBuildHandled
      && $composerIntentStream === null && $sessionId !== '') {
    $projectToolAllowed = array_values(array_intersect(
      ember_agent_allowed_tools((int)$uid,$sessionId,false),
      array_merge(['task_goals','pfile_read','pfile_edit','pfile_write','prun',
        'pvcs_commit','pvcs_branch','pvcs_merge'],COREUI_PFTOOLS_PROC_KINDS)));
  }
  $projectDecision = null;
  // Review 0.8.34: a stream that failed (provider refusal, no answer in time) is no task decision. B1 below
  // explains it; before, this block replaced the empty reply with "keine gueltige Werkzeugentscheidung" first.
  if ((!empty($GLOBALS['COREUI_TASK_RESUME_ACTIVE']) || $projectContinuation) && (string)($acc['failure'] ?? '') === '') {
    // On a resumed run, the first model reply is still an active TASK
    // decision. Never mistake unmarked prose for a completed interrupted
    // project merely because the SSE stream itself ended successfully.
    $parseTask = static fn(string $text): array => coreui_task_decision(
      $text, static fn(string $r): ?array => coreui_agent_next_tool($r,$projectToolAllowed));
    $decision=$parseTask($reply);
    // 0.8.18: a plain answer stays Mara's answer when the journal confirms the saved state (console_agent_loop.php).
    $proseReply=($decision['kind']==='invalid' && ($decision['shape'] ?? '')==='prose_only') ? trim($reply) : '';
    $executionRepair = coreui_agent_execution_repair($decision,$projectToolAllowed);
    if (($decision['kind']==='invalid' || $executionRepair!=='')
        && !empty($acc['ok']) && !empty($acc['done'])
        && empty($acc['truncated']) && isset($model,$sys,$u)
        && !ember_agent_cancel_requested()) {
      coreui_work_record($pdo,'model','info','Fortgesetzter Arbeitsauftrag: Entscheidung wird korrigiert',
        ['reason'=>$executionRepair !== '' ? 'project_execution_available' : 'task_decision_missing',
         'error_type'=>(string)($decision['shape'] ?? '')]);
      $fix=console_stream_ollama($model,$sys,
        $executionRepair !== '' ? $u . $executionRepair
          : coreui_task_decision_repair_prompt($u,(string)($decision['shape'] ?? ''),$reply),
        false,null,false,false);
      // #374 (0.9.25): a repair the provider refused (HTTP 429, a refused key, a context overflow) is no invalid
      // decision. It ends the resumed run with that call's class and Mara's explanation; nothing is sent again.
      $fixFailure = coreui_core_call_stream_failure($fix);
      if ($fixFailure !== '' && $fixFailure !== 'cancelled') {
        $fixReport = ember_stream_call_report($fix);
        coreui_work_record($pdo,'model','error','Anfrage an den Core fehlgeschlagen',
          coreui_core_call_failure_meta($fixFailure,$fixReport));
        $GLOBALS['COREUI_AGENT_TASK_OUTCOME']='interrupted';
        $GLOBALS['COREUI_AGENT_TASK_REASON']=$fixFailure;
        $reply=coreui_core_call_failure_text($fixFailure,$fixReport,
          coreui_ollama_error_hint((string)($fix['error_type'] ?? '')))
          . ' Der Projektauftrag ist deshalb unterbrochen; bereits gespeicherte Dateien bleiben erhalten.';
        $decision=['kind'=>'core_call_failed','text'=>'','tool'=>null,'shape'=>''];
      } elseif (!empty($fix['ok']) && !empty($fix['done']) && empty($fix['truncated'])) {
        $candidate=ember_sanitize_public_reply((string)($fix['content']??''),
          (string)($fix['thinking']??''));
        $repaired=$parseTask($candidate);
        if ($repaired['kind']!=='invalid'
            && ($executionRepair==='' || $repaired['kind']==='action'
              || ($repaired['kind']==='blocked' && coreui_agent_execution_repair($repaired,$projectToolAllowed)===''))) {
          $decision=$repaired;
          $reply=$candidate;
        }
      }
    }
    if ($decision['kind']==='action') {
      if (!empty($acc['ok']) && !empty($acc['done']) && empty($acc['truncated'])) $projectDecision = $decision['tool'];
    } elseif ($decision['kind']==='done') {
      if (coreui_task_journal_can_finish($pdo,(int)$uid,$sessionId,$agentRunId)) {
        $reply=(string)$decision['text'];
      } else {
        $GLOBALS['COREUI_AGENT_TASK_OUTCOME']='interrupted';
        // #374 (0.8.49): Mara's DONE text with the note and the checks still open in the stored receipts
        // (before, a generic sentence replaced it).
        // #374 (0.9.44): with a missing plan or goals without proof named, when that is why.
        $goalsWhy='';
        try {
          if (coreui_task_goals_missing($pdo,(int)$uid,$sessionId,$agentRunId)!==null) $goalsWhy='missing';
          else {
            $goalsNow=coreui_task_goals_progress($pdo,(int)$uid,$sessionId,$agentRunId);
            if (is_array($goalsNow) && !empty($goalsNow['present']) && empty($goalsNow['complete'])) $goalsWhy='open';
          }
        } catch (Throwable $e) { $goalsWhy=''; }
        $reply=coreui_task_unverified_answer((string)$decision['text'],
          coreui_task_journal_open_checks($pdo,(int)$uid,$sessionId,$agentRunId) ?? [],$goalsWhy);
      }
    } elseif ($decision['kind']==='blocked') {
      $GLOBALS['COREUI_AGENT_TASK_OUTCOME']='interrupted';
      $reply=coreui_agent_blocked_text($decision,$projectToolAllowed);
    } elseif ($decision['kind']==='invalid' && $proseReply!==''
        && coreui_task_journal_can_finish($pdo,(int)$uid,$sessionId,$agentRunId)) {
      $reply=$proseReply;
    } elseif ($decision['kind']==='invalid') {
      $GLOBALS['COREUI_AGENT_TASK_OUTCOME']='interrupted';
      $reply='Der unterbrochene Projektlauf konnte trotz bestaetigtem Checkpoint '
        . 'keine gueltige naechste Werkzeugentscheidung liefern. Es wurde '
        . 'keine alte Dateioperation wiederholt; der Arbeitsstand bleibt erhalten.';
    }
  }
  $projectToolPending = static function(string $text) use ($projectToolAllowed): bool {
    if ($projectToolAllowed === []) return false;
    return coreui_agent_next_tool($text,$projectToolAllowed) !== null
      || coreui_agent_recover_promised_read($text,$projectToolAllowed) !== null;
  };

  // Tool-Marker ([WEB:]/[BROWSE:]/[PY]) werden weiterhin vom gemeinsamen
  // Werkzeugpfad verarbeitet. Ein reines Tokenlimit setzt dagegen gezielt am
  // vorhandenen Antworttext fort und startet nicht mehr die ganze Anfrage neu.
  $hasMarker = $projectDecision !== null || (ember_extract_web_marker($reply) !== null)
            || (ember_extract_browse_marker($reply) !== null)
            || (function_exists('coreui_tci_deep_goal') && coreui_tci_deep_goal($reply) !== null)
            || (function_exists('ember_py_extract_marker') && ember_py_extract_marker($reply) !== null)
            || coreui_documents_extract($reply) !== null
            || coreui_extract_archive_marker($reply) !== null
            || coreui_skills_extract_marker($reply) !== null
            || ember_image_marker_in($reply, (int)$uid)
            || $projectToolPending($reply)
            || ($composerIntentStream !== null && !$isVisionTurn && !$fileTaskHandled);

  if (!$isVisionTurn && !$fileTaskHandled
      && !$hasMarker
      && $reply !== ''
      && !empty($acc['ok'])
      && !empty($acc['done'])
      && !empty($acc['truncated'])
      && !coreui_native_plan_marker_attempt($reply)
      && !coreui_native_plan_continue_marker_attempt($reply)) {
    // Model-selected plan drafts are checkpointed directly. Do not risk
    // duplicate prose via the generic long-reply continuation path.
    console_stream_progress($thinkingEnabled, 'compose');
    $continued = console_stream_continue_truncated($model, $sys, $u, $reply, $thinkingAll, $acc);
    $reply = (string)($continued['reply'] ?? $reply);
    $thinkingAll = (string)($continued['thinking'] ?? $thinkingAll);
    $acc['ok'] = !empty($continued['ok']);
    $acc['done'] = !empty($continued['done']);
    $acc['truncated'] = !empty($continued['truncated']);
    $acc['done_reason'] = (string)($continued['done_reason'] ?? '');
    $acc['eval_count'] = (int)($continued['eval_count'] ?? 0);
    $acc['prompt_eval_count'] = (int)($continued['prompt_eval_count'] ?? 0);
    $acc['continuation_segments'] = (int)($continued['continuation_segments'] ?? 0);
    $acc['context_tokens'] = (int)($continued['context_tokens'] ?? 0);
    $hasMarker = (ember_extract_web_marker($reply) !== null)
              || (ember_extract_browse_marker($reply) !== null)
              || (function_exists('coreui_tci_deep_goal') && coreui_tci_deep_goal($reply) !== null)
              || (function_exists('ember_py_extract_marker') && ember_py_extract_marker($reply) !== null)
            || coreui_documents_extract($reply) !== null
            || coreui_extract_archive_marker($reply) !== null
            || coreui_skills_extract_marker($reply) !== null
            || ember_image_marker_in($reply, (int)$uid)
            || $projectToolPending($reply);
  }

  // A plan with an unfinished marker may be stored as an explicitly marked
  // draft after its bounded continuations. No truncated build can run.
  $nativeTool = coreui_native_tool_parse($reply);
  $nativeToolHandled = $preselectedBuildHandled;
  $streamComplete = !empty($acc['ok']) && !empty($acc['done'])
    && empty($acc['truncated']);
  $safePlanRecovery = is_array($nativeTool)
    && in_array(($nativeTool['type'] ?? ''),
      ['PLAN_SAVE','PLAN_APPEND','PLAN_CONTINUE'],true);
  // Even after a failed Ollama transport, preserve a substantial model-
  // selected Markdown plan as a DRAFT, never as an approved tool action.
  // One shared, serial apply path for the first reply and its correction.
  // File, vision and exact-calculation turns never built a chat prompt.
  $toolModel = isset($model) ? (string)$model : ember_model();
  $toolSys = isset($sys) ? (string)$sys : '';
  $applyNativeTool = static function (string $toolReply, bool $wasTruncated)
      use ($pdo,$char,$uid,$sessionId,$excludeReplyToId,$afterId,$triggerRevision,
        $toolModel,$toolSys,$promptMessage,$thinkingEnabled): ?string {
    coreui_work_record($pdo,'tool','info','Mara hat ein natives Werkzeug angefordert',
      ['reason'=>'model_selected_tool']);
    console_stream_progress($thinkingEnabled,'tool');
    return coreui_native_tool_apply(
      $pdo,(int)$uid,$sessionId,$afterId,$toolReply,
      static function (string $task) use ($pdo,$char,$uid,$sessionId,$excludeReplyToId,
        $afterId,$triggerRevision): ?string {
        return ember_generate_reply($pdo,$char,$task,null,'console',
          (int)$uid,$sessionId,$excludeReplyToId,$afterId,$triggerRevision);
      }, $wasTruncated,
      static function (string $nextPrompt) use ($toolModel,$toolSys): array {
        if (ember_agent_cancel_requested()) return ['text'=>'','ok'=>false];
        // Follow-up calls use the SAME model and queue, serially, without
        // repeating SKILL documents or changing Ollama Modelfile options.
        $next = console_stream_ollama($toolModel,$toolSys,$nextPrompt,false,null,false,false);
        $text = ember_sanitize_public_reply((string)($next['content'] ?? ''),
          (string)($next['thinking'] ?? ''));
        return ['text'=>$text,
          'ok'=>!empty($next['ok']) && !empty($next['done'])
            && empty($next['truncated'])];
      }, $promptMessage
    );
  };
  $nativeEligible = !$fileTaskHandled && !$isVisionTurn && $attachmentIds === []
    && $generationMode !== 'continue';
  if ($nativeEligible && !$nativeToolHandled
      && is_array($nativeTool)
      && ($streamComplete || $safePlanRecovery)) {
    $toolResult = $applyNativeTool($reply, !$streamComplete);
    if (is_string($toolResult)) {
      $nativeToolHandled = true;
      $reply = $toolResult;
      $hasMarker = false;
    }
  }

  // 0.8.34 (B1): a stream that broke off is no reason to ask the Core everything again. Text
  // that arrived stays (marked unfinished below); a refusal of the provider (HTTP 4xx/5xx) or a
  // Core that stopped answering gets a short explanation instead of a second request.
  $streamPlan = ($fileTaskHandled || $nativeToolHandled) ? 'complete'
    : ember_stream_failure_plan($acc, trim(ember_strip_stray_tool_markers($reply)));
  $skipAfterInsert = false;
  if ($streamPlan === 'keep_partial') {
    coreui_work_record($pdo, 'error', 'error', 'Modellstream unvollstaendig',
      ['reason'=>'partial_answer_kept', 'http_code'=>(int)($acc['http_code'] ?? 0),
       'content_chars'=>strlen($reply), 'error_type'=>(string)($acc['failure'] ?? '')]);
    $reply = trim(ember_strip_stray_tool_markers($reply));
    $acc['truncated'] = true;
    $hasMarker = false;
    $projectDecision = null;
  } elseif ($streamPlan === 'provider_error' || $streamPlan === 'timeout_error') {
    $failureType = (string)($acc['error_type'] ?? '');
    coreui_work_record($pdo, 'error', 'error', 'Modellstream unvollstaendig',
      ['reason'=>$streamPlan === 'timeout_error' ? 'no_answer_in_time' : 'provider_refused',
       'http_code'=>(int)($acc['http_code'] ?? 0),
       'ollama_version'=>(string)($acc['ollama_version'] ?? ''),
       'error_type'=>$failureType !== '' ? $failureType : (string)($acc['failure'] ?? '')]);
    $reply = ember_stream_failure_text($streamPlan, !empty($acc['external']),
      (int)($acc['http_code'] ?? 0), (string)($acc['error_type'] ?? ''), ember_stream_call_report($acc));
    $GLOBALS['COREUI_AGENT_TASK_OUTCOME'] = 'interrupted';
    // #374 (0.9.25): the run keeps the class of the refused call (HTTP 429, refused or missing key, ...).
    $GLOBALS['COREUI_AGENT_TASK_REASON'] = $streamPlan === 'timeout_error' ? 'core_timeout'
      : coreui_core_call_stream_failure(['failure'=>'provider'] + $acc);
    $acc['truncated'] = false;
    $hasMarker = false;
    $projectDecision = null;
    $skipAfterInsert = true; // an error notice is nothing to remember or reflect on
  }
  $streamUnsafe = $streamPlan === 'sync_fallback';
  // 0.8.34 (P4): a complete first reply that asks for a work-loop tool starts the loop with it.
  // Before, the reply path built the whole prompt again and asked the Core the same question.
  $firstReply = null;
  $firstAllowed = null;
  $firstAllowedTools = static function () use (&$firstAllowed, $uid, $sessionId): array {
    return $firstAllowed ??= ember_agent_allowed_tools((int)$uid, $sessionId,
      coreui_agent_browse_available(null, ember_browse_enabled()));
  };
  if ($projectDecision === null && $streamPlan === 'complete' && $streamComplete && $hasMarker
      && !$isVisionTurn && !$fileTaskHandled && !$nativeToolHandled && $composerIntentStream === null
      && ($attachmentIds === [] || coreui_documents_extract($reply) !== null) && !coreui_console_download_requested($promptMessage)
      && !ember_agent_cancel_requested()) {
    $firstTool = ember_agent_loop_first_tool($reply, $firstAllowedTools());
    if ($firstTool !== null) {
      $projectDecision = $firstTool;
      $firstReply = $reply;
      coreui_work_record($pdo, 'run', 'info', 'Erste Antwort startet den Arbeitsweg',
        ['reason'=>'stream_decision_reused', 'response_bytes'=>strlen($reply)]);
    } elseif (!ember_browse_enabled() || ember_extract_browse_marker($reply) === null) {
      // 0.8.47: why the reply path asks the Core again (the work view only said "Werkzeuganforderung erkannt").
      // A browser goal keeps its own route below and asks nothing again.
      coreui_work_record($pdo, 'run', 'info', 'Erste Antwort nicht als Arbeitsschritt uebernommen',
        ['reason'=>'first_reply_not_reused', 'source'=>ember_reply_marker_kinds($reply, $firstAllowedTools())]);
    }
  }
  // 0.8.47: a complete first reply that only announces a command ("Ich pruefe es jetzt mit
  // `mariadb --version`.") ended the turn and nothing ran. The Core is asked once for the marker;
  // the command is never taken from the prose.
  if ($projectDecision === null && !$hasMarker && $streamPlan === 'complete' && $streamComplete
      && !$isVisionTurn && !$fileTaskHandled && !$nativeToolHandled && $composerIntentStream === null
      && $attachmentIds === [] && $generationMode !== 'continue' && !$projectContinuation
      && empty($GLOBALS['COREUI_TASK_RESUME_ACTIVE']) && isset($model, $sys, $u) && !ember_agent_cancel_requested()) {
    $announcedAllowed = $firstAllowedTools();
    if (coreui_agent_announced_command($reply, $announcedAllowed)) {
      coreui_work_record($pdo, 'model', 'info', 'Angekuendigter Befehl ohne Marker',
        ['reason'=>'announced_without_marker', 'content_chars'=>strlen($reply)]);
      $fix = console_stream_ollama($model, $sys, $u . coreui_agent_announced_repair($reply), false, null, false, false);
      $candidate = !empty($fix['ok']) && !empty($fix['done']) && empty($fix['truncated'])
        ? trim(ember_sanitize_public_reply((string)($fix['content'] ?? ''), (string)($fix['thinking'] ?? ''))) : '';
      $announcedTool = $candidate !== '' ? ember_agent_loop_first_tool($candidate, $announcedAllowed) : null;
      if ($announcedTool !== null) {
        coreui_work_record($pdo, 'model', 'success', 'Befehl nach Rueckfrage angefordert',
          ['reason'=>'announced_marker_repaired']);
        $projectDecision = $announcedTool;
        $firstReply = $candidate;
        $reply = $candidate;
        $hasMarker = true;
      } elseif ($candidate !== '' && !coreui_agent_announced_command($candidate, $announcedAllowed)
          && preg_match('~\[/?[A-Z][A-Z_]{1,40}\b~u', $candidate) !== 1) {
        // No command needed after all: her direct answer replaces the announcement.
        $reply = $candidate;
      } else {
        coreui_work_record($pdo, 'model', 'info', 'Angekuendigter Befehl blieb ohne Marker',
          ['reason'=>'announced_marker_missing']);
        $reply = coreui_agent_announced_note(trim(ember_strip_stray_tool_markers($reply)));
      }
    }
  }
  if (!$fileTaskHandled && !$nativeToolHandled
      && ($hasMarker || $reply === '' || $streamUnsafe)) {
    if ($hasMarker) {
      coreui_work_record($pdo, 'run', 'info', 'Werkzeuganforderung erkannt');
    } elseif ($isVisionTurn) {
      // 0.5.71: images, videos and PDF pages never stream on purpose; the
      // synchronous vision path below is the normal route, not a failure.
      // 0.6.17: audio takes the same route; Mara hears it herself.
      $listening = function_exists('ember_attach_audio_of') && ember_attach_audio_of($pdo, (int)$uid, $attachmentIds) !== [];
      coreui_work_record($pdo, 'model', 'running', $listening ? 'Aufnahme wird angehoert' : 'Anhang wird angesehen');
    } elseif ($streamUnsafe) {
      coreui_work_record($pdo, 'error', 'error', 'Modellstream unvollstaendig',
        ['reason'=>'stream_incomplete']);
    }
    console_stream_progress($thinkingEnabled, 'tool');
    // v1.1.1.94: $imageUrl statt hart null -> Vision funktioniert jetzt auch in der Console.
    if (ember_agent_cancel_requested(true)) throw new RuntimeException('agent_cancelled');
    // Reuse an already confirmed browser decision from the first model
    // response. The queue still validates the saved user turn and permissions.
    // 0.9.69: a thorough research the person's TCI starts itself ([DEEP: ...]) answers with the plan.
    $tciDeepGoal = $projectDecision === null && $streamComplete && !$isVisionTurn && function_exists('coreui_tci_deep_goal')
      ? coreui_tci_deep_goal($reply) : null;
    $streamBrowseGoal = $tciDeepGoal === null && $projectDecision === null && $streamComplete && !$isVisionTurn
      && coreui_agent_browse_available($composerIntentStream, ember_browse_enabled())
      ? ember_extract_browse_marker($reply) : null;
    if ($tciDeepGoal !== null) {
      $fallback = coreui_tci_deep_reply($pdo, (int)$uid, $sessionId, $tciDeepGoal);
    } elseif ($streamBrowseGoal !== null) {
      $GLOBALS['STU_EMBER_BROWSE_REQUEST'] = $streamBrowseGoal;
      $fallback = null;
    } else {
      $fallback = ember_generate_reply(
        $pdo,
        $char,
        $promptMessage,
        $imageUrl,
        'console',
        (int)$uid,
        $sessionId,
        $excludeReplyToId,
        $afterId,
        $triggerRevision,
        $projectDecision,
        $firstReply
      );
    }
    $enqueued = ember_browse_consume_request($pdo, $channel, (int)$uid, $sessionId, $afterId);
    if ($enqueued) {
      // Job-ID fuer das Live-Browser-Fenster (Phase 3b) holen.
      // WICHTIG: NICHT auf status IN ('queued','running') filtern! Der Worker ist (seit .29) oft
      // schnell genug, den Job hier schon auf 'done' zu haben -> dann faende die Abfrage nichts,
      // browseJobId bliebe 0 und das Fenster ginge nie auf. Der Job wurde GERADE in diesem Turn
      // angelegt (consume_request lief eben), also nehmen wir den juengsten Job dieses Users/Channels
      // unabhaengig vom Status; der Recency-Filter schuetzt vor alten Jobs. Die SSE spielt fuer einen
      // bereits 'done'-Job die gespeicherten Steps/Frames beim Verbinden nach.
      try {
        $sjb = $pdo->prepare(
          "SELECT id FROM stu_ember_browse_jobs
           WHERE channel = 'console' AND recipient_uid = ?
             AND session_id = ? AND trigger_message_id = ?
             AND created_at >= (NOW() - INTERVAL 5 MINUTE)
           ORDER BY id DESC LIMIT 1"
        );
        $sjb->execute([(int)$uid, $sessionId, $afterId]);
        $browseJobId = (int)($sjb->fetchColumn() ?: 0);
        if ($browseJobId > 0 && $generationRequest !== null) {
          coreui_console_generation_attach_browse(
            $pdo,
            (int)$uid,
            $generationRequestId,
            $browseJobId
          );
        }
      } catch (Throwable $eJob) {
        if ($generationRequest !== null) throw $eJob;
      }
    }
    if (!empty($GLOBALS['STU_EMBER_LAST_THINKING'])) {
      $thinkingAll = (string)$GLOBALS['STU_EMBER_LAST_THINKING'];
    }
    if (ember_agent_cancel_requested(true)) throw new RuntimeException('agent_cancelled');
    $reply = is_string($fallback) ? trim($fallback) : '';
  }

  // A public progress line followed by ordinary prose is a normal answer.
  $progressOnly = (!$nativeToolHandled && $reply !== '')
    ? coreui_native_public_progress_only($reply) : null;
  if ($progressOnly !== null) {
    if ($progressOnly['note'] !== null) {
      coreui_work_record($pdo,'commentary','info','Mara meldet ihren naechsten Schritt',
        ['public_note'=>$progressOnly['note'],'source'=>'model_public_text']);
    }
    $reply = $progressOnly['reply'];
  }

  // 0.8.17: without native tools in this turn (attached files) a marker keeps the answer as text.
  if ($reply !== '' && !$nativeToolHandled && !$nativeEligible && coreui_native_tool_attempt($reply)) {
    $kept = coreui_native_markers_drop($reply);
    coreui_work_record($pdo,'tool','info','Werkzeugmarker ohne Werkzeug in diesem Zug entfernt',
      ['reason'=>'native_tool_not_offered','response_bytes'=>strlen($reply)]);
    if ($kept !== '') $reply = $kept;
  }
  if ($reply !== '' && !$nativeToolHandled
      && coreui_native_tool_attempt($reply)
      && coreui_native_tool_parse($reply) === null) {
    // Diagnostic metadata only, never log the private model text.
    if (coreui_native_plan_continue_marker_attempt($reply)) {
      coreui_work_record($pdo,'tool','error',
        'Plan-Fortsetzungsmarker nicht lesbar',
        ['reason'=>'invalid_plan_continue_marker','response_bytes'=>strlen($reply)]);
    }
    $shape = coreui_native_tool_reply_shape($reply);
    coreui_work_record($pdo,'tool','error','Werkzeugantwort nicht lesbar',
      ['reason'=>$shape,'response_bytes'=>strlen($reply),'model'=>$toolModel]);
    // Mara corrects herself ONCE: same model, same queue, a precise reason.
    // Only a then readable single tool (or a plain answer) is used.
    $corrected = null;
    $repairTried = false;
    if ($nativeEligible && $streamComplete && isset($u, $sys, $model)
        && !ember_agent_cancel_requested()) {
      $repairTried = true;
      coreui_work_record($pdo,'model','running','Werkzeugantwort wird einmal korrigiert',
        ['reason'=>$shape,'model'=>$model]);
      $window = ember_context_budget_window($model);
      $fix = console_stream_ollama($model,$sys,
        $u . coreui_native_tool_repair_prompt($shape,$reply,$window !== null && $window <= 8192),
        false,null,false,false);
      $fixText = ember_sanitize_public_reply((string)($fix['content'] ?? ''),
        (string)($fix['thinking'] ?? ''));
      $fixComplete = !empty($fix['ok']) && !empty($fix['done']) && empty($fix['truncated']);
      // 0.8.30: the same single tool block chosen twice runs without the text around it.
      $fixTool = !$fixComplete ? null : (coreui_native_tool_parse($fixText) !== null ? $fixText
        : coreui_native_confirmed_block($fixText, $reply));
      if ($fixTool !== null) {
        if ($fixTool !== $fixText) coreui_work_record($pdo,'tool','info','Werkzeugblock nach Korrektur bestaetigt',
          ['reason'=>'tool_block_confirmed','response_bytes'=>strlen($fixText)]);
        $corrected = $applyNativeTool($fixTool, false);
        if (is_string($corrected)) $nativeToolHandled = true;
      } elseif ($fixComplete && trim($fixText) !== '' && !coreui_native_tool_attempt($fixText)) {
        // She decided to answer normally instead of using a tool.
        $corrected = trim($fixText);
      }
      coreui_work_record($pdo,'tool',is_string($corrected) ? 'success' : 'error',
        is_string($corrected) ? 'Werkzeugantwort korrigiert' : 'Korrektur nicht lesbar',
        ['reason'=>is_string($corrected) ? 'tool_reply_corrected'
          : ($fixComplete ? coreui_native_tool_reply_shape($fixText) : 'correction_incomplete'),
         'response_bytes'=>strlen($fixText)]);
    }
    $reply = is_string($corrected) ? $corrected
      : 'Ich konnte meine Werkzeugantwort ' . ($repairTried ? 'auch nach einem Korrekturversuch ' : '')
        . 'nicht sicher auswerten (Grund: ' . $shape . '). Bereits gespeicherte Planversionen bleiben '
        . 'erhalten, und ich habe keinen Projektbau gestartet. Die Details stehen im Arbeitsweg.';
  }

  if (!$nativeToolHandled && !empty($acc['truncated']) && $reply !== '') {
    coreui_work_record($pdo,'run','info','Antwort blieb nach Fortsetzung unvollstaendig',
      ['reason'=>$streamPlan === 'keep_partial' ? 'stream_' . (string)($acc['failure'] ?? 'incomplete')
        : (!empty($acc['context_tokens']) ? 'context_window_full' : 'continuation_limit'),
       'context_tokens'=>(int)($acc['context_tokens'] ?? 0),
       'source_chars'=>strlen($reply),
       'done_reason'=>(string)($acc['done_reason'] ?? ''),
       'eval_count'=>(int)($acc['eval_count'] ?? 0),
       'prompt_eval_count'=>(int)($acc['prompt_eval_count'] ?? 0),
       'continuation_segments'=>(int)($acc['continuation_segments'] ?? 0),
       'thinking_chars'=>strlen($thinkingAll)]);
    $reply = rtrim($reply) . "\n\n> **Unvollstaendige Core-Ausgabe:** "
      . "Core konnte den Text nicht vollstaendig zu Ende generieren. "
      . "Der sichtbare Antworttext bleibt erhalten, ist aber noch nicht abgeschlossen.";
  }

  // Auch ein synchroner Werkzeug-Fallback passiert vor DB und Client dieselbe Schranke.
  if ($reply !== '') {
    $reply = ember_sanitize_public_reply($reply, $thinkingAll);
  }

  // Safety-Strip etwaiger Marker (wie im normalen Pfad); Erwaehnungen in Code bleiben.
  if ($reply !== '') $reply = trim(ember_strip_stray_tool_markers($reply));
  if ($reply === '' && (coreui_console_artifact_pending((int)$uid, $sessionId, $afterId)
      || coreui_console_artifact_resumed((int)$uid, $sessionId, $afterId))) {
    $reply = 'Die erzeugten Dateien stehen unten zum Herunterladen bereit.';
  }
  // 0.9.69: a reply in which the person's TCI says something is still missing ([OFFEN: ...]) is recorded as a partial
  // result of this request and loses its marker (api/personal_tci_rights.php); every other reply stays as it is.
  if ($reply !== '' && function_exists('coreui_tci_settle_reply')) $reply = coreui_tci_settle_reply($pdo, $reply);
  $replyFinal = $reply;
  $thinkingPublic = ($thinkingEnabled && $replyFinal !== '')
    ? ember_public_thinking_status('complete')
    : '';

  if (ember_agent_cancel_requested(true)) throw new RuntimeException('agent_cancelled');
  // A stored interruption notice is a real answer to show, not proof
  // that the model finished the requested multi-step work.
  $taskInterrupted = ($GLOBALS['COREUI_AGENT_TASK_OUTCOME'] ?? '') === 'interrupted';
  // #374 (0.9.25): why it was interrupted, when a failed Core call ended it (the run's error code).
  $taskReason = $taskInterrupted ? (string)($GLOBALS['COREUI_AGENT_TASK_REASON'] ?? '') : '';
  // #374 (0.9.23): the answer and its run binding, with the receipt of how this run ends, are one transaction.
  // A worker that dies right after saving leaves a run that is settled from that receipt.
  $answerReceipt = false;
  if ($replyFinal !== '') {
    $emberMsgId = ember_insert(
      $pdo,
      $replyFinal,
      $channel,
      $thinkingPublic !== '' ? $thinkingPublic : null,
      (int)$uid,
      $sessionId,
      $afterId,
      $agentRunId !== '' ? static function (PDO $db, int $messageId) use ($uid, $sessionId, $agentRunId, $taskInterrupted, $taskReason, &$answerReceipt): void {
        $answerReceipt = coreui_agent_run_answer_receipt($db, (int)$uid, $sessionId, $agentRunId, $messageId,
          $taskInterrupted, $taskReason);
      } : null
    );
    // 0.8.34 (B5): the user's turn was hidden meanwhile (an earlier message was edited). Its
    // reply is not saved as an orphan; the run ends as cancelled.
    if ($emberMsgId <= 0 && ($GLOBALS['COREUI_INSERT_REFUSED'] ?? '') === 'turn_deleted') {
      throw new RuntimeException('turn_deleted');
    }
    // Safety: lastInsertId() kann (selten) 0 liefern -> 'done' schickte id=0, die Client-Dedup
    // (streamedIds/since_id) liefe leer und der Hintergrund-Poll wuerde die Zeile doppelt rendern.
    // Daher die ID notfalls direkt nachschlagen.
    if ($emberMsgId <= 0) {
      try {
        $sid = $pdo->prepare(
          "SELECT id FROM stu_chat_messages
           WHERE channel='console' AND user_id=? AND character_id=?
             AND session_id=? AND reply_to_id=? AND deleted_at IS NULL
           ORDER BY id DESC LIMIT 1"
        );
        $sid->execute([(int)$uid, ember_character_id(), $sessionId, $afterId]);
        $emberMsgId = (int)($sid->fetchColumn() ?: 0);
      } catch (Throwable $eId) {}
    }
    // 0.6.19: read before ember_after_insert_tasks clears it; reflected after the transcript.
    $voiceTurn = !empty($GLOBALS['COREUI_VOICE_TURN']) && $generationRequest === null && !ember_last_call_is_guardrail();
    // 0.8.34 (B4): memory, reflection and relationship run AFTER the answer is out (see below);
    // their Core calls (up to minutes in the model queue) held back the saved answer before.
    $afterInsertDue = $generationRequest === null && !ember_last_call_is_guardrail() && !$skipAfterInsert;
    // 0.8.51: a turn that worked with tools is work, nothing Mara keeps about the person
    // (ember_after_insert_tasks; the voice reflection after the transcript below as well).
    if (!empty($fileTaskHandled) || !empty($nativeToolHandled) || !empty($preselectedBuildHandled)
        || !empty($projectContinuation)) {
      $GLOBALS['COREUI_TOOL_WORK_TURN'] = true;
    }
    $toolWorkTurn = ember_turn_is_tool_work();
  }

  if ($emberMsgId > 0) {
    try {
      coreui_work_bind_response($pdo, (int)$uid, $sessionId, $afterId, $workRunKey, $emberMsgId);
      $GLOBALS['COREUI_WORK_CONTEXT']['response_message_id'] = $emberMsgId;
    } catch (Throwable $eWork) {
      error_log('[CoreUI] Work response association unavailable: ' . get_class($eWork));
    }
  }

  if ($generationRequest !== null) {
    if ($emberMsgId > 0) {
      coreui_console_generation_finish($pdo, (int)$uid, $generationRequestId, $emberMsgId);
    } elseif ($browseJobId <= 0) {
      coreui_console_generation_finish($pdo, (int)$uid, $generationRequestId, 0, 'empty_response');
    }
  }

  if ($emberMsgId > 0) {
    if (!$answerReceipt && !coreui_agent_run_bind_response($pdo, (int)$uid, $sessionId, $agentRunId, $emberMsgId)) {
      throw new RuntimeException('agent_response_binding_failed');
    }
    if (!coreui_agent_run_finish_answer($pdo, (int)$uid, $sessionId, $agentRunId, $emberMsgId, $taskInterrupted, $taskReason)) {
      throw new RuntimeException('agent_run_finish_conflict');
    }
  } elseif ($browseJobId > 0) {
    if (!coreui_agent_run_attach_browse($pdo,(int)$uid,$sessionId,$agentRunId,$browseJobId)) {
      throw new RuntimeException('agent_browse_binding_failed');
    }
    coreui_agent_run_transition($pdo, (int)$uid, $sessionId, $agentRunId,
      'running', 'waiting_tool');
  } else {
    // A missing assistant message can mean an empty successful Ollama
    // response, thinking-only output, a provider failure, or a failed tool
    // follow-up. Do not claim a context-window overflow from this condition.
    // Preserve bounded, server-observed diagnostics for the work timeline.
    $lastCall = function_exists('ember_last_call_meta') ? ember_last_call_meta() : [];
    if (!is_array($lastCall)) $lastCall = [];
    // 0.8.83: after tool steps the tokens and the end reason come from the last Core call, so its own
    // text lengths belong next to them. Before, the first reply's length stood there (95 characters of a
    // [WEB:] marker) and read as if the empty answer had had text. The first reply keeps its own line.
    $afterTools = function_exists('ember_turn_is_tool_work') && ember_turn_is_tool_work()
      && array_key_exists('content_chars', $lastCall);
    $statusMeta = [
      'reason'=>'empty_response',
      'done_reason'=>(string)($lastCall['done_reason'] ?? ($acc['done_reason'] ?? '')),
      'prompt_eval_count'=>(int)($lastCall['prompt_eval_count'] ?? ($acc['prompt_eval_count'] ?? 0)),
      'eval_count'=>(int)($lastCall['eval_count'] ?? ($acc['eval_count'] ?? 0)),
      'thinking_chars'=>$afterTools ? (int)($lastCall['thinking_chars'] ?? 0) : strlen($thinkingAll),
      'content_chars'=>$afterTools ? (int)$lastCall['content_chars'] : strlen($contentAll),
      'http_code'=>(int)($lastCall['code'] ?? ($acc['http_code'] ?? 0)),
      'error_type'=>(string)($lastCall['error_type'] ?? ($acc['error_type'] ?? '')),
      'ollama_version'=>(string)($lastCall['ollama_version'] ?? ($acc['ollama_version'] ?? '')),
    ] + ($afterTools ? ['first_reply_chars'=>strlen($contentAll)] : []);
    coreui_work_record($pdo, 'model', 'error', 'Keine auswertbare Core-Antwort',
      $statusMeta);
    // #374 (0.9.25): the run names the class of the Core call that left it without an answer.
    coreui_agent_run_transition($pdo, (int)$uid, $sessionId, $agentRunId,
      'running', 'failed', ember_last_call_empty_code($acc));
  }

  // Persist the measured server-side duration at millisecond resolution.
  // The previous transient browser stopwatch disappeared on history redraw.
  $elapsedMs = max(0, (int)round((microtime(true) - $start) * 1000));
  $elapsed = (int)round($elapsedMs / 1000);
  if ($browseJobId > 0) coreui_work_record($pdo, 'tool', 'running', 'Browserauftrag eingereiht',
    ['job_id'=>$browseJobId]);
  if ($emberMsgId > 0) coreui_work_record($pdo, 'run',
    $taskInterrupted ? 'info' : 'success',
    $taskInterrupted ? 'Unterbrechung gespeichert, Auftrag bleibt offen' : 'Antwort gespeichert',
    ['elapsed_ms'=>$elapsedMs] + ($taskInterrupted ? ['reason'=>'task_incomplete'] : []));
  elseif ($browseJobId <= 0) coreui_work_record($pdo, 'run', 'error', 'Kein Antwortdatensatz gespeichert',
    ['reason'=>'empty_response']);
  $workEvents = [];
  if ($emberMsgId > 0) {
    try {
      $workEvents = coreui_work_list($pdo, (int)$uid, $sessionId, $afterId, $emberMsgId);
    } catch (Throwable $eWork) {
      error_log('[CoreUI] Work events not ready: ' . get_class($eWork));
    }
  }
  $taskSnapshot = null;
  if ($agentRunId !== '' && coreui_task_journal_schema_ready($pdo)) {
    try {
      $task = coreui_task_journal_get($pdo,(int)$uid,$sessionId,$agentRunId);
      if (is_array($task)) $taskSnapshot = [
        'status'=>(string)$task['status'],
        'phase'=>(string)$task['phase'],
        'checkpoint_version'=>(int)$task['checkpoint_version'],
        'last_step'=>(int)$task['last_step'],
        'last_verified_step'=>(int)$task['last_verified_step'],
      ];
    } catch (Throwable $e) { /* history remains authoritative */ }
  }
  sse_send('done', [
    'agent_task'   => $taskSnapshot,
    'work_events'   => $workEvents,
    'agent_run_id'  => $agentRunId,
    'text'          => $replyFinal,
    'thinking'      => $thinkingPublic,
    'elapsed'       => $elapsed,
    'elapsed_ms'    => $elapsedMs,
    'id'            => $emberMsgId,
    'artifacts'     => coreui_console_artifact_for_message($pdo, (int)$uid, $emberMsgId),
    // 0.6.39 (P20.5): Mara's images of this answer show at once, not only after a reload.
    'attachments'   => coreui_image_message_attachments($pdo, (int)$uid, $emberMsgId),
    'browse_job_id' => $browseJobId,
    'browse_show_live' => $browseJobId > 0 && coreui_composer_live_browser_selected($userMsgRaw),
    'session_id'    => $sessionId,
    'reply_to_id'   => $afterId,
    'generation_request' => $generationRequestId !== '' ? $generationRequestId : null,
    'generation_mode' => $generationMode !== '' ? $generationMode : ($asyncContinuedFrom > 0 && $emberMsgId > 0 ? 'continue' : null),
    'source_response_id' => $sourceResponseId > 0 ? $sourceResponseId : ($asyncContinuedFrom > 0 && $emberMsgId > 0 ? $asyncContinuedFrom : null),
  ]);
  // 0.8.34 (B4): the answer is out; now what Mara keeps from this exchange (memory, reflection,
  // relationship). Nothing of it belongs to the answer's work view any more.
  if ($emberMsgId > 0 && !empty($afterInsertDue)) {
    unset($GLOBALS['COREUI_WORK_CONTEXT'], $GLOBALS['COREUI_WORK_PUBLISH'], $GLOBALS['COREUI_SOURCE_PREVIEW_PUBLISH']);
    ignore_user_abort(true);
    try {
      ember_after_insert_tasks($pdo, $char, $message, $replyFinal);
    } catch (Throwable $eAfter) {
      if (function_exists('stu__log_error')) {
        stu__log_error(['type'=>'console_after_insert_failed', 'uid'=>(int)$uid, 'error'=>get_class($eAfter)]);
      }
    }
  }
  // 0.6.17 (P20.1): after the answer is out, the transcript of the voice
  // messages and audio files of this turn, for the history and the small line
  // under the recording. Mara has already heard the audio herself.
  if ($emberMsgId > 0 && $attachmentIds !== [] && !ember_agent_cancel_requested()
      && function_exists('ember_attach_audio_of') && ember_attach_audio_of($pdo, (int)$uid, $attachmentIds) !== []
      && ember_attach_audio_allowed($pdo, (int)$uid)) {
    unset($GLOBALS['COREUI_WORK_CONTEXT'], $GLOBALS['COREUI_WORK_PUBLISH'], $GLOBALS['COREUI_SOURCE_PREVIEW_PUBLISH']);
    ignore_user_abort(true);
    @set_time_limit(900);
    try {
      ember_attach_audio_transcribe_after($pdo, (int)$uid, $attachmentIds);
      // 0.6.19: Mara decides herself what of the spoken words goes into her long-term
      // memory, with the same reflection as for text (and the relationship value).
      if (!empty($voiceTurn) && empty($toolWorkTurn) && empty($GLOBALS['COREUI_PROJECT_ISOLATED']) && is_string($replyFinal ?? null)) {
        ember_attach_voice_reflect($pdo, $char, (int)$uid, $attachmentIds, ember_attach_strip_marker($message), $replyFinal);
      }
    } catch (Throwable $eTranscript) {
      if (function_exists('stu__log_error')) {
        stu__log_error(['type'=>'console_audio_transcript_failed', 'uid'=>(int)$uid, 'message'=>$eTranscript->getMessage()]);
      }
    }
  }
  // 0.5.77: messages that fell out of Mara's window are folded into the
  // summary and the archive, after the answer is out and still inside the
  // turn's queue slot, so the next message already knows the older part.
  // A browse job waits for the queue: it goes first, the next turn compacts.
  if ($emberMsgId > 0 && $browseJobId <= 0 && !ember_agent_cancel_requested()) {
    // The answer's work view is complete; the summary call records nothing there.
    unset($GLOBALS['COREUI_WORK_CONTEXT'], $GLOBALS['COREUI_WORK_PUBLISH'], $GLOBALS['COREUI_SOURCE_PREVIEW_PUBLISH']);
    ignore_user_abort(true);
    @set_time_limit(300);
    try {
      coreui_compact_with_core($pdo, (int)$uid, $sessionId, false);
    } catch (Throwable $eCompact) {
      if (function_exists('stu__log_error')) {
        stu__log_error(['type'=>'console_compaction_failed', 'uid'=>(int)$uid, 'message'=>$eCompact->getMessage()]);
      }
    }
  }
} catch (Throwable $e) {
  $cancelled = $e->getMessage() === 'agent_cancelled';
  $turnGone = $e->getMessage() === 'turn_deleted';
  // A cancelled batch can already have finished images. Attach them before ending the run,
  // using the same account/session/turn transaction as an ordinary answer.
  if ($cancelled && empty($emberMsgId) && !empty($GLOBALS['COREUI_PENDING_IMAGES'])) {
    try {
      $partialText = 'Die Bildgenerierung wurde abgebrochen. ' . count($GLOBALS['COREUI_PENDING_IMAGES'])
        . ' fertige Bilder bleiben hier erhalten.';
      $emberMsgId = ember_insert($pdo, $partialText, $channel, null, (int)$uid, $sessionId, $afterId);
      if ($emberMsgId > 0) {
        coreui_work_bind_response($pdo, (int)$uid, $sessionId, $afterId, $workRunKey, $emberMsgId);
        coreui_agent_run_bind_response($pdo, (int)$uid, $sessionId, $agentRunId, $emberMsgId);
      }
    } catch (Throwable $partialError) {
      error_log('[CoreAI] Cancelled image batch could not be attached: ' . get_class($partialError));
    }
  }

  if ($agentRunId !== '') {
    try {
      coreui_agent_run_transition($pdo, (int)$uid, $sessionId, $agentRunId,
        'running', ($cancelled || $turnGone) ? 'cancelled' : 'interrupted',
        $turnGone ? 'turn_deleted' : ($cancelled ? null : 'request_interrupted'));
    } catch (Throwable $ignored) {}
  }
  if ($generationRequest !== null) {
    try {
      // Only while the request is still open: an error never replaces a saved answer.
      coreui_console_generation_finish(
        $pdo,
        (int)$uid,
        $generationRequestId,
        0,
        $turnGone ? 'turn_deleted' : ($cancelled ? 'agent_cancelled' : 'generation_failed')
      );
    } catch (Throwable $ignored) {}
  }
  if (function_exists('stu__log_error')) {
    stu__log_error([
      'type'    => 'console_stream_exception',
      'message' => $e->getMessage(),
      'line'    => $e->getLine(),
    ]);
  }
  if ($cancelled) {
    coreui_work_record($pdo, 'run', 'info', 'Auftrag auf Wunsch abgebrochen',
      ['reason'=>'user_cancelled']);
    sse_send('cancelled', ['agent_run_id'=>$agentRunId,'status'=>'cancelled']);
  } elseif ($turnGone) {
    coreui_work_record($pdo, 'run', 'info', 'Antwort verworfen, die Nachricht wurde geaendert',
      ['reason'=>'turn_deleted']);
    sse_send('error', ['error'=>'turn_deleted']);
  } else {
    coreui_work_record($pdo, 'error', 'error', 'Verarbeitung abgebrochen',
      ['reason'=>'server_exception']);
    $publicError = $e->getMessage() === 'model_queue_timeout'
      ? 'model_queue_timeout' : 'exception';
    sse_send('error', ['error' => $publicError]);
  }
} finally {
  unset($GLOBALS['COREUI_WORK_CONTEXT'], $GLOBALS['COREUI_WORK_PDO'], $GLOBALS['COREUI_WORK_PUBLISH'], $GLOBALS['COREUI_SOURCE_PREVIEW_PUBLISH']);
  // 0.8.34 (P7): this run no longer needs its Core kept loaded.
  ember_core_in_use_release();
  ember_generation_lock_release($turnLock ?? null);
  // Console-AFK sofort zuruecknehmen -> Ember erscheint im Global wieder online.
  // (Bei [BROWSE:] haelt der Worker ueber sein eigenes Browse-Flag unabhaengig weiter AFK.)
  // Ein lokaler Rechenschritt setzt den Status nicht und darf daher auch keinen
  // AFK-Marker eines parallel laufenden Modell- oder Werkzeugturns loeschen.
}
exit;


// ─────────────────────────────────────────────────────────────────────────────
// Streaming-Ollama-Call: NDJSON -> SSE. Optionen spiegeln ember_call_ollama()
// (Gemma4-Defaults), damit Embers Stimme im Stream identisch zum Sync-Pfad ist.
// Der kontobezogene Thinking-Schalter wird als echter Ollama-Parameter gesendet.
// ─────────────────────────────────────────────────────────────────────────────
function console_stream_ollama(string $model, string $systemPrompt, string $userPrompt,
                               bool $augmentSkills = true, ?int $timeoutOverride = null,
                               ?bool $thinkOverride = null, bool $withSkills = true): array {
  // A short internal classification needs no SKILL documents at all.
  if ($withSkills) $userPrompt = coreui_skills_augment($userPrompt, $augmentSkills);
  $url       = ember_url();
  $keepAlive = ember_keep_alive();

  // Same date line as ember_call_ollama() for every call of the turn.
  $userPrompt = ember_with_today($userPrompt);
  // Keep SSE and synchronous generation on the same validated option policy.
  $options = ember_ollama_known_good_options($model);
  $callContext = coreui_context_call_meta(ember_context_capabilities($model, $options));

  $messages = [];
  if (trim($systemPrompt) !== '') $messages[] = ['role' => 'system', 'content' => $systemPrompt];
  $messages[] = ['role' => 'user', 'content' => $userPrompt];

  $payload = [
    'model'    => $model,
    'stream'   => true,
    'think'    => coreui_general_think_value($model, $thinkOverride ?? ember_thinking_enabled()),
    'messages' => $messages,
  ];
  // Do not send an empty options object for native Gemma defaults.
  if ($options !== []) $payload['options'] = $options;
  if ($keepAlive !== null) $payload['keep_alive'] = $keepAlive;

  $flags = JSON_UNESCAPED_UNICODE;
  if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
  $workDb = $GLOBALS['COREUI_WORK_PDO'] ?? null;
  // #374 (0.9.25): a turn fixed to an external Core whose key is gone sends nothing, and nothing to local Ollama.
  $providerBlocked = function_exists('coreui_provider_turn_blocked') ? coreui_provider_turn_blocked() : '';
  if ($providerBlocked !== '') {
    if ($workDb instanceof PDO) {
      coreui_work_record($workDb, 'model', 'error', 'Modellstream fehlgeschlagen',
        coreui_core_call_failure_meta($providerBlocked, ['provider'=>'external'] + $callContext)
          + ['model'=>(string)($callContext['call_model'] ?? $model)]);
    }
    return ['thinking'=>'', 'content'=>'', 'ok'=>false, 'done'=>false, 'truncated'=>false, 'done_reason'=>'',
      'eval_count'=>0, 'prompt_eval_count'=>0, 'context_tokens'=>0, 'failure'=>'provider', 'error_type'=>'',
      'ollama_version'=>'', 'http_code'=>0, 'curl_errno'=>0, 'external'=>true, 'call_error'=>$providerBlocked,
      'retry_after_s'=>0, 'provider_context_tokens'=>0] + $callContext;
  }
  // 0.8.11: an external OpenAI-compatible API instead of Ollama when this account chose it; its
  // event stream is turned into Ollama lines, so everything below stays (api/model_provider.php).
  $wire = coreui_provider_wire(coreui_provider_active(), $url, $payload, $model);
  $body = json_encode($wire['body'], $flags);
  $feed = $wire['feed'];

  $thinkingAcc = '';
  $contentAcc  = '';
  $buf         = '';
  $doneSeen    = false;
  $done        = false;
  $doneReason  = '';
  $evalCount   = 0;
  $promptEvalCount = 0;
  $apiError    = '';
  $localErrorBody = '';
  $timing      = [];
  $lastHeartbeat = microtime(true);
  // 0.8.34: the stream ends when the Core stops sending, not after a fixed total time. A long
  // answer that is still arriving (thinking on a CPU) was cut at 600 s and then started again.
  $limits = ember_stream_limits(max(30, min(900, ember_timeout_for_model($model))), $timeoutOverride);
  $transfer = (object)['started'=>microtime(true), 'last_byte'=>null, 'abort'=>''];

  $consumeLine = static function (string $line) use (
    &$thinkingAcc,
    &$contentAcc,
    &$doneSeen,
    &$done,
    &$doneReason,
    &$evalCount,
    &$promptEvalCount,
    &$apiError,
    &$timing
  ): void {
    $line = trim($line);
    if ($line === '') return;
    $j = json_decode($line, true);
    if (!is_array($j)) return;
    if (isset($j['error']) && is_string($j['error'])) $apiError = trim($j['error']);
    if (array_key_exists('done', $j)) {
      $doneSeen = true;
      $done = (bool)$j['done'];
    }
    if (isset($j['done_reason'])) $doneReason = trim((string)$j['done_reason']);
    if (isset($j['eval_count'])) $evalCount = max(0, (int)$j['eval_count']);
    if (isset($j['prompt_eval_count'])) $promptEvalCount = max(0, (int)$j['prompt_eval_count']);
    if (isset($j['prompt_eval_duration']) || isset($j['eval_duration']) || isset($j['load_duration'])) {
      $timing = ember_ollama_timing_ms($j);
    }
    $msg = $j['message'] ?? null;
    if (!is_array($msg)) return;
    if (isset($msg['thinking']) && is_string($msg['thinking'])) $thinkingAcc .= $msg['thinking'];
    if (isset($msg['content']) && is_string($msg['content'])) $contentAcc .= $msg['content'];
  };

  if ($workDb instanceof PDO) {
    coreui_work_record($workDb, 'model', 'info', 'Modellstream vorbereitet', ['model'=>$wire['model']]);
  }
  // #374 (0.9.25): the provider's Retry-After wait is the only header kept.
  $headerState = (object)[];
  $ch = curl_init($wire['url']);
  curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_HTTPHEADER     => $wire['headers'],
    CURLOPT_POSTFIELDS     => $body,
    CURLOPT_CONNECTTIMEOUT => $wire['external'] ? 10 : 3,
    // For a chat answer the total limit is only a last safety net; the Core's timeout (up to
    // 900 s) now limits the first byte, and pauses are watched below.
    CURLOPT_TIMEOUT        => $timeoutOverride === null
      ? $limits['total']
      : max(30, min(240, $timeoutOverride)),
    // Backstop of the same rule inside libcurl: no byte at all for the first-byte window.
    CURLOPT_LOW_SPEED_LIMIT => 1,
    CURLOPT_LOW_SPEED_TIME  => $limits['first_byte'],
    CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
    CURLOPT_NOSIGNAL       => true,
    CURLOPT_NOPROGRESS     => false,
    CURLOPT_XFERINFOFUNCTION => static function (
      $resource,
      $downloadTotal,
      $downloadNow,
      $uploadTotal,
      $uploadNow
    ) use (&$lastHeartbeat, $transfer, $limits): int {
      if (ember_agent_cancel_requested()) { $transfer->abort = 'cancelled'; return 1; }
      $now = microtime(true);
      $stall = ember_stream_stall_reason($now, $transfer->started, $transfer->last_byte, $limits);
      if ($stall !== null) { $transfer->abort = $stall; return 1; }
      if (($now - $lastHeartbeat) >= 10.0) {
        $lastHeartbeat = $now;
        sse_send('heartbeat', ['ok' => true]);
      }
      return 0;
    },
    CURLOPT_HEADERFUNCTION => coreui_core_call_header_reader($headerState),
    // Ollama streamt NDJSON: eine JSON-Zeile pro Token-Schritt.
    CURLOPT_WRITEFUNCTION  => static function ($ch, $chunk) use (&$buf, $consumeLine, $feed, &$lastHeartbeat, $transfer, &$localErrorBody, $wire) {
      if ($chunk !== '') $transfer->last_byte = microtime(true);
      if (!$wire['external'] && (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE) >= 400
          && strlen($localErrorBody) < 16384) {
        $localErrorBody .= substr($chunk, 0, 16384 - strlen($localErrorBody));
      }
      $buf .= $chunk;
      while (($nl = strpos($buf, "\n")) !== false) {
        $line = substr($buf, 0, $nl);
        $buf  = substr($buf, $nl + 1);
        foreach ($feed($line) as $translated) $consumeLine($translated);
        $now = microtime(true);
        if (($now - $lastHeartbeat) >= 10.0) {
          $lastHeartbeat = $now;
          sse_send('heartbeat', ['ok' => true]);
        }
      }
      return strlen($chunk);
    },
  ]);
  // Review 0.8.34: the streamed answer of a chat turn keeps its place while another run holds the Core.
  $modelSlot = ember_global_lock_acquire(null, true);
  if ($modelSlot === false) {
    curl_close($ch);
    if ($workDb instanceof PDO) {
      coreui_work_record($workDb, 'model', 'error', 'Modellwarteschlange nicht verfuegbar',
        ['reason'=>'model_queue_timeout']);
    }
    return ['thinking'=>'','content'=>'','ok'=>false,'done'=>false,
      'truncated'=>false,'error'=>'model_queue_timeout'];
  }
  // 0.8.16: only this local Core stays in the RAM (inside the model queue).
  if (!$wire['external']) {
    ember_core_in_use_mark($model);
    ember_ollama_single_resident($model);
  }
  $modelStartedAt = microtime(true);
  try {
    if ($workDb instanceof PDO) {
      coreui_work_record($workDb, 'model', 'running', 'Modellstream gestartet', ['model'=>$wire['model']]);
    }
    // The first-byte window starts with the request, not with the wait in the model queue.
    $transfer->started = microtime(true);
    $curlOk = curl_exec($ch);
    if (trim($buf) !== '') foreach ($feed($buf) as $translated) $consumeLine($translated);
    foreach ($wire['finish']() as $translated) $consumeLine($translated);
    $curlErrno = curl_errno($ch);
    $curlError = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  } finally {
    curl_close($ch);
    ember_generation_lock_release($modelSlot);
  }
  // Model time covers the actual provider request, not the preceding queue.
  $modelDurationMs = max(0, (int)round((microtime(true) - $modelStartedAt) * 1000));

  // The external API has no local window or output cap of the chosen Core.
  $numPredict = $wire['external'] ? 0 : (int)($options['num_predict'] ?? 0);
  $reasonLower = strtolower($doneReason);
  $truncated = in_array($reasonLower, ['length', 'max_tokens', 'token_limit'], true)
    || ($numPredict > 0 && $evalCount >= $numPredict)
    || ($doneSeen && !$done);
  $ok = $curlOk !== false
    && $curlErrno === 0
    && $httpCode >= 200
    && $httpCode < 300
    && $apiError === ''
    && $doneSeen
    && $done;
  // 0.8.34: why a stream failed decides what happens next (console_stream.php main flow): a
  // provider refusal is not sent again, a stopped Core is not asked the same again for minutes.
  $stallReason = in_array($transfer->abort, ['first_byte_timeout', 'stall_timeout'], true) ? $transfer->abort : '';
  $failure = ember_stream_failure($ok, $httpCode, $curlErrno, $apiError, $stallReason, $transfer->abort === 'cancelled');
  $errorType = !$wire['external'] && !$ok
    ? ($apiError !== '' ? coreui_ollama_error_code($apiError)
      : coreui_ollama_error_body_code($localErrorBody)) : '';
  // #374 (0.9.25): a request too large for the provider's context window, with the limit it names (a number).
  $providerContextTokens = 0;
  if (!$ok && $httpCode >= 400 && in_array($errorType, ['', 'ollama_error'], true)) {
    $localMessage = '';
    if ($apiError === '' && $localErrorBody !== '') {
      $localJson = json_decode(substr($localErrorBody, 0, 16384), true);
      $localMessage = is_array($localJson) && is_string($localJson['error'] ?? null) ? $localJson['error'] : '';
    }
    $errorMessage = $apiError !== '' ? $apiError : $localMessage;
    if (coreui_core_call_context_exceeded($errorMessage)) {
      $errorType = 'provider_context_exceeded';
      $providerContextTokens = coreui_core_call_context_limit($errorMessage);
    }
  }
  $retryAfter = (int)($headerState->retry_after_s ?? 0);
  $diagnosticVersion = !$wire['external'] && !$ok && $httpCode >= 400 ? coreui_ollama_error_version() : '';
  // Prompt plus answer filling the local window is a different cause than
  // an explicit output cap; show and remember it instead of guessing.
  $contextTokens = $truncated && !$wire['external']
    ? (int)(ember_ollama_context_observe($model, $doneReason, $promptEvalCount, $evalCount, $numPredict) ?? 0)
    : 0;

  if (!$ok || $truncated) {
    ember_debug_log('console_stream_incomplete', [
      'http_code' => $httpCode,
      'curl_errno' => $curlErrno,
      'curl_error' => $curlError,
      'api_error' => $apiError,
      'done_seen' => $doneSeen ? 1 : 0,
      'done' => $done ? 1 : 0,
      'done_reason' => $doneReason,
      'eval_count' => $evalCount,
      'prompt_eval_count' => $promptEvalCount,
      'thinking_chars' => strlen($thinkingAcc),
      'content_chars' => strlen($contentAcc),
      'num_predict' => $numPredict,
      'failure' => $failure,
      'stall' => $stallReason,
      'external' => $wire['external'] ? 1 : 0,
    ]);
  }

  // 0.6.84: Settings > Profil counts the tokens of the account's calls (numbers only).
  if (function_exists('coreui_usage_record_call')) {
    coreui_usage_record_call($wire['model'], $promptEvalCount, $evalCount, $wire['external'] ? false : ($payload['think'] ?? false));
  }
  if ($workDb instanceof PDO) {
    // #374 (0.9.25): the provider's own Retry-After wait and the context limit it named, when it sent them.
    $providerLimit = array_filter(['retry_after_s'=>$retryAfter, 'provider_context_tokens'=>$providerContextTokens],
      static fn(int $value): bool => $value > 0);
    // A completed HTTP exchange can still stop at an output-token limit.
    // Never show a green success tick when Ollama reports truncated content.
    coreui_work_record($workDb, 'model',
      $truncated ? 'info' : ($ok ? 'success' : 'error'),
      $truncated ? 'Modellstream abgeschnitten'
        : ($ok ? 'Modellstream empfangen' : 'Modellstream fehlgeschlagen'),
      ['model'=>$wire['model'],'http_code'=>$httpCode,'duration_ms'=>$modelDurationMs,
        'reason'=>$failure !== '' ? ember_stream_failure_reason($failure, $httpCode, $stallReason, $errorType)
          : ($truncated ? ($contextTokens > 0 ? 'context_window_full' : 'output_truncated') : 'completed'),
        'done_reason'=>$doneReason, 'eval_count'=>$evalCount,
        'prompt_eval_count'=>$promptEvalCount,
        'context_tokens'=>$contextTokens,
        'curl_errno'=>$curlErrno, 'error_type'=>$errorType, 'ollama_version'=>$diagnosticVersion,
        'thinking_chars'=>strlen($thinkingAcc),
        'content_chars'=>strlen($contentAcc)] + $callContext + $timing + $providerLimit);
  }
  return [
    'thinking' => $thinkingAcc,
    'content' => $contentAcc,
    'ok' => $ok,
    'done' => $doneSeen && $done,
    'truncated' => $truncated,
    'done_reason' => $doneReason,
    'eval_count' => $evalCount,
    'prompt_eval_count' => $promptEvalCount,
    'context_tokens' => $contextTokens,
    // 0.8.34: why it failed ('' when ok) and what the provider said, for the main flow.
    'failure' => $failure,
    'error_type' => $errorType,
    'ollama_version' => $diagnosticVersion,
    'http_code' => $httpCode,
    'external' => (bool)$wire['external'],
    // #374 (0.9.25): for the shared class of a failed call (api/core_call_outcome.php).
    'curl_errno' => $curlErrno,
    'call_error' => '',
    'retry_after_s' => $retryAfter,
    'provider_context_tokens' => $providerContextTokens,
  ] + $callContext + $timing;
}

function console_stream_continue_truncated(
  string $model,
  string $systemPrompt,
  string $userPrompt,
  string $partial,
  string $thinking,
  array $firstCall
): array {
  $reply = trim($partial);
  $thinkingAll = trim($thinking);
  $lastCall = $firstCall;
  $segments = 0;
  $stalled = false;
  $maxSegments = coreui_native_plan_marker_attempt($reply) ? 4 : 2;

  while ($reply !== '' && !empty($lastCall['truncated'])
      && $segments < $maxSegments && strlen($reply) < 262000) {
    $continuationPrompt = ember_continuation_prompt($userPrompt, $reply);

    $next = console_stream_ollama($model, $systemPrompt, $continuationPrompt);
    $nextThinking = (string)($next['thinking'] ?? '');
    $nextReply = ember_sanitize_public_reply((string)($next['content'] ?? ''), $nextThinking);
    if (empty($next['ok']) || empty($next['done']) || $nextReply === '') {
      $lastCall = $next;
      break;
    }

    $joined = ember_join_continuation($reply, $nextReply);
    if ($joined === $reply) {
      $stalled = true;
      break;
    }
    $reply = $joined;
    if (trim($nextThinking) !== '') {
      $thinkingAll .= ($thinkingAll !== '' ? "\n" : '') . trim($nextThinking);
    }
    $lastCall = $next;
    $segments++;
  }

  $complete = !$stalled && !empty($lastCall['ok'])
    && !empty($lastCall['done']) && empty($lastCall['truncated']);
  if (!$complete) {
    ember_debug_log('console_stream_continuation_limit', [
      'segments' => $segments,
      'done_reason' => (string)($lastCall['done_reason'] ?? ''),
      'eval_count' => (int)($lastCall['eval_count'] ?? 0),
    ]);
  }

  return [
    'reply' => $reply,
    'thinking' => $thinkingAll,
    // The initial successful response must not disappear after a failed retry.
    'ok' => !empty($firstCall['ok']),
    'done' => !empty($firstCall['done']),
    'truncated' => !$complete,
    'continuation_segments' => $segments,
    'done_reason' => (string)($lastCall['done_reason'] ?? ''),
    'eval_count' => (int)($lastCall['eval_count'] ?? 0),
    'prompt_eval_count' => (int)($lastCall['prompt_eval_count'] ?? 0),
    'context_tokens' => (int)($lastCall['context_tokens'] ?? 0),
  ];
}
