// CoreAI 0.8.84: the Core install window, Manage Cores, the Core licence, the Core library, the update
// window and the CoreAI Update card, the image viewer and the image editor in English in a real
// browser (Playwright).
//   node scripts/ui-language-core-ui-selftest.cjs
// A page with the real markup of these windows (cut out of app.html and settings.html), the real
// scripts and stylesheets and a stand-in server. Checks: every text and label CoreAI writes is English;
// the licence text and the change notes stay exactly as written, even where they hold words the
// interface knows; the licence block's own status line is English; "Wiederholen" is Retry in the update
// window and Redo in the image editor; numbers are written the English way (9.6 GB); Core and model
// names stay; switching back to German restores the German texts; no page errors.
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const types = {'.css': 'text/css', '.js': 'text/javascript', '.html': 'text/html', '.jpg': 'image/jpeg', '.woff2': 'font/woff2'};
// Words only German has, or umlauts, mark a text as German.
const GERMAN = /[äöüÄÖÜß„]|\b(?:und|oder|der|die|das|den|dem|des|nicht|mit|für|ist|sind|ein|eine|ich|wird|wurde|noch|von|im|bei|nach|Stufe|Stufen|Lizenz|Bild|Fehler|Datei|gesamt|frei|braucht|Speicherplatz|Arbeitsspeicher|Prozessor|Tempo|mittel|flott|Neustart|Sichern|Laden|Wiederholen|Später|Aktualisieren|Installieren|Entfernen|Abbrechen|Schließen|Treffer|Quelle|Werkzeug|Pinsel|Radierer|Rückgängig|Herunterladen|Gespeichert|Bearbeiten|Auflösung)\b/;

// The real markup of a window: an element with everything in it, cut out of a page.
function block(html, start) {
  const at = html.indexOf(start);
  assert.ok(at >= 0, 'markup missing: ' + start);
  const tag = /^<(\w+)/.exec(start)[1];
  const re = new RegExp('<(/?)' + tag + '\\b[^>]*>', 'g');
  re.lastIndex = at;
  let depth = 0, m;
  while ((m = re.exec(html))) {
    depth += m[1] ? -1 : 1;
    if (!depth) return html.slice(at, re.lastIndex);
  }
  throw new Error('unclosed markup: ' + start);
}
const app = read('app.html');
const settings = read('settings.html');
const PAGE = `<!doctype html><html lang="de"><head><meta charset="utf-8">
<link rel="stylesheet" href="/css/console.css"><link rel="stylesheet" href="/css/coreui-update.css">
<link rel="stylesheet" href="/css/coreui-theme.css"><link rel="stylesheet" href="/css/coreui-image-viewer.css">
<link rel="stylesheet" href="/css/settings.css"></head><body>
${block(app, '<div class="core-install" id="coreInstall"')}
${block(app, '<div class="core-generator-license" id="coreGeneratorLicense"')}
${block(app, '<div class="core-library" id="coreLibrary"')}
${block(settings, '<section class="settings-panel cfg-card wide amber settings-panel-update" id="updateCard"')}
<script src="/js/coreui-ui-lang-en.js"></script>
<script src="/js/coreui-ui-language.js"></script>
<script src="/js/coreui-core-install.js"></script>
<script src="/js/coreui-model-library.js"></script>
<script src="/js/coreui-image-viewer.js"></script>
<script src="/js/coreui-image-editor.js"></script>
<script src="/js/coreui-update.js"></script></body></html>`;

