// CoreAI 0.8.31: the note at the end of the chat (0.9.62; before above the input), with the set assistant name, and the retry at an answer whose run broke off.
// 0.9.64: also at the end of the personal TCI's page, with the TCI's name.
// node scripts/retry-hint-ui-selftest.cjs
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '..');
const read = p => fs.readFileSync(path.join(root, p), 'utf8');
const app = read('app.html');
const client = read('js/console-app.js');
const css = read('css/console.css');

// 0.9.62: the note stands at the end of the chat, below the last message and outside the log, and at the end
// of the welcome screen below the examples; it is no longer above the input. It is not hidden on phones.
const note = 'Mara ist eine KI und kann Fehler machen. Bricht ein Lauf ab, tippe unter der Antwort auf ↻.';
const composer = app.slice(app.indexOf('<footer class="composer">'), app.indexOf('</footer>', app.indexOf('<footer class="composer">')));
assert(composer.length > 100 && !composer.includes('ist eine KI'), 'the note is no longer in the composer');
const feedNote = '<p class="chat-ai-note" id="chatAiNote" data-ai-note>' + note + '</p>';
const log = app.indexOf('id="messagesInner"');
const logEnd = app.indexOf('></div>', log);
const feedEnd = app.indexOf('</section>', log);
assert(app.includes(feedNote), 'the note is in the chat feed');
assert(log > 0 && logEnd < app.indexOf(feedNote) && app.indexOf(feedNote) < feedEnd
  && app.indexOf(feedNote) > app.lastIndexOf('<section class="feed-shell"', log),
  'the note stands after the messages, inside the feed and outside the log');
assert(app.slice(logEnd + 7, app.indexOf(feedNote)).replace(/<!--[\s\S]*?-->/g, '').trim() === '', 'nothing stands between the last message and the note');
const welcomeNote = '<p class="chat-ai-note welcome-ai-note" data-ai-note>' + note + '</p>';
const welcome = app.slice(app.indexOf('<section class="welcome-screen"'), app.indexOf('</section>', app.indexOf('<section class="welcome-screen"')));
assert(welcome.includes(welcomeNote) && welcome.indexOf(welcomeNote) > welcome.lastIndexOf('</button>'),
  'the welcome screen shows the note below the examples');
// 0.9.64: the personal TCI's page (app.html?area=tci) ends with the same note under its start; the note then names
// the TCI (state.assistantName is the TCI's name there), and it is hidden while no TCI exists yet.
const tciHome = app.slice(app.indexOf('<section class="tci-home" id="tciHome"'), app.indexOf('</section>', app.indexOf('<section class="tci-home" id="tciHome"')));
assert(tciHome.length > 100 && tciHome.trim().endsWith(welcomeNote), 'the TCI page ends with the note');
assert.equal(app.split('data-ai-note').length - 1, 3, 'exactly three notes: chat end, welcome screen and the TCI page');
assert(/\.coreui-tci-none \.tci-home \[data-ai-note\] \{ display: none; \}/.test(read('css/coreui-personal-tci.css')),
  'no note on the TCI page while there is no TCI');
