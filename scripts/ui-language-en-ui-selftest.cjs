// CoreAI 0.8.82: the chat page in English in a real browser (Playwright).
//   node scripts/ui-language-en-ui-selftest.cjs
// The whole app.html with its real scripts and stylesheets; the server (auth, character, chats and
// messages) is a stand-in. Checks: English for an English choice and for a browser that is not German,
// German for a German browser; the start screen, the side bar, the input row and its labels in English;
// no German left on the visible page outside the places that hold people's words; messages, Mara's
// answers, chat titles, the header title and what is typed stay exactly as written, also while Mara's
// answer streams in; texts the page draws later, changed texts and later labels are translated; the
// browser's own boxes are translated; switching back to German restores the German page and the
// watcher stops; no page errors.
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const shots = process.env.COREUI_SHOTS || '';
const types = {'.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.svg': 'image/svg+xml',
  '.woff2': 'font/woff2', '.html': 'text/html', '.webp': 'image/webp', '.jpg': 'image/jpeg', '.json': 'application/json'};

// German words chosen so that they are dictionary texts: the page must still leave them alone
// where a person or Mara wrote them.
const CHATS = [
  {id: 'cs_settings01', title: 'Einstellungen', updated_at: '2026-12-07T08:00:00+01:00', last_message_at: '2026-12-07T08:00:00+01:00', message_count: 2},
  {id: 'cs_archive02', title: 'Archivieren', updated_at: '2026-12-06T08:00:00+01:00', last_message_at: '2026-12-06T08:00:00+01:00', message_count: 0},
];
const MESSAGES = [
  {id: 11, message: 'Abbrechen', character_name: 'Lena', is_ember: false, created_at: '2026-12-07T08:00:00+01:00'},
  {id: 12, message: 'Neuer Chat', character_name: 'ember', is_ember: true, created_at: '2026-12-07T08:00:05+01:00'},
];
// Visible German that is allowed: none. Words that only German has, or umlauts, mark a text as German.
const GERMAN = /[äöüÄÖÜß]|\b(?:und|oder|der|die|das|nicht|mit|für|ist|eine?|Neuer|Nachricht|Einstellungen|Abbrechen|Senden|Löschen|Suche|Verbindung|Heute|Gestern|Projekte?)\b/;

async function boot(browser, {lang, locale, url}) {
  const context = await browser.newContext({viewport: {width: 1280, height: 900}, locale});
  await context.addInitScript(choice => {
    try { localStorage.setItem('emberCoreUI.preferences.v1', JSON.stringify({uiLanguage: choice})); } catch (e) {}
    // The browser's own boxes, recorded before CoreAI's scripts wrap them.
    window.__boxes = [];
    window.confirm = function (message) { window.__boxes.push(['confirm', message]); return false; };
    window.prompt = function (message, value) { window.__boxes.push(['prompt', message, value]); return null; };
    window.alert = function (message) { window.__boxes.push(['alert', message]); };
  }, lang);
  await context.route('https://coreui.test/**', route => {
    const address = new URL(route.request().url());
    const file = address.pathname;
    const json = body => route.fulfill({contentType: 'application/json', body: JSON.stringify(body)});
    if (file === '/api/auth.php') return json({ok: true, user_id: 1, csrf_token: 'token', display_name: 'Lena', assistant_name: 'Mara'});
    if (file === '/api/storage.php') {
      const key = address.searchParams.get('key');
      if (key === 'stu_active_character_id') return json({ok: true, value: 'c1'});
      if (key === 'stu_characters') return json({ok: true, value: JSON.stringify([{id: 'c1', name: 'Lena'}])});
      return json({ok: true, value: null});
    }
    if (file === '/api/console_sessions.php' && route.request().method() === 'GET' && address.searchParams.get('action') === 'list') {
      return json({ok: true, sessions: CHATS});
    }
    if (file === '/api/console_messages.php' && route.request().method() === 'GET') {
      return json({ok: true, session_id: address.searchParams.get('session_id'), messages: MESSAGES, last_id: 12, oldest_id: 11, has_more_before: false});
    }
    if (file === '/api/skill_packages.php') return json({ok: true, options: [], chosen: []});
    if (file.startsWith('/api/')) return json({ok: true});
    const local = path.join(root, decodeURIComponent(file));
    if (local.startsWith(root + path.sep) && fs.existsSync(local) && fs.statSync(local).isFile()) {
      return route.fulfill({contentType: types[path.extname(local)] || 'application/octet-stream', body: fs.readFileSync(local)});
    }
    return route.fulfill({status: 404, body: ''});
  });
  const page = await context.newPage();
  const errors = [];
  page.on('pageerror', error => errors.push(error.message + (process.env.COREUI_DEBUG ? ' ' + error.stack : '')));
  await page.goto('https://coreui.test/app.html' + (url || ''));
  await page.waitForFunction(() => document.querySelectorAll('#sessionList .session-item').length > 0, null, {timeout: 15000});
  return {context, page, errors};
}

// The texts a person sees, outside messages, chat titles, fields and code.
function visibleTexts(page) {
  return page.evaluate(() => {
    const words = '.msg-row, .session-item-title, #headerSessionName, pre, textarea, [translate="no"], script, style';
    const shown = el => !!(el && (el.offsetWidth || el.offsetHeight || el.getClientRects().length))
      && getComputedStyle(el).visibility !== 'hidden';
    const out = [];
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    let node;
    while ((node = walker.nextNode())) {
      const text = node.nodeValue.replace(/\s+/g, ' ').trim();
      const el = node.parentElement;
      if (!text || !el || el.closest(words) || !shown(el)) continue;
      out.push(text);
    }
    document.querySelectorAll('[placeholder],[title],[aria-label]').forEach(el => {
      if (el.closest('.msg-row, .session-item, #headerSessionName, [translate="no"]') || !shown(el)) return;
      ['placeholder', 'title', 'aria-label'].forEach(name => {
        const value = el.getAttribute(name);
        if (value && value.trim()) out.push('@' + name + ': ' + value);
      });
    });
    return out;
  });
}

(async () => {
  const browser = await chromium.launch();
  try {
    // 1. English chosen, a German browser: the open chat in English, people's words untouched.
    const en = await boot(browser, {lang: 'en', locale: 'de-DE', url: '?session=cs_settings01'});
    const page = en.page;
    await page.waitForFunction(() => document.querySelectorAll('#messagesInner .msg-row, .msg-row').length >= 2, null, {timeout: 15000});
    await page.waitForTimeout(300);
    assert.equal(await page.evaluate(() => document.documentElement.lang), 'en');
    assert.equal(await page.evaluate(() => document.documentElement.getAttribute('data-coreui-ui-lang')), 'en');
    assert.equal((await page.locator('#btnNewSession').textContent()).trim(), 'New chat');
    assert.equal(await page.locator('#btnSend').getAttribute('aria-label'), 'Send message');
    assert.equal(await page.locator('#inputMessage').getAttribute('placeholder'), 'Message Mara…', 'the placeholder the page sets later is English too');
    assert.equal(await page.locator('#inputMessage').getAttribute('aria-label'),
      'Message to your CoreAI; long text is attached as Markdown automatically');
    const texts = await visibleTexts(page);
    const german = texts.filter(text => GERMAN.test(text));
    assert.deepEqual(german, [], 'no German on the visible English chat page: ' + german.join(' | '));

    // What people and Mara wrote stays as written.
    assert.equal((await page.locator('.msg-row.user .msg-bubble').first().textContent()).trim(), 'Abbrechen');
    assert.equal((await page.locator('.msg-row.ember .msg-bubble').first().innerText()).trim(), 'Neuer Chat');
    const titles = await page.locator('#sessionList .session-item-title').allTextContents();
    assert(titles.includes('Einstellungen') && titles.includes('Archivieren'), 'chat titles stay: ' + titles.join(', '));
    assert.equal((await page.locator('#headerSessionName').textContent()).trim(), 'Einstellungen', 'the header title of a chat stays');
    await page.locator('#inputMessage').fill('Abbrechen');
    await page.waitForTimeout(100);
    assert.equal(await page.locator('#inputMessage').inputValue(), 'Abbrechen', 'what is typed stays');
    assert.equal(await page.locator('#inputMessage').getAttribute('placeholder'), 'Message Mara…');

    // Mara's answer streaming in: never translated, no errors from the watcher.
    const streamed = await page.evaluate(async () => {
      const bubble = document.querySelector('.msg-row.ember .msg-bubble');
      const text = document.createTextNode('');
      bubble.appendChild(text);
      const parts = ['Ab', 'brechen', ' ', 'Neuer Chat', ' ', 'Senden'];
      for (const part of parts) { text.nodeValue += part; await new Promise(resolve => setTimeout(resolve, 5)); }
      await new Promise(resolve => setTimeout(resolve, 50));
      return text.nodeValue;
    });
    assert.equal(streamed, 'Abbrechen Neuer Chat Senden', 'a streaming answer stays as Mara wrote it');

    // Texts the page draws or changes later, and labels set later.
    const later = await page.evaluate(async () => {
      const tick = () => new Promise(resolve => setTimeout(resolve, 30));
      const box = document.createElement('div');
      box.id = 'laterProbe';
      box.textContent = 'Link kopiert.';
      document.body.appendChild(box);
      await tick();
      const added = box.textContent;
      box.firstChild.nodeValue = 'Abbrechen';
      await tick();
      const changed = box.textContent;
      box.textContent = 'Archivieren';
      await tick();
      const replaced = box.textContent;
      box.setAttribute('title', 'Neuer Chat');
      box.setAttribute('aria-label', 'Nachricht senden');
      await tick();
      const label = [box.getAttribute('title'), box.getAttribute('aria-label')];
      const inner = document.createElement('section');
      inner.innerHTML = '<p>Einstellungen</p><textarea placeholder="Abbrechen">Abbrechen</textarea><span translate="no">Abbrechen</span>';
      document.body.appendChild(inner);
      await tick();
      return {added, changed, replaced, label, p: inner.querySelector('p').textContent,
        field: [inner.querySelector('textarea').value, inner.querySelector('textarea').getAttribute('placeholder')],
        marked: inner.querySelector('span').textContent};
    });
    assert.deepEqual(later, {added: 'Link copied.', changed: 'Cancel', replaced: 'Archive', label: ['New chat', 'Send message'],
      p: 'Settings', field: ['Abbrechen', 'Cancel'], marked: 'Abbrechen'});

    // The browser's own boxes: the message translated, the default text of a prompt kept.
    const boxes = await page.evaluate(() => {
      window.__boxes.length = 0;
      confirm('Abbrechen');
      prompt('Neuer Chat', 'Abbrechen');
      alert('Link kopiert.');
      return window.__boxes;
    });
    assert.deepEqual(boxes, [['confirm', 'Cancel'], ['prompt', 'New chat', 'Abbrechen'], ['alert', 'Link copied.']]);
    if (shots) await page.screenshot({path: path.join(shots, 'ui-language-en.png')});

    // Back to German: the German page returns and later texts stay German.
    const back = await page.evaluate(async () => {
      localStorage.setItem('emberCoreUI.preferences.v1', JSON.stringify({uiLanguage: 'de'}));
      window.dispatchEvent(new CustomEvent('coreui:preferences'));
      await new Promise(resolve => setTimeout(resolve, 30));
      const box = document.createElement('div');
      box.textContent = 'Link kopiert.';
      document.body.appendChild(box);
      await new Promise(resolve => setTimeout(resolve, 30));
      window.__boxes.length = 0;
      confirm('Abbrechen');
      return {lang: document.documentElement.lang, button: document.querySelector('#btnNewSession').textContent.trim(),
        send: document.querySelector('#btnSend').getAttribute('aria-label'), probe: document.getElementById('laterProbe').textContent,
        label: document.getElementById('laterProbe').getAttribute('title'), added: box.textContent, box: window.__boxes[0][1]};
    });
    assert.deepEqual(back, {lang: 'de', button: 'Neuer Chat', send: 'Nachricht senden', probe: 'Archivieren',
      label: 'Neuer Chat', added: 'Link kopiert.', box: 'Abbrechen'});
    assert.deepEqual(en.errors, [], 'no page errors in English');
    await en.context.close();

    // 2. Automatic: a French browser gets English, an Austrian browser German.
    const fr = await boot(browser, {lang: 'auto', locale: 'fr-FR'});
    assert.equal(await fr.page.evaluate(() => document.documentElement.lang), 'en');
    assert.equal((await fr.page.locator('#btnNewSession').textContent()).trim(), 'New chat');
    const frGerman = (await visibleTexts(fr.page)).filter(text => GERMAN.test(text));
    assert.deepEqual(frGerman, [], 'no German on the start screen of a French browser: ' + frGerman.join(' | '));
    assert.deepEqual(fr.errors, []);
    await fr.context.close();

    const at = await boot(browser, {lang: 'auto', locale: 'de-AT'});
    assert.equal(await at.page.evaluate(() => document.documentElement.lang), 'de');
    assert.equal((await at.page.locator('#btnNewSession').textContent()).trim(), 'Neuer Chat');
    assert.equal(await at.page.locator('#btnSend').getAttribute('aria-label'), 'Nachricht senden');
    assert.deepEqual(at.errors, []);
    await at.context.close();
  } finally {
    await browser.close();
  }
  console.log('CoreAI chat page in English: start screen, side bar and input row translated, people\'s words untouched, later texts, browser boxes, German again and browser detection OK');
})().catch(error => { console.error(error); process.exit(1); });