// Texts others wrote, with words the interface knows: they must stay as written.
const LICENSE = 'FLUX Non-Commercial License v2.1\n\nSchließen Sie diesen Vertrag nur, wenn Sie zustimmen.\nAbbrechen ist jederzeit möglich.';
const NOTES = '## 0.8.85\n\n- **Einstellungen:** Speichern geht schneller.\n- Schließen und Abbrechen bleiben.\n\nAktualisieren';
const GIB = 1073741824;
// Texts that read the same in English and German.
const SAME = /^(?:[^A-Za-zÄÖÜäöüß]*|[\w.:\/+-]*\d[\w.:\/+-]*|[\w.-]+:[\w.-]+|[a-z0-9]+(?:-[a-z0-9]+)+|\d+(?:[.,]\d+)? ?(?:px|%|B|KB|MB|GB|GiB)|pGen Engine (?:Standard|Magic) \(\d+B\))$/;
const SHARED = new Set(['Ollama', 'Hugging Face', 'Ollama + Hugging Face', 'CoreAI', 'Update', 'Download', 'Commit', 'Original',
  'COREAI UPDATE', 'UPDATES', 'AUTO-UPDATE', '(OPTIONAL)', 'PGEN CORE', 'QUANTUM GEN ENGINE', 'FLUX Non-Commercial License v2.1',
  'Apache-2.0', 'Normal', 'TCI', 'TCI Core Schnell', 'TCI Core Normal', 'TCI Core Plus', 'TCI Core Premium', 'Winter.jpg']);
// What the Core library shows from Ollama and Hugging Face stays as they wrote it.
const LIBRARY = ['Ollama · Qwen3 is the latest generation of Qwen models.', 'Hugging Face · GGUF files for local use.'];

const ROWS = [
  {key: 'ollama', label: 'Ollama', value: 'Version 0.40.6 erreichbar', state: 'ok'},
  {key: 'ram', label: 'Arbeitsspeicher', value: '31 GB gesamt, 6,2 GB frei · braucht ca. 9,6 GB, Ollama muss dafür andere Cores entladen', state: 'warn'},
  {key: 'cpu', label: 'Prozessor', value: '20 Threads · AVX-512', state: 'ok'},
  {key: 'disk', label: 'Speicherplatz', value: '20 GB frei · Download ca. 8 GB, danach wird es eng', state: 'warn'},
  {key: 'speed', label: 'Tempo', value: 'mittel (Richtwert für den Prozessor)', state: 'ok'}
];
const TIERS = [
  {tier: 'schnell', label: 'TCI Core Schnell', base: 'gemma4:e2b', download_gb: 7.5, local: ['gemma4:e2b'], removable: ['gemma4:e2b'], cloud: [],
    alias_of: 'gemma4:e4b', cloud_base: null, cloud_missing: false, status: 'installed'},
  {tier: 'normal', label: 'TCI Core Normal', base: 'gemma4:e4b', download_gb: 9.6, local: ['ember-coreui:latest', 'gemma4:e4b'], removable: [],
    cloud: [], alias_of: null, cloud_base: null, cloud_missing: false, status: 'installed'},
  {tier: 'plus', label: 'TCI Core Plus', base: 'gemma4:12b', download_gb: 8, local: [], cloud: [], alias_of: null,
    cloud_base: 'gemma4:12b-cloud', cloud_missing: false, status: 'missing'},
  {tier: 'premium', label: 'TCI Core Premium', base: 'gemma4:31b', download_gb: 20, local: [], cloud: ['gemma4:31b-cloud'],
    alias_of: null, cloud_base: 'gemma4:31b-cloud', cloud_missing: false, status: 'cloud'}
];
const PGEN = {active: 'flux2-klein-4b-standard', engine_ready: true, can_install_9b: true, license_accepted: false, models: [
  {id: 'flux2-klein-4b-standard', label: 'pGen Engine Standard (4B)', base_model: 'flux2-klein-4b', mode: 'standard', license_required: false,
    license: 'Apache-2.0', ready: true, base_installed: true, base_ready: true, installed: true, loading: false, prepare_required: false,
    seconds_512: 67, ram_1024_gb: 14.4},
  {id: 'flux2-klein-9b-standard', label: 'pGen Engine Standard (9B)', base_model: 'flux2-klein-9b', mode: 'standard', license_required: true,
    license: 'FLUX Non-Commercial License v2.1', ready: false, base_installed: false, base_ready: false, installed: false, loading: false,
    prepare_required: false, seconds_512: 137, ram_1024_gb: 22.6}
]};
const UPDATING = {running: true, kind: 'update', label: 'TCI Core Normal', item: 2, items: 3, phase: 'pull', step: 'Lädt herunter …',
  completed: 3.4 * GIB, total: 9.6 * GIB, percent: 35};
