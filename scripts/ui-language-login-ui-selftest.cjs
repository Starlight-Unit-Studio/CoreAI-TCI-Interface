// CoreAI 0.8.93: the sign-in page, the start page and the protocols page in English, in a real browser (Playwright).
//   node scripts/ui-language-login-ui-selftest.cjs
// The real login.html, index.html and protocols.html with their scripts and stylesheets; the server is a
// stand-in. The interface language is English in a de-DE browser. Visited: the sign-in page (signing in,
// creating an account with the security check, guest access with the time it is possible again, too many
// wrong passwords, the second step with tries left and a code by email, a passkey that is not set up, a
// session that has ended), the start page with every status it shows, and the protocols page with chats,
// without chats and without a connection. Checked on each: no German on the visible page outside the
// places that hold people's words; a few texts word for word; numeric dates the British way; Mara's
// greeting in English and the title of a chat as written; every status a button or the start page shows
// for a moment in English; switching back to German brings the German page back; no page errors.
// scripts/ui-language-login-selftest.cjs checks every text without a browser.
'use strict';
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const ORIGIN = 'https://coreui.test';
const types = {'.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.woff2': 'font/woff2',
  '.jpg': 'image/jpeg', '.webp': 'image/webp', '.svg': 'image/svg+xml', '.json': 'application/json'};
// Words only German has, or umlauts, mark a text as German.
const GERMAN = /[äöüÄÖÜß„]|\b(?:und|oder|der|die|das|den|dem|des|nicht|mit|für|ist|sind|ein|eine|einen|ich|du|dein|deine|auf|wird|wurde|werden|noch|auch|bei|zu|vom|von|im|nach|kein|keine|Fehler|Konto|Passwort|Passwörter|Anmeldung|Anmelden|Einloggen|Registrieren|Gast|Zugang|Versuch|Versuche|Minuten|Uhr|Zurück|Bestätigen|Verbindung|Verbinden|Bereit|Protokolle|Archiv|Sicherheitsprüfung|Wiederherstellungscode|Schritt|Stimme|Bilder|Projekte|Recherche|gesendet|gilt|heute|wieder|möglich)\b/i;
// What people wrote: the title of a chat, an address the server sent the code to.
const TITLE = 'Einkaufsliste für Samstag und Wochenplan';
const SENT_TO = 'l***@example.test';
const NAMES = [SENT_TO];
const withoutNames = text => NAMES.reduce((rest, name) => rest === name ? rest : rest.split(name).join('#'), text);
// Texts that read the same in German and English: names, brands, versions and words both languages share.
const SAME_BOTH = new Set(['COREAI:', 'TCI INTERFACE', 'COREAI: TCI INTERFACE', 'TCI Core Mara Thorne', 'TCI CORE // ONLINE', 'MARA THORNE', 'MARA', 'CODE',
  'Starlight Unit Studios', 'name@domain.tld', 'Datenschutz', 'Privacy', 'Legal notice', '|', 'TERRA-NET MATRIX INIT…', 'Terra-Net-Uplink']);
// Mara's time over her greeting, a version line.
const SAME_BOTH_LIKE = [/^MARA \/\/ \d\d:\d\d$/, /^(?:QUANTUM SOFTWARE|COREAI: TCI INTERFACE) \/\/ N-73 \/\/ v\d+\.\d+\.\d+$/, /^© 2023-2026 Patrick Schildgen · Starlight Unit Studios \/\/ CoreAI: TCI Interface v\d+\.\d+\.\d+$/];
const GREETINGS_EN = ['Good morning. I’m ready when you are. Sign in and let’s get started.', 'Good to see you. Sign in and let’s get started.',
  'Good evening. Sign in and we’ll carry on together.', 'Still up? So am I. Sign in and let’s get started.'];

// --- Stand-ins -----------------------------------------------------------------------------------
// A security check the browser really solves: the answer lies far enough out for the button to show its progress.
const SALT = 'selftest-0.8.93-';
const ANSWER = 160000;
const CAPTCHA = {ok: true, required: true, algorithm: 'SHA-256', salt: SALT, maxnumber: 200000, signature: 'sig',
  challenge: crypto.createHash('sha256').update(SALT + ANSWER).digest('hex')};
