// CoreAI 0.9.46: the three-dot menu of a project on a phone and on a desktop, in a real browser (Playwright).
//   node scripts/project-menu-ui-selftest.cjs
// The real markup of app.html with all its stylesheets in their order and the real js/coreui-projects.js; a stand-in
// for the chat app and for api/console_sessions.php. Until 0.9.46 a tap on the three dots of a project only dimmed a
// phone's screen: on the project pages the shared menu rule (bottom:auto) beat the sheet's own rule, so the sheet
// fell to its place in the page flow below the screen, and its own layer (z-index 220) lay under the dimmed layer
// (1090). Checked here, on the project directory and on a project's page, in both skins: on a phone the sheet is on
// screen, at the bottom edge, the topmost element where its entries are, its entries work, and a tap on the dimmed
// layer closes it; on a desktop the menu stays next to its button without a dimmed layer.
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const read = p => fs.readFileSync(path.join(root, p), 'utf8');
const types = {'.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2',
  '.png': 'image/png', '.svg': 'image/svg+xml', '.webp': 'image/webp'};
const PROJECT = 'a'.repeat(32);

const app = read('app.html');
const head = app.slice(app.indexOf('<head>'), app.indexOf('</head>'));
const styles = (head.match(/<link[^>]+stylesheet[^>]*>/g) || []).filter(link => !/fonts\.googleapis/.test(link));
assert(styles.length >= 10 && styles.some(link => link.includes('coreui-projects.css'))
  && styles.some(link => link.includes('coreui-project-theme.css')), 'the chat page loads the project stylesheets');
assert(styles.findIndex(link => link.includes('coreui-projects.css'))
  < styles.findIndex(link => link.includes('coreui-project-theme.css')), 'the project theme comes after the project styles');
const bodyStart = app.indexOf('<body');
const body = app.slice(app.indexOf('>', bodyStart) + 1, app.lastIndexOf('</body>')).replace(/<script[\s\S]*?<\/script>/g, '');
assert(body.includes('id="coreuiProjectHome"') && body.includes('id="projectHomeMore"')
  && body.includes('id="coreuiProjectDirectory"'), 'the project pages are in app.html');

const harness = skin => `<!doctype html><html lang="de"${skin ? ` data-coreui-skin="${skin}"` : ''}><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
${styles.join('\n')}</head><body>${body}
<script>
window.CoreAIChatApp = {prepareProjectDraft: function () { return true; }, closeDrawer: function () {},
  getSessions: function () { return []; }, syncPinnedSection: function () {}};
</script>
<script src="/js/coreui-projects.js"></script></body></html>`;

async function open(browser, viewport, skin) {
  const context = await browser.newContext({viewport, locale: 'de-DE'});
  await context.route('https://coreui.test/**', async route => {
    const u = new URL(route.request().url());
    if (u.pathname === '/app.html') return route.fulfill({status: 200, contentType: 'text/html', body: harness(skin)});
    if (u.pathname === '/api/console_sessions.php') {
      const action = u.searchParams.get('action');
      if (action === 'projects') {
        return route.fulfill({json: {ok: true, csrf_token: 'c'.repeat(32), projects: [{id: PROJECT, name: 'Testprojekt',
          description: '', instructions_md: '', context_mode: 'open', pinned: false, chat_count: 0,
          created_at: '2026-12-28 09:00:00', updated_at: '2026-12-28 10:00:00'}]}});
      }
      if (action === 'chat_locked_list') return route.fulfill({json: {ok: true, sessions: []}});
      return route.fulfill({json: {ok: true}});
    }
    if (u.pathname.startsWith('/api/')) return route.fulfill({status: 200, json: {ok: true}});
    const file = path.join(root, decodeURIComponent(u.pathname));
    if (!file.startsWith(root) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) return route.fulfill({status: 404, body: ''});
    return route.fulfill({status: 200, contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file)});
  });
  const page = await context.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(String(e)));
  await page.goto('https://coreui.test/app.html');
  await page.waitForFunction(() => window.CoreAIProjects && document.body);
  return {context, page, errors};
}

// What a person sees and taps: the menu's box, the element on top at the centre of each entry, the dimmed layer.
function state(page) {
  return page.evaluate(() => {
    const menu = document.getElementById('projectFloatingMenu');
    const layer = document.querySelector('.project-menu-backdrop');
    if (!menu) return null;
    const box = menu.getBoundingClientRect();
    const entries = Array.from(menu.querySelectorAll('button')).map(b => {
      const r = b.getBoundingClientRect();
      const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
      return {label: b.textContent, onTop: !!hit && b.contains(hit), visible: r.height > 0 && r.top >= 0 && r.bottom <= innerHeight};
    });
    return {hidden: menu.hidden, top: box.top, bottom: box.bottom, left: box.left, right: box.right,
      width: innerWidth, height: innerHeight, entries,
      layer: !!layer && !layer.hidden && getComputedStyle(layer).display !== 'none'};
  });
}

