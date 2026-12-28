'use strict';
// CoreAI 0.9.46 (#374): waiting for an answer ends a turn whose run the server ended without one.
//   node scripts/lost-run-wait-selftest.cjs
// In the live test a server restart during a project build left the reopened chat on its last step with a running
// clock: after a reload (or a lost connection) the page only waited for an answer, while the server had already ended
// the run of the lost worker as interrupted. This runs the real waiting code of js/console-app.js (the answer poll
// doPoll, the background poll and checkRunEndedWhileWaiting) against a stand-in server and checks: a poll that still
// names the run asks nothing; once the run is no longer named its status is asked at once and then every fourth poll,
// one request at a time; a run that still runs keeps the wait; an interrupted, failed or cancelled run ends the turn
// with its status and reason, as the history shows it, and the poll stops; an answer ends the wait as before; the
// background poll does the same check, never while the first request of a turn is still in flight.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../js/console-app.js'), 'utf8');
function cut(from, to) {
  const begin = source.indexOf(from);
  const end = source.indexOf(to, begin);
  assert(begin > 0 && end > begin, 'missing in console-app.js: ' + from);
  return source.slice(begin, end);
}
const code = cut('  var RUN_END_CHECK_POLLS = 4;', '  function requestActiveRunCancel() {')
  + cut('  function startFastPoll(ses, userMsgId) {', '  // Background Poll liest')
  + cut('  function doBackgroundPoll() {', '  // #112: after the network returns');
assert(code.includes("['cancelled', 'failed', 'interrupted'].indexOf(String(status.status)) < 0"),
  'only an ended run ends the wait');
assert(source.includes("if (!found) checkRunEndedWhileWaiting(ses, userMsgId, d);"), 'the answer poll asks for the run');
assert(source.includes("} else if (!receivedReply && typeof state.pendingBySession[sessionId] === 'number') {\n        checkRunEndedWhileWaiting(ses, pendingTurnId, d);"),
  'the background poll asks for the run too');
assert(!source.includes('Ember hat nicht geantwortet'), 'the old line with the wrong name is gone');
assert(source.includes("appendMessageEl('system', '\\u231b Es ist keine Antwort angekommen.');"), 'the line after the poll budget');
const en = fs.readFileSync(path.join(__dirname, '../js/coreui-ui-lang-en.js'), 'utf8');
assert(en.includes("'Es ist keine Antwort angekommen.': 'No answer arrived.',") && !en.includes('Ember hat nicht geantwortet'),
  'the English page has the new line');

const SID = 'cs_112233445566778899001122';
const RUN = 'a'.repeat(32);
const TURN = 41;