assert(/state\.assistantName = state\.tci \? String\(state\.tci\.name/.test(client), 'the note names the TCI on its page');
// No rule anywhere (also inside the phone media queries) hides the note.
const noteRules = [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].filter(m => /chat-ai-note|welcome-ai-note/.test(m[1]));
assert(noteRules.length >= 3 && noteRules.every(m => !/display\s*:\s*none|visibility\s*:\s*hidden/.test(m[2])),
  'the note stays visible on phones');
assert(!css.includes('composer-ai-note') && !client.includes('composerAiNote'), 'no leftover of the note above the input');
assert(css.includes('.chat-ai-note {') && css.includes('.msg-retry-hint {') && css.includes('.msg-retry-btn {')
  && css.includes(':root[data-coreui-theme="dark"] .chat-ai-note') && css.includes(':root[data-coreui-theme="dark"] .msg-retry-hint'),
  'note, hint and button have light and dark styles');

const pick = name => {
  const start = client.indexOf('function ' + name + '(');
  assert(start >= 0, 'missing ' + name);
  let depth = 0;
  for (let i = client.indexOf('{', start); i < client.length; i++) {
    if (client[i] === '{') depth++;
    if (client[i] === '}' && --depth === 0) return client.slice(start, i + 1);
  }
  throw new Error('unclosed ' + name);
};

// Both notes name the assistant the person has set, and follow a later change of the name.
const noteEls = [{ textContent: note }, { textContent: note }];
const named = { state: { assistantName: 'Nova' }, document: { querySelectorAll: sel => (sel === '[data-ai-note]' ? noteEls : []) } };
vm.createContext(named);
vm.runInContext(pick('refreshChatAiNote') + '\nthis.refreshChatAiNote = refreshChatAiNote;', named);
named.refreshChatAiNote();
for (const el of noteEls) assert.equal(el.textContent, 'Nova ist eine KI und kann Fehler machen. Bricht ein Lauf ab, tippe unter der Antwort auf ↻.', 'the note uses the set name');
named.state.assistantName = '';
named.refreshChatAiNote();
for (const el of noteEls) assert.equal(el.textContent, note, 'without a set name the note says Mara');
assert(/function refreshComposerPlaceholder\(\) \{\s*refreshChatAiNote\(\);/.test(client),
  'the note is refreshed wherever the name is (login, profile, chat switch)');

// 0.9.62: following the chat stops below the note, so the note at the end is never cut off; without a message,
// or while the feed is hidden (the note has no box), the latest row as before; while Mara works, below her work.
assert(/CoreUIChatFollow\.create\(messagesArea, jumpLatest,[\s\S]{0,160}?followEnd,\s*messagesInner\)/.test(client),
  'the chat follows the end given by followEnd');
const row = {id: 'row'};
const typing = {id: 'typing'};
const laidOut = {id: 'note', getClientRects: () => [1]};
const noBox = {id: 'note', getClientRects: () => []};
const followBox = (note, last, typingEl) => {
  const box = {state: {typingEl: typingEl || null}, messagesInner: {lastElementChild: last || null}, chatAiNote: note};
  vm.createContext(box);
  vm.runInContext(pick('followEnd') + '\nthis.followEnd = followEnd;', box);
  return box.followEnd();
};
assert.equal(followBox(laidOut, row), laidOut, 'with messages the chat follows down to the note');
assert.equal(followBox(laidOut, row, typing), laidOut, 'while Mara works the note stays below her work and in view');
assert.equal(followBox(noBox, row), row, 'a note without a box (feed hidden) is not followed');
assert.equal(followBox(laidOut, null), null, 'without a message nothing is followed, as before');
assert.equal(followBox(null, row, typing), typing, 'without the note the live work, as before');

// Behaviour of the retry hint, with a minimal document.
const states = client.match(/var RETRY_STATES = \[[^\]]*\];/);
assert(states, 'the retry states are defined');
const element = tag => ({
  tag, className: '', textContent: '', type: '', attributes: {}, children: [], listeners: {},
  setAttribute(k, v) { this.attributes[k] = String(v); },
  appendChild(c) { this.children.push(c); return c; },
  addEventListener(t, f) { this.listeners[t] = f; }
});
const started = [];
const sandbox = {
  document: { createElement: element },
  startGenerationAction: (record, mode, button) => started.push([record.id, mode, button.className])
};
vm.createContext(sandbox);
vm.runInContext(states[0] + '\n' + pick('runNeedsRetry') + '\n' + pick('buildRetryHint')
  + '\nthis.runNeedsRetry = runNeedsRetry; this.buildRetryHint = buildRetryHint;', sandbox);
const base = { id: 41, reply_to_id: 40 };
const withRun = (status, task) => Object.assign({}, base, { agent_run: { id: 'a'.repeat(32), status, task: task ? { status: task } : null } });
const withEvents = events => Object.assign({}, base, { work_events: events });
for (const [record, why] of [
  [withRun('interrupted'), 'an interrupted run'],
  [withRun('failed'), 'a failed run'],
  [withRun('completed', 'interrupted'), 'an interrupted task'],
  [withEvents([{ kind: 'run', state: 'error', title: 'Projektauftrag ohne bestaetigten Abschluss unterbrochen' }]), 'a run error in the work timeline'],
  [withEvents([{ kind: 'tool', state: 'error', title: 'Korrektur nicht lesbar' }]), 'a tool reply that stayed unreadable'],
]) {
  assert.equal(sandbox.runNeedsRetry(record), true, 'retry offered for ' + why);
  const hint = sandbox.buildRetryHint(record);
  assert(hint && hint.className === 'msg-retry-hint', 'hint shown for ' + why);
  assert.equal(hint.children[0].textContent, 'Dieser Lauf ist nicht abgeschlossen.');
  assert.equal(hint.children[1].textContent, '↻ Erneut versuchen');
  assert.equal(hint.children[1].attributes['aria-label'], 'Lauf erneut versuchen');
}
for (const [record, why] of [
  [withRun('completed', 'completed'), 'a completed run'],
  [withRun('cancelled', 'cancelled'), 'a run the person cancelled'],
  [withEvents([{ kind: 'tool', state: 'error', title: 'Websuche ohne Treffer' }, { kind: 'run', state: 'success', title: 'Antwort gespeichert' }]), 'a recovered tool error'],
  [base, 'an answer without run data'],
  [Object.assign(withRun('failed'), { id: 0 }), 'an answer that is not saved yet'],
  [null, 'no record'],
]) {
  assert.equal(sandbox.buildRetryHint(record), null, 'no hint for ' + why);
}
const failed = withRun('interrupted');
const hint = sandbox.buildRetryHint(failed);
hint.children[1].listeners.click();
assert.deepEqual(started, [[41, 'regenerate', 'msg-retry-btn']], 'the button starts a new answer for this turn');

// The hint stands above the action bar; the ↻ in the bar is marked for such an answer.
const hintAt = client.indexOf("var retryHint = role === 'ember' ? buildRetryHint(record || null) : null;\n    if (retryHint) content.appendChild(retryHint);");
assert(hintAt > 0 && hintAt < client.indexOf("var actions = buildMessageActions(role, text, record || null);"),
  'the hint is added to the answer, before the action bar');
assert(client.includes("if (runNeedsRetry(record)) regenerate.classList.add('is-retry-suggested');")
  && css.includes('.msg-action.is-retry-suggested'), 'the retry button of the action bar is highlighted');
console.log('CoreAI retry hint: note at the end of the chat and of the welcome screen, retry at an answer whose run broke off OK');
