// CoreAI 0.8.94: Mara asks before her browser changes anything on a website (the write card).
//   node scripts/browse-write-ui-selftest.cjs              (COREUI_SHOTS=dir keeps screenshots)
// Chromium with the real stylesheets of app.html and the real browser card code of js/console-app.js;
// a fake stream drives it, api/console_browse_write.php is answered by the test and records every request.
// 1. The site card: "Änderungen auf <Seite> erlauben?", the page without its query string, what the
//    permission covers, ERLAUBNIS in the badge, the remaining time. "Erlauben" counts only after the card
//    was visible a moment; then one request with the CSRF header names exactly this pause and request.
// 2. The action card: the verb of the action, the button of the page, every field with what Mara wrote
//    (as text, never markup, never translated, the full length named when the preview is shorter),
//    "Nicht ausführen" and "Schreiben beenden". A double click on "Erlauben" does not confirm the action
//    card that appears in its place. A refused answer says why ("Nichts wurde ausgeführt") and frees the
//    buttons. The card closes when Mara goes on.
// 3. In English: every text of the card is English, the page's own words stay as they are.
// 4. Day and night theme, desktop and phone: readable, nothing wider than the screen, 40 px targets.
// 5. Wiring: the endpoint, the stream, the allowlist, both preflights know this test.
'use strict';
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const shots = process.env.COREUI_SHOTS || '';
const appJs = read('js/console-app.js');
const appHtml = read('app.html');

// --- 5. Wiring --------------------------------------------------------------------------------------------------
for (const file of ['scripts/preflight.sh', 'scripts/preflight-native.sh']) {
  const text = read(file);
  assert.ok(text.includes('  scripts/browse-write-ui-selftest.cjs\n'), file + ' lists this test');
  assert.ok(text.includes('node "$PROJECT_ROOT/scripts/browse-write-ui-selftest.cjs"'), file + ' runs this test');
}
assert.ok(fs.existsSync(path.join(root, 'api/console_browse_write.php')), 'the write endpoint exists');
assert.ok(read('api/console_browse_stream.php').includes('coreui_browse_write_public($kind'), 'the stream sends the write cards');
for (const file of ['config/nginx.conf.template', 'config/runtime/nginx.conf.template']) {
  assert.ok(read(file).includes('|console_browse_write|'), file + ' allows the endpoint');
}

const begin = appJs.indexOf('  // ── Live-Browser-Agentenansicht');
const end = appJs.indexOf('  function consoleMessagesUrl(ses, afterId) {');
assert.ok(begin > 0 && end > begin, 'the browser card code in console-app.js');
const cardCode = appJs.slice(begin, end);
for (const name of ['function postBrowseWrite(', 'function fillWrite(d)', 'function decideWrite(decision)', 'function onWait(d)',
  'function browseWriteError(error)']) assert.ok(cardCode.includes(name), 'cut out whole: ' + name);

const head = appHtml.slice(appHtml.indexOf('<head>'), appHtml.indexOf('</head>'));
const bodyTag = (appHtml.match(/<body\b[^>]*>/) || [])[0];
const styles = (head.match(/<link[^>]+stylesheet[^>]*>/g) || []).filter(link => !/fonts\.googleapis/.test(link)).join('\n');
assert.ok(bodyTag && styles.includes('css/console.css') && styles.includes('css/coreui-theme.css'), 'the real styles of app.html');
const types = {'.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.svg': 'image/svg+xml', '.woff2': 'font/woff2',
  '.jpg': 'image/jpeg', '.webp': 'image/webp'};

const PAGE = (theme, lang) => `<!doctype html><html lang="de" data-coreui-theme="${theme}"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">${styles}
<script>window.CoreUIPreferences = {load: function () { return {uiLanguage: '${lang}'}; }};</script>
<script src="/js/coreui-ui-lang-en.js"></script><script src="/js/coreui-ui-language.js"></script></head>${bodyTag}
<main class="messages-area" id="messagesArea" style="height:100vh;overflow-y:auto"><section class="feed-shell"><div class="messages-inner" id="messagesInner">
<div class="msg-row user"><div class="msg-content"><div class="msg-bubble">Schreib bitte im Forum eine kurze Antwort unter die Regeln.</div></div></div>
<div class="msg-row ember" id="typing"><div class="msg-content"></div></div>
</div></section></main><script src="/card.js"></script></body></html>`;