function harness() {
  const h = {polls: [], statusRequests: [], ended: [], timers: [], cleared: [], bgScheduled: 0, statusAnswers: [],
    pollAnswers: [], pendingStatus: null, appended: []};
  const state = {
    characterId: 'user', pendingBySession: {[SID]: TURN}, activeAgentRunsBySession: {[SID]: {id: RUN, cancel_requested: false}},
    pollAttemptsBySession: {}, pollFailuresBySession: {}, pollTimers: {}, liveWorkEventsBySession: {},
    messageCacheBySession: {[SID]: [{id: TURN, message: 'Baue eine Website', character_id: 'user'}]},
    liveBrowse: null, bgFailures: 0, historyFailuresBySession: {}
  };
  h.state = state;
  const ses = {id: SID};
  h.ses = ses;
  const resolved = value => ({then: fn => { const r = fn(value); return r && r.then ? r : resolved(r); }, catch: () => resolved(value)});
  h.sandbox = {
    state, window: {}, document: {hidden: false}, API_BASE: './api', MAX_POLL_ATTEMPTS: 700, POLL_FAST_MS: 1500,
    HISTORY_TIMEOUT_MS: 15000, insights: null, statusLabel: {textContent: 'VERBUNDEN'},
    consoleMessagesUrl: (s, after) => 'messages?after=' + after,
    sessionClientCursor: () => TURN,
    activeSession: () => ses,
    netOnline: () => true, netBackoff: () => 3000,
    netJson: url => { h.polls.push(url); const answer = h.pollAnswers.shift(); assert(answer, 'unexpected poll ' + url); return Promise.resolve(answer); },
    fetch: url => {
      h.statusRequests.push(url);
      return new Promise(resolve => { h.pendingStatus = () => resolve({json: () => h.statusAnswers.shift()}); });
    },
    setTimeout: (fn, ms) => { h.timers.push({fn, ms}); return h.timers.length; },
    clearTimeout: id => { h.cleared.push(id); },
    endTurnWithoutAnswer: (s, turnId, status, errorCode, answered) => {
      h.ended.push({turnId, status, errorCode, answered});
      delete state.pendingBySession[SID];
      delete state.activeAgentRunsBySession[SID];
    },
    dbLoadSessions: () => resolved([]), renderSessionList: () => {},
    scheduleBackgroundPoll: () => { h.bgScheduled++; },
    asyncResultIds: () => [],
    isEmberMsg: m => m.is_ember === true,
    ingestNewMessages: () => {},
    // Like the real recovery: a poll that names the turn's run sets its record again.
    recoverActiveRun: (s, d) => {
      if (d.active_run && Number(d.active_run.turn_id) === TURN) state.activeAgentRunsBySession[SID] = {id: d.active_run.id, cancel_requested: false};
      return false;
    },
    reconnectRecoveredRun: () => {}, renderHistory: () => {},
    isActiveSession: id => id === SID,
    removeTypingIndicator: () => {}, updateActivePendingUi: () => {}, setStatus: () => {},
    appendMessageEl: (role, text) => { h.appended.push(text); }, scrollToBottom: () => {},
    drainQueuedTurn: () => {}, clearAgentRun: () => { delete state.activeAgentRunsBySession[SID]; },
    delete: undefined
  };
  vm.runInNewContext(code + '\nthis.startFastPoll = startFastPoll; this.doBackgroundPoll = doBackgroundPoll;'
    + ' this.checkRunEndedWhileWaiting = checkRunEndedWhileWaiting;', h.sandbox);
  return h;
}
const tick = () => new Promise(resolve => setImmediate(resolve));
const named = {ok: true, session_id: SID, messages: [], active_run: {id: RUN, turn_id: TURN, run_key: 'base', status: 'running'}};
const gone = {ok: true, session_id: SID, messages: [], active_run: null};
async function nextPoll(h, answer) {
  h.pollAnswers.push(answer);
  const timer = h.timers.pop();
  assert(timer && timer.ms === 1500, 'the poll goes on');
  timer.fn();
  await tick(); await tick();
}

