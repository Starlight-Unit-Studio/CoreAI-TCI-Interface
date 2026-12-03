// CoreAI 0.8.54: times in the interface.
//   node scripts/time-ui-selftest.cjs              (COREUI_SHOTS=dir keeps screenshots)
// Operator decision (03.12.2026): the chats in the drawer in groups by their last activity
// (Heute, Gestern, Letzte 7 Tage, Letzte 30 Tage, then one heading per month) and a line
// where a new day begins in the chat. The last activity also shows in a project's chat list
// and in "Chat wechseln" (Strg+K).
// 1. js/coreui-time.js in Node, in Berlin time: midnight, daylight saving time, groups, labels.
// 2. Chromium with the clock fixed at 03.12.2026 14:30 in Berlin, the real drawer markup and
//    stylesheets of app.html, the real renderSessionList() and the real day-line code of
//    js/console-app.js: the groups in the list and the archive, pinned chats without
//    headings, the lines after a whole history, an older page and a live answer (lines that
//    are right stay the same nodes), no loop of the observer, the reader's place kept with
//    and without native scroll anchoring, the change at midnight, day and night theme.
// 3. The real renderChats() of js/coreui-projects.js and "Chat wechseln" of
//    js/coreui-shortcuts-app.js with their last activity.
// 4. Wiring: app.html loads js/coreui-time.js before js/console-app.js; the rows carry their
//    instant; both preflights know the module and this test.
'use strict';
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const shots = process.env.COREUI_SHOTS || '';
const timeJs = read('js/coreui-time.js');
const appJs = read('js/console-app.js');
const appHtml = read('app.html');

// --- 1. The helpers, in Berlin time ---------------------------------------------------------------------------
process.env.TZ = 'Europe/Berlin';
const box = {window: {}};
vm.runInNewContext(timeJs, box, {filename: 'js/coreui-time.js'});
const T = box.window.CoreAITime;
assert.ok(T && typeof T.chatGroup === 'function', 'CoreAITime is defined');
assert.equal(new Date('2026-12-03T14:30:00Z').getHours(), 15, 'the test runs in Berlin time');
const NOW = '2026-12-03T14:30:00+01:00';
assert.equal(T.dayLabel('2026-12-03T09:12:00+01:00', NOW), 'Heute');
assert.equal(T.dayLabel('2026-12-02T23:50:00+01:00', NOW), 'Gestern');
assert.equal(T.dayLabel('2026-12-01T09:12:00+01:00', NOW), 'Dienstag, 1. Dezember 2026');
assert.equal(T.dayLabel('2026-03-28T10:00:00+01:00', NOW), 'Samstag, 28. März 2026', 'the month with its umlaut');
assert.equal(T.dayLabel('2026-12-04T08:00:00+01:00', NOW), 'Heute', 'a clock ahead of this one counts as today');
assert.equal(T.dayLabel('', NOW), '');
assert.equal(T.dayLabel('kein Datum', NOW), '');
// Midnight in Berlin is 23:00 UTC: the day is the viewer's, not the one of UTC.
const NIGHT = '2026-12-03T00:45:00+01:00';
assert.equal(T.dayLabel('2026-12-02T23:30:00Z', NIGHT), 'Heute', '00:30 in Berlin is today, though UTC still says 2 December');
assert.equal(T.dayLabel('2026-12-02T22:59:00Z', NIGHT), 'Gestern', '23:59 in Berlin is yesterday');
assert.equal(T.dayKey('2026-12-02T23:30:00Z'), '2026-12-03');
assert.equal(T.when('2026-12-02T23:30:00Z', NIGHT), 'heute 00:30');
// Daylight saving time: a day of 23 or 25 hours is still one day.
assert.equal(T.dayLabel('2026-03-29T01:30:00+01:00', '2026-03-30T12:00:00+02:00'), 'Gestern', 'the short day of March');
assert.equal(T.dayLabel('2026-03-28T23:30:00+01:00', '2026-03-30T12:00:00+02:00'), 'Samstag, 28. März 2026');
assert.equal(T.dayLabel('2026-10-25T00:30:00+02:00', '2026-10-26T00:30:00+01:00'), 'Gestern', 'the long day of October');
assert.equal(T.chatGroup('2026-03-23T12:00:00+01:00', '2026-03-30T00:30:00+02:00').label, 'Letzte 30 Tage', 'seven calendar days across the change');
// The groups of the chat list.
const group = value => { const g = T.chatGroup(value, NOW); return g.label + '/' + g.rank; };
assert.equal(group('2026-12-03T14:05:00+01:00'), 'Heute/0');
assert.equal(group('2026-12-02T08:00:00+01:00'), 'Gestern/1');
assert.equal(group('2026-12-01T21:00:00+01:00'), 'Letzte 7 Tage/2');
assert.equal(group('2026-11-27T10:00:00+01:00'), 'Letzte 7 Tage/2', 'six days ago');
assert.equal(group('2026-11-26T10:00:00+01:00'), 'Letzte 30 Tage/3', 'seven days ago');
assert.equal(group('2026-11-04T10:00:00+01:00'), 'Letzte 30 Tage/3', '29 days ago');
assert.equal(group('2026-11-03T10:00:00+01:00'), 'November 2026/5', '30 days ago: its month');
assert.equal(group('2026-10-15T10:00:00+02:00'), 'Oktober 2026/6');
assert.equal(group('2025-12-24T10:00:00+01:00'), 'Dezember 2025/16', 'the same month a year earlier is its own heading');
assert.equal(group('2026-12-05T10:00:00+01:00'), 'Heute/0', 'a time ahead counts as today');
assert.equal(group(null), 'Heute/0', 'a chat without a time (just created) counts as today');
assert.equal(group('kaputt'), 'Heute/0');
assert.equal(T.chatGroup('2026-12-01T09:00:00+01:00', '2026-12-31T12:00:00+01:00').label, 'Dezember 2026',
  'on the 31st, the 1st of the month is 30 days ago and under its month');