const CARD = `
var sources = [];
function EventSource(url) { this.url = url; this.h = {}; this.closed = false; sources.push(this); }
EventSource.prototype.addEventListener = function (type, fn) { this.h[type] = fn; };
EventSource.prototype.close = function () { this.closed = true; };
var API_BASE = '/api', BROWSE_IDLE_MS = 720000, uiPreferences = {liveFrameMotion: true, showLiveBrowser: true};
var messagesInner = document.getElementById('messagesInner');
var state = {pendingBySession: {s1: 41}, typingEl: document.getElementById('typing'), thinkingPanelEl: null, pollTimers: {},
  assistantName: 'Mara', csrfToken: 'csrf-test-token'};
function scrollToBottom() {} function showTypingIndicator() {} function clearAgentRun() {} function liveWorkForReply() { return []; }
function rememberLiveWorkEvent(a, b, c, e) { return e; } function isActiveSession() { return true; } function updateActivePendingUi() {}
function setStatus() {} function drainQueuedTurn() {}
` + cardCode + `
openBrowseWindow(77, 's1', true, 41, 'base');
window.__state = state;
window.__emit = function (type, data) { var s = sources[sources.length - 1]; if (s.h[type]) s.h[type]({data: JSON.stringify(data)}); };
`;

// Relative luminance and contrast (WCAG 2.1).
const CONTRAST = `window.__contrast = function (fgEl, bgEl, base) {
  function rgba(c) { var m = c.match(/[\\d.]+/g).map(Number); return {r: m[0], g: m[1], b: m[2], a: m.length > 3 ? m[3] : 1}; }
  function over(top, under) { return {r: top.r * top.a + under.r * (1 - top.a), g: top.g * top.a + under.g * (1 - top.a), b: top.b * top.a + under.b * (1 - top.a), a: 1}; }
  function lum(c) { return [c.r, c.g, c.b].map(function (v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); })
    .reduce(function (s, v, i) { return s + v * [0.2126, 0.7152, 0.0722][i]; }, 0); }
  var chain = []; var el = bgEl;
  while (el && el.nodeType === 1) { chain.unshift(rgba(getComputedStyle(el).backgroundColor)); el = el.parentElement; }
  var bg = rgba(base);
  chain.forEach(function (c) { bg = over(c, bg); });
  var fg = over(rgba(getComputedStyle(fgEl).color), bg);
  var a = lum(fg), b = lum(bg);
  return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
};`;

async function open(browser, theme, viewport, options) {
  const opts = Object.assign({lang: 'de', reply: null}, options || {});
  const context = await browser.newContext({viewport, locale: 'de-DE', deviceScaleFactor: shots ? 2 : 1});
  const requests = [];
  await context.route('http://coreui.test/**', route => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.pathname === '/page.html') return route.fulfill({contentType: 'text/html', body: PAGE(theme, opts.lang)});
    if (url.pathname === '/card.js') return route.fulfill({contentType: 'text/javascript', body: CARD + CONTRAST});
    if (url.pathname === '/api/console_browse_write.php') {
      const body = JSON.parse(request.postData() || '{}');
      requests.push({method: request.method(), csrf: request.headers()['x-coreui-csrf'], body});
      const answer = opts.reply ? opts.reply(body) : null;
      if (answer) return route.fulfill({status: answer.status, contentType: 'application/json', body: JSON.stringify(answer.body)});
      return route.fulfill({status: 200, contentType: 'application/json', body: '{"ok":true,"status":"done"}'});
    }
    if (url.pathname.startsWith('/api/')) return route.fulfill({status: 404, contentType: 'application/json', body: '{"ok":false}'});
    const file = path.join(root, decodeURIComponent(url.pathname));
    if (fs.existsSync(file) && fs.statSync(file).isFile()) {
      return route.fulfill({contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file)});
    }
    return route.fulfill({status: 404, body: ''});
  });
  const page = await context.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.goto('http://coreui.test/page.html');
  await page.evaluate(() => document.fonts.ready);
  return {context, page, errors, requests};
}

