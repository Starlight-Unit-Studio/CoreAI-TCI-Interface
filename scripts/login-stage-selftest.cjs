// CoreAI 0.8.41: the sign-in page as a Terra-Net stage, in a real browser (Playwright).
//   node scripts/login-stage-selftest.cjs
// The page shows the Terra-Net panorama, Mara in her cockpit with a greeting for the visitor's local time,
// a short console, the sign-in card and four tiles. Checks: the greeting by time of day in German and
// English; the console says "AKTIV" only over HTTPS and warns without it; on a desktop the console, the
// name plate and the greeting stay in the lower part of Mara's picture (her face and eyes stay free); on
// a phone Mara's avatar and greeting come first, then the card, the console and the tiles, without
// sideways scrolling; English: passkey button, mode switch and sign-in button in English (they were German
// before); reduced motion shows the console at once; the dark theme gives the card and the greeting a dark
// background; signing in still works. A stand-in serves the page and api/auth.php.
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const types = {'.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.woff2': 'font/woff2',
  '.jpg': 'image/jpeg', '.webp': 'image/webp', '.ttf': 'font/ttf'};

// --- The greeting and the console line (pure, without a browser) -------------------------------------
const stageSource = fs.readFileSync(path.join(root, 'js/coreui-login-stage.js'), 'utf8');
function stage(protocol, lang) {
  const nodes = {};
  const node = id => (nodes[id] ||= {id, textContent: '', attrs: {'data-ui-text': ''}, classes: new Set(),
    classList: {add(c) { nodes[id].classes.add(c); }}, removeAttribute(a) { delete nodes[id].attrs[a]; }});
  ['loginMaraGreeting', 'loginMaraTime', 'loginTermSecureState'].forEach(id => { node(id).textContent = id === 'loginTermSecureState' ? 'AKTIV' : ''; });
  const win = {location: {protocol}, addEventListener() {}, CoreUIUiLanguage: {current: () => lang},
    document: {readyState: 'complete', getElementById: id => nodes[id] || null}};
  vm.runInNewContext(stageSource, {window: win});
  return {api: win.CoreAILoginStage, nodes};
}
const {api} = stage('https:', 'de');
assert.deepEqual([4, 5, 10, 11, 16, 17, 21, 22, 0].map(api.partOfDay),
  ['night', 'morning', 'morning', 'day', 'day', 'evening', 'evening', 'night', 'night'], 'parts of the day');
assert.match(api.greeting(7, 'de'), /^Guten Morgen\. /);
assert.match(api.greeting(13, 'de'), /^Schön, dass du da bist\. /);
assert.match(api.greeting(19, 'de'), /^Guten Abend\. /);
assert.match(api.greeting(2, 'de'), /^Noch wach\? /);
assert.match(api.greeting(7, 'en'), /^Good morning\. /);
assert.match(api.greeting(23, 'en'), /^Still up\? /);
for (const h of [0, 6, 12, 18, 23]) {
  assert.match(api.greeting(h, 'de'), /Melde dich an/, 'every German greeting asks to sign in');
  assert.match(api.greeting(h, 'en'), /Sign in/, 'every English greeting asks to sign in');
}
assert.equal(api.timeLabel(new Date(2026, 11, 2, 7, 5)), 'MARA // 07:05');
const secure = stage('https:', 'de').nodes;
assert.equal(secure.loginTermSecureState.textContent, 'AKTIV', 'over HTTPS the encrypted connection is active');
assert.ok(!secure.loginTermSecureState.classes.has('is-warn'));
const plain = stage('http:', 'de').nodes;
assert.equal(plain.loginTermSecureState.textContent, 'OHNE HTTPS', 'without HTTPS the console says so');
assert.ok(plain.loginTermSecureState.classes.has('is-warn') && !('data-ui-text' in plain.loginTermSecureState.attrs));
assert.equal(stage('http:', 'en').nodes.loginTermSecureState.textContent, 'NO HTTPS');
assert.match(stage('https:', 'de').nodes.loginMaraGreeting.textContent, /Melde dich an/);

// --- The page in a browser ---------------------------------------------------------------------------
const html = fs.readFileSync(path.join(root, 'login.html'), 'utf8');
assert.match(html, /<link rel="stylesheet" href="\.\/css\/coreui-login-stage\.css\?v=\d{25}" \/>/, 'the stage stylesheet with a cache key');
assert.match(html, /<script src="\.\/js\/coreui-login-stage\.js\?v=\d{25}" defer><\/script>/, 'the greeting script with a cache key');
for (const id of ['loginForm', 'email', 'password', 'loginBtn', 'passkeyBtn', 'loginModeToggle', 'guestBtn', 'mfaStep', 'loginError']) {
  assert.ok(html.includes(`id="${id}"`), 'the sign-in keeps ' + id);
}

