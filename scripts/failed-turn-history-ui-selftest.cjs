'use strict';
// CoreAI 0.8.80: a question whose run failed before an answer was saved showed nothing of that run after a
// reload (operator report 07.12.2026). The production renderer of console-app.js draws the run's work steps
// and the failure text below the question again; checked in a real browser with the real work timeline.
// #374 (0.9.26): also a run the person cancelled, one that was never started and one without any recorded
// step; and a run that ends live without an answer is drawn by the same renderer as after a reload.
// #374 (0.9.27): the images a run made before it ended stay visible below its end, live and after a reload.
// #374 (0.9.28): and the plan versions it saved, as downloads (after a reload; the server sends them with the run).
// #374 (0.9.49): the row of the chat's newest interrupted task offers "Fortsetzen" when the server offers it, or
// says why not; only the tap opens the turn's stream with the resume flag.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const root = path.join(__dirname, '..');
const app = fs.readFileSync(path.join(root, 'js/console-app.js'), 'utf8');
function slice(from, to) {
  const start = app.indexOf(from);
  const end = app.indexOf(to, start);
  assert(start >= 0 && end > start, 'production source not found: ' + from);
  return app.slice(start, end);
}
const renderers = slice('  // 0.8.80: the text of a turn that ended without a saved answer', '\n  function isContinuationRecord(');
const reasons = slice('  // #374 (0.9.26): the reasons a run ends without finishing', '\n  // 0.8.31: did this answer');
const endTurn = slice('  // #374 (0.9.26): a turn that ends live without a saved answer', '\n  function pollCancelledRun(');
// The real attachment renderer draws the kept images, as below an answer.
const attachment = slice('  function buildAttachmentEl(att) {', '\n  function ');
assert(endTurn.includes('function keptImagesFromEvents(events) {') && endTurn.includes('images: keptImagesFromEvents(liveEvents)}'),
  'a live end keeps the images of its steps');
// Every live end of a turn without an answer goes through the helper; turn_deleted keeps its short line.
const cancelPoll = slice('  function pollCancelledRun(', '\n  function requestActiveRunCancel(');
const cancelAsk = slice('  function requestActiveRunCancel(', '\n  function ');
const stream = slice('  function openStreamForReply(', '\n  function resetGenerationUi(');
assert(cancelPoll.includes('endTurnWithoutAnswer(ses, state.pendingBySession[sessionId], data.status, data.error_code,')
  && !cancelPoll.includes("appendMessageEl('system'"), 'a polled end is drawn below the question');
assert(cancelAsk.includes('endTurnWithoutAnswer(ses, state.pendingBySession[sessionId], data.status, data.error_code,')
  && !cancelAsk.includes("'Auftrag abgebrochen.'"), 'a confirmed stop is drawn below the question');
assert(stream.includes("endTurnWithoutAnswer(ses, userMsgId, 'cancelled', null, false);")
  && stream.includes("endTurnWithoutAnswer(ses, userMsgId, 'interrupted', runEndReason(code) ? code : null, false);")
  && !stream.includes("appendMessageEl('system','Auftrag abgebrochen.')")
  && stream.split("appendMessageEl('system', 'Der Auftrag wurde unterbrochen.')").length === 2
  && stream.includes("if (code === 'turn_deleted') {"), 'the stream ends are drawn below the question, a changed question keeps its line');
const record = slice('  function renderMessageRecord(m) {', '\n  // 0.8.80: the text of a turn that ended');
assert(record.includes("appendMessageEl('user'") && record.includes('appendFailedTurnEl(m);'),
  'a question is followed by its failed run');
const finalize = slice('  function finalizeStream(', '\n  function ', );
const live = app.slice(app.indexOf('if (emberId <= 0 && browseJobId <= 0) {'), app.indexOf("failedRow.classList.add('is-failed')"));
assert(live.includes("failedBubble.textContent = failedReplyText(sessionId, savedWork, 'failed');")
  && live.includes('failedQuestion.failed_run = {status:') && finalize.length > 0,
  'the live failure uses the same text and keeps the run on the cached question');
const messages = fs.readFileSync(path.join(root, 'api/console_messages.php'), 'utf8');
assert(messages.includes("$row['failed_run'] = !$isEmber ? ($failedTurnMap[$id] ?? null) : null;")
  && messages.indexOf('coreui_agent_run_reconcile_session') < messages.indexOf('coreui_work_failed_turns('),
  'the history endpoint sends the failed run of a question, after reconciling lost runs');

const failedEvents = [
  {id: 11, kind: 'tool', state: 'success', title: 'Websuche ausgefuehrt', meta: {hits: 30}, time: '2026-12-07T12:27:30+00:00'},
  {id: 12, kind: 'model', state: 'error', title: 'Keine auswertbare Core-Antwort',
    meta: {reason: 'empty_response', done_reason: 'stop', http_code: 200, content_chars: 0, thinking_chars: 812, first_reply_chars: 95,
      prompt_eval_count: 9120, eval_count: 240}, time: '2026-12-07T12:28:01+00:00'},
  {id: 13, kind: 'run', state: 'error', title: 'Kein Antwortdatensatz gespeichert', meta: {reason: 'empty_response'},
    time: '2026-12-07T12:28:01+00:00'},
];

(async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({viewport: {width: 412, height: 900}});
    // 0.9.28: a base address, as app.html has one, for the download routes of the cards.
    await page.setContent('<!doctype html><html><head><base href="https://coreai.test/"></head><body><div id="host"></div></body></html>');
    await page.addScriptTag({content: fs.readFileSync(path.join(root, 'js/coreui-work-events.js'), 'utf8')});
    // 0.9.28: the real download cards, as below an answer.
    await page.addScriptTag({content: fs.readFileSync(path.join(root, 'js/coreui-artifacts.js'), 'utf8')});
    await page.addScriptTag({content: `
      var messagesInner = document.getElementById('host');
      // 0.9.67: the page's flag for the personal TCI's chat (false: Mara's chat).
      var TCI_MODE = false;
      var state = {activeSessionId: 's1', assistantName: 'Mara', pendingBySession: {}};
      var sessions = {s1: {id: 's1', project_id: ''}, p1: {id: 'p1', project_id: 'a'.repeat(32)}};
      function sessionById(id) { return sessions[String(id)] || null; }
      function applyMessageAvatar(el) { el.textContent = 'M'; }
      function buildTciMessageHeading() { var h = document.createElement('div'); h.className = 'msg-heading'; h.textContent = 'TCI CORE: MARA'; return h; }
      var API_BASE = './api';
      // 0.9.49: what a tap on "Fortsetzen" calls.
      var resumeLog = [];
      state.sendTimestampBySession = {};
      state.characterId = 'ember';
      function isActiveSession(id) { return String(id) === String(state.activeSessionId); }
      function generationActionError(code) { resumeLog.push('error:' + code); }
      function updateActivePendingUi() { resumeLog.push('pending'); }
      function setStatus(kind, text) { resumeLog.push('status:' + text); }
      function showTypingIndicator() { resumeLog.push('typing'); }
      function openStreamForReply(ses, turnId, request, characterId, options) {
        resumeLog.push('stream:' + JSON.stringify([ses.id, turnId, request, characterId, options]));
      }
      window.resumeCalls = function () { var out = resumeLog; resumeLog = []; return out; };
      window.records = {};
      ${attachment}
      ${reasons}
      ${renderers}
      window.draw = function (rec) { window.records[rec.id] = rec; var row = appendFailedTurnEl(rec); return row ? row.getAttribute('data-failed-turn') : null; };
      window.text = failedReplyText;
    `});
    const run = {status: 'failed', error_code: 'empty_response', finished_at: '2026-12-07T12:28:01+00:00', work_events: failedEvents};
    assert.equal(await page.evaluate(r => window.draw({id: 41, session_id: 's1', failed_run: r}), run), '41');
    const row = page.locator('[data-failed-turn="41"]');
    assert.equal(await row.getAttribute('class'), 'msg-row ember is-failed');
    assert.equal(await row.locator('.msg-bubble').textContent(),
      '⚠ Mara konnte keine Antwort speichern. Der Grund steht im Arbeitsweg darüber.');
    const timeline = await row.locator('.msg-content').textContent();
    assert(timeline.includes('Keine auswertbare Core-Antwort') && timeline.includes('Kein Antwortdatensatz gespeichert'),
      'the failed steps are shown again: ' + timeline);
    assert.equal(await row.locator('.msg-failed-reason').count(), 0, 'with steps the reason is in the steps, not a second line');
    // The diagnostics stay behind the (i) of the failed step.
    const details = await row.locator('.work-info').evaluateAll(nodes => nodes.map(n => n.textContent).join(' | '));
    assert(details.includes('Core-Endgrund') && details.includes('Antworttext (Zeichen)') && details.includes('Denkstatus (Zeichen)')
      && details.includes('Erste Antwort (Zeichen)') // 0.8.83: the first reply before the tool steps
      && details.includes('812') && details.includes('HTTP'), 'the diagnostics are reachable: ' + details);
    assert(/\d\d:\d\d, 07\.12\.26/.test(await row.locator('.msg-time').textContent()), 'the row has its time');

    // A project chat keeps its project text; a broken-off run says so; nothing for a running or empty run.
    assert.equal(await page.evaluate(r => window.draw({id: 42, session_id: 'p1', failed_run: r}), run), '42');
    assert.equal(await page.locator('[data-failed-turn="42"] .msg-bubble').textContent(),
      '⚠ Mara konnte keine Antwort speichern. Der Projektauftrag ist nicht abgeschlossen. Bereits gesicherte Dateien bleiben erhalten.');
    assert.equal(await page.evaluate(() => window.text('s1', [{title: 'Projektauftrag unterbrochen, Dateien bleiben erhalten'}], 'failed')),
      '⚠ Mara konnte keine Antwort speichern. Der Projektauftrag ist nicht abgeschlossen. Bereits gesicherte Dateien bleiben erhalten.');
    assert.equal(await page.evaluate(() => window.text('s1', [{title: 'Websuche ausgefuehrt'}], 'interrupted')),
      '⚠ Der Lauf wurde unterbrochen, bevor Mara eine Antwort speichern konnte. Der Grund steht im Arbeitsweg darüber.');
    assert.equal(await page.evaluate(r => { state.pendingBySession.s1 = 43; return window.draw({id: 43, session_id: 's1', failed_run: r}); }, run), null,
      'a question that is running again shows its live row instead');
    assert.equal(await page.evaluate(() => window.draw({id: 45, session_id: 's1'})), null);
    assert.equal(await page.evaluate(() => window.draw({id: 46, session_id: 's1', failed_run: {status: 'running', work_events: []}})), null,
      'a run that is still at work is no end of the turn');

    // 0.9.26: a run without any recorded step is drawn too, without a timeline; its text does not point to
    // steps that are not there, and a known reason stands below it.
    assert.equal(await page.evaluate(() => window.draw({id: 44, session_id: 's1', failed_run: {status: 'failed', work_events: []}})), '44');
    const stepless = page.locator('[data-failed-turn="44"]');
    assert.equal(await stepless.locator('.msg-bubble').textContent(), '⚠ Mara konnte keine Antwort speichern.');
    assert.equal(await stepless.locator('.work-events, .msg-failed-reason').count(), 0, 'no timeline and no reason without a code');
    assert.equal(await page.evaluate(() => window.draw({id: 47, session_id: 's1',
      failed_run: {status: 'interrupted', error_code: 'worker_lost', finished_at: '2026-12-25T09:00:00+00:00', work_events: []}})), '47');
    const lost = page.locator('[data-failed-turn="47"]');
    assert.equal(await lost.locator('.msg-bubble').textContent(), '⚠ Der Lauf wurde unterbrochen, bevor Mara eine Antwort speichern konnte.');
    assert.equal(await lost.locator('.msg-failed-reason').textContent(), 'GRUNDDer Serverprozess der Antwort ging verloren');
    assert.equal(await page.evaluate(() => window.text('s1', [], 'failed', 'transport_error')), '⚠ Mara konnte keine Antwort speichern.');
    // 0.9.67: in the personal TCI's chat a reply that could not be saved names the TCI and points to no work steps.
    {
      const tci = await page.evaluate(() => {
        TCI_MODE = true; state.assistantName = 'Nova';
        const out = [window.text('s1', [{title: 'Websuche ausgefuehrt'}], 'failed', 'transport_error'), window.text('p1', [], 'interrupted', 'worker_lost'),
          window.text('s1', [], 'cancelled', null), window.text('s1', [], 'cancelled', 'never_started')];
        TCI_MODE = false; state.assistantName = 'Mara';
        return out;
      });
      assert.deepEqual(tci, ['\u26a0 Nova konnte gerade nicht antworten. Du kannst die Nachricht erneut senden.',
        '\u26a0 Nova wurde unterbrochen, bevor eine Antwort gespeichert war. Du kannst die Nachricht erneut senden.',
        'Abgebrochen: Nova hat auf deinen Wunsch aufgehört, bevor eine Antwort gespeichert war.',
        'Diese Nachricht wurde nicht bearbeitet; Nova hat noch nicht daran gearbeitet. Du kannst sie erneut senden.'], 'TCI chat: the reply names the TCI');
    }
    assert.equal(await page.evaluate(() => window.text('p1', [], 'interrupted', 'worker_lost')),
      '⚠ Der Lauf wurde unterbrochen, bevor Mara eine Antwort speichern konnte. Bereits gesicherte Dateien bleiben erhalten.');
    assert.equal(await page.evaluate(() => window.draw({id: 48, session_id: 's1',
      failed_run: {status: 'failed', error_code: 'some_future_code', work_events: []}})), '48');
    assert.equal(await page.locator('[data-failed-turn="48"] .msg-failed-reason').count(), 0, 'an unknown code shows no reason');

    // 0.9.26: a run the person cancelled says so after a reload, with its steps; neutral, not a warning.
    const cancelSteps = [{id: 21, kind: 'run', state: 'info', title: 'Auftrag auf Wunsch abgebrochen', meta: {}, time: '2026-12-25T09:01:00+00:00'}];
    assert.equal(await page.evaluate(e => window.draw({id: 49, session_id: 's1', failed_run: {status: 'cancelled', error_code: null, work_events: e}}), cancelSteps), '49');
    const cancelled = page.locator('[data-failed-turn="49"]');
    assert.equal(await cancelled.getAttribute('class'), 'msg-row ember is-failed is-cancelled');
    assert.equal(await cancelled.locator('.msg-bubble').textContent(),
      'Auftrag abgebrochen: Mara hat auf deinen Wunsch aufgehört, bevor sie eine Antwort gespeichert hat.');
    assert((await cancelled.locator('.msg-content').textContent()).includes('Auftrag auf Wunsch abgebrochen'), 'the cancelled steps are shown');
    assert.equal(await cancelled.locator('.msg-failed-reason').count(), 0);
    assert.equal(await page.evaluate(() => window.text('p1', [], 'cancelled', null)),
      'Auftrag abgebrochen: Mara hat auf deinen Wunsch aufgehört, bevor sie eine Antwort gespeichert hat. Bereits gesicherte Dateien bleiben erhalten.');
    assert.equal(await page.evaluate(() => window.draw({id: 50, session_id: 's1', failed_run: {status: 'cancelled', error_code: 'never_started', work_events: []}})), '50');
    assert.equal(await page.locator('[data-failed-turn="50"] .msg-bubble').textContent(),
      'Dieser Auftrag wurde nicht gestartet; Mara hat noch nicht daran gearbeitet. Du kannst die Frage erneut senden.');
    assert.equal(await page.locator('[data-failed-turn="50"] .msg-failed-reason').count(), 0);
    assert.equal(await page.locator('.msg-row').count(), 7, 'the failed, stepless and cancelled runs were drawn, nothing else');
    assert.equal(await page.locator('.msg-resume-hint').count(), 0, 'no "Fortsetzen" without the server\'s offer');
    assert.equal(await page.locator('.msg-failed-kept, .msg-generated').count(), 0, 'no image line without images');

    // 0.9.27: a run that made an image before it ended shows the image below its end, as an answer would,
    // with a line that it stays. Only image entries with a valid id, at most four.
    const img = n => ({uuid: String(n).repeat(32), kind: 'image', name: 'Mara-Bild.png', mime: 'image/png', size: 1234,
      url: './api/console_media.php?uuid=' + String(n).repeat(32), generated: true});
    assert.equal(await page.evaluate(i => window.draw({id: 51, session_id: 's1', failed_run: {status: 'interrupted', error_code: 'worker_lost',
      work_events: [], images: i}}), [img(1), {uuid: '../x', kind: 'image'}, {uuid: 'b'.repeat(32), kind: 'document'}]), '51');
    const kept = page.locator('[data-failed-turn="51"]');
    assert.equal(await kept.locator('figure.msg-generated img.msg-image').count(), 1, 'one valid image is drawn');
    assert.equal(await kept.locator('figure.msg-generated img').getAttribute('src'), './api/console_media.php?uuid=' + '1'.repeat(32));
    assert.equal(await kept.locator('.msg-failed-kept').textContent(), 'Das fertige Bild bleibt erhalten.');
    const keptOrder = await kept.locator('.msg-content > *').evaluateAll(nodes => nodes.map(n => n.className));
    assert.deepEqual(keptOrder, ['msg-heading', 'msg-bubble', 'msg-failed-reason', 'msg-generated', 'msg-failed-kept', 'msg-time'],
      'the end, its reason, the image, the line that it stays, the time');
    assert.equal(await page.evaluate(i => window.draw({id: 52, session_id: 's1', failed_run: {status: 'failed', work_events: [], images: i}}),
      [img(1), img(2), img(3), img(4), img(5)]), '52');
    assert.equal(await page.locator('[data-failed-turn="52"] figure.msg-generated').count(), 4, 'at most four images');
    assert.equal(await page.locator('[data-failed-turn="52"] .msg-failed-kept').textContent(), 'Die fertigen Bilder bleiben erhalten.');
    assert.equal(await page.locator('.msg-artifacts').count(), 0, 'no plan cards without plans');

    // 0.9.28: a run that saved plan versions before it ended keeps them as downloads below its end, with a line
    // that they stay. Only plan entries with a valid id; the link is the authenticated plan route of that id.
    const plan = (n, v) => ({id: String(n).repeat(32), name: 'projektplan-v' + v + '.md', mime_type: 'text/markdown', size_bytes: 900,
      sha256: 'f'.repeat(64), partial: false, available: true, kind: 'plan'});
    assert.equal(await page.evaluate(p => window.draw({id: 53, session_id: 's1', failed_run: {status: 'interrupted', error_code: 'plan_incomplete',
      work_events: [], images: [], plans: p}}), [plan(3, 2), {id: '../x', name: 'projektplan-v1.md', kind: 'plan', size_bytes: 1},
      Object.assign(plan(4, 9), {kind: 'file'})]), '53');
    const planRow = page.locator('[data-failed-turn="53"]');
    assert.equal(await planRow.locator('.msg-artifacts .msg-artifact').count(), 1, 'one valid plan version is drawn');
    assert.equal(await planRow.locator('.msg-file-name').textContent(), 'projektplan-v2.md');
    assert(String(await planRow.locator('a.msg-artifact-link').getAttribute('href')).endsWith('/api/console_plan.php?id=' + '3'.repeat(32)),
      'the card downloads from the plan route');
    assert.equal(await planRow.locator('.msg-failed-kept').textContent(), 'Der gesicherte Projektplan bleibt erhalten.');
    assert.equal(await planRow.locator('.msg-failed-reason').textContent(), 'GRUNDDer Projektplan ist noch nicht vollständig');
    assert.deepEqual(await planRow.locator('.msg-content > *').evaluateAll(nodes => nodes.map(n => n.className)),
      ['msg-heading', 'msg-bubble', 'msg-failed-reason', 'msg-artifacts', 'msg-failed-kept', 'msg-time'],
      'the end, its reason, the plan, the line that it stays, the time');
    assert.equal(await page.evaluate(p => window.draw({id: 54, session_id: 's1', failed_run: {status: 'interrupted', error_code: 'build_incomplete',
      work_events: [], plans: p}}), [plan(5, 1), plan(6, 2)]), '54');
    assert.equal(await page.locator('[data-failed-turn="54"] .msg-artifacts .msg-artifact').count(), 2);
    assert.equal(await page.locator('[data-failed-turn="54"] .msg-failed-kept').textContent(), 'Die gesicherten Planversionen bleiben erhalten.');
    assert.equal(await page.locator('[data-failed-turn="54"] .msg-failed-reason').textContent(),
      'GRUNDDer Projektbau hat nicht alle Dateien vollständig geliefert');
    assert.equal(await page.evaluate(p => window.draw({id: 55, session_id: 's1', failed_run: {status: 'failed', work_events: [], plans: p}}),
      [{id: '../x', kind: 'plan'}]), '55');
    assert.equal(await page.locator('[data-failed-turn="55"] .msg-artifacts, [data-failed-turn="55"] .msg-failed-kept').count(), 0,
      'no card and no line without a valid plan');

    // 0.9.49: the row of an interrupted task the server can continue offers "Fortsetzen", before its time.
    const lostRun = resume => ({status: 'interrupted', error_code: 'worker_lost', work_events: [], resume: resume});
    assert.equal(await page.evaluate(r => window.draw({id: 56, session_id: 's1', character_id: 'ember', failed_run: r}),
      lostRun({available: true, reason: null})), '56');
    const resumable = page.locator('[data-failed-turn="56"]');
    assert.deepEqual(await resumable.locator('.msg-content > *').evaluateAll(nodes => nodes.map(n => n.className)),
      ['msg-heading', 'msg-bubble', 'msg-failed-reason', 'msg-retry-hint msg-resume-hint', 'msg-time'],
      'the end, its reason, the offer, the time');
    assert.equal(await resumable.locator('.msg-resume-hint > span').textContent(), 'Mara kann ab dem letzten bestätigten Schritt weitermachen.');
    const resumeButton = resumable.locator('button.msg-resume-btn');
    assert.equal(await resumeButton.textContent(), 'Fortsetzen');
    assert.equal(await resumeButton.getAttribute('aria-label'), 'Auftrag ab dem letzten bestätigten Schritt fortsetzen');
    assert.equal(await resumeButton.getAttribute('type'), 'button');
    // Without the offer two reasons are explained; any other reason, and a run that did not break off, shows nothing more.
    assert.equal(await page.evaluate(r => window.draw({id: 57, session_id: 's1', failed_run: r}),
      lostRun({available: false, reason: 'unconfirmed_side_effect'})), '57');
    assert.equal(await page.locator('[data-failed-turn="57"] .msg-failed-kept').textContent(),
      'Ein Schritt dieses Auftrags ist noch unbestätigt. Damit nichts doppelt passiert, kann Mara hier nicht fortsetzen.');
    assert.equal(await page.evaluate(r => window.draw({id: 58, session_id: 's1', failed_run: r}),
      lostRun({available: false, reason: 'checkpoint_already_resumed'})), '58');
    assert.equal(await page.locator('[data-failed-turn="58"] .msg-failed-kept').textContent(),
      'Mara hat diesen Auftrag ab dem letzten bestätigten Schritt schon einmal fortgesetzt. Seitdem ist kein neuer Schritt bestätigt.');
    assert.equal(await page.evaluate(r => window.draw({id: 59, session_id: 's1', failed_run: r}),
      lostRun({available: false, reason: 'turn_not_latest'})), '59');
    assert.equal(await page.evaluate(r => window.draw({id: 60, session_id: 's1', failed_run: Object.assign(r, {status: 'failed'})}),
      lostRun({available: true, reason: null})), '60');
    assert.equal(await page.evaluate(r => window.draw({id: 61, session_id: 's1', failed_run: r}), lostRun(undefined)), '61');
    for (const id of [57, 58, 59, 60, 61]) {
      assert.equal(await page.locator('[data-failed-turn="' + id + '"] .msg-resume-btn').count(), 0, 'no "Fortsetzen" in row ' + id);
    }
    assert.equal(await page.locator('[data-failed-turn="59"] .msg-failed-kept, [data-failed-turn="60"] .msg-failed-kept, '
      + '[data-failed-turn="61"] .msg-failed-kept').count(), 0, 'no line for the other reasons');
    // A tap while the chat is busy asks nothing of the server and keeps the row.
    await page.evaluate(() => { state.pendingBySession.s1 = 99; });
    await resumeButton.click();
    assert.deepEqual(await page.evaluate(() => window.resumeCalls()), ['error:generation_busy']);
    assert.equal(await resumable.count(), 1);
    // The tap: the row gives way to the live run, which opens the turn's stream with the resume flag.
    await page.evaluate(() => { delete state.pendingBySession.s1; });
    await resumeButton.click();
    assert.deepEqual(await page.evaluate(() => window.resumeCalls()), ['pending', 'status:MARA SETZT FORT\u2026', 'typing',
      'stream:' + JSON.stringify(['s1', 56, null, 'ember', {resume: true}])]);
    assert.equal(await page.locator('[data-failed-turn="56"]').count(), 0, 'the row gives way to the live run');
    assert.deepEqual(await page.evaluate(() => [state.pendingBySession.s1, 'failed_run' in window.records[56],
      typeof state.sendTimestampBySession.s1]), [56, false, 'number'], 'the chat is busy with this turn; a redraw does not show the old end');

    // 0.9.26: the live end. The chat had the question and its live steps; the run was cancelled. The question
    // keeps the run (a redraw shows it as a reload does) and the row stands below the question, before a
    // question queued meanwhile is sent.
    await page.setContent('<!doctype html><html><body><div id="host"></div></body></html>');
    await page.addScriptTag({content: fs.readFileSync(path.join(root, 'js/coreui-work-events.js'), 'utf8')});
    await page.addScriptTag({content: `
      var messagesInner = document.getElementById('host');
      var calls = [];
      var state = {activeSessionId: 's1', assistantName: 'Mara', pendingBySession: {}, liveWorkEventsBySession: {},
        messageCacheBySession: {}};
      var sessions = {s1: {id: 's1', project_id: ''}};
      function sessionById(id) { return sessions[String(id)] || null; }
      function applyMessageAvatar(el) { el.textContent = 'M'; }
      function buildTciMessageHeading() { var h = document.createElement('div'); h.className = 'msg-heading'; return h; }
      var API_BASE = './api';
      ${attachment}
      function isEmberMsg(row) { return row.character_id === 'ember'; }
      function isActiveSession(id) { return String(id) === 's1'; }
      function resetGenerationUi(ses) { calls.push('reset:' + JSON.stringify(state.pendingBySession)); delete state.liveWorkEventsBySession[String(ses.id)];
        var next = document.createElement('div'); next.className = 'queued-question'; messagesInner.appendChild(next); }
      function loadChatHistory() { calls.push('history'); }
      function appendMessageEl(role, text) { calls.push(role + ':' + text); }
      function scrollToBottom() {}
      ${reasons}
      ${renderers}
      ${endTurn}
      window.live = function (turnId, status, code, answered, rows, events) {
        messagesInner.innerHTML = ''; calls = [];
        state.messageCacheBySession.s1 = rows;
        state.pendingBySession.s1 = turnId;
        state.liveWorkEventsBySession.s1 = {turnId: Number(turnId), runKey: 'base', events: events};
        endTurnWithoutAnswer(sessions.s1, turnId, status, code, answered);
        return {calls: calls, failedRun: (rows[0] || {}).failed_run || null,
          order: Array.from(messagesInner.children).map(el => el.getAttribute('data-failed-turn') || el.className),
          text: (messagesInner.querySelector('.msg-bubble') || {}).textContent || ''};
      };
    `});
    const liveSteps = [{id: 31, kind: 'run', state: 'info', title: 'Auftrag gestartet', meta: {}, time: '2026-12-25T09:02:00+00:00'}];
    let out = await page.evaluate(e => window.live(61, 'cancelled', null, false, [{id: 61, character_id: 'user'}], e), liveSteps);
    assert.deepEqual(out.order, ['61', 'queued-question'], 'the row stands below the question, a queued question after it');
    assert.equal(out.text, 'Auftrag abgebrochen: Mara hat auf deinen Wunsch aufgehört, bevor sie eine Antwort gespeichert hat.');
    assert.deepEqual(out.calls, ['reset:{}'], 'no passing system line; the pending mark was gone before the row was drawn');
    assert.equal(out.failedRun.status, 'cancelled');
    assert.deepEqual(out.failedRun.work_events.map(e => e.title), ['Auftrag gestartet'], 'the live steps stay with the question');
    out = await page.evaluate(() => window.live(62, 'interrupted', 'worker_lost', false, [{id: 62, character_id: 'user'}], []));
    assert.deepEqual(out.order, ['62', 'queued-question']);
    assert.equal(out.text, '⚠ Der Lauf wurde unterbrochen, bevor Mara eine Antwort speichern konnte.');
    // A run that saved an answer: the history shows the answer (and how its run ended), no failure row.
    out = await page.evaluate(() => window.live(63, 'interrupted', 'provider_rate_limited', true, [{id: 63, character_id: 'user'}], []));
    assert.deepEqual(out.calls, ['reset:{}', 'history']);
    assert.equal(out.failedRun, null);
    // A new variant of an answered question was cancelled: the question keeps its answer, a short line says it.
    out = await page.evaluate(() => window.live(64, 'cancelled', null, false,
      [{id: 64, character_id: 'user'}, {id: 65, character_id: 'ember', reply_to_id: 64}], []));
    assert.deepEqual(out.calls, ['reset:{}', 'system:Auftrag abgebrochen.']);
    assert.equal(out.failedRun, null);
    // A question that got an answer since (a new run, an edit) shows no older end kept in the cache.
    const redraw = await page.evaluate(() => {
      messagesInner.innerHTML = '';
      state.pendingBySession = {};
      state.messageCacheBySession.s1 = [{id: 66, character_id: 'user', failed_run: {status: 'failed', work_events: []}},
        {id: 67, character_id: 'ember', reply_to_id: 66}];
      return [appendFailedTurnEl(state.messageCacheBySession.s1[0]), messagesInner.children.length];
    });
    assert.deepEqual(redraw, [null, 0], 'an answered question draws no old failure');
    // 0.9.27: the live end keeps the images its steps made (and, after a resume, reused), once each, in order.
    const imageSteps = [
      {id: 71, kind: 'tool', state: 'running', title: 'Schritt 1 von 8: Bild', meta: {}},
      {id: 72, kind: 'artifact', state: 'success', title: 'Bild erzeugt', meta: {source: 'image', image_uuid: 'c'.repeat(32), image_px: 512}},
      {id: 73, kind: 'artifact', state: 'success', title: 'Bild erzeugt', meta: {source: 'image', image_uuid: 'c'.repeat(32), image_px: 512}},
      {id: 74, kind: 'tool', state: 'info', title: 'Bild erzeugt', meta: {source: 'image', image_uuid: 'e'.repeat(32)}},
      {id: 75, kind: 'artifact', state: 'info', title: 'Bild bereits erstellt', meta: {source: 'image', reason: 'image_reused', image_uuid: 'd'.repeat(32)}},
      {id: 76, kind: 'artifact', state: 'success', title: 'Bild erzeugt', meta: {source: 'image', image_uuid: 'not-an-id'}},
    ];
    out = await page.evaluate(e => window.live(68, 'interrupted', 'worker_lost', false, [{id: 68, character_id: 'user'}], e), imageSteps);
    assert.deepEqual(out.failedRun.images.map(i => i.uuid), ['c'.repeat(32), 'd'.repeat(32)], 'the made and the reused image, once each');
    const liveRow = await page.evaluate(() => {
      const row = messagesInner.querySelector('[data-failed-turn="68"]');
      return {figures: row.querySelectorAll('figure.msg-generated').length, line: row.querySelector('.msg-failed-kept').textContent,
        content: row.querySelector('.msg-content').textContent};
    });
    assert.equal(liveRow.figures, 2);
    assert.equal(liveRow.line, 'Die fertigen Bilder bleiben erhalten.');
    assert(liveRow.content.includes('Ich erzeuge es nicht noch einmal'), 'the reuse step says so: ' + liveRow.content);
    // The question's id is not known yet (the pending mark is just true): the short line, never question 1.
    out = await page.evaluate(() => window.live(true, 'interrupted', null, false, [{id: 1, character_id: 'user'}], []));
    assert.deepEqual(out.calls, ['reset:{}', 'system:Der Auftrag wurde unterbrochen.']);
    assert.equal(out.failedRun, null);
  } finally {
    await browser.close();
  }
  console.log('CoreAI turns without an answer after a reload and live: failed, broken off, cancelled, never started and stepless runs, with steps, reason, an honest text and the images and plan versions they kept below the question, and "Fortsetzen" only where the server offers it OK');
})().catch(error => { console.error(error); process.exit(1); });