(async () => {
  // 1. After a reload the run still runs: no status request; then the server ended it (lost worker).
  let h = harness();
  h.pollAnswers.push(named);
  h.sandbox.startFastPoll(h.ses, TURN);
  await tick(); await tick();
  assert.equal(h.statusRequests.length, 0, 'a poll that names the run asks nothing');
  await nextPoll(h, gone);
  assert.equal(h.statusRequests.length, 1, 'once the run is not named, its status is asked at once');
  assert(h.statusRequests[0].includes('action=run_status') && h.statusRequests[0].includes('run_id=' + RUN)
    && h.statusRequests[0].includes('session_id=' + SID), 'the status of this run in this chat');
  // The answer is slow: four more polls (the round would ask again on the fourth) send no second request.
  for (let i = 0; i < 4; i++) await nextPoll(h, gone);
  assert.equal(h.statusRequests.length, 1, 'one request at a time');
  h.statusAnswers.push({ok: true, run_id: RUN, status: 'running', error_code: null, answered: false});
  h.pendingStatus(); await tick(); await tick();
  assert.equal(h.ended.length, 0, 'a run that still runs keeps the wait');
  for (let i = 0; i < 3; i++) await nextPoll(h, gone);
  assert.equal(h.statusRequests.length, 1, 'not on every poll');
  await nextPoll(h, gone);
  assert.equal(h.statusRequests.length, 2, 'every fourth poll while the run is not named');
  h.statusAnswers.push({ok: true, run_id: RUN, status: 'interrupted', error_code: 'worker_lost', answered: false});
  h.pendingStatus(); await tick(); await tick();
  assert.deepEqual(h.ended, [{turnId: TURN, status: 'interrupted', errorCode: 'worker_lost', answered: false}],
    'the interrupted run ends the turn with its reason, as the history shows it');
  const lastTimer = h.timers.length;
  assert(h.cleared.length >= 1 && h.state.pollTimers[SID] === undefined, 'the poll stops');
  assert(h.bgScheduled >= 1, 'the chat goes back to its normal background poll');
  // A poll still on its way when the turn ended does nothing more.
  if (lastTimer) { h.pollAnswers.push(gone); h.timers.pop().fn(); await tick(); await tick(); }
  assert.equal(h.statusRequests.length, 2, 'no request after the end');
  assert.equal(h.ended.length, 1, 'the turn ends once');

  // 2. The run is named again after it was gone for a poll (the counter starts over).
  h = harness();
  h.pollAnswers.push(gone);
  h.sandbox.startFastPoll(h.ses, TURN);
  await tick(); await tick();
  assert.equal(h.statusRequests.length, 1);
  h.statusAnswers.push({ok: true, status: 'running', answered: false});
  h.pendingStatus(); await tick(); await tick();
  await nextPoll(h, named);
  await nextPoll(h, gone);
  assert.equal(h.statusRequests.length, 2, 'a run gone again is asked for at once');

  // 3. Failed and cancelled runs end the turn too; a completed run does not (its answer comes with the poll).
  for (const status of ['failed', 'cancelled', 'completed']) {
    h = harness();
    h.pollAnswers.push(gone);
    h.sandbox.startFastPoll(h.ses, TURN);
    await tick(); await tick();
    h.statusAnswers.push({ok: true, status, error_code: status === 'failed' ? 'provider_auth' : null, answered: false});
    h.pendingStatus(); await tick(); await tick();
    if (status === 'completed') assert.equal(h.ended.length, 0, 'a completed run keeps the poll for its answer');
    else assert.deepEqual(h.ended.map(e => e.status), [status], status + ' ends the turn');
  }

  // 4. A failed status request or a refused answer changes nothing; the next round asks again.
  h = harness();
  h.pollAnswers.push(gone);
  h.sandbox.startFastPoll(h.ses, TURN);
  await tick(); await tick();
  h.statusAnswers.push({ok: false, error: 'agent_run_not_found'});
  h.pendingStatus(); await tick(); await tick();
  assert.equal(h.ended.length, 0, 'an unknown run does not end the turn');
  for (let i = 0; i < 4; i++) await nextPoll(h, gone);
  assert.equal(h.statusRequests.length, 2, 'asked again in the next round');

  // 5. An answer ends the wait as before, without a status request.
  h = harness();
  h.pollAnswers.push({ok: true, session_id: SID, active_run: null,
    messages: [{id: 42, is_ember: true, reply_to_id: TURN, message: 'Fertig.'}]});
  h.sandbox.startFastPoll(h.ses, TURN);
  await tick(); await tick();
  assert.equal(h.statusRequests.length, 0, 'an answer needs no status');
  assert.equal(h.state.pendingBySession[SID], undefined, 'the answer ends the wait');

  // 6. Without a known run (the first request of the turn is still on its way) nothing is asked.
  h = harness();
  delete h.state.activeAgentRunsBySession[SID];
  h.pollAnswers.push(gone);
  h.sandbox.startFastPoll(h.ses, TURN);
  await tick(); await tick();
  assert.equal(h.statusRequests.length, 0, 'no run id, no status request');

  // 6b. Only for the turn that waits, and only for a run id of the server's form.
  h = harness();
  h.sandbox.checkRunEndedWhileWaiting(h.ses, 40, gone);
  assert.equal(h.statusRequests.length, 0, 'another turn asks nothing');
  h.state.activeAgentRunsBySession[SID] = {id: 'not-a-run', cancel_requested: false};
  h.sandbox.checkRunEndedWhileWaiting(h.ses, TURN, gone);
  assert.equal(h.statusRequests.length, 0, 'an id not of the server form asks nothing');
  h.state.activeAgentRunsBySession[SID] = {id: RUN, cancel_requested: false};
  h.sandbox.checkRunEndedWhileWaiting(h.ses, TURN, gone);
  assert.equal(h.statusRequests.length, 1, 'the waiting turn with its run asks');

  // 7. The background poll checks the same way, but not while the turn's first request is in flight (pending true).
  h = harness();
  h.pollAnswers.push(gone);
  h.sandbox.doBackgroundPoll();
  await tick(); await tick();
  assert.equal(h.statusRequests.length, 1, 'the background poll asks for a run it no longer sees');
  h.statusAnswers.push({ok: true, status: 'interrupted', error_code: 'worker_lost', answered: false});
  h.pendingStatus(); await tick(); await tick();
  assert.deepEqual(h.ended.map(e => e.status), ['interrupted'], 'and ends the turn');
  h = harness();
  h.state.pendingBySession[SID] = true;
  h.pollAnswers.push(gone);
  h.sandbox.doBackgroundPoll();
  await tick(); await tick();
  assert.equal(h.statusRequests.length, 0, 'not while the first request of the turn is in flight');

  console.log('lost-run-wait-selftest: OK (a lost run ends the wait with its reason, checked every fourth poll, one request at a time, answers and running runs unchanged)');
})().catch(e => { console.error(e); process.exit(1); });
