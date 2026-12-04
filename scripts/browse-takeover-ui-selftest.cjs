// CoreAI 0.8.56: the person takes over Mara's browser (login card, "Aktion erforderlich", steering).
//   node scripts/browse-takeover-ui-selftest.cjs              (COREUI_SHOTS=dir keeps screenshots)
// Chromium with the real stylesheets of app.html and the real browser card code of js/console-app.js;
// a fake stream drives it, the input endpoint is answered by the test and records every request.
// 1. Login card: "Bei <Seite> anmelden" with exactly the fields of the page (names as text, never
//    markup), the remaining time, ANMELDUNG in the badge, amber dot. "Anmelden" sends the values once
//    with the CSRF header and empties the fields at once: no value stays anywhere in the page. Nothing
//    filled sends nothing. A refused input says why and frees the buttons again.
// 2. "Aktion erforderlich" over the picture (CAPTCHA, code, passkey) with "Verifizierung abschließen":
//    the large view opens for steering. A click sends its share of the picture, typing in the picture
//    is text (text before Enter), the wheel scrolls, the bar sends text, Enter, Backspace, Tab and
//    scrolling; Escape belongs to the page while steering. "Kontrolle zurückgeben" sends done; when Mara
//    goes on, the large view closes again.
// 3. "Selbst steuern" from the login card sends takeover and opens the steering view.
// 4. A hidden live view (setting off) appears when Mara needs the person and asks only for the newest
//    picture; the answer budget of the chat does not count while the person has the browser.
// 5. Day and night theme, desktop and phone: readable, nothing wider than the screen, 40 px targets.
// 6. Wiring: endpoint, stream (latest, wait), both preflights know this test.
// 7. 0.8.57: "Angemeldet bleiben" (only when offered, never checked by itself), the device may fill the
//    card (username, current-password), the person confirms before their own CoreAI password leaves, the
//    password manager: entries of the site as text, a question before anything is read, the approval
//    sends only manager and entry; the one-time code while steering; keeping a takeover.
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

// --- 6. Wiring --------------------------------------------------------------------------------------------------
for (const file of ['scripts/preflight.sh', 'scripts/preflight-native.sh']) {
  const text = read(file);
  assert.ok(text.includes('  scripts/browse-takeover-ui-selftest.cjs\n'), file + ' lists this test');
  assert.ok(text.includes('node "$PROJECT_ROOT/scripts/browse-takeover-ui-selftest.cjs"'), file + ' runs this test');
}
const stream = read('api/console_browse_stream.php');
assert.ok(stream.includes("bsse_send('wait'") && stream.includes("($_GET['latest'] ?? '') === '1'"),
  'the stream sends wait and can start at the newest picture');
