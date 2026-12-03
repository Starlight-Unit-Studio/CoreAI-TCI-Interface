// CoreAI 0.8.55: the browser card in the chat after the reference screenshots.
//   node scripts/browse-card-ui-selftest.cjs              (COREUI_SHOTS=dir keeps screenshots)
// Operator decision (03.12.2026): size, buttons and layout like the reference, with the typical
// CoreAI elements. Chromium with the real stylesheets of app.html and the real browser card code of
// js/console-app.js (openBrowseWindow, buildBrowsePanel), a fake stream drives it:
// 1. The head in one row: the CoreAI mark with its live dot, what happens right now as the title
//    (cut with an ellipsis, the whole text in its title), "Browser von Mara", LIVE and the size
//    button; the address and the N-73 code in the foot.
// 2. The preview keeps the shape of the browser window of each frame (1280x800 from 0.8.55,
//    1280x900 from an older worker), so picture and cursor are never stretched.
// 3. Large over the chat: a tap on the preview, Enter on it or the size button; Escape, the size
//    button or a click beside it bring the card back to its place and the focus back. A row that
//    was replaced meanwhile ends the card; switching chats closes the large view.
// 4. The live dot and the badge: green and LIVE while Mara works, amber while waiting or warned,
//    blue and FERTIG ✓ when she is done.
// 5. Day and night theme, desktop and phone: readable contrast, nothing wider than the screen,
//    touch targets of 36 px on a phone.
// 6. Wiring: the worker's window is 1280x800; both preflights know this test.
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
const worker = read('tools/ember_browse_worker.py');

// --- 6. Wiring --------------------------------------------------------------------------------------------------
assert.ok(/^BROWSER_VIEW_W = 1280$/m.test(worker) && /^BROWSER_VIEW_H = 800$/m.test(worker),
  'the worker window is 1280x800 (16:10)');
assert.ok(worker.includes('viewport={"width": BROWSER_VIEW_W, "height": BROWSER_VIEW_H},'), 'the worker opens its window with that size');
assert.ok(!/"height": 900/.test(worker), 'no 900-pixel window left in the worker');
for (const file of ['scripts/preflight.sh', 'scripts/preflight-native.sh']) {
  const text = read(file);
  assert.ok(text.includes('  scripts/browse-card-ui-selftest.cjs\n'), file + ' lists this test');
  assert.ok(text.includes('node "$PROJECT_ROOT/scripts/browse-card-ui-selftest.cjs"'), file + ' runs this test');
}

const begin = appJs.indexOf('  // ── Live-Browser-Agentenansicht');
const end = appJs.indexOf('  function consoleMessagesUrl(ses, afterId) {');
assert.ok(begin > 0 && end > begin, 'the browser card code in console-app.js');
const cardCode = appJs.slice(begin, end);
assert.ok(cardCode.includes('function buildBrowsePanel(content) {') && cardCode.includes('function setExpanded(big) {'),
  'the card and its large view are cut out whole');

const head = appHtml.slice(appHtml.indexOf('<head>'), appHtml.indexOf('</head>'));
const bodyTag = (appHtml.match(/<body\b[^>]*>/) || [])[0];
const styles = (head.match(/<link[^>]+stylesheet[^>]*>/g) || []).filter(link => !/fonts\.googleapis/.test(link)).join('\n');
assert.ok(bodyTag && styles.includes('css/console.css') && styles.includes('css/coreui-theme.css'), 'the real styles of app.html');
const types = {'.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.svg': 'image/svg+xml', '.woff2': 'font/woff2',
  '.jpg': 'image/jpeg', '.webp': 'image/webp'};