function serve(context, calls, layout) {
  return context.route('https://coreui.test/**', async route => {
    const url = new URL(route.request().url());
    const rel = decodeURIComponent(url.pathname.replace(/^\//, ''));
    if (rel === 'api/public_shell.php') return route.fulfill({json:{ok:true,
      notice:{active:true,text:'Service notice',expires_at:null},server_time:Math.floor(Date.now()/1000),
      presentation:{login_layout:layout || 'stage'}}});
    if (rel === 'api/auth.php') {
      const action = url.searchParams.get('action');
      calls.push(action);
      if (action === 'me') return route.fulfill({json: {ok: false, registration_enabled: true, guest_enabled: true}});
      if (action === 'login') return route.fulfill({json: {ok: true, user_id: 7}});
      return route.fulfill({json: {ok: true}});
    }
    if (rel === 'app.html') return route.fulfill({contentType: 'text/html', body: '<!doctype html><title>app</title><p id="app">app</p>'});
    if (rel.startsWith('api/')) return route.fulfill({json: {ok: true}});
    const file = path.join(root, rel);
    if (!file.startsWith(root) || !fs.existsSync(file)) return route.fulfill({status: 404, body: ''});
    return route.fulfill({contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file)});
  });
}

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.PW_CHROMIUM_PATH || undefined, args: ['--no-sandbox']});
  const errors = [];
  const open = async (options, prepare, layout) => {
    const context = await browser.newContext({locale: 'de-DE', ...options});
    const calls = [];
    await serve(context, calls, layout);
    const page = await context.newPage();
    page.on('pageerror', e => errors.push(e.message));
    if (prepare) await prepare(page);
    await page.goto('https://coreui.test/login.html');
    await page.waitForFunction(() => document.getElementById('loginModeToggle') && !document.getElementById('loginModeToggle').hidden);
    await page.waitForFunction(expected=>document.documentElement.getAttribute('data-login-layout')===expected,layout||'stage');
    await page.locator('.login-card').waitFor({state:'visible'});
    return {context, page, calls};
  };
  const box = (page, selector) => page.locator(selector).boundingBox();
  try {
    // Desktop: Mara's face stays free.
    for (const [w, h] of [[1440, 900], [1366, 768], [1920, 1080]]) {
      const {context, page} = await open({viewport: {width: w, height: h}});
      const mara = await box(page, '.login-mara');
      const card = await box(page, '.login-card');
      assert.ok(mara && card && mara.width > 400 && card.x > mara.x + mara.width - 1, `${w}x${h}: Mara beside the card`);
      for (const sel of ['.login-term', '.login-mara-plate', '.login-mara-say']) {
        const b = await box(page, sel);
        assert.ok(b && b.y >= mara.y + mara.height * 0.5 - 1 && b.y + b.height <= mara.y + mara.height + 1,
          `${w}x${h}: ${sel} stays in the lower half of Mara's picture: ${JSON.stringify([b, mara])}`);
      }
      assert.equal(await page.locator('.login-mara-avatar').isVisible(), false, 'no avatar beside the big picture');
      assert.match(await page.textContent('#loginMaraGreeting'), /Melde dich an/);
      assert.match(await page.textContent('#loginMaraTime'), /^MARA \/\/ \d\d:\d\d$/);
      assert.equal((await page.textContent('#loginTermSecureState')).trim(), 'AKTIV', 'served over HTTPS');
      assert.equal(await page.locator('.login-tile').count(), 4);
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), `${w}x${h}: no sideways scrolling`);
      await context.close();
    }

    // Phone: avatar and greeting, card, console, tiles; no sideways scrolling.
    {
      const {context, page} = await open({viewport: {width: 390, height: 844}, isMobile: true, hasTouch: true});
      const say = await box(page, '.login-mara-say');
      const card = await box(page, '.login-card');
      const term = await box(page, '.login-term');
      const tiles = await box(page, '.login-features');
      assert.ok(await page.locator('.login-mara-avatar').isVisible(), 'the phone shows Mara as an avatar');
      assert.equal(await page.locator('.login-mara-plate').isVisible(), false);
      assert.ok(say.y + say.height <= card.y && card.y + card.height <= term.y && term.y + term.height <= tiles.y,
        'order on a phone: greeting, card, console, tiles');
      assert.ok(card.width <= 390 && await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'phone: no sideways scrolling');
      await context.close();
    }

    // English: everything on the card in English, also after switching the mode.
    {
      const {context, page} = await open({viewport: {width: 1440, height: 900}, locale: 'en-US'});
      assert.equal((await page.textContent('#loginBtn')).trim(), 'SIGN IN');
      assert.equal((await page.textContent('#passkeyBtn')).trim(), 'SIGN IN WITH PASSKEY', 'the passkey button was German before');
      assert.equal((await page.textContent('#loginModeToggle')).trim(), 'NEW HERE? REGISTER');
      assert.equal((await page.textContent('.login-card-title')).trim(), 'ACCESS');
      assert.match(await page.textContent('#loginMaraGreeting'), /Sign in/);
      await page.click('#loginModeToggle');
      assert.equal((await page.textContent('#loginBtn')).trim(), 'CREATE ACCOUNT', 'register mode in English');
      assert.equal((await page.textContent('#loginModeToggle')).trim(), 'HAVE AN ACCOUNT? SIGN IN');
      await page.click('#loginModeToggle');
      assert.equal((await page.textContent('#loginBtn')).trim(), 'SIGN IN', 'back to sign-in in English');
      assert.equal((await page.textContent('#loginModeToggle')).trim(), 'NEW HERE? REGISTER');
      const tileTitles = await page.locator('.login-tile b').allTextContents();
      assert.deepEqual(tileTitles, ['PROJECTS', 'IMAGES', 'RESEARCH', 'VOICE']);
      await context.close();
    }

    // German stays German after the same switch.
    {
      const {context, page} = await open({viewport: {width: 1440, height: 900}});
      await page.click('#loginModeToggle');
      assert.equal((await page.textContent('#loginBtn')).trim(), 'KONTO ERSTELLEN');
      await page.click('#loginModeToggle');
      assert.equal((await page.textContent('#loginBtn')).trim(), 'EINLOGGEN');
      assert.equal((await page.textContent('#passkeyBtn')).trim(), 'MIT PASSKEY ANMELDEN');
      // Signing in still works.
      await page.fill('#email', 'pilot@example.test');
      await page.fill('#password', 'geheim1234');
      await page.click('#loginBtn');
      await page.waitForURL('https://coreui.test/app.html');
      await context.close();
    }

    // Reduced motion: the console is there at once.
    {
      const {context, page} = await open({viewport: {width: 1440, height: 900}, reducedMotion: 'reduce'});
      const opacity = await page.locator('.login-term-line').first().evaluate(el => getComputedStyle(el).opacity);
      assert.equal(opacity, '1', 'reduced motion shows the console lines at once');
      await context.close();
    }

    // Dark theme: dark card and greeting.
    {
      const {context, page} = await open({viewport: {width: 1440, height: 900}}, p => p.addInitScript(() => {
        try { localStorage.setItem('emberCoreUI.preferences.v1', JSON.stringify({theme: 'dark'})); } catch (e) {}
      }));
      assert.equal(await page.evaluate(() => document.documentElement.getAttribute('data-coreui-theme')), 'dark');
      const dark = sel => page.locator(sel).evaluate(el => {
        const m = getComputedStyle(el).backgroundColor.match(/\d+(\.\d+)?/g).map(Number);
        return (m[0] + m[1] + m[2]) / 3 < 80;
      });
      assert.ok(await dark('.login-stage .login-card') && await dark('.login-mara-bubble'), 'dark card and greeting');
      await context.close();
    }
    // Both classic phone/desktop presentations retain the same current auth controls.
    for (const [width,height] of [[390,844],[1440,900]]) {
      for (const theme of ['light','dark']) {
        const {context,page,calls}=await open({viewport:{width,height},reducedMotion:'reduce'},p=>p.addInitScript(theme=>{
          localStorage.setItem('emberCoreUI.preferences.v1',JSON.stringify({theme,uiLanguage:'en'}));
        },theme),'classic');
        assert.equal(await page.locator('.login-classic').count(),1);
        assert.equal(await page.locator('.login-mara').isVisible(),false);
        assert.equal(await page.locator('.login-features').isVisible(),false);
        assert.equal(await page.locator('.login-stage-head').isVisible(),false);
        await page.locator('.login-classic-brand').waitFor({state:'visible',timeout:5000});
        assert.equal(await page.locator('.login-classic-brand').isVisible(),true,JSON.stringify(await page.locator('.login-classic-brand').evaluate(el=>({box:el.getBoundingClientRect().toJSON(),display:getComputedStyle(el).display,visibility:getComputedStyle(el).visibility,root:document.documentElement.outerHTML.slice(0,200),parent:el.parentElement.className})))) ;
        assert.equal(await page.locator('.studio-mark-login .logo').isVisible(),true);
        const card=await box(page,'.login-card');
        assert.ok(Math.abs(card.x+card.width/2-width/2)<2,'classic card horizontally centered');
        assert.ok(card.width<=width-24,'classic card fits phone width');
        assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'classic without horizontal overflow');
        for(const id of ['loginForm','email','password','loginBtn','passkeyBtn','guestBtn','mfaStep','mfaCode','mfaUse-recovery','loginError']) {
          assert.equal(await page.locator('#'+id).count(),1,'one shared '+id);
        }
        await page.locator('.coreui-system-ticker').waitFor({state:'visible'});
        await page.focus('#email');await page.keyboard.press('Tab');assert.equal(await page.evaluate(()=>document.activeElement.id),'password','keyboard order');
        await page.click('#loginModeToggle');assert.equal(await page.locator('#passwordRepeat').isVisible(),true,'registration retained');
        await page.click('#loginModeToggle');
        await page.fill('#email','classic@example.test');await page.fill('#password','geheim1234');
        await page.click('#loginBtn');await page.waitForURL('https://coreui.test/app.html');
        assert.ok(calls.includes('login'),'classic uses current login handler');await context.close();
      }
    }
    assert.deepEqual(errors, [], 'no script errors');
  } finally {
    await browser.close();
  }
  console.log('CoreAI login stage: Mara\'s greeting, console and tiles, her face kept free, phone order, English texts, dark theme and sign-in OK');
})().catch(e => { console.error('Login stage FAIL:', e); process.exit(1); });
