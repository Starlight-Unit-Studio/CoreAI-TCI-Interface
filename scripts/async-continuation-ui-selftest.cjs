'use strict';
// CoreAI 0.9.29 (#374): the chat page continues a run after the report of its own browser task.
// 0.9.45: and after the plan reply of its own verified Deep Research, also from a history that still names the run on it.
// 0.9.46: a poll without an answer asks whether the server ended the run without one (a recorded stand-in here;
// scripts/lost-run-wait-selftest.cjs tests that check).
//   node scripts/async-continuation-ui-selftest.cjs
// Runs the real recovery, fast poll and background poll of js/console-app.js in a VM with recorded stand-ins for the
// network, the stream and the page: the server's offer is taken once per verified checkpoint and opens the
// continuation, the run's own reports are no answer while it works, and a turn without an offer ends as before.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../js/console-app.js'), 'utf8');
const cut = (from, to) => {
  const begin = source.indexOf(from);
  const end = source.indexOf(to, begin);
  assert(begin > 0 && end > begin, 'Expected code missing from console-app.js: ' + from.trim());
  return source.slice(begin, end);
};
const snippet = cut('  function recoverActiveRun(ses, data) {', '  function renderHistory(ses) {')
  + cut('  function doPoll(ses, userMsgId) {', '  // Background Poll liest')
  + cut('  function doBackgroundPoll() {', '  // #112: after the network returns');

const sessionId = 'cs_aabbccddeeff001122334455';
const runId = 'b'.repeat(32);
const turnId = 41, reportId = 77;
let calls, state, nextResponse, timers;
const ses = {id: sessionId};
function reset() {
  calls = {streams: [], fastPolls: [], cleared: 0, rendered: 0, drained: 0, background: 0, runChecks: []};
  timers = [];
  state = {
    characterId: 'ember',
    messageCacheBySession: {[sessionId]: [
      {id: turnId, message: 'Lies die Doku und baue die Seite', character_id: 'user'},
      {id: reportId, message: 'Die Doku nennt die Route.', character_id: 'ember', is_ember: true, reply_to_id: turnId},
    ]},
    pendingBySession: {}, pendingCancelBySession: {}, activeAgentRunsBySession: {}, liveWorkEventsBySession: {},
    finishedRunsBySession: {}, pollTimers: {}, pollAttemptsBySession: {}, pollFailuresBySession: {},
    historyFailuresBySession: {}, bgFailures: 0, thinkingPanelEl: null, liveBrowse: null,
  };
  sandbox.state = state;
}
const sandbox = {
  window: {},
  document: {hidden: false},
  statusLabel: {textContent: 'VERBUNDEN'},
  MAX_POLL_ATTEMPTS: 99, POLL_FAST_MS: 10, HISTORY_TIMEOUT_MS: 1000,
  insights: null,
  workEventMerge: (left, right) => [...(left || []), ...(right || [])],
  isEmberMsg: m => m.is_ember === true || m.character_id === 'ember',
  isActiveSession: id => id === sessionId,
  activeSession: () => ses,
  sessionClientCursor: () => turnId,
  updateActivePendingUi: () => {},
  requestActiveRunCancel: () => {},
  openStreamForReply: (...args) => calls.streams.push(args),
  openBrowseWindow: () => {},
  startFastPoll: (...args) => calls.fastPolls.push(args),
  // 0.9.46: the check for a run the server ended without an answer (scripts/lost-run-wait-selftest.cjs tests it).
  checkRunEndedWhileWaiting: (...args) => calls.runChecks.push(args),
  startGenerationStatusPoll: () => { throw Error('no generation request in this test'); },
  netJson: () => Promise.resolve(nextResponse),
  netOnline: () => true,
  netBackoff: () => 10,
  consoleMessagesUrl: () => '/api/console_messages.php',
  ingestNewMessages: (s, rows) => {
    const cache = state.messageCacheBySession[sessionId];
    rows.forEach(row => { if (!cache.some(r => r.id === row.id)) cache.push(row); });
  },
  clearAgentRun: id => { calls.cleared++; delete state.activeAgentRunsBySession[id]; },
  removeTypingIndicator: () => {}, setStatus: () => {}, scrollToBottom: () => {},
  appendMessageEl: () => {}, renderSessionList: () => {},
  dbLoadSessions: () => Promise.resolve(),
  drainQueuedTurn: () => { calls.drained++; },
  scheduleBackgroundPoll: () => { calls.background++; },
  renderHistory: () => { calls.rendered++; },
  setTimeout: (fn, ms) => { timers.push(fn); return timers.length; },
  clearTimeout: () => {},
};
vm.runInNewContext(snippet + '\nthis.recover = recoverActiveRun; this.reconnect = reconnectRecoveredRun;'
  + ' this.doPoll = doPoll; this.doBackgroundPoll = doBackgroundPoll; this.asyncResultIds = asyncResultIds;', sandbox);