const SITE = {seq: 3, kind: 'write_site', write_id: 9, origin: 'https://forum.example', host: 'forum.example', action: '',
  label: 'Regeln | Forum', page: 'https://forum.example/thema/regeln', fields: [], seconds_left: 300};
const COMMIT = {seq: 4, kind: 'write_commit', write_id: 10, origin: 'https://forum.example', host: 'forum.example', action: 'send',
  label: 'Antwort senden', page: 'https://forum.example/thema/regeln',
  fields: [{label: 'Betreff', length: 14, preview: 'Danke für alles'},
    {label: '<img src=x onerror="window.__xss=1">Text', length: 900, preview: 'Löschen bitte nicht übersetzen <b>fett</b>'}],
  seconds_left: 297};
const emitWait = (page, data) => page.evaluate(d => window.__emit('wait', d), data);
const waitFor = async (requests, count, label) => {
  for (let i = 0; i < 60 && requests.length < count; i++) await new Promise(r => setTimeout(r, 50));
  assert.ok(requests.length >= count, label + ': ' + requests.length + ' requests');
};
const look = page => page.evaluate(() => {
  const panel = document.querySelector('.browse-live');
  const q = sel => panel.querySelector(sel);
  const shown = el => !!el && !el.hidden && el.getClientRects().length > 0;
  return {
    badge: q('.browse-live-state').textContent,
    write: shown(q('.browse-live-write')), login: shown(q('.browse-live-login')), veil: shown(q('.browse-live-veil')),
    steer: shown(q('.browse-live-steer')),
    title: q('.browse-write-title').textContent, page: q('.browse-write-page').textContent, text: q('.browse-write-text').textContent,
    target: shown(q('.browse-write-target')) ? q('.browse-write-target').textContent : null,
    fields: shown(q('.browse-write-fields')) ? Array.from(q('.browse-write-fields').children).map(li => li.textContent) : [],
    yes: q('.browse-write-yes').textContent, no: q('.browse-write-no').textContent,
    stop: shown(q('.browse-write-stop')) ? q('.browse-write-stop').textContent : null,
    yesDisabled: q('.browse-write-yes').disabled, noDisabled: q('.browse-write-no').disabled,
    times: Array.from(panel.querySelectorAll('.browse-wait-time')).filter(shown).map(el => el.textContent),
    state: Array.from(panel.querySelectorAll('.browse-person-state')).filter(shown).map(el => el.textContent),
    warn: Array.from(panel.querySelectorAll('.browse-person-state.warn')).some(shown),
    waiting: window.__state.liveBrowse && window.__state.liveBrowse.waiting,
  };
});

