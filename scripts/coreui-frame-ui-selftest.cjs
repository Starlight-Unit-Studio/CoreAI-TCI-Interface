// CoreAI 0.9.60: one layout for Mara's chat (app.html) and the team bridge (team.html) in a real browser
// (Playwright). 0.9.61: Admin Core is no row in either sidebar (it took too much room); it stays a tile in the
// areas for Inhaber and Admin and a link in Settings. The tab bar at the bottom is low (at most 48 pixels on the
// phone), its tabs stay at least 36 pixels high and the icons 24 pixels.
//   node scripts/coreui-frame-ui-selftest.cjs
// Serves both pages with stand-ins for api/auth.php, api/console_sessions.php and api/team_bridge.php (only
// synthetic test data). Checks the rule of 0.9.60: from 900 pixels on the sidebar is the way around CoreAI on
// both pages and no tab is shown; below 900 pixels the sidebar folds away and the tabs at the bottom do that
// work; there is never both. The chat sidebar names Protokolle. 0.9.64: both sidebars lead to the personal TCI's page
// (app.html?area=tci); the team bridge stays a row of its own. 0.9.71: these three area rows are desktop-only;
// the opened phone drawer keeps the chat/project navigation without duplicates.
// The team page shows the chat's sidebar with its conversations (the open one marked, a click opens it, the
// plus opens a new conversation; the button at the top stays for the full list), its settings and sign-out buttons, and its Projekte entry opens the project
// overview of the chat. The areas sheet of the chat closes when the window grows past 900 pixels. English, the
// dark theme, and no sideways scrolling.
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const types = {'.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.woff2': 'font/woff2', '.svg': 'image/svg+xml', '.webp': 'image/webp', '.json': 'application/json'};

const t0 = '2026-12-29 10:00:00';
const agents = [
  {agent_id: 1, alias: 'Inhaber', kind: 'person', transport: 'session', is_test: false, enabled: true, role: 'owner'},
  {agent_id: 2, alias: 'Test Alpha', kind: 'tci', transport: 'test', is_test: true, enabled: true, role: 'member'},
];
const members = [{agent_id: 1, alias: 'Inhaber', kind: 'person', enabled: true, permission: 'write'}, {agent_id: 2, alias: 'Test Alpha', kind: 'tci', enabled: true, permission: 'write'}];
const threads = [
  {thread_id: 7, subject: 'Test Abstimmung', state: 'open', permission: 'write', created_at: t0, updated_at: t0, closed_at: null, members, unacknowledged: 2},
  {thread_id: 8, subject: 'Test Rückblick', state: 'closed', permission: 'write', created_at: t0, updated_at: '2026-12-28 17:00:00', closed_at: '2026-12-28 17:00:00', members, unacknowledged: 0},
];

function answer(file, url, level, calls) {
  calls.push(file + (url.searchParams.get('action') ? '?' + url.searchParams.get('action') : ''));
  if (file === 'auth.php') {
    if (url.searchParams.get('action') === 'logout') return {ok: true};
    return {ok: true, user_id: 1, username: 'inhaber', display_name: 'Test Person', assistant_name: 'Mara', permission_level: level, is_guest: false, csrf_token: 'tok-frame', avatars: {}};
  }
  if (file === 'console_sessions.php') return {ok: true, sessions: [], projects: [], csrf_token: 'tok-frame'};
  if (file === 'team_bridge.php') {
    const action = url.searchParams.get('action');
    if (action === 'status') return {ok: true, bridge: {enabled: true, paused: false, limits: {body_bytes: 8192, read_max: 50, sends_per_minute: 10}}, me: agents[0], participants: agents};
    if (action === 'threads') return {ok: true, threads};
    if (action === 'messages') return {ok: true, messages: [], last_cursor: null, next_cursor: null};
    return {ok: true};
  }
  return {ok: true};
}