assert.equal(T.chatGroup('2026-11-30T09:00:00+01:00', '2027-01-02T12:00:00+01:00').label, 'November 2026', 'across the new year');
// The short last activity of the lists.
assert.equal(T.when('2026-12-03T14:05:00+01:00', NOW), 'heute 14:05');
assert.equal(T.when('2026-12-02T21:40:00+01:00', NOW), 'gestern 21:40');
assert.equal(T.when('2026-12-01T09:12:00+01:00', NOW), '01.12.2026');
assert.equal(T.when(null, NOW), '');
assert.equal(T.when(new Date('2026-12-03T13:05:00Z'), NOW), 'heute 14:05', 'a Date works as well');

// --- 4. Wiring ----------------------------------------------------------------------------------------------
const loaded = file => appHtml.indexOf('<script src="./' + file + '?v=');
assert.ok(loaded('js/coreui-time.js') > 0 && loaded('js/coreui-time.js') < loaded('js/console-app.js'),
  'app.html loads js/coreui-time.js before js/console-app.js');
assert.ok(loaded('js/coreui-time.js') < loaded('js/coreui-projects.js') && loaded('js/coreui-time.js') < loaded('js/coreui-shortcuts-app.js'),
  'and before the project and shortcut modules');
assert.ok(appJs.includes("    var now = createdAt ? new Date(createdAt) : new Date();\n")
  && appJs.includes("    content.appendChild(timeEl);\n    // 0.8.54: the instant of the row, for the line where a new day begins (syncDayDividers).\n    row.setAttribute('data-time', now.toISOString());\n"),
  'each message row carries the instant its visible time shows');
assert.ok(appJs.includes("        state.typingEl.setAttribute('data-time', now.toISOString());\n"), 'and so does a finished live answer');
assert.ok(appJs.includes("    dayDividerObserver.observe(messagesHost, {childList: true});\n"), 'the observer watches only the list itself');
assert.ok(appJs.includes("    var grouped = groupSessionsByTime(state.showArchived ? archiveChats : recentChats);\n"), 'the list is grouped');
for (const preflight of ['scripts/preflight.sh', 'scripts/preflight-native.sh']) {
  const text = read(preflight);
  assert.ok(text.includes('  js/coreui-time.js\n') && text.includes('  scripts/time-ui-selftest.cjs\n')
    && text.includes('node "$PROJECT_ROOT/scripts/time-ui-selftest.cjs"'), preflight + ' knows the module and runs this test');
}