const INSTALLED = [
  {name: 'ember-coreui:latest', label: 'TCI Core Normal', kind: 'tci', updatable: true, size_bytes: 9.6 * GIB, parameter_size: '8B',
    removable: false, protected_reason: 'Der Standard-Core muss installiert bleiben.'},
  {name: 'gemma4:e4b', label: 'gemma4:e4b', kind: 'local', updatable: true, size_bytes: 9.6 * GIB, parameter_size: '8B',
    removable: false, protected_reason: 'Die Basis des Standard-Cores bleibt geschützt.'},
  {name: 'qwen3:4b', label: 'qwen3:4b', kind: 'local', updatable: true, size_bytes: 2.5 * GIB, parameter_size: '4B', removable: true, protected_reason: ''},
  {name: 'gpt-oss:120b-cloud', label: 'gpt-oss:120b-cloud', kind: 'cloud', updatable: false, size_bytes: 0, parameter_size: '', removable: true,
    protected_reason: ''}
];

function update(over) {
  return Object.assign({installed: true, state: 'idle', phase: '', running: false, queued_seconds: 0, stalled: false, message: '',
    available: true, current_version: '0.8.84', current_commit: 'aaaaaaa', latest_version: '0.8.85', latest_commit: 'bbbbbbb',
    notes: NOTES, checked_at: '2026-12-08T08:00:00Z', check_error: '', checking: false, auto_enabled: false, snooze_seconds: 0}, over || {});
}