assert.ok(fs.existsSync(path.join(root, 'api/console_browse_input.php')), 'the input endpoint exists');
assert.ok(/var browse = state\.liveBrowse;\n\s+if \(!\(browse && browse\.waiting && String\(browse\.sessionId\) === sessionId\)\) \{\n\s+state\.pollAttemptsBySession\[sessionId\] = Number/.test(appJs),
  'the answer budget does not count while Mara waits for the person');

const begin = appJs.indexOf('  // ── Live-Browser-Agentenansicht');
const end = appJs.indexOf('  function consoleMessagesUrl(ses, afterId) {');
assert.ok(begin > 0 && end > begin, 'the browser card code in console-app.js');
const cardCode = appJs.slice(begin, end);
for (const name of ['function postBrowseInput(', 'function onWait(d)', 'function sendLogin(event)', 'function steerKey(event)',
  'function promote()']) assert.ok(cardCode.includes(name), 'cut out whole: ' + name);

const head = appHtml.slice(appHtml.indexOf('<head>'), appHtml.indexOf('</head>'));
const bodyTag = (appHtml.match(/<body\b[^>]*>/) || [])[0];
const styles = (head.match(/<link[^>]+stylesheet[^>]*>/g) || []).filter(link => !/fonts\.googleapis/.test(link)).join('\n');
assert.ok(bodyTag && styles.includes('css/console.css') && styles.includes('css/coreui-theme.css'), 'the real styles of app.html');
const types = {'.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.svg': 'image/svg+xml', '.woff2': 'font/woff2',
  '.jpg': 'image/jpeg', '.webp': 'image/webp'};

const SITE = `<!doctype html><html><body style="margin:0;font-family:Arial;background:#f0f2f5">
<div style="display:flex;gap:40px;padding:60px 80px"><div style="flex:1"><h1 style="color:#1877f2;font-size:56px;margin:80px 0 10px">sozialnetz</h1>
<p style="font-size:26px;color:#1c1e21">Bleib mit Freunden in Verbindung.</p></div>
<div style="width:396px;background:#fff;border-radius:8px;box-shadow:0 2px 12px rgba(0,0,0,.15);padding:18px;margin-top:40px">
<input style="width:100%;box-sizing:border-box;font-size:17px;padding:14px;border:1px solid #dddfe2;border-radius:6px;margin-bottom:12px" placeholder="E-Mail oder Telefonnummer">
<input type="password" style="width:100%;box-sizing:border-box;font-size:17px;padding:14px;border:1px solid #dddfe2;border-radius:6px;margin-bottom:12px" placeholder="Passwort">
<button style="width:100%;background:#1877f2;color:#fff;border:0;border-radius:6px;font-size:20px;padding:12px;font-weight:bold">Anmelden</button>
</div></div></body></html>`;

const PAGE = theme => `<!doctype html><html lang="de" data-coreui-theme="${theme}"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">${styles}</head>${bodyTag}
<main class="messages-area" id="messagesArea" style="height:100vh;overflow-y:auto"><section class="feed-shell"><div class="messages-inner" id="messagesInner">
<div class="msg-row user"><div class="msg-content"><div class="msg-bubble">Kannst du dich bei sozialnetz anmelden und die eine Zeile im Post ändern?</div></div></div>
<div class="msg-row ember" id="typing"><div class="msg-content"></div></div>
</div></section></main><script src="/card.js"></script></body></html>`;

const CARD = showLive => `
var sources = [];
function EventSource(url) { this.url = url; this.h = {}; this.closed = false; sources.push(this); }
EventSource.prototype.addEventListener = function (type, fn) { this.h[type] = fn; };
EventSource.prototype.close = function () { this.closed = true; };
var API_BASE = '/api', BROWSE_IDLE_MS = 720000, uiPreferences = {liveFrameMotion: true, showLiveBrowser: ${showLive}};
var messagesInner = document.getElementById('messagesInner');
var state = {pendingBySession: {s1: 41}, typingEl: document.getElementById('typing'), thinkingPanelEl: null, pollTimers: {},
  assistantName: 'Mara', csrfToken: 'csrf-test-token'};
function scrollToBottom() {} function showTypingIndicator() {} function clearAgentRun() {} function liveWorkForReply() { return []; }
function rememberLiveWorkEvent(a, b, c, e) { return e; } function isActiveSession() { return true; } function updateActivePendingUi() {}
function setStatus() {} function drainQueuedTurn() {}
` + cardCode + `
openBrowseWindow(77, 's1', true, 41, 'base');
window.__state = state;
window.__sources = sources;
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
  const opts = Object.assign({showLive: true, reply: null, pwmReply: null}, options || {});
  const context = await browser.newContext({viewport, locale: 'de-DE', deviceScaleFactor: shots ? 2 : 1});
  const requests = [];
  const pwmRequests = [];
  await context.route('http://coreui.test/**', route => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.pathname === '/page.html') return route.fulfill({contentType: 'text/html', body: PAGE(theme)});
    if (url.pathname === '/card.js') return route.fulfill({contentType: 'text/javascript', body: CARD(opts.showLive) + CONTRAST});
    if (url.pathname === '/api/console_browse_input.php') {
      const body = JSON.parse(request.postData() || '{}');
      const entry = {method: request.method(), csrf: request.headers()['x-coreui-csrf'], body};
      // The times stay out of the comparisons of the request itself.
      Object.defineProperty(entry, 'arrived', {value: Date.now(), enumerable: false});
      Object.defineProperty(entry, 'answered', {value: 0, writable: true, enumerable: false});
      requests.push(entry);
      const finish = () => {
        entry.answered = Date.now();
        const answer = opts.reply ? opts.reply(body) : null;
        if (answer) return route.fulfill({status: answer.status, contentType: 'application/json', body: JSON.stringify(answer.body)});
        return route.fulfill({status: 202, contentType: 'application/json', body: '{"ok":true}'});
      };
      // Text takes a moment on the server: what the person does next must wait for it (order).
      if (body.kind === 'text') return new Promise(resolve => setTimeout(resolve, 400)).then(finish);
      return finish();
    }
    if (url.pathname === '/api/console_browse_pwm.php') {
      const body = JSON.parse(request.postData() || '{}');
      pwmRequests.push({method: request.method(), csrf: request.headers()['x-coreui-csrf'], body});
      const answer = opts.pwmReply ? opts.pwmReply(body) : null;
      if (answer) return route.fulfill({status: answer.status, contentType: 'application/json', body: JSON.stringify(answer.body)});
      return route.fulfill({status: 202, contentType: 'application/json', body: '{"ok":true}'});
    }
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
  return {context, page, errors, requests, pwmRequests};
}

async function frame(page, b64) {
  await page.evaluate(b => {
    window.__frameId = (window.__frameId || 0) + 1;
    window.__emit('frame', {id: window.__frameId, step: 2, b64: b, cx: 640, cy: 420, vw: 1280, vh: 800, click: false,
      url: 'https://sozialnetz.example/login', label: 'Anmeldung bei sozialnetz.example'});
  }, b64);
  await page.waitForFunction(() => document.querySelector('.browse-live-shot.ready'));
  await page.waitForTimeout(300);
}

const LOGIN = {seq: 1, kind: 'login', host: 'sozialnetz.example', title: 'Anmelden | sozialnetz', reason: 'login', note: '',
  fields: [{n: '1', type: 'email', label: 'E-Mail oder Telefonnummer'}, {n: '2', type: 'password', label: 'Passwort'}],
  seconds_left: 600};
const VERIFY = {seq: 2, kind: 'verify', host: 'pruefung.example', title: 'Kurze Prüfung', reason: 'captcha', note: '', fields: [],
  seconds_left: 597};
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
    classes: panel.className, badge: q('.browse-live-state').textContent,
    login: shown(q('.browse-live-login')), veil: shown(q('.browse-live-veil')), steer: shown(q('.browse-live-steer')),
    title: q('.browse-login-title').textContent, site: q('.browse-login-site').textContent,
    safe: q('.browse-login-safe').textContent,
    labels: Array.from(panel.querySelectorAll('.browse-login-field span')).map(el => el.textContent),
    types: Array.from(panel.querySelectorAll('.browse-login-field input')).map(el => el.type),
    times: Array.from(panel.querySelectorAll('.browse-wait-time')).filter(shown).map(el => el.textContent),
    veilText: q('.browse-veil-text').textContent,
    state: Array.from(panel.querySelectorAll('.browse-person-state')).filter(shown).map(el => el.textContent),
    overlay: !!panel.closest('.browse-live-overlay'),
    stageRole: q('.browse-live-stage').getAttribute('role'),
    stageFocused: document.activeElement === q('.browse-live-stage'),
    waiting: window.__state.liveBrowse && window.__state.liveBrowse.waiting,
    goDisabled: q('.browse-login-go').disabled,
    dot: getComputedStyle(q('.browse-live-dot')).backgroundColor,
    amb: getComputedStyle(document.documentElement).getPropertyValue('--amb').trim(),
    skip: q('.browse-steer-skip').textContent,
  };
});
const hexToRgb = hex => {
  const m = hex.replace('#', '').match(/../g).map(h => parseInt(h, 16));
  return `rgb(${m[0]}, ${m[1]}, ${m[2]})`;
};

(async () => {
  const browser = await chromium.launch();
  try {
    const site = await browser.newPage({viewport: {width: 1280, height: 800}});
    await site.setContent(SITE);
    const picture = (await site.screenshot({type: 'jpeg', quality: 60})).toString('base64');
    await site.close();

    // --- 1. Login card ------------------------------------------------------------------------------------------------
    {
      const {context, page, errors, requests} = await open(browser, 'light', {width: 1180, height: 820});
      await frame(page, picture);
      await emitWait(page, Object.assign({}, LOGIN, {fields: LOGIN.fields.concat([{n: '3', type: 'text', label: '<img src=x onerror="window.__xss=1">Code'}])}));
      let g = await look(page);
      assert.ok(g.login && !g.veil && !g.steer, 'the login card shows, nothing else');
      assert.equal(g.title, 'Bei sozialnetz.example anmelden');
      assert.equal(g.site, 'S', 'the first letter of the site');
      assert.equal(g.safe, 'Verschlüsselt direkt an den Browser. Mara liest nicht mit.');
      assert.deepEqual(g.labels, ['E-Mail oder Telefonnummer', 'Passwort', '<img src=x onerror="window.__xss=1">Code'],
        'exactly the fields of the page, names as text');
      assert.deepEqual(g.types, ['email', 'password', 'text'], 'the kinds of the fields');
      assert.ok(await page.evaluate(() => !window.__xss && !document.querySelector('.browse-login-field img')), 'a field name is never markup');
      assert.deepEqual(g.times, ['noch 10:00'], 'the remaining time');
      assert.equal(g.badge, 'ANMELDUNG');
      assert.equal(g.dot, hexToRgb(g.amb), 'the live dot turns amber while Mara waits for the person');
      assert.equal(g.waiting, true, 'the chat knows Mara waits for the person');
      assert.ok(await page.evaluate(() => /person/.test(document.querySelector('.browse-live').className)));
      await emitWait(page, Object.assign({}, LOGIN, {seconds_left: 585}));
      g = await look(page);
      assert.deepEqual(g.times, ['noch 9:45'], 'the refresh every 15 s only moves the time');
      assert.equal(g.labels.length, 3, 'the refresh keeps the fields of the pause (and what is typed in them)');
      // Nothing filled: nothing goes out, the first field gets the focus.
      await page.click('.browse-login-go');
      await page.waitForTimeout(150);
      assert.equal(requests.length, 0, 'an empty card sends nothing');
      assert.ok(await page.evaluate(() => document.activeElement === document.querySelector('.browse-login-field input')),
        'the first field gets the focus');
      // Filled: once, with the CSRF header, and the fields are empty at once.
      await page.fill('.browse-login-field input[type=email]', 'mara@example.org');
      await page.fill('.browse-login-field input[type=password]', 'Sehr-Geheim-42');
      await page.click('.browse-login-go');
      await waitFor(requests, 1, 'the login goes out');
      assert.deepEqual(requests[0], {method: 'POST', csrf: 'csrf-test-token',
        body: {session_id: 's1', job_id: 77, seq: 1, kind: 'login', fields: {1: 'mara@example.org', 2: 'Sehr-Geheim-42', 3: ''}}},
        'one request with the values of exactly this pause');
      g = await look(page);
      assert.ok(await page.evaluate(() => Array.from(document.querySelectorAll('.browse-login-field input')).every(i => i.value === '')),
        'the fields are empty right after sending');
      assert.ok(await page.evaluate(() => !document.documentElement.outerHTML.includes('Sehr-Geheim-42')
        && !document.documentElement.outerHTML.includes('mara@example.org')), 'no value stays in the page');
      assert.equal(g.goDisabled, true, 'the card waits for Mara');
      assert.deepEqual(g.state, ['Übergebe die Anmeldung an den Browser …']);
      await page.click('.browse-login-go', {force: true}).catch(() => {});
      await page.waitForTimeout(120);
      assert.equal(requests.length, 1, 'sent once');
      // Mara goes on: the card closes.
      await emitWait(page, {kind: null, seq: 1});
      g = await look(page);
      assert.ok(!g.login && !g.veil && !g.steer && g.badge === 'LIVE' && g.waiting === false, 'the card closes when Mara goes on');
      // The same site asks again after a failed login.
      await emitWait(page, Object.assign({}, LOGIN, {seq: 3, note: 'again'}));
      assert.equal(await page.textContent('.browse-login-note'), 'Die letzte Anmeldung hat nicht geklappt. Prüfe deine Angaben.');
      await page.click('.browse-login-skip');
      await waitFor(requests, 2, 'skip goes out');
      assert.deepEqual(requests[1].body, {session_id: 's1', job_id: 77, seq: 3, kind: 'skip'}, 'without login');
      assert.deepEqual((await look(page)).state, ['Mara macht ohne Anmeldung weiter …']);
      assert.deepEqual(errors, [], 'login card: no page errors');
      await context.close();
    }

    // A refused input says why and frees the card.
    {
      const {context, page, errors, requests} = await open(browser, 'light', {width: 1180, height: 820},
        {reply: () => ({status: 409, body: {ok: false, error: 'browse_not_waiting'}})});
      await frame(page, picture);
      await emitWait(page, LOGIN);
      await page.fill('.browse-login-field input[type=password]', 'Sehr-Geheim-42');
      await page.click('.browse-login-go');
      await waitFor(requests, 1, 'the refused login');
      await page.waitForFunction(() => !document.querySelector('.browse-login-go').disabled);
      const g = await look(page);
      assert.deepEqual(g.state, ['Die Pause ist schon vorbei.'], 'the reason, in words');
      assert.ok(await page.evaluate(() => document.querySelector('.browse-login-state').classList.contains('warn')));
      assert.ok(await page.evaluate(() => !document.documentElement.outerHTML.includes('Sehr-Geheim-42')), 'still no value in the page');
      assert.deepEqual(errors, []);
      await context.close();
    }

    // --- 2. "Aktion erforderlich" and steering -----------------------------------------------------------------------
    {
      const {context, page, errors, requests} = await open(browser, 'light', {width: 1180, height: 820});
      await frame(page, picture);
      await emitWait(page, VERIFY);
      let g = await look(page);
      assert.ok(g.veil && !g.login && !g.steer, '"Aktion erforderlich" over the picture');
      assert.equal(await page.textContent('.browse-veil-title'), 'Aktion erforderlich');
      assert.equal(g.veilText, 'pruefung.example möchte prüfen, ob hier ein Mensch ist.');
      assert.equal(g.badge, 'AKTION');
      assert.equal(g.stageRole, null, 'the picture is no button while its own buttons lie on it');
      assert.deepEqual(g.times, ['noch 9:57']);
      if (shots) await page.screenshot({path: path.join(shots, 'browse-verify-light.png')});
      for (const [seq, reason, text] of [[20, 'code', 'pruefung.example fragt nach einem Bestätigungscode.'],
        [21, 'passkey', 'pruefung.example möchte einen Passkey.']]) {
        await emitWait(page, Object.assign({}, VERIFY, {seq, reason}));
        assert.equal((await look(page)).veilText, text, reason);
      }
      await emitWait(page, VERIFY);
      await page.click('.browse-veil-go');
      g = await look(page);
      assert.ok(g.overlay && g.steer && !g.veil, '"Verifizierung abschließen" opens the large view for steering');
      assert.equal(g.badge, 'DU STEUERST');
      assert.equal(g.stageRole, 'application', 'the picture takes clicks and keys');
      assert.ok(g.stageFocused, 'the focus is in the picture');
      assert.equal(g.skip, 'Ohne Prüfung weiter');
      assert.equal(requests.length, 0, 'opening the view sends nothing');
      if (shots) await page.screenshot({path: path.join(shots, 'browse-steer-light.png')});
      // A click: its share of the picture.
      const box = await page.evaluate(() => { const b = document.querySelector('.browse-live-shot').getBoundingClientRect(); return {x: b.x, y: b.y, w: b.width, h: b.height}; });
      await page.mouse.click(box.x + box.w * 0.25, box.y + box.h * 0.75);
      await waitFor(requests, 1, 'the click');
      assert.equal(requests[0].body.kind, 'click');
      assert.ok(Math.abs(requests[0].body.x - 0.25) < 0.01 && Math.abs(requests[0].body.y - 0.75) < 0.01,
        'the share of the picture: ' + JSON.stringify(requests[0].body));
      assert.equal(requests[0].body.seq, 2);
      // Typing in the picture is text; Enter follows the text.
      await page.keyboard.type('ab1');
      await page.keyboard.press('Enter');
      await waitFor(requests, 3, 'text and Enter');
      assert.deepEqual(requests.slice(1, 3).map(r => r.body.kind === 'text' ? 'text:' + r.body.text : 'key:' + r.body.key),
        ['text:ab1', 'key:Enter'], 'text before Enter');
      assert.ok(requests[1].answered > 0 && requests[2].arrived >= requests[1].answered,
        'Enter leaves only after the text has arrived (one input after the other)');
      // The wheel scrolls the page.
      await page.mouse.move(box.x + box.w / 2, box.y + box.h / 2);
      await page.mouse.wheel(0, 300);
      await waitFor(requests, 4, 'the wheel');
      assert.ok(requests[3].body.kind === 'scroll' && requests[3].body.dy > 0, 'scroll down: ' + JSON.stringify(requests[3].body));
      // Escape belongs to the page: the view stays open.
      await page.focus('.browse-live-stage');
      await page.keyboard.press('Escape');
      await waitFor(requests, 5, 'Escape');
      assert.equal(requests[4].body.key, 'Escape');
      assert.ok((await look(page)).overlay, 'Escape does not close the view while the person steers');
      // The bar.
      await page.fill('.browse-steer-text', '123456');
      await page.press('.browse-steer-text', 'Enter');
      await waitFor(requests, 6, 'bar text');
      assert.deepEqual(requests[5].body, {session_id: 's1', job_id: 77, seq: 2, kind: 'text', text: '123456'});
      assert.equal(await page.inputValue('.browse-steer-text'), '', 'the bar is empty after sending');
      for (const [sel, want] of [['[data-browse-key="Enter"]', {kind: 'key', key: 'Enter'}], ['[data-browse-key="Backspace"]', {kind: 'key', key: 'Backspace'}],
        ['[data-browse-key="Tab"]', {kind: 'key', key: 'Tab'}], ['[data-browse-scroll="-600"]', {kind: 'scroll', dy: -600}],
        ['[data-browse-scroll="600"]', {kind: 'scroll', dy: 600}]]) {
        const before = requests.length;
        await page.click('.browse-live-steer ' + sel);
        await waitFor(requests, before + 1, sel);
        const body = requests[requests.length - 1].body;
        assert.deepEqual(Object.fromEntries(Object.entries(body).filter(([k]) => k === 'kind' || k === 'key' || k === 'dy')), want, sel);
      }
      // Ctrl+C in the picture stays with the own browser.
      const beforeCopy = requests.length;
      await page.focus('.browse-live-stage');
      await page.keyboard.press('Control+c');
      await page.waitForTimeout(450);
      assert.equal(requests.length, beforeCopy, 'shortcuts are not sent');
      await page.click('.browse-steer-done');
      await waitFor(requests, beforeCopy + 1, 'done');
      assert.equal(requests[requests.length - 1].body.kind, 'done');
      assert.deepEqual((await look(page)).state, ['Du gibst die Kontrolle zurück …']);
      await emitWait(page, {kind: null, seq: 2});
      g = await look(page);
      assert.ok(!g.overlay && !g.steer && !g.veil && g.badge === 'LIVE', 'the view closes again when Mara goes on');
      assert.equal(g.stageRole, 'button', 'the picture is a button again');
      assert.ok(requests.every(r => r.csrf === 'csrf-test-token' && r.method === 'POST'), 'every input with the CSRF header');
      assert.deepEqual(errors, [], 'steering: no page errors');
      await context.close();
    }

    // --- 3. "Selbst steuern" from the login card ---------------------------------------------------------------------
    {
      const {context, page, errors, requests} = await open(browser, 'light', {width: 1180, height: 820});
      await frame(page, picture);
      await emitWait(page, LOGIN);
      await page.fill('.browse-login-field input[type=password]', 'Sehr-Geheim-42');
      await page.click('.browse-login-self');
      await waitFor(requests, 1, 'takeover');
      assert.deepEqual(requests[0].body, {session_id: 's1', job_id: 77, seq: 1, kind: 'takeover'}, 'takeover, without any value');
      let g = await look(page);
      assert.ok(g.overlay && g.steer && !g.login, 'the steering view opens');
      assert.equal(g.skip, 'Ohne Anmeldung weiter');
      assert.ok(await page.evaluate(() => !document.documentElement.outerHTML.includes('Sehr-Geheim-42')
        && !document.querySelector('.browse-login-field')), 'the card forgets what was typed');
      await emitWait(page, Object.assign({}, LOGIN, {kind: 'takeover', reason: 'person', fields: []}));
      g = await look(page);
      assert.ok(g.overlay && g.steer && g.badge === 'DU STEUERST', 'the worker confirms the takeover');
      await page.click('.browse-live-size');
      g = await look(page);
      assert.ok(!g.overlay && g.steer, 'the person may make the view small; the bar stays');
      await page.click('.browse-steer-skip');
      await waitFor(requests, 2, 'skip from the bar');
      assert.equal(requests[1].body.kind, 'skip');
      assert.deepEqual(errors, []);
      await context.close();
    }

    // --- 4. A hidden live view appears when Mara needs the person ----------------------------------------------------
    {
      const {context, page, errors} = await open(browser, 'light', {width: 1180, height: 820}, {showLive: false});
      assert.ok(await page.evaluate(() => !document.querySelector('.browse-live') && /steps_only=1/.test(window.__sources[0].url)),
        'the live view is hidden by the setting');
      await emitWait(page, LOGIN);
      await page.waitForTimeout(80);
      const g = await look(page);
      assert.ok(g.login && g.title === 'Bei sozialnetz.example anmelden', 'the card appears with the login');
      const urls = await page.evaluate(() => window.__sources.map(s => s.url + (s.closed ? ' closed' : '')));
      assert.equal(urls.length, 2, 'one new stream: ' + urls.join(' | '));
      assert.ok(/ closed$/.test(urls[0]) && !/steps_only/.test(urls[1]) && /&latest=1$/.test(urls[1]),
        'the new stream brings pictures, beginning with the newest: ' + urls[1]);
      assert.equal(await page.evaluate(() => document.querySelectorAll('.browse-live').length), 1, 'one card');
      assert.deepEqual(errors, []);
      await context.close();
    }

    // --- 5. Night theme and phone ------------------------------------------------------------------------------------
    for (const [theme, viewport, base] of [['dark', {width: 1180, height: 820}, 'rgb(12,20,39)'],
      ['light', {width: 390, height: 844}, 'rgb(255,255,255)'], ['dark', {width: 390, height: 844}, 'rgb(12,20,39)']]) {
      const {context, page, errors} = await open(browser, theme, viewport);
      const where = theme + ' ' + viewport.width;
      await frame(page, picture);
      await emitWait(page, LOGIN);
      const sizes = await page.evaluate(() => {
        const panel = document.querySelector('.browse-live');
        return {
          panelOverflow: panel.scrollWidth - panel.clientWidth,
          pageOverflow: document.scrollingElement.scrollWidth - window.innerWidth,
          // 0.8.57: options the card does not offer here (password manager, confirmation) stay hidden and are no targets.
          targets: Array.from(panel.querySelectorAll('.browse-live-login button, .browse-login-field input'))
            .filter(el => el.getClientRects().length > 0)
            .map(el => { const b = el.getBoundingClientRect(); return [el.className || el.type, b.width, b.height]; }),
          inputFont: parseFloat(getComputedStyle(panel.querySelector('.browse-login-field input')).fontSize),
        };
      });
      assert.ok(sizes.panelOverflow <= 0 && sizes.pageOverflow <= 0, where + ': nothing wider than the screen');
      assert.ok(['browse-login-self', 'browse-login-go'].every(c => sizes.targets.some(([name]) => String(name).split(' ').includes(c)))
        && sizes.targets.filter(([name]) => name === 'text' || name === 'password' || name === 'email').length >= 2,
        where + ': the fields and both buttons are shown: ' + sizes.targets.map(t => t[0]).join(', '));
      for (const [name, w, h] of sizes.targets) assert.ok(h + 0.01 >= 40 && w + 0.01 >= 40, where + ': ' + name + ' is a 40 px target (' + w + 'x' + h + ')');
      if (viewport.width < 500) assert.ok(sizes.inputFont >= 16, where + ': 16 px text in the fields (no zoom on a phone)');
      for (const sel of ['.browse-login-title', '.browse-login-safe', '.browse-login-field span', '.browse-login-self', '.browse-login-go',
        '.browse-wait-time']) {
        const ratio = await page.evaluate(([s, b]) => window.__contrast(document.querySelector(s), document.querySelector(s), b), [sel, base]);
        assert.ok(ratio >= 4.5, where + ': ' + sel + ' readable, contrast ' + ratio.toFixed(2));
      }
      if (shots) await page.screenshot({path: path.join(shots, `browse-login-${viewport.width < 500 ? 'phone' : 'desktop'}-${theme}.png`), fullPage: false});
      await emitWait(page, {kind: null, seq: 1});
      await emitWait(page, VERIFY);
      for (const sel of ['.browse-veil-title', '.browse-veil-text', '.browse-veil-go', '.browse-veil-skip']) {
        const ratio = await page.evaluate(([s, b]) => window.__contrast(document.querySelector(s), document.querySelector(s), b), [sel, base]);
        assert.ok(ratio >= 4.5, where + ': ' + sel + ' readable, contrast ' + ratio.toFixed(2));
      }
      await page.click('.browse-veil-go');
      const steer = await page.evaluate(() => {
        const panel = document.querySelector('.browse-live');
        const b = panel.getBoundingClientRect();
        const s = panel.querySelector('.browse-live-stage').getBoundingClientRect();
        return {left: b.left, right: b.right, top: b.top, bottom: b.bottom, ratio: s.width / s.height,
          targets: Array.from(panel.querySelectorAll('.browse-live-steer button, .browse-steer-text'))
            .filter(el => el.getClientRects().length > 0)
            .map(el => { const r = el.getBoundingClientRect(); return [el.className || el.getAttribute('data-browse-key') || el.getAttribute('data-browse-scroll'), r.width, r.height]; })};
      });
      assert.ok(steer.left >= 0 && steer.right <= viewport.width + 0.5, where + ': the steering view fits the width');
      assert.ok(Math.abs(steer.ratio - 1.6) < 0.01, where + ': the picture keeps 16:10 while steering');
      for (const [name, w, h] of steer.targets) assert.ok(h + 0.01 >= 40 && w + 0.01 >= 40, where + ': ' + name + ' is a 40 px target (' + w + 'x' + h + ')');
      for (const sel of ['.browse-steer-hint', '.browse-steer-note', '.browse-steer-done', '.browse-steer-send']) {
        const ratio = await page.evaluate(([s, b]) => window.__contrast(document.querySelector(s), document.querySelector(s), b), [sel, base]);
        assert.ok(ratio >= 4.5, where + ': ' + sel + ' readable, contrast ' + ratio.toFixed(2));
      }
      if (shots) await page.screenshot({path: path.join(shots, `browse-steer-${viewport.width < 500 ? 'phone' : 'desktop'}-${theme}.png`)});
      assert.deepEqual(errors, [], where + ': no page errors');
      await context.close();
    }

    // --- 7. 0.8.57: keeping a sign-in, the own CoreAI password, the password manager -----------------------------
    {
      const replies = [];
      const entries = [
        {manager: 1, manager_name: 'Mein Tresor', ref: '11111111-1111-4111-8111-111111111111', title: 'Konto bei sozialnetz', account: 'ma•••@example.org'},
        {manager: 2, manager_name: '1Password', ref: 'v:i', title: '<img src=x onerror="window.__xss=2">Zweitkonto', account: ''},
      ];
      const {context, page, errors, requests, pwmRequests} = await open(browser, 'light', {width: 1180, height: 820}, {
        reply: () => replies.shift() || null,
        pwmReply: body => body.action === 'list'
          ? {status: 200, body: {ok: true, site: 'sozialnetz.example', entries, problems: [{manager: 3, manager_name: 'Büro', error: 'pwm_locked'}]}}
          : (replies.length ? replies.shift() : null),
      });
      await frame(page, picture);
      const shown = sel => page.evaluate(s => Array.from(document.querySelectorAll(s)).some(el => !el.hidden && el.getClientRects().length > 0), sel);
      // Offered only when the server says so.
      await emitWait(page, LOGIN);
      assert.equal(await shown('.browse-login-keep'), false, 'no "Angemeldet bleiben" when keeping is not offered (guest, no migration)');
      assert.equal(await shown('.browse-login-pwm'), false, 'no password manager button without a connected manager');
      await emitWait(page, Object.assign({}, LOGIN, {seq: 4, remember: true, managers: 2}));
      assert.equal(await shown('.browse-login-keep'), true, '"Angemeldet bleiben" is offered');
      assert.equal(await page.isChecked('.browse-login-remember'), false, 'and never checked by itself');
      assert.equal(await shown('.browse-login-pwm'), true, 'the password manager button is there');
      assert.equal(await page.textContent('.browse-login-keep'), 'Angemeldet bleiben');
      assert.equal(await page.textContent('.browse-login-pwm'), 'Passwortmanager');
      const fill = await page.evaluate(() => Array.from(document.querySelectorAll('.browse-login-field input'))
        .map(i => [i.type, i.getAttribute('autocomplete'), i.name]));
      assert.deepEqual(fill, [['email', 'username', 'username'], ['password', 'current-password', 'password']],
        'the device may fill name and password into the card');
      assert.equal(await page.getAttribute('.browse-login-form', 'autocomplete'), 'on');
      // The own CoreAI password: the server asks, the person confirms.
      replies.push({status: 409, body: {ok: false, error: 'browse_login_own_password'}});
      await page.check('.browse-login-remember');
      await page.fill('.browse-login-field input[type=email]', 'mara@example.org');
      await page.fill('.browse-login-field input[type=password]', 'Mein-CoreAI-Passwort');
      await page.click('.browse-login-go');
      await waitFor(requests, 1, 'the login goes out');
      assert.deepEqual(requests[0].body, {session_id: 's1', job_id: 77, seq: 4, kind: 'login', remember: true,
        fields: {1: 'mara@example.org', 2: 'Mein-CoreAI-Passwort'}}, '"Angemeldet bleiben" travels with the login');
      await page.waitForFunction(() => !document.querySelector('.browse-login-own').hidden);
      assert.equal(await page.textContent('.browse-login-own-text'), 'Das ist dein CoreAI-Passwort. Soll es wirklich an sozialnetz.example gehen?');
      assert.ok(await page.evaluate(() => !document.documentElement.outerHTML.includes('Mein-CoreAI-Passwort')
        && Array.from(document.querySelectorAll('.browse-login-field input')).every(i => i.value === '')), 'no value is in the page meanwhile');
      assert.ok(await page.evaluate(() => document.activeElement === document.querySelector('.browse-login-own-yes')), 'the question has the focus');
      await page.click('.browse-login-own-yes');
      await waitFor(requests, 2, 'confirmed');
      assert.deepEqual(requests[1].body, {session_id: 's1', job_id: 77, seq: 4, kind: 'login', remember: true, own_password_ok: true,
        fields: {1: 'mara@example.org', 2: 'Mein-CoreAI-Passwort'}}, 'sent again only after the confirmation');
      assert.equal(await shown('.browse-login-own'), false, 'the question closes');
      // "Abbrechen" sends nothing.
      await emitWait(page, Object.assign({}, LOGIN, {seq: 5, remember: true, managers: 2}));
      replies.push({status: 409, body: {ok: false, error: 'browse_login_own_password'}});
      await page.fill('.browse-login-field input[type=email]', 'mara@example.org');
      await page.fill('.browse-login-field input[type=password]', 'Mein-CoreAI-Passwort');
      await page.click('.browse-login-go');
      await waitFor(requests, 3, 'the second login goes out');
      await page.waitForFunction(() => !document.querySelector('.browse-login-own').hidden);
      await page.click('.browse-login-own-no');
      await page.waitForTimeout(200);
      assert.equal(requests.length, 3, '"Abbrechen" sends nothing');
      assert.equal(await page.isDisabled('.browse-login-go'), false, 'the card is free again');
      assert.deepEqual((await look(page)).state, ['Nicht gesendet.']);
      // The password manager: entries of the site as text, a question, then only manager and entry go out.
      await emitWait(page, Object.assign({}, LOGIN, {seq: 6, remember: true, managers: 2}));
      await page.click('.browse-login-pwm');
      await page.waitForFunction(() => document.querySelectorAll('.browse-live-login .browse-pwm-entry').length === 2);
      assert.deepEqual(pwmRequests[0].body, {session_id: 's1', job_id: 77, seq: 6, action: 'list'}, 'the list of this pause');
      assert.equal(pwmRequests[0].csrf, 'csrf-test-token');
      const listed = await page.evaluate(() => Array.from(document.querySelectorAll('.browse-live-login .browse-pwm-entry'))
        .map(b => [b.querySelector('strong').textContent, b.querySelector('small').textContent]));
      assert.deepEqual(listed, [['Konto bei sozialnetz', 'ma•••@example.org · Mein Tresor'],
        ['<img src=x onerror="window.__xss=2">Zweitkonto', '1Password']], 'title, start of the name and manager, as text');
      assert.ok(await page.evaluate(() => !window.__xss && !document.querySelector('.browse-pwm img')), 'an entry title is never markup');
      assert.equal(await page.textContent('.browse-live-login .browse-pwm-state'),
        'Büro: Der Passwortmanager ist gesperrt. Entsperre ihn und versuche es noch einmal.', 'a manager that could not answer is named');
      assert.equal(await shown('.browse-live-login .browse-pwm-confirm'), false, 'nothing is read before a choice');
      await page.check('.browse-login-remember');
      await page.click('.browse-live-login .browse-pwm-entry >> nth=0');
      assert.equal(await page.textContent('.browse-live-login .browse-pwm-question'),
        'Anmeldung bei sozialnetz.example mit „Konto bei sozialnetz“ ausfüllen? Die Werte gehen verschlüsselt direkt an den Browser.');
      assert.equal(await page.getAttribute('.browse-live-login .browse-pwm-entry >> nth=0', 'aria-pressed'), 'true');
      if (shots) await page.screenshot({path: path.join(shots, 'browse-login-pwm-desktop-light.png')});
      const sizes = await page.evaluate(() => Array.from(document.querySelectorAll('.browse-live-login button, .browse-login-keep'))
        .filter(el => el.getClientRects().length > 0).map(el => { const b = el.getBoundingClientRect(); return [el.className, b.width, b.height]; }));
      for (const [name, w, h] of sizes) assert.ok(h + 0.01 >= 40 && w + 0.01 >= 40, 'light 1180: ' + name + ' is a 40 px target (' + w + 'x' + h + ')');
      for (const sel of ['.browse-login-keep span', '.browse-live-login .browse-pwm-question', '.browse-live-login .browse-pwm-entry strong',
        '.browse-live-login .browse-pwm-entry small', '.browse-live-login .browse-pwm-yes', '.browse-live-login .browse-pwm-state']) {
        const ratio = await page.evaluate(([s, b]) => window.__contrast(document.querySelector(s), document.querySelector(s), b), [sel, 'rgb(255,255,255)']);
        assert.ok(ratio >= 4.5, 'light 1180: ' + sel + ' readable, contrast ' + ratio.toFixed(2));
      }
      await page.click('.browse-live-login .browse-pwm-yes');
      await page.waitForFunction(() => document.querySelector('.browse-login-go').disabled);
      for (let i = 0; i < 40 && pwmRequests.length < 2; i++) await page.waitForTimeout(50);
      assert.deepEqual(pwmRequests[1].body, {session_id: 's1', job_id: 77, seq: 6, action: 'fill', manager: 1,
        ref: '11111111-1111-4111-8111-111111111111', remember: true}, 'the approval sends manager and entry only');
      assert.equal(await shown('.browse-live-login .browse-pwm'), false, 'the choice closes');
      // A refusal says why and frees the card.
      await emitWait(page, Object.assign({}, LOGIN, {seq: 7, remember: true, managers: 2}));
      replies.push({status: 409, body: {ok: false, error: 'pwm_entry_wrong_site'}});
      await page.click('.browse-login-pwm');
      await page.waitForFunction(() => document.querySelectorAll('.browse-live-login .browse-pwm-entry').length === 2);
      await page.click('.browse-live-login .browse-pwm-entry >> nth=1');
      await page.click('.browse-live-login .browse-pwm-yes');
      await page.waitForFunction(() => !document.querySelector('.browse-login-go').disabled);
      assert.deepEqual(pwmRequests[3].body, {session_id: 's1', job_id: 77, seq: 7, action: 'fill', manager: 2, ref: 'v:i'},
        'without "Angemeldet bleiben" nothing asks to keep it');
      assert.deepEqual((await look(page)).state, ['Dieser Eintrag gehört nicht zu sozialnetz.example.']);
      // While steering: the one-time code and keeping the sign-in made by the person.
      await emitWait(page, Object.assign({}, VERIFY, {seq: 8, reason: 'code', remember: true, managers: 1}));
      await page.click('.browse-veil-go');
      assert.equal(await shown('.browse-steer-code'), true, 'the code button while steering');
      assert.equal(await shown('.browse-steer-keep'), true, '"Angemeldet bleiben" while steering');
      assert.equal(await page.isChecked('.browse-steer-remember'), false);
      await page.click('.browse-steer-code');
      await page.waitForFunction(() => document.querySelectorAll('.browse-live-steer .browse-pwm-entry').length === 2);
      await page.click('.browse-live-steer .browse-pwm-entry >> nth=0');
      assert.equal(await page.textContent('.browse-live-steer .browse-pwm-question'),
        'Den aktuellen Code von „Konto bei sozialnetz“ in die Seite tippen? Klicke vorher in das Code-Feld.');
      await page.click('.browse-live-steer .browse-pwm-yes');
      for (let i = 0; i < 40 && pwmRequests.length < 6; i++) await page.waitForTimeout(50);
      assert.deepEqual(pwmRequests[5].body, {session_id: 's1', job_id: 77, seq: 8, action: 'code', manager: 1,
        ref: '11111111-1111-4111-8111-111111111111'}, 'the code request names the entry only');
      await page.waitForFunction(() => Array.from(document.querySelectorAll('.browse-person-state')).some(el => !el.hidden && /Code an die Seite/.test(el.textContent)));
      await page.check('.browse-steer-remember');
      const before = requests.length;
      await page.click('.browse-steer-done');
      await waitFor(requests, before + 1, 'done goes out');
      assert.deepEqual(requests[before].body, {session_id: 's1', job_id: 77, seq: 8, kind: 'done', remember: true},
        'giving control back keeps the sign-in when chosen');
      assert.deepEqual(errors, []);
      await context.close();
    }
    for (const [theme, viewport, base] of [['dark', {width: 1180, height: 820}, 'rgb(12,20,39)'],
      ['light', {width: 390, height: 844}, 'rgb(255,255,255)'], ['dark', {width: 390, height: 844}, 'rgb(12,20,39)']]) {
      const where = theme + ' ' + viewport.width;
      const {context, page, errors} = await open(browser, theme, viewport, {
        pwmReply: body => body.action === 'list' ? {status: 200, body: {ok: true, site: 'sozialnetz.example', problems: [],
          entries: [{manager: 1, manager_name: 'Mein Tresor', ref: 'r', title: 'Konto bei sozialnetz', account: 'ma•••@example.org'}]}} : null,
      });
      await frame(page, picture);
      await emitWait(page, Object.assign({}, LOGIN, {remember: true, managers: 1}));
      await page.click('.browse-login-pwm');
      await page.waitForFunction(() => document.querySelectorAll('.browse-live-login .browse-pwm-entry').length === 1);
      await page.click('.browse-live-login .browse-pwm-entry');
      const look7 = await page.evaluate(() => {
        const panel = document.querySelector('.browse-live');
        return {overflow: Math.max(panel.scrollWidth - panel.clientWidth, document.scrollingElement.scrollWidth - window.innerWidth),
          targets: Array.from(panel.querySelectorAll('.browse-live-login button, .browse-login-keep'))
            .filter(el => el.getClientRects().length > 0).map(el => { const b = el.getBoundingClientRect(); return [el.className, b.width, b.height]; })};
      });
      assert.ok(look7.overflow <= 0, where + ': nothing wider than the screen with the manager list open');
      for (const [name, w, h] of look7.targets) assert.ok(h + 0.01 >= 40 && w + 0.01 >= 40, where + ': ' + name + ' is a 40 px target (' + w + 'x' + h + ')');
      for (const sel of ['.browse-login-keep span', '.browse-live-login .browse-pwm-question', '.browse-live-login .browse-pwm-entry strong',
        '.browse-live-login .browse-pwm-entry small', '.browse-live-login .browse-pwm-yes', '.browse-live-login .browse-pwm-no']) {
        const ratio = await page.evaluate(([s, b]) => window.__contrast(document.querySelector(s), document.querySelector(s), b), [sel, base]);
        assert.ok(ratio >= 4.5, where + ': ' + sel + ' readable, contrast ' + ratio.toFixed(2));
      }
      if (shots) await page.screenshot({path: path.join(shots, `browse-login-pwm-${viewport.width < 500 ? 'phone' : 'desktop'}-${theme}.png`)});
      assert.deepEqual(errors, [], where + ': no page errors');
      await context.close();
    }
  } finally {
    await browser.close();
  }
  console.log('CoreAI browser takeover: login card with the page\'s fields (text only, sent once, emptied at once), "Aktion erforderlich" with "Verifizierung abschließen", steering by click, typing, wheel and bar, "Kontrolle zurückgeben", "Selbst steuern", hidden view appears, day and night, phone and desktop, wiring; 0.8.57: "Angemeldet bleiben", the own CoreAI password confirmed, password manager entries and codes approved one by one OK');
})().catch(error => { console.error('Browser takeover FAIL: ' + (error && error.message || error)); process.exit(1); });