// --- 2. and 3. In Chromium -------------------------------------------------------------------------------------
const slice = (source, begin, end, what) => {
  const a = source.indexOf(begin);
  const b = source.indexOf(end, a);
  assert.ok(a > 0 && b > a, what + ' missing');
  return source.slice(a, b);
};
const listCode = slice(appJs, '  function syncPinnedSection() {', '  function netJson(url, opts) {', 'renderSessionList');
const dayCode = slice(appJs, '  // 0.8.54: a line where a new day begins in the chat', '\n  // ── ', 'the day lines');
assert.ok(dayCode.includes("document.addEventListener('visibilitychange'"), 'the day-line code is cut out whole');
const projectsJs = read('js/coreui-projects.js');
const projectHelpers = slice(projectsJs, '  function el(tag,cl,txt) {', '  function renderSidebar() {', 'el and action');
const projectChats = slice(projectsJs, '  function renderChats() {', '  function sourceHref(id,view) {', 'renderChats');

const drawerStart = appHtml.indexOf('<nav class="drawer"');
const drawerEnd = appHtml.indexOf('</nav>', drawerStart) + '</nav>'.length;
const head = appHtml.slice(appHtml.indexOf('<head>'), appHtml.indexOf('</head>'));
const bodyTag = (appHtml.match(/<body\b[^>]*>/) || [])[0];
const sidebarControl = (appHtml.match(/<input\s+class="sidebar-control"[\s\S]*?\/>/) || [])[0];
const styles = (head.match(/<link[^>]+stylesheet[^>]*>/g) || []).filter(link => !/fonts\.googleapis/.test(link)).join('\n');
assert.ok(drawerStart > 0 && bodyTag && sidebarControl && styles.includes('css/coreui-sidebar-refresh.css'), 'the real drawer and styles');

const iso = local => new Date(local).toISOString();
// The server sends the list by updated_at, newest first; one chat came back out of order
// (moved locally), so the groups must still stay together.
const SESSIONS = [
  {id: 'cs_today2', title: 'Wetter Berlin', updated_at: iso('2026-12-03T14:05:00+01:00'), message_count: 4},
  {id: 'cs_pin', title: 'Angeheftete Notizen', updated_at: iso('2026-11-01T10:00:00+01:00'), pinned: true, message_count: 2},
  {id: 'cs_yest', title: 'Datenbank-Setup', updated_at: iso('2026-12-02T21:40:00+01:00'), message_count: 9},
  {id: 'cs_today1', title: 'Homepage Idee', updated_at: iso('2026-12-03T09:12:00+01:00'), message_count: 3},
  {id: 'cs_week', title: 'Projektplan', updated_at: iso('2026-11-30T18:00:00+01:00'), message_count: 12},
  {id: 'cs_month', title: 'Rezepte', updated_at: iso('2026-11-20T12:00:00+01:00'), message_count: 5},
  {id: 'cs_nov', title: 'Reise nach Rom', updated_at: iso('2026-11-02T12:00:00+01:00'), message_count: 7},
  {id: 'cs_new', title: 'Neuer Chat', created_at: iso('2026-12-03T14:29:00+01:00'), message_count: 0},
  {id: 'cs_oct', title: 'Alter Chat', updated_at: iso('2026-10-11T12:00:00+02:00'), message_count: 1},
  {id: 'cs_arch1', title: 'Archiv heute', updated_at: iso('2026-12-03T08:00:00+01:00'), archived: true, message_count: 2},
  {id: 'cs_arch2', title: 'Archiv alt', updated_at: iso('2026-09-03T08:00:00+02:00'), archived: true, message_count: 2},
];
const PAGE = `(function () {
  var state = {showArchived: false, pendingBySession: {}, messageCacheBySession: {}, sessions: ${JSON.stringify(SESSIONS)}};
  var sessionListEl = document.getElementById('sessionList');
  var sessionCountEl = document.getElementById('sessionCount'), sessionArchiveToggle = null, headerSessionName = {textContent: ''};
  var pinnedZone = document.getElementById('pinnedZone'), pinnedCountEl = document.getElementById('pinnedCount');
  var pinnedSessionListEl = document.getElementById('pinnedSessionList');
  var pinnedProjectListEl = document.getElementById('sidebarPinnedProjects');
  var pinnedEmptyEl = document.getElementById('sidebarPinnedEmpty');
  var sessionZoneLabel = document.getElementById('sessionZoneLabel');
  var messagesInner = document.getElementById('messagesInner');
  var messagesArea = document.getElementById('messagesArea');
  function isActiveSession(id) { return String(id) === 'cs_today2'; }
  function sessionById(id) { return state.sessions.find(function (s) { return String(s.id) === String(id); }) || null; }
  function ok() { return Promise.resolve({ok: true}); }
  var dbSessionAction = ok, dbRenameSession = ok, dbArchiveSession = ok, dbRestoreSession = ok, dbDeleteSession = ok, dbCreateSession = ok;
  function dbLoadSessions() { return Promise.resolve(); }
  function selectSession() {} function closeDrawer() {} function appendMessageEl() {} function clearSessionRuntime() {} function showDraftChat() {}
  var renders = 0;
` + listCode + dayCode + `
  var realRender = renderSessionList;
  renderSessionList = function () { renders++; realRender(); };
  window.__t = {state: state, render: renderSessionList, sync: syncDayDividers, renders: function () { return renders; }};
  renderSessionList();
})();`;