async function phone(browser, skin) {
  const {context, page, errors} = await open(browser, {width: 390, height: 844}, skin);
  const where = skin || 'default skin';
  for (const place of ['directory', 'project']) {
    if (place === 'directory') {
      await page.evaluate(() => window.CoreAIProjects.openDirectory());
      await page.click('.project-directory-options');
    } else {
      await page.evaluate(id => window.CoreAIProjects.openProject(id), PROJECT);
      await page.click('#projectHomeMore');
    }
    const s = await state(page);
    const label = `phone, ${where}, ${place}`;
    assert(s && !s.hidden, label + ': the menu opens');
    assert(s.layer, label + ': the screen behind the sheet is dimmed');
    assert(s.top >= 0 && s.bottom <= s.height + 1 && s.bottom >= s.height - 60,
      label + ': the sheet is on screen at the bottom edge (top ' + s.top + ', bottom ' + s.bottom + ' of ' + s.height + ')');
    assert(s.left <= 1 && s.right >= s.width - 1, label + ': the sheet spans the width of the screen');
    assert.deepEqual(s.entries.map(e => e.label), ['Schließen', 'Details bearbeiten', 'Projekt teilen', 'Projekt anpinnen', 'Projekt löschen'],
      label + ': the entries of the project');
    for (const e of s.entries) assert(e.visible && e.onTop, label + ': "' + e.label + '" is visible and the topmost element');
    // A tap on the dimmed layer above the sheet closes it; an entry does what it says.
    await page.mouse.click(195, 40);
    assert.equal((await state(page)).hidden, true, label + ': a tap on the dimmed layer closes the sheet');
    assert.equal((await state(page)).layer, false, label + ': and removes the dimmed layer');
    await page.click(place === 'directory' ? '.project-directory-options' : '#projectHomeMore');
    await page.click('#projectFloatingMenu >> text=Details bearbeiten');
    assert.equal(await page.isVisible('#projectModalSettings'), true, label + ': "Details bearbeiten" opens the project details');
    assert.equal((await state(page)).hidden, true, label + ': the sheet closes after an entry');
    await page.evaluate(() => { const m = document.querySelector('.project-modal-scrim'); if (m) m.hidden = true; });
    await page.click(place === 'directory' ? '.project-directory-options' : '#projectHomeMore');
    await page.click('#projectFloatingMenu .project-menu-close');
    assert.equal((await state(page)).hidden, true, label + ': "Schließen" closes the sheet');
  }
  assert.deepEqual(errors, [], 'no script error on the phone (' + where + ')');
  await context.close();
}

async function desktop(browser, skin) {
  const {context, page, errors} = await open(browser, {width: 1280, height: 900}, skin);
  const where = skin || 'default skin';
  await page.evaluate(id => window.CoreAIProjects.openProject(id), PROJECT);
  await page.click('#projectHomeMore');
  const s = await state(page);
  const button = await page.evaluate(() => {
    const r = document.getElementById('projectHomeMore').getBoundingClientRect();
    return {top: r.top, bottom: r.bottom, right: r.right};
  });
  const label = `desktop, ${where}`;
  assert(s && !s.hidden && !s.layer, label + ': the menu opens without a dimmed layer');
  assert(s.right - s.left < 400 && Math.abs(s.right - button.right) < 12 && s.top >= button.bottom,
    label + ': the menu sits right under its button');
  for (const e of s.entries.filter(e => e.label !== 'Schließen')) assert(e.visible && e.onTop, label + ': "' + e.label + '" can be clicked');
  await page.mouse.click(40, 860);
  assert.equal((await state(page)).hidden, true, label + ': a click outside closes the menu');
  assert.deepEqual(errors, [], 'no script error on the desktop (' + where + ')');
  await context.close();
}

(async () => {
  const browser = await chromium.launch();
  try {
    for (const skin of ['', 'softglass']) {
      await phone(browser, skin);
      await desktop(browser, skin);
    }
  } finally {
    await browser.close();
  }
  console.log('project-menu-ui-selftest: OK (phone sheet on screen above its dimmed layer on the directory and a project page, entries work, desktop menu at its button, both skins)');
})().catch(e => { console.error(e); process.exit(1); });