(async () => {
  const browser = await chromium.launch();
  try {
    // --- 1. and 2. German, day, desktop ---------------------------------------------------------------------------
    {
      let refuse = null;
      const {context, page, errors, requests} = await open(browser, 'light', {width: 1180, height: 820},
        {reply: body => refuse && refuse(body)});
      await emitWait(page, SITE);
      let g = await look(page);
      assert.ok(g.write && !g.login && !g.veil && !g.steer, 'the site card shows, nothing else');
      assert.equal(g.badge, 'ERLAUBNIS');
      assert.equal(g.title, 'Änderungen auf forum.example erlauben?');
      assert.equal(g.page, 'https://forum.example/thema/regeln');
      assert.equal(g.text, 'Mara möchte auf forum.example Felder ausfüllen und Auswahlen treffen. Was andere sehen (Absenden, '
        + 'Veröffentlichen, Löschen), bestätigst du jedes Mal einzeln. Die Erlaubnis gilt nur für diese Seite und höchstens 30 Minuten.');
      assert.deepEqual([g.target, g.fields, g.yes, g.no, g.stop], [null, [], 'Erlauben', 'Nicht erlauben', null], 'site card: no fields, no stop');
      assert.deepEqual(g.times, ['noch 5:00'], 'the remaining time');
      assert.equal(g.waiting, true, 'the chat knows Mara waits for the person');
      assert.equal(g.yesDisabled, true, '"Erlauben" waits a moment before it counts');
      await page.click('.browse-write-yes', {force: true});
      await page.waitForTimeout(150);
      assert.equal(requests.length, 0, 'a click right after the card appeared sends nothing');
      await page.waitForFunction(() => !document.querySelector('.browse-write-yes').disabled);
      await page.click('.browse-write-yes');
      await waitFor(requests, 1, 'the permission goes out');
      assert.deepEqual(requests[0], {method: 'POST', csrf: 'csrf-test-token',
        body: {session_id: 's1', job_id: 77, seq: 3, write_id: 9, decision: 'allow'}}, 'one request for exactly this pause and request');
      g = await look(page);
      assert.deepEqual(g.state, ['Erlaubt. Mara bereitet die Änderungen vor …']);
      assert.ok(g.yesDisabled && g.noDisabled, 'the card waits for Mara');
      // A double click: the action card appears where "Erlauben" was; the second click does not confirm it.
      await emitWait(page, COMMIT);
      await page.click('.browse-write-yes', {force: true});
      await page.waitForTimeout(150);
      assert.equal(requests.length, 1, 'a click that was meant for the site card does not confirm the action');
      // Even a button some other code enabled early does not count before the moment has passed.
      await page.evaluate(() => { const yes = document.querySelector('.browse-write-yes'); yes.disabled = false; yes.click(); yes.disabled = true; });
      await page.waitForTimeout(150);
      assert.equal(requests.length, 1, 'a confirmation counts only after the card was visible a moment, whatever the button says');
      g = await look(page);
      assert.equal(g.badge, 'BESTÄTIGUNG');
      assert.equal(g.title, 'Senden auf forum.example?');
      assert.equal(g.text, 'Mara führt das genau einmal aus, nur mit diesem Inhalt.');
      assert.equal(g.target, 'Knopf Antwort senden');
      assert.deepEqual(g.fields, ['BetreffDanke für alles',
        '<img src=x onerror="window.__xss=1">TextLöschen bitte nicht übersetzen <b>fett</b>900 Zeichen insgesamt'],
        'every field with what Mara wrote, as text');
      assert.ok(await page.evaluate(() => !window.__xss && !document.querySelector('.browse-write-fields img, .browse-write-fields b')),
        'a field is never markup');
      assert.deepEqual([g.yes, g.no, g.stop], ['Senden', 'Nicht ausführen', 'Schreiben beenden']);
      assert.deepEqual(g.state, [], 'a new card starts without the old state');
      assert.deepEqual(g.times, ['noch 4:57']);
      await page.waitForFunction(() => !document.querySelector('.browse-write-yes').disabled);
      // Refused: the reason, nothing was done, the buttons free again.
      refuse = () => ({status: 409, body: {ok: false, error: 'browse_write_site_gone'}});
      await page.click('.browse-write-yes');
      await waitFor(requests, 2, 'the confirmation goes out');
      assert.deepEqual(requests[1].body, {session_id: 's1', job_id: 77, seq: 4, write_id: 10, decision: 'confirm'});
      await page.waitForFunction(() => Array.from(document.querySelectorAll('.browse-person-state')).some(el => !el.hidden && /vorbei/.test(el.textContent)));
      g = await look(page);
      assert.deepEqual(g.state, ['Die Erlaubnis für diese Seite ist vorbei. Nichts wurde ausgeführt.']);
      assert.ok(g.warn && !g.yesDisabled && !g.noDisabled, 'a warning, and the buttons are free again');
      refuse = () => ({status: 409, body: {ok: false, error: 'browse_write_expired'}});
      await page.click('.browse-write-no');
      await waitFor(requests, 3, 'the denial goes out');
      assert.equal(requests[2].body.decision, 'deny');
      await page.waitForFunction(() => Array.from(document.querySelectorAll('.browse-person-state')).some(el => !el.hidden && /abgelaufen/.test(el.textContent)));
      refuse = null;
      await page.click('.browse-write-stop');
      await waitFor(requests, 4, 'stop goes out');
      assert.deepEqual(requests[3].body, {session_id: 's1', job_id: 77, seq: 4, write_id: 10, decision: 'stop'});
      g = await look(page);
      assert.deepEqual(g.state, ['Schreiben beendet. Mara ändert in diesem Auftrag nichts mehr …']);
      // Mara goes on: the card closes, nothing of it stays.
      await emitWait(page, {kind: null, seq: 4});
      g = await look(page);
      assert.ok(!g.write && g.badge === 'LIVE' && !g.waiting, 'the card closes when Mara goes on');
      assert.ok(await page.evaluate(() => !document.querySelector('.browse-live').textContent.includes('Danke für alles')),
        'what Mara wrote is gone from the page');
      // A refreshed card (every 15 s) keeps the arming and the fields.
      await emitWait(page, Object.assign({}, COMMIT, {seq: 5}));
      await emitWait(page, Object.assign({}, COMMIT, {seq: 5, seconds_left: 280}));
      g = await look(page);
      assert.equal(g.fields.length, 2);
      assert.deepEqual(g.times, ['noch 4:40'], 'the refresh only moves the time');
      for (const [index, action] of ['submit', 'publish', 'save', 'delete', 'upload', 'accept', 'unknown'].entries()) {
        await emitWait(page, Object.assign({}, COMMIT, {seq: 10 + index, action}));
        g = await look(page);
        const verb = {submit: 'Absenden', publish: 'Veröffentlichen', save: 'Speichern', 'delete': 'Löschen', upload: 'Hochladen',
          accept: 'Zustimmen', unknown: 'Ausführen'}[action];
        assert.deepEqual([g.title, g.yes], [verb + ' auf forum.example?', verb], 'the verb of ' + action);
      }
      if (shots) await page.screenshot({path: path.join(shots, 'browse-write-desktop-light.png')});
      assert.deepEqual(errors, []);
      await context.close();
    }

    // --- 3. English ---------------------------------------------------------------------------------------------
    {
      const {context, page, errors, requests} = await open(browser, 'light', {width: 1180, height: 820},
        {lang: 'en', reply: () => ({status: 409, body: {ok: false, error: 'browse_write_not_waiting'}})});
      await emitWait(page, SITE);
      await page.waitForTimeout(100);
      let g = await look(page);
      assert.equal(g.badge, 'PERMISSION');
      assert.equal(g.title, 'Allow changes on forum.example?');
      assert.equal(g.text, 'Mara wants to fill in fields and make choices on forum.example. Anything others see (submitting, publishing, '
        + 'deleting) you confirm one at a time. The permission holds for this site only and for 30 minutes at most.');
      assert.deepEqual([g.yes, g.no], ['Allow', 'Do not allow']);
      assert.deepEqual(g.times, ['5:00 left']);
      await page.waitForFunction(() => !document.querySelector('.browse-write-yes').disabled);
      await page.click('.browse-write-yes');
      await waitFor(requests, 1, 'the permission goes out');
      await page.waitForFunction(() => Array.from(document.querySelectorAll('.browse-person-state')).some(el => !el.hidden && /over/.test(el.textContent)));
      assert.deepEqual((await look(page)).state, ['This request is already over.']);
      await emitWait(page, COMMIT);
      await page.waitForTimeout(100);
      g = await look(page);
      assert.equal(g.badge, 'CONFIRMATION');
      assert.equal(g.title, 'Send on forum.example?');
      assert.equal(g.text, 'Mara does this exactly once, with exactly this content.');
      assert.equal(g.target, 'Button Antwort senden', 'the button of the page keeps its own words');
      assert.deepEqual(g.fields, ['BetreffDanke für alles',
        '<img src=x onerror="window.__xss=1">TextLöschen bitte nicht übersetzen <b>fett</b>900 characters in total'],
        'what Mara wrote stays as written');
      assert.deepEqual([g.yes, g.no, g.stop], ['Send', 'Do not do it', 'Stop writing']);
      for (const [index, [action, title]] of [['submit', 'Submit on forum.example?'], ['delete', 'Delete on forum.example?'],
        ['accept', 'Agree on forum.example?'], ['upload', 'Upload on forum.example?']].entries()) {
        await emitWait(page, Object.assign({}, COMMIT, {seq: 20 + index, action}));
        await page.waitForTimeout(60);
        assert.equal((await look(page)).title, title);
      }
      const german = await page.evaluate(() => {
        const box = document.querySelector('.browse-live-write').cloneNode(true);
        box.querySelectorAll('[data-no-translate]').forEach(el => el.remove());
        return box.textContent;
      });
      assert.ok(!/[äöüÄÖÜß]|\b(?:und|nicht|auf|Knopf|Erlauben|Senden)\b/.test(german), 'no German left on the English card: ' + german);
      assert.deepEqual(errors, []);
      await context.close();
    }

    // --- 4. Day and night, desktop and phone ------------------------------------------------------------------------
    for (const [theme, viewport, base] of [['dark', {width: 1180, height: 820}, 'rgb(12,20,39)'],
      ['light', {width: 390, height: 844}, 'rgb(255,255,255)'], ['dark', {width: 390, height: 844}, 'rgb(12,20,39)']]) {
      const where = theme + ' ' + viewport.width;
      const {context, page, errors} = await open(browser, theme, viewport);
      await emitWait(page, COMMIT);
      await page.waitForFunction(() => !document.querySelector('.browse-write-yes').disabled);
      const box = await page.evaluate(() => {
        const panel = document.querySelector('.browse-live');
        return {overflow: Math.max(panel.scrollWidth - panel.clientWidth, document.scrollingElement.scrollWidth - window.innerWidth),
          targets: Array.from(panel.querySelectorAll('.browse-live-write button'))
            .filter(el => el.getClientRects().length > 0).map(el => { const b = el.getBoundingClientRect(); return [el.className, b.width, b.height]; })};
      });
      assert.ok(box.overflow <= 0, where + ': nothing wider than the screen');
      assert.equal(box.targets.length, 3, where + ': three buttons');
      for (const [name, w, h] of box.targets) assert.ok(h + 0.01 >= 40 && w + 0.01 >= 40, where + ': ' + name + ' is a 40 px target (' + w + 'x' + h + ')');
      for (const sel of ['.browse-write-title', '.browse-write-page', '.browse-write-text', '.browse-write-target span', '.browse-write-label',
        '.browse-write-fields strong', '.browse-write-value', '.browse-write-fields small', '.browse-write-yes', '.browse-write-no',
        '.browse-write-stop']) {
        const ratio = await page.evaluate(([s, b]) => window.__contrast(document.querySelector(s), document.querySelector(s), b), [sel, base]);
        assert.ok(ratio >= 4.5, where + ': ' + sel + ' readable, contrast ' + ratio.toFixed(2));
      }
      if (shots) await page.screenshot({path: path.join(shots, `browse-write-${viewport.width < 500 ? 'phone' : 'desktop'}-${theme}.png`)});
      assert.deepEqual(errors, [], where + ': no page errors');
      await context.close();
    }
  } finally {
    await browser.close();
  }
  console.log('CoreAI browser write card: site permission and single action asked separately, the page\'s words and Mara\'s field contents '
    + 'as text, a confirmation counts only after the card was visible a moment, refusals explained, stop writing, closes when Mara goes on, '
    + 'English, day and night, phone and desktop, wiring OK');
})().catch(error => { console.error('Browser write card FAIL: ' + (error && error.message || error)); process.exit(1); });