const CHAT = `<main class="messages-area" id="messagesArea" style="height:440px;overflow-y:auto">
  <section class="feed-shell"><div class="messages-inner" id="messagesInner" role="log" aria-live="polite" aria-relevant="additions text"></div></section>
</main>`;
const types = {'.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.svg': 'image/svg+xml', '.woff2': 'font/woff2', '.jpg': 'image/jpeg', '.webp': 'image/webp'};

async function open(browser, theme, extra) {
  const context = await browser.newContext({viewport: {width: 1180, height: 760}, locale: 'de-DE', timezoneId: 'Europe/Berlin',
    deviceScaleFactor: shots ? 2 : 1});
  await context.route('http://coreui.test/**', route => {
    const url = new URL(route.request().url());
    if (url.pathname === '/page.html') {
      return route.fulfill({contentType: 'text/html', body: `<!doctype html><html lang="de" data-coreui-theme="${theme}"><head><meta charset="utf-8">`
        + `<meta name="viewport" content="width=device-width,initial-scale=1">${styles}`
        + `<style>.app-shell-test{display:flex;height:100vh}.app-shell-test>nav{flex:0 0 300px}.app-shell-test>.chat{flex:1;min-width:0;padding:18px}</style></head>`
        + `${bodyTag}${sidebarControl}<div class="app-shell-test">${appHtml.slice(drawerStart, drawerEnd)}<div class="chat">${CHAT}</div></div>`
        + `${extra || ''}<script src="/js/coreui-time.js"></script><script src="/page.js"></script></body></html>`});
    }
    if (url.pathname === '/page.js') return route.fulfill({contentType: 'text/javascript', body: PAGE});
    const file = path.join(root, decodeURIComponent(url.pathname));
    if (fs.existsSync(file) && fs.statSync(file).isFile()) {
      return route.fulfill({contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file)});
    }
    return route.fulfill({status: 404, body: ''});
  });
  const page = await context.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.clock.install({time: new Date('2026-12-03T14:30:00+01:00')});
  await page.goto('http://coreui.test/page.html');
  return {context, page, errors};
}

const listShape = page => page.$$eval('#sessionList > li', l => l.map(li => li.classList.contains('session-group-label')
  ? '# ' + li.textContent : li.getAttribute('data-session-id')));
// A message row as appendMessageEl() draws it: the visible time and the instant in data-time.
const ROWS = `window.__row = function (role, local, text) {
  var at = new Date(local);
  var row = document.createElement('div');
  row.className = 'msg-row ' + role;
  row.setAttribute('data-time', at.toISOString());
  var content = document.createElement('div'); content.className = 'msg-content';
  var bubble = document.createElement('div'); bubble.className = 'msg-bubble'; bubble.textContent = text;
  var time = document.createElement('div'); time.className = 'msg-time';
  time.textContent = at.toLocaleTimeString('de-DE', {hour:'2-digit', minute:'2-digit'}) + ', ' + at.toLocaleDateString('de-DE', {day:'2-digit', month:'2-digit', year:'2-digit'});
  content.appendChild(bubble); content.appendChild(time); row.appendChild(content);
  return row;
};
window.__added = 0;
new MutationObserver(function (records) {
  records.forEach(function (r) { r.addedNodes.forEach(function (n) { if (n.classList && n.classList.contains('msg-day-divider')) window.__added++; }); });
}).observe(document.getElementById('messagesInner'), {childList: true});`;
const feed = page => page.$$eval('#messagesInner > *', l => l.map(n => n.classList.contains('msg-day-divider')
  ? '# ' + n.textContent + (n.getAttribute('role') === 'separator' && n.getAttribute('aria-label') === n.textContent ? '' : ' (no separator role)')
  : n.classList.contains('msg-row') ? n.querySelector('.msg-bubble').textContent : n.className));