function server() {
  const srv = {update: update(), running: false, install: null, licenseGate: null, removed: false};
  srv.route = async route => {
    const request = route.request();
    const url = new URL(request.url());
    const file = decodeURIComponent(url.pathname);
    if (file === '/core.html') return route.fulfill({contentType: 'text/html', body: PAGE});
    if (file === '/api/update.php') {
      const action = url.searchParams.get('action');
      if (request.method() === 'POST') {
        if (action === 'later') {
          srv.update = update(Object.assign({}, srv.update, {snooze_seconds: 1500}));
          return route.fulfill({json: {ok: true, snooze_until: Math.floor(Date.now() / 1000) + 1500, snooze_seconds: 1500}});
        }
        if (action === 'start') {
          srv.running = true;
          return route.fulfill({json: {ok: true, running: true, state: 'running', phase: 'download', version: '0.8.84', update: srv.update}});
        }
        return route.fulfill({json: {ok: true}});
      }
      if (srv.running) {
        return route.fulfill({json: {ok: true, running: true, state: 'running', phase: 'download', step: 'Downloading the new version',
          percent: 41, version: '0.8.84', owner: true, update: Object.assign({}, srv.update, {running: true}), csrf_token: 'tok'}});
      }
      return route.fulfill({json: {ok: true, running: false, state: srv.update.state, version: '0.8.84', owner: true, update: srv.update, csrf_token: 'tok'}});
    }
    if (file === '/api/user_settings.php') {
      const q = url.searchParams;
      if (request.method() === 'POST') {
        const body = JSON.parse(request.postData() || '{}');
        if (body.action === 'installed_core_uninstall') { srv.removed = true; return route.fulfill({json: {ok: true, removed: [body.model]}}); }
        if (body.action === 'ollama_library_install') {
          return route.fulfill({json: {ok: true, install: {kind: 'library', running: true, phase: 'pull', step: 'Lädt herunter …', percent: 12,
            completed: 1.2 * GIB, total: 9.6 * GIB}}});
        }
        return route.fulfill({json: {ok: true}});
      }
      if (q.has('core_generator_license')) {
        if (srv.licenseGate) await srv.licenseGate;
        return route.fulfill({json: {ok: true, license: {name: 'FLUX Non-Commercial License v2.1', text: LICENSE, sha256: 'a'.repeat(64),
          accepted: false}, csrf_token: 'tok'}});
      }
      if (q.has('pgen')) return route.fulfill({json: {ok: true, pgen: PGEN, csrf_token: 'tok'}});
      if (q.has('core_install')) {
        return route.fulfill({json: {ok: true, can_install: true, install: null, csrf_token: 'tok', auto: {enabled: true, last: 1765180800, next: 1765785600},
          check: {tier: 'plus', label: 'TCI Core Plus', base: 'gemma4:12b', core: 'ember-coreui:12b', download_gb: 9.6, installed: false,
            verdict: 'knapp', blocked: false, rows: ROWS, cloud_base: 'gemma4:12b-cloud'}}});
      }
      if (q.has('core_manage')) {
        return route.fulfill({json: {ok: true, tiers: TIERS, plan: [{base: 'gemma4:e2b', label: 'TCI Core Schnell'}, {base: 'gemma4:e4b', label: 'TCI Core Normal'}],
          auto: {enabled: true, last: 1765180800, next: 1765785600}, install: srv.install, csrf_token: 'tok'}});
      }
      if (q.has('core_cloud')) {
        return route.fulfill({json: {ok: true, cloud: {version: '0.11.2', version_ok: false, min_version: '0.12.0', account: {state: 'unsupported'}}}});
      }
      if (q.has('core_install_status')) return route.fulfill({json: {ok: true, install: srv.install}});
      if (q.has('core_installed')) {
        return route.fulfill({json: {ok: true, cores: srv.removed ? INSTALLED.filter(core => core.name !== 'qwen3:4b') : INSTALLED, csrf_token: 'tok'}});
      }
      if (q.has('core_library_search')) {
        return route.fulfill({json: {ok: true, models: [{name: 'qwen3', source: 'ollama', summary: 'Qwen3 is the latest generation of Qwen models.'},
          {name: 'unsloth/Qwen3-8B-GGUF', source: 'huggingface', summary: 'GGUF files for local use.'}], unavailable_sources: ['Hugging Face'], csrf_token: 'tok'}});
      }
      if (q.has('ollama_detail')) {
        return route.fulfill({json: {ok: true, detail: {name: 'qwen3', description: 'Qwen3 models for local use.', license: 'Apache-2.0',
          url: 'https://ollama.com/library/qwen3', tags: [{name: 'qwen3:8b', size: '5,2 GB', installed: false}, {name: 'qwen3:4b', size: '2,5 GB', installed: true}]}}});
      }
      return route.fulfill({json: {ok: true}});
    }
    const full = path.join(root, file);
    if (!full.startsWith(root + path.sep) || !fs.existsSync(full)) return route.fulfill({status: 404, body: ''});
    return route.fulfill({contentType: types[path.extname(full)] || 'application/octet-stream', body: fs.readFileSync(full)});
  };
  return srv;
}