// A website as the worker would show it: a login page, rendered at the size of a frame.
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
<div class="msg-row ember"><div class="msg-content"><div class="msg-bubble">Ich öffne die Seite und schaue, ob ich den Post direkt bearbeiten kann.</div></div></div>
<div class="msg-row ember" id="typing"><div class="msg-content"></div></div>
</div></section></main><script src="/card.js"></script></body></html>`;

const CARD = `
var sources = [];
function EventSource(url) { this.url = url; this.h = {}; this.closed = false; sources.push(this); }
EventSource.prototype.addEventListener = function (type, fn) { this.h[type] = fn; };
EventSource.prototype.close = function () { this.closed = true; };
var API_BASE = '/api', BROWSE_IDLE_MS = 720000, uiPreferences = {liveFrameMotion: true, showLiveBrowser: true};
var messagesInner = document.getElementById('messagesInner');
var state = {pendingBySession: {s1: 41}, typingEl: document.getElementById('typing'), thinkingPanelEl: null, pollTimers: {}, assistantName: 'Mara'};
function scrollToBottom() {} function showTypingIndicator() {} function clearAgentRun() {} function liveWorkForReply() { return []; }
function rememberLiveWorkEvent(a, b, c, e) { return e; } function isActiveSession() { return true; } function updateActivePendingUi() {}
function setStatus() {} function drainQueuedTurn() {}
` + cardCode + `
openBrowseWindow(77, 's1', true, 41, 'base');
window.__state = state;
window.__emit = function (type, data) { sources[sources.length - 1].h[type]({data: JSON.stringify(data)}); };
window.__open = function () { openBrowseWindow(78, 's1', true, 41, 'base'); };
`;

// Relative luminance and contrast (WCAG 2.1).
const CONTRAST = `window.__contrast = function (fgEl, bgEl, base) {
  function rgba(c) { var m = c.match(/[\\d.]+/g).map(Number); return {r: m[0], g: m[1], b: m[2], a: m.length > 3 ? m[3] : 1}; }
  function over(top, under) { return {r: top.r * top.a + under.r * (1 - top.a), g: top.g * top.a + under.g * (1 - top.a), b: top.b * top.a + under.b * (1 - top.a), a: 1}; }
  function lum(c) { return [c.r, c.g, c.b].map(function (v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); })
    .reduce(function (s, v, i) { return s + v * [0.2126, 0.7152, 0.0722][i]; }, 0); }
  var bg = over(rgba(getComputedStyle(bgEl).backgroundColor), rgba(base));
  var fg = over(rgba(getComputedStyle(fgEl).color), bg);
  var a = lum(fg), b = lum(bg);
  return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
};`;

async function open(browser, theme, viewport, frames) {
  const context = await browser.newContext({viewport, locale: 'de-DE', deviceScaleFactor: shots ? 2 : 1});
  await context.route('http://coreui.test/**', route => {
    const url = new URL(route.request().url());
    if (url.pathname === '/page.html') return route.fulfill({contentType: 'text/html', body: PAGE(theme)});
    if (url.pathname === '/card.js') return route.fulfill({contentType: 'text/javascript', body: CARD + CONTRAST});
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
  return {context, page, errors};
}

async function frame(page, b64, extra) {
  await page.evaluate(([b, x]) => {
    window.__frameId = (window.__frameId || 0) + 1;
    window.__emit('frame', Object.assign({id: window.__frameId, step: 2, b64: b, cx: 640, cy: 420, vw: 1280, vh: 800, click: false,
      url: 'https://sozialnetz.example/login', label: 'Mara öffnet die Anmeldeseite'}, x || {}));
  }, [b64, extra || null]);
  await page.waitForFunction(() => document.querySelector('.browse-live-shot.ready'));
  await page.waitForTimeout(350);
}

const geometry = page => page.evaluate(() => {
  const r = el => { const b = el.getBoundingClientRect(); return {x: b.x, y: b.y, w: b.width, h: b.height, top: b.top, bottom: b.bottom, left: b.left, right: b.right}; };
  const panel = document.querySelector('.browse-live');
  const q = sel => panel.querySelector(sel);
  return {
    panel: r(panel), icon: r(q('.browse-live-icon')), heading: r(q('.browse-live-heading')), state: r(q('.browse-live-state')),
    size: r(q('.browse-live-size')), stage: r(q('.browse-live-stage')), footer: r(q('.browse-live-footer')),
    title: q('.browse-live-status').textContent, titleAttr: q('.browse-live-status').title,
    owner: q('.browse-live-owner').textContent, badge: q('.browse-live-state').textContent, url: q('.browse-live-url').textContent,
    code: q('.browse-live-code').textContent,
    titleCut: q('.browse-live-status').scrollWidth > q('.browse-live-status').clientWidth,
    titleEllipsis: getComputedStyle(q('.browse-live-status')).textOverflow,
    panelOverflow: panel.scrollWidth - panel.clientWidth,
    pageOverflow: document.scrollingElement.scrollWidth - window.innerWidth,
    viewport: {w: window.innerWidth, h: window.innerHeight},
    classes: panel.className,
    dot: getComputedStyle(q('.browse-live-dot')).backgroundColor,
    amb: getComputedStyle(document.documentElement).getPropertyValue('--amb').trim(),
    inOverlay: !!panel.closest('.browse-live-overlay'),
    inRow: !!panel.closest('#typing'),
  };
});
const rowAligned = g => [g.icon, g.heading, g.state, g.size].every(b => b.top < g.heading.bottom && b.bottom > g.heading.top);
const hexToRgb = hex => {
  const m = hex.replace('#', '').match(/../g).map(h => parseInt(h, 16));
  return `rgb(${m[0]}, ${m[1]}, ${m[2]})`;
};

(async () => {
  const browser = await chromium.launch();
  try {
    const site = await browser.newPage({viewport: {width: 1280, height: 800}});
    await site.setContent(SITE);
    const shot1280x800 = (await site.screenshot({type: 'jpeg', quality: 60})).toString('base64');
    await site.setViewportSize({width: 1280, height: 900});
    const shot1280x900 = (await site.screenshot({type: 'jpeg', quality: 60})).toString('base64');
    await site.close();

    // --- 1.-4. Desktop, day theme: the whole behaviour ---------------------------------------------------------------
    {
      const {context, page, errors} = await open(browser, 'light', {width: 1180, height: 820});
      let g = await geometry(page);
      assert.equal(g.title, 'Browser wird vorbereitet …', 'the title before the first picture');
      assert.equal(g.owner, 'Browser von Mara', 'whose browser it is');
      assert.equal(g.badge, 'LIVE');
      assert.equal(g.url, 'coreui://browser/verbinden');
      assert.equal(g.code, 'N-73 // GHOST', 'the CoreAI code stays in the foot');
      assert.ok(/running/.test(g.classes), 'the card starts running');

      // The queue: amber dot and WARTET; running again: green and LIVE.
      await page.evaluate(() => window.__emit('status', {status: 'queued'}));
      g = await geometry(page);
      assert.ok(/waiting/.test(g.classes) && g.badge === 'WARTET', 'waiting while Mara is busy');
      assert.equal(g.dot, hexToRgb(g.amb), 'the live dot turns amber while waiting');
      await page.evaluate(() => window.__emit('status', {status: 'running'}));
      g = await geometry(page);
      assert.ok(!/waiting/.test(g.classes) && g.badge === 'LIVE', 'running again');

      await frame(page, shot1280x800);
      g = await geometry(page);
      assert.equal(g.title, 'Mara öffnet die Anmeldeseite', 'what happens right now is the title');
      assert.equal(g.url, 'https://sozialnetz.example/login', 'the address in the foot');
      assert.ok(rowAligned(g), 'icon, title, LIVE and the size button in one row');
      assert.ok(g.icon.right <= g.heading.left && g.heading.right <= g.state.left && g.state.right <= g.size.left,
        'mark, title, badge and button side by side, nothing overlaps');
      assert.ok(g.panel.w <= 600.5 && g.panel.w >= 520, 'compact in the chat (at most 600 px): ' + g.panel.w);
      assert.ok(Math.abs(g.stage.w / g.stage.h - 1.6) < 0.01, 'the preview in the shape of the window, 16:10: ' + (g.stage.w / g.stage.h));
      assert.ok(g.stage.top > g.heading.bottom && g.footer.top >= g.stage.bottom - 0.5, 'head, preview, foot from top to bottom');
      assert.ok(g.panelOverflow <= 0 && g.pageOverflow <= 0, 'nothing wider than the card or the page');
      assert.ok(await page.evaluate(() => window.__contrast(document.querySelector('.browse-live-status'), document.querySelector('.browse-live'), 'rgb(255,255,255)')) >= 4.5,
        'the title is readable (day)');
      assert.ok(await page.evaluate(() => window.__contrast(document.querySelector('.browse-live-owner'), document.querySelector('.browse-live'), 'rgb(255,255,255)')) >= 4.5,
        '"Browser von Mara" is readable (day)');
      if (shots) await page.screenshot({path: path.join(shots, 'browse-card-desktop-light.png')});

      // A long step is cut with an ellipsis; the whole text stays in the title.
      const long = 'Mara öffnet die sichere Anmeldung von sozialnetz für die Seite von Starlight Unit Studios und prüft den Beitrag';
      await page.evaluate(t => window.__emit('step', {id: 3, kind: 'step', text: t}), long);
      g = await geometry(page);
      assert.ok(g.titleCut && g.titleEllipsis === 'ellipsis' && g.titleAttr === long, 'a long title ends with … and keeps its whole text');
      assert.ok(rowAligned(g) && g.heading.h < 52, 'a long title does not break the head into more rows');

      // An older worker sends 1280x900: the preview takes that shape.
      await page.evaluate(() => { document.querySelector('.browse-live-shot').classList.remove('ready'); });
      await frame(page, shot1280x900, {vw: 1280, vh: 900});
      g = await geometry(page);
      assert.ok(Math.abs(g.stage.w / g.stage.h - 1280 / 900) < 0.01, 'a 1280x900 frame keeps its own shape: ' + (g.stage.w / g.stage.h));
      await frame(page, shot1280x800);

      // Large: a tap on the preview.
      await page.click('.browse-live-stage');
      g = await geometry(page);
      assert.ok(g.inOverlay && !g.inRow && /expanded/.test(g.classes), 'a tap opens the card large over the chat');
      assert.ok(await page.evaluate(() => {
        const o = document.querySelector('.browse-live-overlay');
        return o.getAttribute('role') === 'dialog' && o.getAttribute('aria-modal') === 'true' && o.getAttribute('aria-label') === 'Browser von Mara';
      }), 'the large view is a dialog named after Mara');
      assert.ok(await page.evaluate(() => {
        const row = document.querySelector('#typing .msg-content');
        return Array.from(row.childNodes).some(n => n.nodeType === 8 && n.data === 'browse-live');
      }), 'the card keeps its place in the chat');
      assert.ok(g.panel.left >= 0 && g.panel.top >= 0 && g.panel.right <= g.viewport.w && g.panel.bottom <= g.viewport.h,
        'the large card fits the window: ' + JSON.stringify(g.panel));
      assert.ok(g.panel.w > 900, 'large means large: ' + g.panel.w);
      assert.ok(Math.abs(g.stage.w / g.stage.h - 1.6) < 0.01, 'the large preview keeps 16:10');
      assert.ok(await page.evaluate(() => {
        const b = document.querySelector('.browse-live-size');
        return document.activeElement === b && b.getAttribute('aria-pressed') === 'true' && b.title === 'Kleiner anzeigen';
      }), 'the size button has the focus and says "Kleiner anzeigen"');
      // A tap on the large preview does nothing (in 0.8.56 it belongs to the person's own control).
      await page.click('.browse-live-stage');
      assert.ok((await geometry(page)).inOverlay, 'a tap on the large preview keeps it large');
      if (shots) await page.screenshot({path: path.join(shots, 'browse-card-large-light.png')});

      // Escape: back to its place, the focus back to the preview.
      await page.keyboard.press('Escape');
      g = await geometry(page);
      assert.ok(!g.inOverlay && g.inRow && !/expanded/.test(g.classes), 'Escape brings the card back to its place');
      assert.ok(await page.evaluate(() => !document.querySelector('.browse-live-overlay')
        && document.activeElement === document.querySelector('.browse-live-stage')
        && !Array.from(document.querySelector('#typing .msg-content').childNodes).some(n => n.nodeType === 8)),
      'no layer or placeholder left, the focus back on the preview');

      // The size button and a click beside the card.
      await page.click('.browse-live-size');
      assert.ok((await geometry(page)).inOverlay, 'the size button opens it large');
      await page.mouse.click(4, 4);
      assert.ok(!(await geometry(page)).inOverlay, 'a click beside the card closes the large view');
      await page.click('.browse-live-size');
      await page.click('.browse-live-size');
      assert.ok(!(await geometry(page)).inOverlay, 'the size button closes it again');

      // Keyboard: Enter on the preview.
      await page.focus('.browse-live-stage');
      await page.keyboard.press('Enter');
      assert.ok((await geometry(page)).inOverlay, 'Enter on the preview opens it large');
      await page.keyboard.press('Escape');

      // Warned: amber; done: blue dot and FERTIG ✓.
      await page.evaluate(() => window.__emit('step', {id: 4, kind: 'warn', text: 'Nicht erlaubt: Anmeldeformulare werden nicht ausgefüllt'}));
      g = await geometry(page);
      assert.ok(/warned/.test(g.classes) && g.dot === hexToRgb(g.amb), 'a warning turns the dot amber');
      await page.evaluate(() => { window.__emit('step', {id: 5, kind: 'step', text: 'Fertig, das Ergebnis steht im Chat ✓'}); window.__emit('done', {status: 'done'}); });
      g = await geometry(page);
      assert.ok(/complete/.test(g.classes) && !/running/.test(g.classes) && g.badge === 'FERTIG ✓', 'done: FERTIG ✓');
      assert.equal(g.dot, await page.evaluate(() => getComputedStyle(document.querySelector('.browse-live-size')).color), 'done: the dot turns blue');
      assert.equal(g.title, 'Fertig, das Ergebnis steht im Chat ✓');

      // Large while the reply replaces the row: closing ends the card instead of leaving it behind.
      await page.click('.browse-live-size');
      await page.evaluate(() => { const row = document.getElementById('typing'); row.parentNode.removeChild(row); });
      await page.keyboard.press('Escape');
      assert.ok(await page.evaluate(() => !document.querySelector('.browse-live') && !document.querySelector('.browse-live-overlay')),
        'a replaced row: the card ends with the large view');

      // Switching chats while large: the large view closes.
      await page.evaluate(() => {
        const inner = document.getElementById('messagesInner');
        const row = document.createElement('div'); row.className = 'msg-row ember'; row.id = 'typing';
        const content = document.createElement('div'); content.className = 'msg-content'; row.appendChild(content);
        inner.appendChild(row); window.__state.typingEl = row; window.__state.liveBrowse = null; window.__open();
      });
      await page.click('.browse-live-size');
      await page.evaluate(() => window.__state.liveBrowse.close());
      assert.ok(await page.evaluate(() => !document.querySelector('.browse-live-overlay') && !!document.querySelector('#typing .browse-live')),
        'closing the live view (chat switch) closes the large view and leaves the card in its row');
      assert.deepEqual(errors, [], 'desktop: no page errors');
      await context.close();
    }

    // --- 5. Night theme and phone ------------------------------------------------------------------------------------
    // A wide but low window (a laptop in landscape) proves the large view follows the height, too.
    for (const [theme, viewport, base] of [['dark', {width: 1180, height: 820}, 'rgb(12,20,39)'],
      ['light', {width: 1400, height: 640}, 'rgb(255,255,255)'],
      ['light', {width: 390, height: 844}, 'rgb(255,255,255)'], ['dark', {width: 390, height: 844}, 'rgb(12,20,39)']]) {
      const {context, page, errors} = await open(browser, theme, viewport);
      await frame(page, shot1280x800);
      const g = await geometry(page);
      const where = theme + ' ' + viewport.width;
      assert.ok(rowAligned(g), where + ': the head stays one row');
      assert.ok(g.icon.right <= g.heading.left && g.heading.right <= g.state.left && g.state.right <= g.size.left, where + ': nothing overlaps in the head');
      assert.ok(g.panelOverflow <= 0 && g.pageOverflow <= 0, where + ': nothing wider than the screen');
      assert.ok(Math.abs(g.stage.w / g.stage.h - 1.6) < 0.01, where + ': 16:10');
      for (const sel of ['.browse-live-status', '.browse-live-owner', '.browse-live-url', '.browse-live-state']) {
        const ratio = await page.evaluate(([s, b]) => window.__contrast(document.querySelector(s), document.querySelector('.browse-live'), b), [sel, base]);
        assert.ok(ratio >= 4.5, where + ': ' + sel + ' readable, contrast ' + ratio.toFixed(2));
      }
      if (viewport.width < 500) {
        assert.ok(g.size.w >= 36 && g.size.h >= 36, where + ': the size button is a 36 px touch target');
        assert.ok(g.panel.w <= viewport.width - 16, where + ': the card keeps the side margin');
      }
      const kind = viewport.width < 500 ? 'phone' : viewport.height < 700 ? 'low' : 'desktop';
      if (shots) await page.screenshot({path: path.join(shots, `browse-card-${kind}-${theme}.png`)});
      await page.click('.browse-live-stage');
      const big = await geometry(page);
      assert.ok(big.inOverlay && big.panel.left >= 0 && big.panel.right <= viewport.width && big.panel.top >= 0 && big.panel.bottom <= viewport.height,
        where + ': the large view fits the screen');
      assert.ok(Math.abs(big.stage.w / big.stage.h - 1.6) < 0.01, where + ': the large view keeps 16:10');
      if (shots) await page.screenshot({path: path.join(shots, `browse-card-large-${kind}-${theme}.png`)});
      assert.deepEqual(errors, [], where + ': no page errors');
      await context.close();
    }
  } finally {
    await browser.close();
  }
  console.log('CoreAI browser card: head after the reference (mark with live dot, step, owner, LIVE, size), preview in the window shape, large view by tap, button and keyboard, day and night, phone and desktop, wiring OK');
})().catch(error => { console.error('Browser card FAIL: ' + (error && error.message || error)); process.exit(1); });