const settle = page => page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.PW_CHROMIUM_PATH || undefined, args: ['--no-sandbox']});
  try {
    for (const theme of ['light', 'dark']) {
      const {context, page, errors} = await open(browser, theme, '<script>' + ROWS + '</script>');
      // The drawer: groups in the order of their time, chats inside a group as they came.
      assert.deepEqual(await listShape(page), ['# Heute', 'cs_today2', 'cs_today1', 'cs_new', '# Gestern', 'cs_yest',
        '# Letzte 7 Tage', 'cs_week', '# Letzte 30 Tage', 'cs_month', '# November 2026', 'cs_nov', '# Oktober 2026', 'cs_oct'],
        theme + ': the recent chats under their headings');
      assert.deepEqual(await page.$$eval('#pinnedSessionList > li', l => l.map(li => li.getAttribute('data-session-id') || li.className)),
        ['cs_pin'], theme + ': pinned chats keep their own section without headings');
      const label = await page.$eval('#sessionList .session-group-label', li => {
        const s = getComputedStyle(li);
        return {role: li.getAttribute('role'), size: parseFloat(s.fontSize), color: s.color, list: s.listStyleType, height: li.getBoundingClientRect().height};
      });
      assert.equal(label.role, 'presentation');
      assert.ok(label.size >= 11 && label.size <= 13 && label.height >= 14 && label.list === 'none', theme + ': a quiet heading ' + JSON.stringify(label));
      const row = await page.$eval('#sessionList .session-item', li => li.getBoundingClientRect().height);
      assert.ok(row >= 40, theme + ': the chat rows keep their height');

      // A whole history (as renderHistory commits it): the older button stays first, a system line has no day.
      await page.evaluate(() => {
        var older = document.createElement('button'); older.className = 'history-load-older'; older.textContent = 'AELTERE NACHRICHTEN LADEN';
        var system = document.createElement('div'); system.className = 'msg-row system';
        var bubble = document.createElement('div'); bubble.className = 'msg-bubble'; bubble.textContent = 'System'; system.appendChild(bubble);
        document.getElementById('messagesInner').replaceChildren(older,
          __row('user', '2026-12-01T09:12:00+01:00', 'Frage am Dienstag'), __row('ember', '2026-12-01T09:13:00+01:00', 'Antwort am Dienstag'),
          system,
          __row('user', '2026-12-02T21:40:00+01:00', 'Frage gestern'), __row('ember', '2026-12-02T21:41:00+01:00', 'Antwort gestern'),
          __row('user', '2026-12-03T09:00:00+01:00', 'Frage heute'), __row('ember', '2026-12-03T14:05:00+01:00', 'Antwort heute'));
      });
      await settle(page);
      assert.deepEqual(await feed(page), ['history-load-older', '# Dienstag, 1. Dezember 2026', 'Frage am Dienstag', 'Antwort am Dienstag',
        'System', '# Gestern', 'Frage gestern', 'Antwort gestern', '# Heute', 'Frage heute', 'Antwort heute'], theme + ': lines after the whole history');
      const line = await page.$eval('#messagesInner .msg-day-divider', d => {
        const s = getComputedStyle(d); const before = getComputedStyle(d, '::before');
        return {size: parseFloat(s.fontSize), height: d.getBoundingClientRect().height, rule: before.content !== 'none' && parseFloat(before.height) === 1};
      });
      assert.ok(line.size >= 9 && line.size <= 12 && line.height < 30 && line.rule, theme + ': a fine line with a small label ' + JSON.stringify(line));
      if (shots) await page.screenshot({path: path.join(shots, `time-${theme}.png`)});

      // An older page in front (as prependOlderRecords does it): a line that is still right stays the same node.
      await page.evaluate(() => { window.__tuesday = document.querySelector('#messagesInner .msg-day-divider'); window.__added = 0; });
      await page.evaluate(() => {
        var inner = document.getElementById('messagesInner');
        var older = inner.querySelector('.history-load-older');
        inner.removeChild(older);
        var part = document.createDocumentFragment();
        part.appendChild(__row('user', '2026-11-30T20:00:00+01:00', 'Frage am Montag'));
        part.appendChild(__row('ember', '2026-11-30T20:01:00+01:00', 'Antwort am Montag'));
        part.appendChild(__row('user', '2026-12-01T08:00:00+01:00', 'Frueh am Dienstag'));
        inner.insertBefore(part, inner.firstChild);
        inner.insertBefore(older, inner.firstChild);
      });
      await settle(page);
      assert.deepEqual(await feed(page), ['history-load-older', '# Montag, 30. November 2026', 'Frage am Montag', 'Antwort am Montag',
        '# Dienstag, 1. Dezember 2026', 'Frueh am Dienstag', 'Frage am Dienstag', 'Antwort am Dienstag', 'System', '# Gestern',
        'Frage gestern', 'Antwort gestern', '# Heute', 'Frage heute', 'Antwort heute'], theme + ': lines after an older page');
      assert.equal(await page.evaluate(() => window.__added), 2, theme + ': only the line of the new day and the Tuesday line in its new place are placed');
      assert.equal(await page.evaluate(() => window.__tuesday.isConnected), false,
        theme + ': the old Tuesday line is not left behind in the middle of that day');

      // A live answer of today: no new line, no line placed again, and the observer does not wake itself.
      await page.evaluate(() => { window.__nodes = Array.from(document.querySelectorAll('#messagesInner .msg-day-divider')); window.__added = 0; });
      await page.evaluate(() => document.getElementById('messagesInner').appendChild(__row('ember', '2026-12-03T14:29:00+01:00', 'Live-Antwort')));
      await settle(page);
      await settle(page);
      assert.equal(await page.evaluate(() => window.__added), 0, theme + ': a live answer of the same day places no line');
      assert.ok(await page.evaluate(() => window.__nodes.every(n => n.isConnected)
        && document.querySelectorAll('#messagesInner .msg-day-divider').length === window.__nodes.length), theme + ': the lines stay the same nodes');

      // Midnight: one minute later "Heute" is "Gestern", in the chat and in the drawer, drawn once.
      const rendersBefore = await page.evaluate(() => window.__t.renders());
      await page.clock.fastForward('09:31:00'); // 14:30 + 9:31 = 00:01 on 4 December
      await settle(page);
      assert.equal(await page.evaluate(() => window.__t.renders()), rendersBefore + 1, theme + ': the list is drawn again once after midnight');
      assert.deepEqual((await feed(page)).filter(x => x.startsWith('# ')), ['# Montag, 30. November 2026', '# Dienstag, 1. Dezember 2026',
        '# Mittwoch, 2. Dezember 2026', '# Gestern'], theme + ': the lines after midnight');
      assert.deepEqual((await listShape(page)).filter(x => x.startsWith('# ')), ['# Gestern', '# Letzte 7 Tage', '# Letzte 30 Tage',
        '# November 2026', '# Oktober 2026'], theme + ': the drawer after midnight');
      await page.clock.fastForward('00:05:00');
      assert.equal(await page.evaluate(() => window.__t.renders()), rendersBefore + 1, theme + ': and not again on the same day');

      // The archive view has its headings too.
      await page.evaluate(() => { window.__t.state.showArchived = true; window.__t.render(); });
      assert.deepEqual(await listShape(page), ['# Gestern', 'cs_arch1', '# September 2026', 'cs_arch2'], theme + ': the archive view');
      assert.deepEqual(errors, [], theme + ': no page errors');
      await context.close();
    }

    // The reader's place after an older page: the page sets scrollTop itself (like prependOlderRecords),
    // so native scroll anchoring cannot cover the lines that follow; with it on and off.
    for (const mode of ['anchoring on', 'anchoring off']) {
      const extra = '<script>' + ROWS + (mode === 'anchoring off'
        ? `;document.addEventListener('DOMContentLoaded', function () { document.getElementById('messagesArea').style.overflowAnchor = 'none'; });`
        : '') + '</script>';
      const {context, page, errors} = await open(browser, 'light', extra);
      await page.evaluate(() => {
        var inner = document.getElementById('messagesInner');
        var rows = [];
        for (var i = 0; i < 24; i++) rows.push(__row(i % 2 ? 'ember' : 'user', '2026-12-03T09:' + String(10 + i).padStart(2, '0') + ':00+01:00', 'Heute ' + i));
        inner.replaceChildren.apply(inner, rows);
      });
      await settle(page);
      // The rows fade in with a small move (message-arrive, 360 ms); measure once they stand still.
      await page.waitForTimeout(500);
      const before = await page.evaluate(() => {
        var area = document.getElementById('messagesArea');
        area.scrollTop = 600;
        var anchor = Array.from(document.querySelectorAll('#messagesInner .msg-row')).find(r => r.getBoundingClientRect().bottom > area.getBoundingClientRect().top);
        window.__anchor = anchor;
        return anchor.getBoundingClientRect().top;
      });
      // An older page from three other days, placed in front with the compensation prependOlderRecords does.
      await page.evaluate(() => {
        var area = document.getElementById('messagesArea');
        var inner = document.getElementById('messagesInner');
        var height = area.scrollHeight, top = area.scrollTop;
        var part = document.createDocumentFragment();
        ['2026-11-28', '2026-11-29', '2026-11-30'].forEach(function (day) {
          part.appendChild(__row('user', day + 'T10:00:00+01:00', 'Alt ' + day));
          part.appendChild(__row('ember', day + 'T10:01:00+01:00', 'Alt Antwort ' + day));
        });
        inner.insertBefore(part, inner.firstChild);
        area.scrollTop = Math.max(0, area.scrollHeight - height + top);
      });
      await settle(page);
      const after = await page.evaluate(() => window.__anchor.getBoundingClientRect().top);
      assert.equal(await page.$$eval('#messagesInner .msg-day-divider', l => l.length), 4, mode + ': three older days and today');
      assert.ok(Math.abs(after - before) <= 1, `${mode}: the row the reader looked at stays in place (${before} -> ${after})`);
      assert.deepEqual(errors, [], mode + ': no page errors');
      await context.close();
    }

    // A project's chat list (the real renderChats) and "Chat wechseln" (the real module).
    {
      const projectPage = `<!doctype html><html lang="de" data-coreui-theme="light"><head><meta charset="utf-8">${styles}</head>
<body class="app-body project-home-active"><section style="max-width:760px;margin:24px auto"><div id="projectHomeChatList"></div></section>
<script src="/js/coreui-time.js"></script><script>
(function () {
  var current = 'p1';
  var sessions = [
    {id: 'a', title: 'Startseite bauen', project_id: 'p1', updated_at: '${iso('2026-12-03T14:05:00+01:00')}', last_message_preview: 'Ich habe die Navigation angepasst.'},
    {id: 'b', title: 'Datenbank', project_id: 'p1', updated_at: '${iso('2026-12-02T21:40:00+01:00')}', message_count: 4},
    {id: 'c', title: 'Ideen', project_id: 'p1', updated_at: '${iso('2026-11-20T08:00:00+01:00')}', last_message_preview: 'Liste'},
    {id: 'd', title: 'Ohne Zeit', project_id: 'p1', last_message_preview: 'Neu'},
    {id: 'x', title: 'Anderes Projekt', project_id: 'p2', updated_at: '${iso('2026-12-03T14:10:00+01:00')}'}];
  function $(id) { return document.getElementById(id); }
  function dismissFloatingMenu() {} function showFloatingMenu() {} function chatApp() { return null; }
  function post() { return Promise.resolve({}); } function refresh() {} function fail() { return ''; }
${projectHelpers}${projectChats}
  renderChats();
})();
</script></body></html>`;
      const context = await browser.newContext({viewport: {width: 900, height: 600}, locale: 'de-DE', timezoneId: 'Europe/Berlin', deviceScaleFactor: shots ? 2 : 1});
      await context.route('http://coreui.test/**', route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/project.html') return route.fulfill({contentType: 'text/html', body: projectPage});
        const file = path.join(root, decodeURIComponent(url.pathname));
        if (fs.existsSync(file) && fs.statSync(file).isFile()) return route.fulfill({contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file)});
        return route.fulfill({status: 404, body: ''});
      });
      const page = await context.newPage();
      const errors = [];
      page.on('pageerror', e => errors.push(e.message));
      await page.clock.install({time: new Date('2026-12-03T14:30:00+01:00')});
      await page.goto('http://coreui.test/project.html');
      assert.deepEqual(await page.$$eval('#projectHomeChatList .project-chat-result-main', l => l.map(b =>
        Array.from(b.children).map(c => (c.className ? c.className + ':' : '') + c.textContent))), [
        ['Startseite bauen', 'project-chat-result-when:Zuletzt: heute 14:05', 'Ich habe die Navigation angepasst.'],
        ['Datenbank', 'project-chat-result-when:Zuletzt: gestern 21:40', '4 Nachrichten'],
        ['Ideen', 'project-chat-result-when:Zuletzt: 20.11.2026', 'Liste'],
        ['Ohne Zeit', 'Neu']], 'the project chats with their last activity, newest first, only this project');
      const when = await page.$eval('.project-chat-result-when', s => ({size: parseFloat(getComputedStyle(s).fontSize), display: getComputedStyle(s).display}));
      assert.ok(when.size === 12 && when.display === 'block', 'the last activity is a small line of its own ' + JSON.stringify(when));
      if (shots) await page.screenshot({path: path.join(shots, 'time-project-chats.png')});
      assert.deepEqual(errors, [], 'project chats: no page errors');
      await context.close();
    }
    {
      const switchPage = `<!doctype html><html lang="de"><head><meta charset="utf-8"><link rel="stylesheet" href="/css/console.css"><link rel="stylesheet" href="/css/coreui-shortcuts.css"></head><body>
<input id="sidebarControl" type="checkbox" checked><nav id="drawer"><button id="btnNewSession" type="button">Neuer Chat</button></nav>
<button id="btnDrawer" type="button">Menü</button><textarea id="inputMessage"></textarea>
<script>
  window.CoreAIChatApp = {
    active: function () { return {id: 'cs_1', title: 'Planung'}; },
    getSessions: function () { return [
      {id: 'cs_1', title: 'Planung', updated_at: '${iso('2026-12-03T14:05:00+01:00')}'},
      {id: 'cs_2', title: 'Reise nach Rom', pinned: true, updated_at: '${iso('2026-12-02T21:40:00+01:00')}'},
      {id: 'cs_3', title: 'Rezepte', updated_at: '${iso('2026-11-20T12:00:00+01:00')}'},
      {id: 'cs_4', title: 'Neu ohne Zeit'}]; },
    select: function () { return Promise.resolve(); }
  };
</script>
<script src="/js/coreui-time.js"></script><script src="/js/coreui-preferences.js"></script><script src="/js/coreui-send-keys.js"></script>
<script src="/js/coreui-shortcuts.js"></script><script src="/js/coreui-shortcuts-app.js"></script></body></html>`;
      const context = await browser.newContext({viewport: {width: 900, height: 600}, locale: 'de-DE', timezoneId: 'Europe/Berlin', deviceScaleFactor: shots ? 2 : 1});
      await context.route('http://coreui.test/**', route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/switch.html') return route.fulfill({contentType: 'text/html', body: switchPage});
        if (url.pathname.startsWith('/api/')) return route.fulfill({json: {ok: true}});
        const file = path.join(root, decodeURIComponent(url.pathname));
        if (fs.existsSync(file) && fs.statSync(file).isFile()) return route.fulfill({contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file)});
        return route.fulfill({status: 404, body: ''});
      });
      const page = await context.newPage();
      const errors = [];
      page.on('pageerror', e => errors.push(e.message));
      await page.clock.install({time: new Date('2026-12-03T14:30:00+01:00')});
      await page.goto('http://coreui.test/switch.html');
      await page.keyboard.press('Control+K');
      await page.waitForSelector('#chatSwitch:not([hidden])');
      assert.deepEqual(await page.$$eval('#chatSwitchList .sc-switch-item', l => l.map(b => [b.querySelector('span').textContent,
        b.querySelector('small') ? b.querySelector('small').textContent : null])), [
        ['Reise nach Rom', 'Angepinnt · gestern 21:40'], ['Planung', 'Geöffnet · heute 14:05'], ['Rezepte', '20.11.2026'], ['Neu ohne Zeit', null]],
        '"Chat wechseln" shows the last activity next to the state');
      if (shots) await page.screenshot({path: path.join(shots, 'time-chat-switch.png')});
      assert.deepEqual(errors, [], 'chat switch: no page errors');
      await context.close();
    }
  } finally {
    await browser.close();
  }
  console.log('CoreAI interface time: chat list in time groups, day lines in the chat (history, older page, live, midnight, reader position), project chats and chat switch with last activity, wiring OK');
})().catch(error => { console.error('Interface time FAIL: ' + (error && error.message || error)); process.exit(1); });