(async () => {
  const browser = await chromium.launch();
  try {
    const context = await browser.newContext({viewport: {width: 1280, height: 900}, locale: 'de-DE'});
    await context.addInitScript(() => {
      window.__prefs = {uiLanguage: 'en'};
      window.CoreUIPreferences = {load: () => window.__prefs};
      // Every text and label CoreAI wrote inside a window, outside the places that keep what others wrote.
      window.__texts = (selector, keep) => {
        const box = document.querySelector(selector);
        if (!box) return null;
        const texts = [];
        const walker = document.createTreeWalker(box, NodeFilter.SHOW_TEXT);
        let node;
        while ((node = walker.nextNode())) {
          const text = node.nodeValue.replace(/\s+/g, ' ').trim();
          if (text && !(keep && node.parentElement.closest(keep))) texts.push(text);
        }
        [box, ...box.querySelectorAll('[aria-label], [title], [placeholder]')].forEach(element => {
          if (keep && element.closest(keep)) return;
          ['aria-label', 'title', 'placeholder'].forEach(name => { if (element.getAttribute(name)) texts.push(element.getAttribute(name)); });
        });
        return texts;
      };
    });
    const srv = server();
    await context.route('https://coreui.test/**', srv.route);
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(String(error && error.message || error)));
    await page.goto('https://coreui.test/core.html');
    assert.equal(await page.evaluate(() => document.documentElement.lang), 'en', 'the page is English');
    const texts = (selector, keep) => page.evaluate(([selector, keep]) => window.__texts(selector, keep), [selector, keep || '']);
    const settle = () => page.waitForTimeout(150);
    const noGerman = (list, where) => {
      const german = list.filter(text => GERMAN.test(text));
      assert.deepEqual(german, [], 'German left in ' + where + ': ' + JSON.stringify(german));
    };
    const language = async lang => {
      await page.evaluate(lang => { window.__prefs = {uiLanguage: lang}; window.dispatchEvent(new Event('coreui:preferences')); }, lang);
      await settle();
    };
    // Each text of a window in English and in German: a text that reads the same in both is German left
    // over, unless it is signs and numbers, a Core, model or version name, or a word both languages share.
    const digits = list => list.map(text => text.replace(/\d/g, '#'));
    const english = async (selector, keep, where, kept) => {
      const shown = await texts(selector, keep);
      await language('de');
      const german = await texts(selector, keep);
      await language('en');
      assert.deepEqual(digits(await texts(selector, keep)), digits(shown), where + ': the same English again after German');
      assert.equal(german.length, shown.length, where + ': as many texts in German as in English');
      // A list of names (joined by ", " or " · ") is neutral when each name is.
      const neutral = text => text.split(/ · |, /).every(part => SAME.test(part) || SHARED.has(part));
      const left = shown.filter((text, i) => text === german[i] && !neutral(text) && !(kept || []).includes(text));
      assert.deepEqual(left, [], where + ': the same in English and German: ' + JSON.stringify(left));
      noGerman(shown, where);
      return shown;
    };
    const has = (list, wanted, where) => {
      for (const text of wanted) assert.ok(list.includes(text), where + ' shows ' + JSON.stringify(text) + '\n' + list.join('\n'));
    };

    // --- The update window: a new version for the Inhaber, with change notes ----------------------
    await page.waitForSelector('#coreaiUpdate .cu-window');
    await settle();
    let shown = await english('#coreaiUpdate', '.cu-notes > :not(.cu-more)', 'the update window');
    has(shown, ['New version available', 'Later', 'Start update', 'Restart Ollama afterwards'], 'the update window');
    const notes = await page.evaluate(() => [...document.querySelectorAll('#coreaiUpdate .cu-notes > :not(.cu-more)')].map(node => node.textContent));
    assert.deepEqual(notes, ['0.8.85', 'Einstellungen: Speichern geht schneller.Schließen und Abbrechen bleiben.', 'Aktualisieren'],
      'the change notes stay as written');

    // The card in Settings > System, then "Later".
    await page.click('#coreaiUpdate .cu-later');
    await page.waitForSelector('#coreaiUpdate', {state: 'detached'});
    await settle();
    shown = await english('#updateCard', '', 'the CoreAI Update card');
    has(shown, ['OWNER ONLY', 'CoreAI Update', 'INSTALLED', 'ON MAIN', 'AUTOMATIC UPDATES', 'CHECK NOW', 'OPEN UPDATE WINDOW'], 'the card');
    // 0.8.93: the date of the last check the British way ("08/12/26, 09:00").
    assert.ok(shown.some(text => /^New version 0\.8\.85 available\. Last checked: \d\d\/\d\d\/\d\d, \d\d:\d\d\.$/.test(text)), 'the card state in English');
    assert.ok(shown.some(text => /^“Later” is on: the automatic start and the reminder window stay paused for about 25 more minutes\. Updating manually is possible\.$/.test(text)),
      'the paused hint in English: ' + JSON.stringify(shown));

    // A failed update: "Wiederholen" means Retry here.
    srv.update = update({state: 'failed', available: false, message: 'Preflight failed: 2 checks red.', failure_kind: 'preflight', snooze_seconds: 0});
    // "Later" pauses the window on this page: a fresh load shows the failure.
    await page.reload();
    await page.waitForSelector('#coreaiUpdate .cu-window');
    await settle();
    shown = await english('#coreaiUpdate', '.cu-notes > :not(.cu-more)', 'the failed update window', ['Preflight failed: 2 checks red.']);
    has(shown, ['Update failed', 'Retry', 'Preflight failed: 2 checks red.'], 'the failed update window');
    assert.ok(!shown.includes('Redo'), 'no Redo in the update window');
    shown = await english('#updateCard', '', 'the card after a failed update');
    assert.ok(shown.some(text => /^Last update failed: Preflight failed: 2 checks red\. Last checked: \d\d\/\d\d\/\d\d, \d\d:\d\d\.$/.test(text)),
      'the host\'s English message kept in the card');
    has(shown, ['Off by default. When on, CoreAI installs new GitHub merges after the regular check. For that the database is backed up and services are restarted.'],
      'the card');

    // Waiting for the restart: the update's own steps, the host's English step kept.
    srv.update = update();
    await page.click('#coreaiUpdate .cu-start');
    await page.waitForSelector('#coreaiUpdate .cu-wait');
    await page.waitForFunction(() => /Downloading the new version/.test(document.querySelector('#coreaiUpdate .cu-phase').textContent));
    await settle();
    shown = await english('#coreaiUpdate', '', 'the wait window', ['Downloading the new version']);
    has(shown, ['Please wait for the restart', 'Back up', 'Download', 'Install', 'Restart', 'Downloading the new version', 'Installation progress'], 'the wait window');
    assert.ok(shown.some(text => /^Running for \d+:\d\d min\. The page reloads by itself afterwards\.$/.test(text)), 'the time line in English: ' + JSON.stringify(shown));
    await page.evaluate(() => { const node = document.getElementById('coreaiUpdate'); if (node) node.remove(); document.documentElement.classList.remove('coreai-update-open'); });

    // --- The Core install window: the hardware check ----------------------------------------------
    await page.evaluate(() => window.CoreUICoreInstall.instance.open('plus'));
    await page.waitForFunction(() => document.querySelectorAll('#coreInstallRows > *').length > 0);
    await settle();
    shown = await english('#coreInstall', '', 'the Core install window');
    has(shown, ['TCI Core Plus', 'Memory', 'Processor', 'Disk space', 'Speed', '20 threads · AVX-512', 'medium (estimate for the processor)',
      '31 GB total, 6.2 GB free · needs about 9.6 GB, Ollama has to unload other Cores for it', '20 GB free · download about 8 GB, tight afterwards',
      'Technical: gemma4:12b, created as ember-coreui:12b',
      'This tier is not installed on the server yet. Ollama downloads about 9.6 GB for it, then CoreAI builds the TCI Core from it with the Modelfile. This tier also exists as a cloud Core without a download (Ollama account needed): under Manage Cores.'],
    'the hardware check');

    // Manage Cores: tiers, second names, pGen, updates, Ollama, an update running.
    srv.install = UPDATING;
    await page.evaluate(() => window.CoreUICoreInstall.instance.manage());
    await page.waitForFunction(() => document.querySelectorAll('#coreInstallTierList > li').length === 4);
    await page.waitForFunction(() => /0\.11\.2/.test(document.getElementById('coreInstallCloudState').textContent));
    await settle();
    shown = await english('#coreInstall', '', 'Manage Cores');
    has(shown, ['Manage Cores', 'TCI Core Schnell', 'TCI Core Normal', 'installed', 'Update',
      'Ollama brings out new versions of the Gemma tiers at irregular intervals. An update downloads only changed model layers and then rebuilds the TCI Cores with the Modelfile.',
      'TCI Core Normal (2 of 3): Downloading … 3.4 GB of 9.6 GB (35 %)',
      'Ollama 0.11.2 is too old for the optional online features (from 0.12.0). Please update Ollama on the server.'], 'Manage Cores');
    assert.ok(shown.some(text => /^Note: gemma4:e2b is only a second name for gemma4:e4b\. An update downloads the real e2b \(about 7\.5 GB\)\.$/.test(text)),
      'the second name note in English: ' + JSON.stringify(shown.filter(text => /gemma4:e2b/.test(text))));
    assert.ok(shown.some(text => /^Last checked: \d\d\/\d\d\/\d{4}, \d\d:\d\d\. Next auto-update from \d\d\/\d\d\/\d{4}, \d\d:\d\d\. An update checks Core Schnell, Core Normal\.$/.test(text)),
      'the update plan in English: ' + JSON.stringify(shown));
    srv.install = null;

    // The licence: its status line in English, the licence itself exactly as written.
    let release;
    srv.licenseGate = new Promise(resolve => { release = resolve; });
    await page.evaluate(() => { window.__licence = window.CoreUICoreInstall.instance.openLicense(); });
    await page.waitForFunction(() => !document.getElementById('coreGeneratorLicense').hidden);
    await settle();
    assert.equal(await page.textContent('#coreGeneratorLicenseText'), 'Loading the complete original licence text …', 'the status line in English');
    release();
    await page.evaluate(() => window.__licence);
    await settle();
    assert.equal(await page.textContent('#coreGeneratorLicenseText'), LICENSE, 'the licence text stays exactly as written');
    assert.equal(await page.getAttribute('#coreGeneratorLicenseText', 'data-ui-status'), null, 'the licence text is no status line');
    shown = await english('#coreGeneratorLicense', 'pre:not([data-ui-status])', 'the licence window');
    assert.equal(await page.getAttribute('#coreGeneratorLicenseText', 'aria-label'), 'Full licence text', 'the licence block\'s own label is English');
    has(shown, ['CORE LICENCE // FLUX.2', 'FLUX Non-Commercial License v2.1', 'Open the official licence on GitHub', 'Close',
      'Please read the original text and then confirm your acceptance.'], 'the licence window');
    await page.click('#coreGeneratorLicenseCancel');
    await page.evaluate(() => window.CoreUICoreInstall.instance.close());

    // --- The Core library: search, a Core's variants, installed Cores ------------------------------
    await page.evaluate(() => window.CoreUIModelLibrary.instance.open());
    await page.waitForFunction(() => document.querySelectorAll('#coreLibraryResults .core-library-result').length === 2);
    await settle();
    shown = await english('#coreLibrary', '', 'the Core library', LIBRARY);
    assert.ok(shown.includes('2 Cores found. One source cannot be reached right now: Hugging Face.'), 'the search status: ' + JSON.stringify(shown));
    await page.evaluate(() => window.CoreUIModelLibrary.instance.loadDetail({name: 'qwen3', source: 'ollama'}));
    await page.waitForFunction(() => document.querySelectorAll('#coreLibraryTag option').length === 2);
    await page.click('#coreLibraryInstall');
    await settle();
    shown = await english('#coreLibrary', '', 'a Core in the library', LIBRARY);
    has(shown, ['qwen3', 'Qwen3 models for local use. Licence: Apache-2.0', 'qwen3:8b · 5.2 GB', 'qwen3:4b · 2.5 GB · installed', 'Really install?',
      'qwen3:8b needs about 5.2 GB to download, according to Ollama. Check the model licence. The server downloads the Core locally.'], 'a Core in the library');
    await page.evaluate(() => window.CoreUIModelLibrary.instance.switchTab('installed'));
    await page.waitForFunction(() => document.querySelectorAll('#coreLibraryInstalledList .core-library-installed-item').length === 4);
    await settle();
    shown = await english('#coreLibrary', '', 'the installed Cores', LIBRARY);
    has(shown, ['4 installed Cores in the local Ollama service.', 'The default Core must stay installed.', 'The base of the default Core stays protected.',
      'TCI Core · 8B · 9.6 GB', 'Local Core · 4B · 2.5 GB', 'Cloud link', 'Uninstall'], 'the installed Cores');
    await page.click('#coreLibraryInstalledList .core-library-remove');
    await page.click('#coreLibraryInstalledList .core-library-remove');
    await page.waitForFunction(() => /removed\./.test(document.getElementById('coreLibraryInstalledStatus').textContent));
    await settle();
    assert.equal(await page.textContent('#coreLibraryInstalledStatus'), 'qwen3:4b removed. Saved choices were reset.');
    await page.evaluate(() => window.CoreUIModelLibrary.instance.close());

    // --- The image viewer and the image editor ----------------------------------------------------
    await page.evaluate(() => window.CoreAIImageViewer.open({items: [{src: '/images/mara_winter.jpg', name: 'Winter.jpg', size: 1468006,
      mime: 'image/jpeg', origin: 'Hochgeladen'}]}));
    await page.waitForFunction(() => { const img = document.querySelector('.coreai-image-viewer img'); return img && img.complete && img.naturalWidth > 0; });
    await page.click('.coreai-image-viewer-info');
    await settle();
    shown = await english('.coreai-image-viewer', '.coreai-image-viewer-name', 'the image viewer');
    assert.ok(shown.includes('File size: 1.40 MB'), 'the file size the English way: ' + JSON.stringify(shown));
    assert.ok(shown.some(text => /^Resolution: \d+ × \d+ px$/.test(text)), 'the resolution in English: ' + JSON.stringify(shown));
    await page.evaluate(() => window.CoreAIImageViewer.close());

    await page.evaluate(() => window.CoreAIImageEditor.open({src: '/images/mara_winter.jpg', name: 'Winter.jpg'}));
    await page.waitForFunction(() => { const dialog = document.querySelector('.coreai-image-editor'); return dialog && !dialog.hidden; });
    await settle();
    shown = await english('.coreai-image-editor', 'textarea', 'the image editor');
    has(shown, ['Redo', 'Undo'], 'the image editor');
    assert.ok(!shown.includes('Retry'), 'no Retry in the image editor');

    // --- Back to German ---------------------------------------------------------------------------
    await page.evaluate(() => { window.__prefs = {uiLanguage: 'de'}; window.dispatchEvent(new Event('coreui:preferences')); });
    await settle();
    assert.equal(await page.evaluate(() => document.documentElement.lang), 'de');
    has(await texts('.coreai-image-editor', 'textarea'), ['Wiederholen', 'Rückgängig'], 'the image editor in German');
    has(await texts('#updateCard'), ['NUR INHABER', 'JETZT PRÜFEN', 'AUTOMATISCHE UPDATES'], 'the card in German');
    has(await texts('#coreInstall'), ['Cores verwalten', 'CORES VERWALTEN', 'installiert'], 'the Core install window in German');
    has(await texts('#coreLibrary'), ['qwen3:4b entfernt. Gespeicherte Auswahlen wurden zurückgesetzt.', 'Deinstallieren'], 'the library in German');
    assert.equal(await page.textContent('#coreGeneratorLicenseText'), LICENSE, 'the licence text is untouched in German too');

    assert.deepEqual(errors, [], 'no page errors');
    console.log('CoreAI Core install, Manage Cores, licence, library, update window and card, image viewer and editor in English: '
      + 'licence text and change notes kept, Retry and Redo, numbers, names and switching back OK');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });
