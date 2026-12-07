'use strict';
// CoreAI 0.8.80: a question whose run failed before an answer was saved showed nothing of that run after a
// reload (operator report 07.12.2026). The production renderer of console-app.js draws the run's work steps
// and the failure text below the question again; checked in a real browser with the real work timeline.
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
    await page.setContent('<!doctype html><html><body><div id="host"></div></body></html>');
    await page.addScriptTag({content: fs.readFileSync(path.join(root, 'js/coreui-work-events.js'), 'utf8')});
    await page.addScriptTag({content: `
      var messagesInner = document.getElementById('host');
      var state = {activeSessionId: 's1', assistantName: 'Mara', pendingBySession: {}};
      var sessions = {s1: {id: 's1', project_id: ''}, p1: {id: 'p1', project_id: 'a'.repeat(32)}};
      function sessionById(id) { return sessions[String(id)] || null; }
      function applyMessageAvatar(el) { el.textContent = 'M'; }
      function buildTciMessageHeading() { var h = document.createElement('div'); h.className = 'msg-heading'; h.textContent = 'TCI CORE: MARA'; return h; }
      ${renderers}
      window.draw = function (rec) { var row = appendFailedTurnEl(rec); return row ? row.getAttribute('data-failed-turn') : null; };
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
    assert.equal(await page.evaluate(() => window.text('s1', [], 'interrupted')),
      '⚠ Der Lauf wurde unterbrochen, bevor Mara eine Antwort speichern konnte. Der Grund steht im Arbeitsweg darüber.');
    assert.equal(await page.evaluate(r => { state.pendingBySession.s1 = 43; return window.draw({id: 43, session_id: 's1', failed_run: r}); }, run), null,
      'a question that is running again shows its live row instead');
    assert.equal(await page.evaluate(() => window.draw({id: 44, session_id: 's1', failed_run: {status: 'failed', work_events: []}})), null);
    assert.equal(await page.evaluate(() => window.draw({id: 45, session_id: 's1'})), null);
    assert.equal(await page.locator('.msg-row').count(), 2, 'only the two failed runs were drawn');
  } finally {
    await browser.close();
  }
  console.log('CoreAI failed turns after a reload: steps, diagnostics and an honest text below the question OK');
})().catch(error => { console.error(error); process.exit(1); });