const offer = (checkpoint, extra) => Object.assign({id: runId, turn_id: turnId, run_key: 'base', status: 'queued',
  cancel_requested: false, resume_checkpoint: checkpoint, continuation: true, async_results: [reportId]}, extra || {});
const tick = () => new Promise(resolve => setImmediate(resolve));

(async () => {
  // 1. The offer is taken once per verified checkpoint, also when this tab saw the run end before.
  reset();
  assert.deepEqual([...sandbox.asyncResultIds(offer(1), turnId)], [reportId]);
  assert.deepEqual([...sandbox.asyncResultIds(offer(1), turnId + 1)], [], 'reports of another turn are not this run\'s');
  assert.deepEqual([...sandbox.asyncResultIds(offer(1, {async_results: ['x', -3, 1.5, 9]}), turnId)], [9], 'only positive ids');
  state.finishedRunsBySession[sessionId] = {[runId]: true};
  assert.equal(sandbox.recover(ses, {active_run: offer(1)}), true, 'the offer is taken although the run ended here');
  assert.equal(state.pendingBySession[sessionId], turnId);
  assert.equal(state.activeAgentRunsBySession[sessionId].id, runId);
  assert.equal(sandbox.recover(ses, {active_run: offer(1)}), false, 'a stale snapshot never opens the same continuation twice');
  delete state.pendingBySession[sessionId];
  assert.equal(sandbox.recover(ses, {active_run: offer(1)}), false, 'not even after the turn ended');
  state.pendingBySession[sessionId] = turnId;
  assert.equal(sandbox.recover(ses, {active_run: offer(2)}), true, 'the next verified checkpoint is a new offer, also while waiting');
  assert.equal(sandbox.recover(ses, {active_run: offer(5, {status: 'running'})}), false,
    'only a queued offer is a continuation; a running run is observed as before');
  assert.equal(state.finishedRunsBySession[sessionId][runId + '@5'], undefined);
  sandbox.reconnect(ses, offer(2));
  assert.deepEqual(calls.streams.map(a => [a[1], a[2], a[3]]), [[turnId, null, 'user']], 'the continuation opens the base stream of the turn');
  // 2. Without the server naming the report it stays the turn's answer, as before.
  reset();
  assert.equal(sandbox.recover(ses, {active_run: offer(1, {async_results: []})}), false, 'an unnamed reply is the answer');
  assert.equal(sandbox.recover(ses, {active_run: offer(1, {continuation: false, async_results: []})}), false, 'a plain resume never runs over an answer');
  assert.equal(sandbox.recover(ses, {active_run: offer(1, {status: 'running', continuation: false})}), true,
    'a running continuation that names its report is observed');
  // 3. Fast poll while waiting for the browser task.
  reset();
  state.pendingBySession[sessionId] = turnId;
  state.activeAgentRunsBySession[sessionId] = {id: runId, cancel_requested: false};
  const report = {id: reportId, message: 'Die Doku nennt die Route.', character_id: 'ember', is_ember: true, reply_to_id: turnId};
  nextResponse = {ok: true, session_id: sessionId, messages: [report],
    active_run: {id: runId, turn_id: turnId, run_key: 'base', status: 'waiting_tool', cancel_requested: false, browse_job_id: 5}};
  sandbox.doPoll(ses, turnId); await tick();
  assert.equal(timers.length, 1, 'a report while the run still waits: keep polling');
  assert.deepEqual(calls.runChecks, [], 'a reply while the run waits for its tool: no check whether the run ended');
  assert.equal(calls.cleared, 0); assert.equal(state.pendingBySession[sessionId], turnId);
  nextResponse = {ok: true, session_id: sessionId, messages: [report], active_run: offer(1)};
  timers.length = 0;
  sandbox.doPoll(ses, turnId); await tick();
  assert.equal(calls.streams.length, 1, 'the offer opens the continuation from the poll');
  assert.equal(timers.length, 0, 'and ends this poll');
  assert.equal(calls.cleared, 0, 'the report did not end the turn');
  assert.equal(state.pendingBySession[sessionId], turnId);
  assert.equal(calls.rendered, 1);
  nextResponse = {ok: true, session_id: sessionId, messages: [report], active_run: offer(1, {status: 'running', continuation: false})};
  sandbox.doPoll(ses, turnId); await tick();
  assert.equal(calls.cleared, 0, 'a running continuation that names its report keeps the turn open');
  assert.equal(timers.length, 1);
  assert.deepEqual(calls.runChecks.map(a => [a[0], a[1], a[2] === nextResponse]), [[ses, turnId, true]],
    'a poll without an answer asks, with its snapshot, whether the server ended the run without one (0.9.46)');
  const answer = {id: 80, message: 'Fertig.', character_id: 'ember', is_ember: true, reply_to_id: turnId,
    generation: {mode: 'continue', source_response_id: reportId}};
  nextResponse = {ok: true, session_id: sessionId, messages: [report, answer], active_run: null};
  sandbox.doPoll(ses, turnId); await tick();
  assert.equal(calls.cleared, 1, 'its answer ends the turn');
  assert.equal(state.pendingBySession[sessionId], undefined);
  // Without an offer the report ends the turn, as before 0.9.29.
  reset();
  state.pendingBySession[sessionId] = turnId;
  nextResponse = {ok: true, session_id: sessionId, messages: [report], active_run: null};
  sandbox.doPoll(ses, turnId); await tick();
  assert.equal(calls.cleared, 1); assert.equal(calls.streams.length, 0);
  assert.equal(state.pendingBySession[sessionId], undefined, 'a report without an offer is the answer');
  // 4. Background poll.
  reset();
  state.pendingBySession[sessionId] = turnId;
  nextResponse = {ok: true, session_id: sessionId, messages: [report], active_run: offer(3)};
  sandbox.doBackgroundPoll(); await tick();
  assert.equal(calls.streams.length, 1, 'the background poll opens the continuation');
  assert.equal(state.pendingBySession[sessionId], turnId, 'and the report does not end the turn');
  assert.equal(calls.cleared, 0);
  sandbox.doBackgroundPoll(); await tick();
  assert.equal(calls.streams.length, 1, 'the same offer is taken once');
  reset();
  state.pendingBySession[sessionId] = turnId;
  nextResponse = {ok: true, session_id: sessionId, messages: [report], active_run: null};
  sandbox.doBackgroundPoll(); await tick();
  assert.equal(state.pendingBySession[sessionId], undefined, 'without an offer the report ends the turn');
  assert.equal(calls.streams.length, 0);
  // 5. (0.9.45) Deep Research: the plan reply was the run's answer until the research was verified. A history loaded
  // before that still names the run on the plan; named by the server as the run's result it is no answer any more.
  reset();
  const planId = 90;
  const planRow = {id: planId, message: '[[deep-research:12]] Ich habe einen Rechercheplan erstellt: Thema.', character_id: 'ember',
    is_ember: true, reply_to_id: turnId, agent_run: {id: runId, status: 'waiting_tool'}};
  state.messageCacheBySession[sessionId] = [state.messageCacheBySession[sessionId][0], planRow];
  assert.equal(sandbox.recover(ses, {active_run: offer(1, {async_results: []})}), false,
    'a reply bound to the run that the server does not name stays its answer');
  assert.equal(sandbox.recover(ses, {active_run: offer(1, {async_results: [planId]})}), true,
    'the plan reply the server names as the run\'s result does not stop its continuation');
  assert.equal(state.pendingBySession[sessionId], turnId);
  state.messageCacheBySession[sessionId].push({id: planId + 1, message: 'Andere Antwort', character_id: 'ember', is_ember: true,
    reply_to_id: turnId + 5, agent_run: {id: runId, status: 'completed'}});
  delete state.pendingBySession[sessionId];
  assert.equal(sandbox.recover(ses, {active_run: offer(2, {async_results: [planId]})}), false,
    'another reply bound to the run still is its answer');
  reset();
  state.messageCacheBySession[sessionId] = [state.messageCacheBySession[sessionId][0], planRow];
  state.pendingBySession[sessionId] = turnId;
  nextResponse = {ok: true, session_id: sessionId, messages: [planRow], active_run: offer(1, {async_results: [planId]})};
  sandbox.doPoll(ses, turnId); await tick();
  assert.equal(calls.streams.length, 1, 'the fast poll opens the continuation after the plan reply');
  assert.equal(calls.cleared, 0, 'and the plan reply did not end the turn');
  reset();
  state.messageCacheBySession[sessionId] = [state.messageCacheBySession[sessionId][0], planRow];
  state.pendingBySession[sessionId] = turnId;
  nextResponse = {ok: true, session_id: sessionId, messages: [planRow], active_run: offer(1, {async_results: [planId]})};
  sandbox.doBackgroundPoll(); await tick();
  assert.equal(calls.streams.length, 1, 'the background poll opens it too');
  assert.equal(state.pendingBySession[sessionId], turnId);
  console.log('CoreAI async continuation (chat page): the offer is taken once per checkpoint in both polls and after a reload, '
    + 'the run\'s own reports and its research plan reply are no answer while it works, without an offer as before OK');
})().catch(error => { console.error(error); process.exit(1); });