async function open(browser, page, viewport, opts) {
  const o = Object.assign({level: 0, mobile: false, scheme: 'light', lang: ''}, opts || {});
  const ctx = await browser.newContext({viewport, isMobile: o.mobile, hasTouch: o.mobile, locale: 'de-DE', colorScheme: o.scheme});
  const calls = [];
  const errors = [];
  if (o.lang) await ctx.addInitScript(lang => { try { localStorage.setItem('emberCoreUI.preferences.v1', JSON.stringify({uiLanguage: lang})); } catch (e) { /* no storage */ } }, o.lang);
  await ctx.route('**/*', async route => {
    const url = new URL(route.request().url());
    if (url.hostname !== 'coreui.test') return route.abort();
    if (url.pathname.startsWith('/api/')) {
      return route.fulfill({contentType: 'application/json', body: JSON.stringify(answer(path.basename(url.pathname), url, o.level, calls))});
    }
    const file = path.join(root, decodeURIComponent(url.pathname));
    if (!file.startsWith(root) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) return route.fulfill({status: 404, body: ''});
    return route.fulfill({contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file)});
  });
  const tab = await ctx.newPage();
  tab.on('pageerror', e => errors.push(String(e)));
  await tab.goto('https://coreui.test/' + page);
  await tab.waitForTimeout(1200);
  return {ctx, tab, calls, errors};
}

const shown = (tab, sel) => tab.evaluate(s => {
  const n = document.querySelector(s);
  if (!n || n.hidden) return false;
  const cs = getComputedStyle(n);
  if (cs.display === 'none' || cs.visibility === 'hidden') return false;
  const r = n.getBoundingClientRect();
  return r.width > 0 && r.height > 0 && r.right > 0 && r.left < innerWidth;
}, sel);
const sideways = tab => tab.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
// No link to Admin Core and no row named Admin Core in a sidebar (0.9.61).
const noAdminIn = sel => {
  const d = document.querySelector(sel);
  return !!d && !d.querySelector('a[href^="admin"], a[href^="./admin"], [data-coreui-admin]')
    && !Array.from(d.querySelectorAll('a, button, span')).some(n => n.textContent.trim() === 'Admin Core');
};
// The height of the tab bar, of a tab and of its icon, in pixels.
const bar = ([barSel, tabSel]) => {
  const h = s => Math.round(document.querySelector(s).getBoundingClientRect().height);
  return {bar: h(barSel), tab: h(tabSel), icon: h(tabSel + ' svg')};
};