const RETRY_AT = '2026-12-08T22:15:00Z';
const RETRY_LOCAL = new Date(RETRY_AT).toLocaleTimeString('de-DE', {hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Berlin'});
const SESSIONS = [{id: '9f2c41', title: TITLE, updated_at: '2026-12-07T08:15:30Z'}, {id: 'a7e003', title: 'Speichern', created_at: '2026-01-05T17:04:09Z'}];
const now = Math.floor(Date.now() / 1000);
// What the server answers next, per action; a test step sets it before it clicks.
const answer = {
  me: {ok: false, error: 'not_authenticated_login', registration_enabled: true, guest_enabled: true},
  captcha: {ok: true, required: false},
  register: {ok: false, error: 'username_taken'},
  guest: {ok: false, error: 'guest_network_exhausted', retry_at: RETRY_AT},
  login: {ok: false, error: 'invalid_credentials'},
  mfa_verify: {ok: false, error: 'mfa_invalid', tries_left: 2},
  mfa_email: {ok: true, sent_to: SENT_TO},
  passkey_options: {ok: false, error: 'passkey_unavailable'},
  list: {ok: true, sessions: SESSIONS}
};
const api = {
  'auth.php': url => answer[url.searchParams.get('action')] || {ok: false, error: 'unknown_action'},
  'console_sessions.php': url => answer[url.searchParams.get('action')] || {ok: false},
  'public_shell.php': () => ({ok: true, server_time: now, notice: {active: false}, presentation: {login_layout: 'stage'}})
};

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.PW_CHROMIUM_PATH || undefined, args: ['--no-sandbox']});
  try {
    const context = await browser.newContext({viewport: {width: 1280, height: 900}, locale: 'de-DE', timezoneId: 'Europe/Berlin'});
    // Every text a button, the error line or the start page shows, as painted, also for a moment.
    const seen = [];
    await context.exposeBinding('__seen', (source, text) => { seen.push(text); });
    await context.addInitScript(() => {
      try {
        if (!sessionStorage.getItem('selftest-started')) {
          sessionStorage.setItem('selftest-started', '1');
          localStorage.setItem('emberCoreUI.preferences.v1', JSON.stringify({uiLanguage: 'en'}));
        }
      } catch (e) { /* no storage */ }
      // While the page is English and the element can be seen (the switch to German for a comparison is left out).
      const last = new Map();
      const watch = () => {
        for (const id of ['loginBtn', 'guestBtn', 'passkeyBtn', 'loginError', 'mfaNote', 'splashStatus']) {
          const el = document.getElementById(id);
          const shown = el && document.documentElement.lang === 'en' && el.checkVisibility({checkOpacity: false, checkVisibilityCSS: true});
          const text = shown ? el.textContent.replace(/\s+/g, ' ').trim() : '';
          if (text && last.get(id) !== text) { last.set(id, text); window.__seen(id + ': ' + text); }
        }
        requestAnimationFrame(watch);
      };
      requestAnimationFrame(watch);
      // Every visible text and label on the page, outside the places that keep what people wrote.
      window.__texts = keep => {
        const visible = el => !!el && !el.closest('[hidden]') && el.checkVisibility({checkOpacity: false, checkVisibilityCSS: true});
        const texts = [];
        const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
        let node;
        while ((node = walker.nextNode())) {
          const text = node.nodeValue.replace(/\s+/g, ' ').trim();
          const el = node.parentElement;
          if (!text || el.closest(keep) || el.closest('script, style, template, noscript') || !visible(el)) continue;
          texts.push(text);
        }
        for (const el of document.body.querySelectorAll('[aria-label], [title], [placeholder], img[alt]')) {
          if (el.closest('[data-no-translate], [translate="no"]') || !visible(el)) continue;
          for (const name of ['aria-label', 'title', 'placeholder', 'alt']) if (el.getAttribute(name)) texts.push(el.getAttribute(name));
        }
        return texts;
      };
    });
    await context.route(ORIGIN + '/**', async route => {
      const url = new URL(route.request().url());
      const rel = decodeURIComponent(url.pathname.replace(/^\//, ''));
      if (rel.startsWith('api/')) {
        const handler = api[rel.slice(4)];
        return route.fulfill({json: handler ? handler(url) : {ok: true}});
      }
      const file = path.join(root, rel || 'index.html');
      if (!file.startsWith(root) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) return route.fulfill({status: 404, body: ''});
      return route.fulfill({contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file)});
    });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(String(error && error.message || error)));

    const KEEP = '[data-no-translate], [translate="no"], textarea, input, pre:not([data-ui-status]), [contenteditable], :not(html)[lang="de"]';
    const settle = () => page.waitForTimeout(300);
    const texts = () => page.evaluate(keep => window.__texts(keep), KEEP);
    const language = async lang => {
      await page.evaluate(lang => {
        localStorage.setItem('emberCoreUI.preferences.v1', JSON.stringify({uiLanguage: lang}));
        window.dispatchEvent(new CustomEvent('coreui:preferences'));
      }, lang);
      await settle();
    };
    const check = async (where, wanted, compare = true) => {
      const shown = await texts();
      if (process.env.DUMP) console.log('--- ' + where + '\n' + shown.join('\n'));
      const left = shown.filter(text => GERMAN.test(withoutNames(text)));
      assert.deepEqual(left, [], where + ': German left: ' + JSON.stringify(left));
      for (const text of wanted || []) assert.ok(shown.includes(text), where + ' shows ' + JSON.stringify(text) + '\n' + shown.join('\n'));
      if (!compare) return shown;
      // The same page in German: a text with words that reads the same in both languages is a text the
      // English file does not know, unless it is a name or a word English shares (SAME_BOTH).
      await language('de');
      const german = new Set(await texts());
      await language('en');
      const same = [...new Set(shown)].filter(text => german.has(text) && /[A-Za-zÄÖÜäöüß]/.test(text) && !SAME_BOTH.has(text)
        && !SAME_BOTH_LIKE.some(re => re.test(text)));
      if (process.env.COLLECT) { if (same.length) console.log('SAME ' + where + ' ' + JSON.stringify(same)); }
      else assert.deepEqual(same, [], where + ': the same in German and English: ' + JSON.stringify(same));
      return shown;
    };
    const error = async (text, where) => {
      await page.waitForFunction(text => document.getElementById('loginError').textContent === text, text, {timeout: 30000})
        .catch(async () => assert.fail(where + ': the error line shows ' + JSON.stringify(await page.textContent('#loginError')) + ', not ' + JSON.stringify(text)));
    };

    // --- The start page: every status it shows, then on to the sign-in page --------------------------
    await page.goto(ORIGIN + '/index.html');
    assert.equal(await page.evaluate(() => document.documentElement.lang), 'en', 'the start page is English');
    await check('index.html', ['TERRA-NET MATRIX INIT…'], false);
    await page.waitForURL(/\/login\.html$/, {timeout: 10000});
    const splash = seen.filter(text => text.startsWith('splashStatus: ')).map(text => text.slice(14));
    assert.deepEqual(splash.filter(text => GERMAN.test(text)), [], 'the start page showed German: ' + JSON.stringify(splash));
    for (const text of ['TERRA-NET MATRIX INIT…', 'TERRA-NET CONNECTION…', 'CONNECTING COREAI…', 'SECURITY PROTOCOL ACTIVE…', 'READY.']) {
      assert.ok(splash.includes(text), 'the start page shows ' + text + ': ' + JSON.stringify(splash));
    }

    // --- The sign-in page ------------------------------------------------------------------------------
    await page.waitForFunction(() => !document.getElementById('loginModeToggle').hidden && !document.getElementById('guestBtn').hidden);
    await settle();
    await check('login.html', ['SIGN IN', 'ACCESS', 'NEW HERE? REGISTER', 'CHAT AS GUEST', 'PASSWORD', 'SIGN IN WITH PASSKEY',
      '© 2023-2026 Patrick Schildgen · Starlight Unit Studios. All rights reserved.']);
    assert.equal(await page.locator('a[lang="en"][href="./api/privacy_notice.php?document=imprint&lang=en"]').textContent(),'Legal notice','public legal link keeps its English language');
    const greeting = await page.textContent('#loginMaraGreeting');
    assert.ok(GREETINGS_EN.includes(greeting), 'Mara greets in English: ' + greeting);

    // Signing in.
    await page.click('#loginBtn');
    await error('Please enter your email and password.', 'nothing typed');
    await page.fill('#email', 'lena@example.test');
    await page.fill('#password', 'falsch-123');
    await page.click('#loginBtn');
    await error('Wrong email or password.', 'a wrong password');
    answer.login = {ok: false, error: 'too_many_attempts', retry_after: 900};
    await page.click('#loginBtn');
    await error('Too many wrong passwords for this account. Please try again in 15 minutes.', 'too many wrong passwords');
    answer.login = {ok: false, error: 'too_many_attempts', retry_after: 45};
    await page.click('#loginBtn');
    await error('Too many wrong passwords for this account. Please try again in 1 minute.', 'one minute');
    answer.login = {ok: false, error: 'passkey_required'};
    await page.click('#loginBtn');
    await error('Advanced account security is on for this account: sign-in only with a passkey or security key.', 'a passkey required');
    await check('login.html (errors)', [], false);

    // A passkey this server has not set up.
    await page.click('#passkeyBtn');
    await error('Passkeys are not set up on this server.', 'passkeys not set up');
    assert.equal(await page.textContent('#passkeyBtn'), 'SIGN IN WITH PASSKEY');

    // The second step: the authenticator app, tries left, a code by email, a recovery code.
    answer.login = {ok: false, mfa_required: true, methods: {totp: true, email: true, recovery: true}};
    await page.click('#loginBtn');
    await page.waitForSelector('#mfaStep:not([hidden])');
    await settle();
    await check('login.html (second step)', ['SECOND STEP', 'Enter the 6-digit code from your authenticator app.', 'CONFIRM', 'CODE BY EMAIL', 'RECOVERY CODE', 'BACK']);
    await page.click('#mfaBtn');
    await error('Please enter the code.', 'no code');
    await page.fill('#mfaCode', '123456');
    await page.click('#mfaBtn');
    await error('The code is not correct. 2 attempts left.', 'two tries left');
    answer.mfa_verify = {ok: false, error: 'mfa_invalid', tries_left: 1};
    await page.click('#mfaBtn');
    await error('The code is not correct. 1 attempt left.', 'one try left');
    await page.click('#mfaUse-email');
    await settle();
    await page.click('#mfaSend');
    await page.waitForFunction(() => /10/.test(document.getElementById('mfaNote').textContent));
    await settle();
    await check('login.html (code by email)', ['We will send you a 6-digit code by email.', 'SEND CODE BY EMAIL',
      'Code sent to ' + SENT_TO + '. It is valid for 10 minutes.', 'AUTHENTICATOR APP']);
    answer.mfa_email = {ok: true};
    await page.waitForFunction(() => !document.getElementById('mfaSend').disabled, null, {timeout: 6000});
    await page.click('#mfaSend');
    await page.waitForFunction(() => document.getElementById('mfaNote').textContent === 'Code sent to your email address. It is valid for 10 minutes.');
    await page.click('#mfaUse-recovery');
    await settle();
    await check('login.html (recovery code)', ['RECOVERY CODE', 'Enter one of your recovery codes (for example abcde-fghjk). Each code works once.'], false);
    await page.click('#mfaBack');
    await page.waitForSelector('#loginForm:not([hidden])');

    // Creating an account, with the security check the browser solves.
    await page.click('#loginModeToggle');
    await settle();
    await check('login.html (sign up)', ['CREATE ACCOUNT', 'HAVE AN ACCOUNT? SIGN IN', 'What your CoreAI calls you', 'DISPLAY NAME (OPTIONAL)',
      'CONFIRM PASSWORD (MIN. 8 CHARACTERS)']);
    await page.fill('#password', 'kurz');
    await page.click('#loginBtn');
    await error('Password too short (at least 8 characters).', 'a short password');
    await page.fill('#password', 'lang-genug-1');
    await page.fill('#passwordRepeat', 'lang-genug-2');
    await page.click('#loginBtn');
    await error('The passwords do not match.', 'two passwords');
    await page.fill('#passwordRepeat', 'lang-genug-1');
    answer.captcha = CAPTCHA;
    await page.click('#loginBtn');
    await error('There is already an account for this email. Please sign in.', 'an account that exists');
    await page.waitForFunction(() => document.getElementById('loginBtn').textContent === 'CREATE ACCOUNT');
    const button = seen.filter(text => text.startsWith('loginBtn: ')).map(text => text.slice(10));
    assert.deepEqual(button.filter(text => GERMAN.test(text)), [], 'the button showed German: ' + JSON.stringify(button));
    assert.ok(button.some(text => /^SECURITY CHECK \d{1,2} %$/.test(text)), 'the button shows the security check in English: ' + JSON.stringify(button));
    assert.ok(button.includes('CREATING ACCOUNT…'), 'the button shows CREATING ACCOUNT…: ' + JSON.stringify(button));
    answer.captcha = {ok: true, required: false};

    // Guest access: the time it is possible again, the way people read times.
    await page.click('#guestBtn');
    await error('The guest messages for your network are used up for today. Possible again from ' + RETRY_LOCAL + '. With your own account you can carry on at once.', 'guests');
    answer.guest = {ok: false, error: 'guest_daily_exhausted', retry_at: RETRY_AT};
    await page.click('#guestBtn');
    await error('Guest access is fully used for today. Possible again from ' + RETRY_LOCAL + '. With your own account you can carry on at once.', 'guests today');
    const guest = seen.filter(text => text.startsWith('guestBtn: ')).map(text => text.slice(10));
    assert.ok(guest.includes('STARTING GUEST ACCESS…') && guest.includes('CHAT AS GUEST'), 'the guest button in English: ' + JSON.stringify(guest));
    const painted = seen.filter(text => /^(?:loginError|mfaNote|passkeyBtn): /.test(text));
    assert.deepEqual(painted.filter(text => GERMAN.test(withoutNames(text))), [], 'German painted for a moment: ' + JSON.stringify(painted));
    await check('login.html (guest)', [], false);

    // A session that has ended.
    await page.goto(ORIGIN + '/login.html?session=ended');
    await page.waitForSelector('.coreui-session-ended');
    await settle();
    await check('login.html?session=ended', ['Your session has ended. Maintenance may be in progress. Saved work is retained; server jobs can continue. '
      + 'Sign in again when access is available.'], false);

    // --- The protocols page ------------------------------------------------------------------------------
    answer.me = {ok: true, user_id: 3, username: 'lena@example.test', permission_level: 4, is_guest: false, csrf_token: 'tok'};
    await page.goto(ORIGIN + '/protocols.html');
    await page.waitForSelector('#protoList .proto-entry');
    await settle();
    const proto = await check('protocols.html', ['MISSION LOGS', '← BACK', 'SESSION ID: 9f2c41', 'SESSION ID: a7e003', '07/12/2026, 09:15:30', '05/01/2026, 18:04:09']);
    assert.ok(!proto.some(text => /\d{1,2}\.\d{1,2}\.\d{4}/.test(text)), 'no German date left: ' + JSON.stringify(proto));
    assert.deepEqual(await page.$$eval('.proto-entry-title', els => els.map(el => el.textContent)), [TITLE, 'Speichern'], 'the titles of chats stay as written');
    answer.list = {ok: true, sessions: []};
    await page.reload();
    await page.waitForSelector('#protoEmpty', {state: 'visible'});
    await settle();
    await check('protocols.html (no chats)', ['NO LOGS YET.'], false);
    answer.list = {ok: false, error: 'db_unavailable'};
    await page.reload();
    await page.waitForSelector('#protoError', {state: 'visible'});
    await settle();
    await check('protocols.html (no connection)', ['CONNECTION ERROR.'], false);

    // --- Back to German --------------------------------------------------------------------------------
    answer.list = {ok: true, sessions: SESSIONS};
    await page.reload();
    await page.waitForSelector('#protoList .proto-entry');
    await language('de');
    assert.equal(await page.evaluate(() => document.documentElement.lang), 'de', 'the page is German again');
    const german = await texts();
    for (const text of ['EINSATZ-PROTOKOLLE', '← ZURÜCK', 'SESSION-ID: 9f2c41', '7.12.2026, 09:15:30', '5.1.2026, 18:04:09']) {
      assert.ok(german.includes(text), 'German again: ' + text + '\n' + german.join('\n'));
    }
    assert.deepEqual(await page.$$eval('.proto-entry-title', els => els.map(el => el.textContent)), [TITLE, 'Speichern'], 'the titles of chats in German');
    answer.me = {ok: false, registration_enabled: true, guest_enabled: true};
    await page.goto(ORIGIN + '/login.html');
    await page.waitForFunction(() => !document.getElementById('guestBtn').hidden);
    await settle();
    const loginDe = await texts();
    for (const text of ['EINLOGGEN', 'NOCH KEIN KONTO? REGISTRIEREN', 'ALS GAST CHATTEN']) assert.ok(loginDe.includes(text), 'German again: ' + text);
    assert.ok(!GREETINGS_EN.includes(await page.textContent('#loginMaraGreeting')), 'Mara greets in German again');
    assert.deepEqual(errors, [], 'no page errors');
  } finally {
    await browser.close();
  }
  console.log('CoreAI sign-in, start and protocols pages in English in a browser: the start page with every status, signing in, the second step, '
    + 'a passkey, creating an account with the security check, guest access, an ended session, the protocols page with chats, without chats and '
    + 'without a connection; numeric dates the British way, Mara\'s greeting and the titles of chats kept; German again OK');
})().catch(error => { console.error(error); process.exit(1); });