(async () => {
  const browser = await chromium.launch();
  let checks = 0;
  const ok = (cond, what) => { assert.ok(cond, what); checks++; };
  try {
    // The chat on the PC: the sidebar with every area, no tab, no areas sheet.
    for (const width of [900, 1280, 1920]) {
      const {ctx, tab, errors} = await open(browser, 'app.html', {width, height: 860}, {level: 0});
      ok(await shown(tab, '#drawer'), `chat ${width}: the sidebar is shown`);
      ok(!(await shown(tab, '#appTabs')), `chat ${width}: no tabs beside the sidebar`);
      for (const id of ['#sidebarPersonalTci', '#sidebarTeamBridge', '#sidebarProtocols']) ok(await shown(tab, id), `chat ${width}: ${id} in the sidebar`);
      ok(await tab.getAttribute('#sidebarPersonalTci', 'href') === 'app.html?area=tci', 'the personal TCI goes to its page (0.9.64)');
      ok(await tab.getAttribute('#sidebarProtocols', 'href') === 'protocols.html', 'Protokolle goes to protocols.html');
      ok(await tab.evaluate(noAdminIn, '#drawer'), `chat ${width}: no Admin Core row in the sidebar`);
      ok(await sideways(tab) <= 0, `chat ${width}: no sideways scrolling`);
      ok(await tab.evaluate(() => document.querySelector('#drawer .brand-signature').textContent === 'TERRA-NET MATRIX // N-73 // v' + document.querySelector('meta[name="application-version"]').content), `chat ${width}: the signature with the version of the page`);
      ok(!errors.length, `chat ${width}: no page error ${errors.join(' ')}`);
      await ctx.close();
    }
    // Admin Core: in no sidebar for anyone; the tile in the areas only for Inhaber (0) and Admin (1), on both pages.
    for (const [level, want] of [[0, true], [1, true], [2, false], [4, false]]) {
      const a = await open(browser, 'app.html', {width: 1280, height: 860}, {level});
      ok(await a.tab.evaluate(noAdminIn, '#drawer'), `chat: no Admin Core in the sidebar for level ${level}`);
      ok(await a.tab.evaluate(() => document.getElementById('appTileAdmin').hidden) === !want, `chat tile: Admin Core for level ${level}: ${want}`);
      await a.ctx.close();
      const t = await open(browser, 'team.html', {width: 1280, height: 860}, {level});
      ok(await t.tab.evaluate(noAdminIn, '#teamDrawer'), `team: no Admin Core in the sidebar for level ${level}`);
      ok(await t.tab.evaluate(() => document.getElementById('teamTileAdmin').hidden) === !want, `team tile: Admin Core for level ${level}: ${want}`);
      await t.ctx.close();
    }
    // Settings keeps the way to Admin Core.
    ok(/id="adminSettingsLink"[^>]*href="\.\/admin\/index\.html"/.test(fs.readFileSync(path.join(root, 'settings.html'), 'utf8')), 'Settings keeps its Admin Core link');

    // The team page on the PC: the chat's sidebar with the conversations.
    {
      // Where the gear, sign-out, logo, signature and ticker stand in the chat's sidebar: the team page puts them in the same place.
      const PARTS = ['#btnSettings', '#btnLogout', '.ren-matrix', '.brand-signature', '.core-ticker'];
      const where = (tab, drawer) => tab.evaluate(([d, parts]) => parts.map(sel => {
        const n = document.querySelector(d + ' ' + sel); if (!n) return null;
        const r = n.getBoundingClientRect(); return [Math.round(r.left), Math.round(r.top), Math.round(r.width), Math.round(r.height)];
      }), [drawer, PARTS]);
      const chat = await open(browser, 'app.html', {width: 1280, height: 860}, {level: 0});
      const inChat = await where(chat.tab, '#drawer');
      await chat.ctx.close();
      const {ctx, tab, calls, errors} = await open(browser, 'team.html', {width: 1280, height: 860}, {level: 0});
      const inTeam = await where(tab, '#teamDrawer');
      ok(inChat.every(Boolean) && PARTS.every((sel, i) => inTeam[i] && inTeam[i].every((v, k) => Math.abs(v - inChat[i][k]) <= 2)),
        'team PC: gear, sign-out, logo, signature and ticker where the chat has them ' + JSON.stringify({inChat, inTeam}));
      ok(await shown(tab, '#teamDrawer'), 'team PC: the sidebar is shown');
      ok(!(await shown(tab, '.team-tabs')), 'team PC: no tabs beside the sidebar');
      ok(await shown(tab, '#teamThreadsButton'), 'team PC: the conversations button stays (the full list and a new conversation)');
      ok(await shown(tab, '#teamPeopleButton'), 'team PC: the participants button stays');
      const beside = await tab.evaluate(() => {
        const d = document.getElementById('teamDrawer').getBoundingClientRect();
        return ['#teamThreadsButton', '#teamChip', '#teamPeopleButton', '#teamComposer', '#teamMessages'].every(sel => {
          const n = document.querySelector(sel); if (!n) return true;
          const r = n.getBoundingClientRect(); return !r.width || (r.left >= d.right - 1 && r.right <= innerWidth + 1);
        });
      });
      ok(beside, 'team PC: the page content stands beside the sidebar, not under it');
      ok(await shown(tab, '#teamDrawer .ren-matrix') && await shown(tab, '#teamDrawer .core-ticker'), 'team PC: the logo and the ticker of the chat');
      // The signature under the logo names the page's own version, as in the chat.
      ok(await tab.evaluate(() => document.querySelector('#teamDrawer .brand-signature').textContent === 'TERRA-NET MATRIX // N-73 // v' + document.querySelector('meta[name="application-version"]').content), 'team PC: the signature with the version of the page');
      ok(await tab.getAttribute('#teamSideNewChat', 'href') === 'app.html', 'team PC: Neuer Chat goes to the chat');
      ok(await tab.getAttribute('#teamSideProjects', 'href') === 'app.html?projects=1', 'team PC: Projekte opens the project overview of the chat');
      for (const id of ['#teamSideTci', '#teamSideBridge', '#teamSideProtocols']) ok(await shown(tab, id), 'team PC: ' + id + ' is visible in the sidebar');
      ok(await tab.getAttribute('#teamSideBridge', 'aria-current') === 'page', 'team PC: the team bridge is the current entry');
      ok(await tab.getAttribute('#teamSideProtocols', 'href') === 'protocols.html', 'team PC: Protokolle');
      ok(await tab.getAttribute('#teamSideTci', 'href') === 'app.html?area=tci', 'team PC: the personal TCI (0.9.64)');
      const rows = await tab.$$eval('#teamSideThreadList li', l => l.map(n => [n.querySelector('strong').textContent, n.querySelector('small').textContent, n.classList.contains('current')]));
      ok(rows.length === 2 && rows[0][0] === 'Test Abstimmung' && rows[0][1] === 'Offen · 2 unbestätigt' && rows[1][1] === 'Geschlossen', 'team PC: both conversations in the sidebar ' + JSON.stringify(rows));
      ok(await tab.evaluate(() => document.getElementById('teamSideThreadsEmpty').hidden), 'team PC: no empty note beside conversations');
      const full = await tab.evaluate(() => { const l = document.querySelector('#teamSideThreadList li'); const u = l.parentElement, cs = getComputedStyle(u); return l.getBoundingClientRect().width >= u.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight) - 1; });
      ok(full, 'team PC: a conversation row takes the full width of the sidebar');
      ok(await tab.evaluate(() => document.querySelector('#teamSideThreadList li strong').hasAttribute('data-no-translate')), 'team PC: the subject stays as written');
      await tab.click('#teamSideThreadList li:nth-child(2) button');
      await tab.waitForTimeout(300);
      ok(await tab.textContent('#teamTitle') === 'Test Rückblick', 'team PC: a click on a row opens that conversation');
      ok(await tab.evaluate(() => { const c = document.querySelectorAll('#teamSideThreadList li.current'); return c.length === 1 && c[0].textContent.indexOf('Test Rückblick') === 0; }), 'team PC: the open conversation is marked');
      ok(calls.includes('team_bridge.php?messages'), 'team PC: opening reads its messages');
      await tab.click('#teamSideNewThread');
      await tab.waitForTimeout(200);
      ok(await shown(tab, '#teamNewThread'), 'team PC: the plus opens a new conversation');
      ok(await sideways(tab) <= 0, 'team PC: no sideways scrolling');
      const before = calls.length;
      await Promise.all([tab.waitForURL(/settings\.html$/), tab.click('#btnSettings')]);
      ok(calls.length >= before, 'team PC: the gear opens the settings');
      ok(!errors.length, 'team PC: no page error ' + errors.join(' '));
      await ctx.close();
    }
    {
      const {ctx, tab, calls} = await open(browser, 'team.html', {width: 1280, height: 860}, {level: 0});
      await Promise.all([tab.waitForURL(/login\.html$/), tab.click('#btnLogout')]);
      ok(calls.includes('auth.php?logout'), 'team PC: sign out asks the server to end the session');
      await ctx.close();
    }
    // The chat's project overview opened from the team page's Projekte entry.
    {
      const {ctx, tab} = await open(browser, 'app.html?projects=1', {width: 1280, height: 860}, {level: 0});
      ok(await tab.evaluate(() => document.body.classList.contains('project-home-active') && !document.getElementById('coreuiProjectDirectory').hidden), 'app.html?projects=1 opens the project overview');
      await ctx.close();
    }

    // The phone and every width below 900 pixels: the tabs, never the sidebar beside them.
    for (const [width, mobile] of [[390, true], [760, false], [899, false]]) {
      const a = await open(browser, 'app.html', {width, height: 844}, {level: 0, mobile});
      ok(await shown(a.tab, '#appTabs'), `chat ${width}: the tabs are shown`);
      const ab = await a.tab.evaluate(bar, ['#appTabs', '.coreui-tab']);
      ok(ab.bar <= 48 && ab.tab >= 36 && ab.icon === 24, `chat ${width}: a low tab bar ` + JSON.stringify(ab));
      ok(!(await shown(a.tab, '#drawer')), `chat ${width}: the sidebar is folded away`);
      // Open the real mobile drawer: just being off-screen would not test removal of the duplicate links.
      await a.tab.click('#btnDrawer');
      await a.tab.waitForSelector('#drawer.open');
      await a.tab.waitForFunction(() => document.getElementById('drawer').getBoundingClientRect().left >= -1);
      ok(await shown(a.tab, '#btnNewSession') && await shown(a.tab, '#sidebarProjectsToggle'), `chat ${width}: New chat and Projects remain in the open drawer`);
      ok(await shown(a.tab, '#sidebarPinnedToggle') && await shown(a.tab, '#sidebarRecentToggle'), `chat ${width}: the chat list sections remain`);
      for (const id of ['#sidebarPersonalTci', '#sidebarTeamBridge', '#sidebarProtocols']) {
        ok(await a.tab.evaluate(sel => {
          const link = document.querySelector(sel);
          const row = link && link.closest('.coreui-desktop-area');
          return !!row && getComputedStyle(row).display === 'none' && row.getClientRects().length === 0 && !link.checkVisibility();
        }, id), `chat ${width}: ${id} is absent from the opened drawer without an empty row`);
      }
      await a.tab.click('#drawerClose');
      await a.tab.waitForFunction(() => !document.getElementById('drawer').classList.contains('open'));
      ok(await shown(a.tab, '#appTabTci'), `chat ${width}: the personal TCI bottom tab remains`);
      await a.tab.click('#appTabAreas');
      await a.tab.waitForTimeout(150);
      ok(await shown(a.tab, '#appAreas') && await shown(a.tab, '#appTileAdmin'), `chat ${width}: the areas with Admin Core for the Inhaber`);
      ok(!(await shown(a.tab, '#messagesArea')), `chat ${width}: the areas take the place of the chat`);
      ok(await shown(a.tab, '#appAreas a[href="team.html"]') && await shown(a.tab, '#appAreas a[href="protocols.html"]'), `chat ${width}: the Team bridge and Logs tiles remain accessible`);
      ok(await sideways(a.tab) <= 0, `chat ${width}: no sideways scrolling`);
      await a.ctx.close();
      const t = await open(browser, 'team.html', {width, height: 844}, {level: 0, mobile});
      ok(await shown(t.tab, '.team-tabs'), `team ${width}: the tabs are shown`);
      const tb = await t.tab.evaluate(bar, ['.team-tabs', '.team-tab']);
      ok(tb.bar <= 48 && tb.tab >= 36 && tb.icon === 24, `team ${width}: a low tab bar ` + JSON.stringify(tb));
      ok(!(await shown(t.tab, '#teamDrawer')), `team ${width}: no sidebar`);
      for (const id of ['#teamSideTci', '#teamSideBridge', '#teamSideProtocols']) {
        ok(await t.tab.evaluate(sel => getComputedStyle(document.querySelector(sel)).display === 'none', id), `team ${width}: ${id} is desktop-only`);
      }
      // Pushed out of the picture is not enough: its links must not be reached with the keyboard either.
      ok(await t.tab.evaluate(() => [...document.querySelectorAll('#teamDrawer a, #teamDrawer button')]
        .every(n => !n.checkVisibility({visibilityProperty: true}))), `team ${width}: the sidebar's links are not reached with the keyboard`);
      ok(await shown(t.tab, '#teamThreadsButton'), `team ${width}: the conversations button`);
      ok(await sideways(t.tab) <= 0, `team ${width}: no sideways scrolling`);
      await t.ctx.close();
    }
    // The areas sheet closes when the window grows past 900 pixels; the chat is back.
    {
      const {ctx, tab} = await open(browser, 'app.html', {width: 800, height: 860}, {level: 0});
      await tab.click('#appTabAreas');
      await tab.waitForTimeout(150);
      ok(await shown(tab, '#appAreas'), 'chat 800: the areas open');
      await tab.setViewportSize({width: 1280, height: 860});
      await tab.waitForTimeout(250);
      ok(await tab.evaluate(() => document.getElementById('appAreas').hidden && !document.querySelector('.app-shell').classList.contains('coreui-areas-open')), 'chat: grown past 900 pixels, the areas close');
      ok(await shown(tab, '#messagesArea') && !(await shown(tab, '#appTabs')), 'chat: grown past 900 pixels, the chat and the sidebar, no tabs');
      for (const id of ['#sidebarPersonalTci', '#sidebarTeamBridge', '#sidebarProtocols']) ok(await shown(tab, id), 'chat: resized to desktop, ' + id + ' restored');
      await ctx.close();
    }

    // English and the dark theme.
    {
      const {ctx, tab} = await open(browser, 'team.html', {width: 1280, height: 860}, {level: 0, lang: 'en'});
      const side = await tab.evaluate(() => Array.from(document.querySelectorAll('#teamDrawer .sidebar-projects-link span, #teamDrawer .hud-button-copy strong, #teamSideThreadsTitle')).map(n => n.textContent.trim()));
      ok(JSON.stringify(side) === JSON.stringify(['New chat', 'Projects', 'Personal TCI', 'Team bridge', 'Logs', 'Conversations']), 'team PC in English: ' + JSON.stringify(side));
      ok(await tab.evaluate(() => document.querySelector('#teamSideThreadList li small').textContent) === 'Open · 2 unconfirmed', 'team PC in English: the state of a conversation');
      ok(await tab.evaluate(() => document.querySelector('#teamSideThreadList li strong').textContent) === 'Test Abstimmung', 'team PC in English: the subject stays as written');
      await ctx.close();
      const a = await open(browser, 'app.html', {width: 1280, height: 860}, {level: 0, lang: 'en'});
      ok(await a.tab.evaluate(() => document.querySelector('#sidebarProtocols span').textContent) === 'Logs', 'chat PC in English: Logs');
      await a.ctx.close();
      const d = await open(browser, 'team.html', {width: 1280, height: 860}, {level: 0, scheme: 'dark'});
      await d.tab.evaluate(() => document.documentElement.setAttribute('data-coreui-theme', 'dark'));
      ok(await shown(d.tab, '#teamDrawer') && await d.tab.evaluate(() => getComputedStyle(document.querySelector('#teamDrawer')).backgroundImage !== ''), 'team PC dark: the sidebar is drawn');
      await d.ctx.close();
    }
  } finally {
    await browser.close();
  }
  console.log(`CoreAI one layout for chat and team bridge: sidebar from 900 pixels without Admin Core, a low tab bar below, the Admin Core tile by role, the team conversations in the sidebar, English OK (${checks} checks)`);
})().catch(e => { console.error('FAIL: ' + (e && e.message || e)); process.exit(1); });
