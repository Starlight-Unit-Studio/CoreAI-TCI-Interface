// CoreAI 0.7.32: Settings > Datenkontrollen after the reference screenshot, in a real browser (Playwright).
//   node scripts/data-controls-ui-selftest.cjs
// A stand-in for api/console_sessions.php (data_summary, archive_all, delete_all). Checked: the rows in
// order (two honestly In Vorbereitung, the crossed-out ones absent), Daten exportieren, Archivierte Chats
// with its count and link, Alle Chats archivieren (confirmation, CSRF, result), Alle Chats löschen (the
// typed word, Esc, CSRF, busy and locked chats in the result, an error from the server), nothing to do,
// and a phone without sideways scrolling. 0.9.10: deleting the own account removes that account's microphone
// recordings and last chat from this browser (others' and the device's settings stay) before the sign-in page.
const {chromium} = require('playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const types = {'.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.woff2': 'font/woff2', '.jpg': 'image/jpeg', '.webp': 'image/webp'};
const shots = process.env.COREUI_SHOTS || '';

const api = {
  'auth.php': {ok: true, user_id: 9, username: 'lena@example.test', display_name: 'Lena', permission_level: 3, is_guest: false, csrf_token: 'tok', avatars: {}},
  'profile.php': {ok: true, csrf_token: 'tok', profile: {display_name: 'Lena', assistant_name: 'Mara', avatars: {}}},
  'user_settings.php': {ok: true, csrf_token: 'tok', default_model: 'ember-core:e4b', default_label: 'TCI Core Normal', core_label: 'TCI Core Normal',
    permission_level: 3, settings: {system_prompt: '', memory_enabled: true, thinking_enabled: true, memory_limit: 16, num_predict: 6500, temperature: 1,
      provider: 'local', model_override: '', num_ctx: null, main_language: 'de'},
    limits: {system_prompt_chars: 6000, num_ctx_choices: [4096], num_ctx_available: true, language_available: true}, external: {enabled: false, configured: false}},
  'health.php': {ok: true, version: '0.7.32', model: 'ember-core:e4b', checks: {database: true, schema: true, ollama: true, storage: true}},
};

async function open(browser, opts, viewport) {
  opts = opts || {};
  const st = {summary: Object.assign({active: 4, archived: 1, locked: 1}, opts.summary || {}), posts: [], exports: 0, originChecks: [], originResult: {marked:true, valid:true, publisher_trust:'unverified', method:'C2PA', sha256:'fixture-hash'}};
  st.selfDelete = opts.selfDelete || {allowed:true,reason:''};
  const context = await browser.newContext({viewport: viewport || {width: 1200, height: 900}, locale: 'de-DE', timezoneId: 'Europe/Berlin'});
  if (opts.language) await context.addInitScript(lang=>localStorage.setItem('emberCoreUI.preferences.v1',JSON.stringify({uiLanguage:lang})),opts.language);
  await context.route('https://coreui.test/**', async route => {
    const req = route.request();
    const u = new URL(req.url());
    const rel = decodeURIComponent(u.pathname.replace(/^\//, ''));
    if (rel === 'api/content_origin_check.php') {
      if (req.method() === 'GET') return route.fulfill({json:{ok:true,csrf_token:'origin-token'}});
      st.originChecks.push({csrf:req.headers()['x-coreui-csrf'], body:req.postDataBuffer().toString()});
      return route.fulfill({json:{ok:true,result:st.originResult}});
    }
    if (rel === 'api/console_sessions.php') {
      if (req.method() === 'GET' && u.searchParams.get('action') === 'data_summary') return route.fulfill({json: Object.assign({ok: true, csrf_token: 'tok',self_delete:st.selfDelete}, st.summary)});
      if (req.method() === 'POST') {
        const body = JSON.parse(req.postData() || '{}');
        st.posts.push({body, csrf: req.headers()['x-coreui-csrf']});
        if (opts.fail) return route.fulfill({status: 403, json: {ok: false, error: 'csrf_failed'}});  // what stu_require_csrf answers
        if (body.action === 'account_delete') {
          if (opts.accountError) return route.fulfill({status:403,json:{ok:false,error:opts.accountError}});
          st.selfDeleted = true;
          // 0.9.10: what the browser keeps for the account; an older server sends nothing.
          const device = opts.device === false ? {} : {device:{account:9,recordings_key:OWN_RECORDINGS}};
          return route.fulfill({json:Object.assign({ok:true,deleted:true},device)});
        }
        if (body.action === 'archive_all') {
          const n = st.summary.active;
          st.summary = {active: 0, archived: st.summary.archived + n, locked: st.summary.locked};
          return route.fulfill({json: Object.assign({ok: true, archived_now: n}, st.summary)});
        }
        if (body.action === 'delete_all') {
          const total = st.summary.active + st.summary.archived;
          st.summary = {active: 1, archived: 1, locked: st.summary.locked};
          return route.fulfill({json: {ok: true, deleted: total - 2, busy: 2, failed: 0, locked: st.summary.locked, files: 3, summary: st.summary}});
        }
      }
      return route.fulfill({json: {ok: true, sessions: []}});
    }
    if (rel === 'api/account_export.php') {
      st.exports++;
      return route.fulfill({contentType: 'application/json', headers: {'Content-Disposition': 'attachment; filename="coreai-export.json"'}, body: '{}'});
    }
    if (rel.startsWith('api/')) return route.fulfill({json: api[rel.slice(4)] || {ok: true}});
    if (rel==='login.html' && st.selfDeleted) return route.fulfill({contentType:'text/html',body:'<title>Signed out</title>'});
    const file = path.join(root, rel || 'index.html');
    if (!fs.existsSync(file)) return route.fulfill({status: 404, body: ''});
    return route.fulfill({contentType: types[path.extname(file)] || 'application/octet-stream', body: fs.readFileSync(file)});
  });
  const page = await context.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.goto('https://coreui.test/settings.html#datenkontrollen');
  return {context, page, errors, st};
}
const until = (page, fn, arg, timeout = 8000) => page.waitForFunction(fn, arg, {timeout});
// 0.9.10: two accounts' recordings and last chats on one device; only the deleted one's go.
const OWN_RECORDINGS = 'a1b2c3d4e5f6a7b8c9d0e1f2', OTHER_RECORDINGS = 'ffeeddccbbaa998877665544';
async function seedDevice(page) {
  await until(page,()=>!!window.CoreAIRecordings);
  await page.evaluate(async keys => {
    localStorage.setItem('emberCoreUI.activeSession.9','41'); localStorage.setItem('emberCoreUI.activeSession.12','77');
    localStorage.setItem('coreai.shortcuts.v1','{"v":1,"items":[]}');
    const blob = () => new Blob(['voice'], {type:'audio/webm'});
    await window.CoreAIRecordings.add(keys[0], {blob:blob(), kind:'stimmsequenz', seconds:2, text:'own one'});
    await window.CoreAIRecordings.add(keys[0], {blob:blob(), kind:'diktat', seconds:3, text:'own two'});
    await window.CoreAIRecordings.add(keys[1], {blob:blob(), kind:'stimmsequenz', seconds:1, text:'other'});
  }, [OWN_RECORDINGS, OTHER_RECORDINGS]);
}
// Read with plain IndexedDB on the page the deletion led to (the module is not loaded there).
const deviceState = page => page.evaluate(() => new Promise((resolve, reject) => {
  const local = {};
  for (let i = 0; i < localStorage.length; i++) local[localStorage.key(i)] = localStorage.getItem(localStorage.key(i));
  const req = indexedDB.open('coreai-recordings', 1);
  req.onerror = () => reject(req.error);
  req.onsuccess = () => {
    const all = req.result.transaction('recordings', 'readonly').objectStore('recordings').getAll();
    all.onsuccess = () => resolve({local, owners: all.result.map(r => r.owner).sort()});
    all.onerror = () => reject(all.error);
  };
}));
const texts = (page, sel) => page.$$eval(sel, l => l.map(x => x.textContent.trim()));

(async () => {
  const browser = await chromium.launch({headless: true, executablePath: process.env.PW_CHROMIUM_PATH || undefined, args: ['--no-sandbox']});
  try {
    let {context, page, errors, st} = await open(browser);
    await until(page, () => !document.getElementById('dcArchiveAll').disabled);
    assert.deepEqual(await texts(page, '#view-datenkontrollen .dc-row .sec-copy strong'),
      ['Geteilte Links', 'Persönliche Daten zusammenführen', 'Daten exportieren', 'KI-Herkunft prüfen', 'Archivierte Chats', 'Alle Chats archivieren', 'Alle Chats löschen','Konto löschen']);
    assert.deepEqual(await texts(page, '#view-datenkontrollen .dc-row .kb-planned'), ['In Vorbereitung', 'In Vorbereitung']);
    const pageText = await page.textContent('#view-datenkontrollen');
    for (const gone of ['Modell für alle verbessern', 'Netzwerkzugriff', 'Work zurücksetzen']) assert.ok(!pageText.includes(gone), gone);
    assert.equal(await page.textContent('#dcArchivedNote'), '1 Chat im Archiv.');
    assert.equal(await page.textContent('#dcActiveNote'), '4 Chats sind aktiv. Du kannst sie im Archiv wiederherstellen.');
    assert.equal(await page.textContent('#dcDeleteNote'), '5 Chats samt Nachrichten und Dateien. Ein gesperrter Chat bleibt unberührt.');
    if (shots) await page.locator('#view-datenkontrollen').screenshot({path: path.join(shots, 'data-controls.png')});
    // Daten exportieren keeps working.
    await page.click('#exportAccountData');
    await until(page, () => !document.getElementById('exportAccountData').disabled);
    assert.equal(st.exports, 1);

    // Alle Chats archivieren: cancel, then confirm.
    await page.click('#dcArchiveAll');
    await page.waitForSelector('#dcArchiveConfirm:not([hidden])');
    assert.equal(await page.textContent('#dcArchiveText'),
      '4 Chats werden archiviert. Du findest sie unter Archivierte Chats und kannst sie dort wiederherstellen. Gesperrte Chats bleiben, wo sie sind.');
    await page.click('#dcArchiveCancel');
    assert.equal(await page.isHidden('#dcArchiveConfirm'), true);
    assert.equal(st.posts.length, 0);
    await page.click('#dcArchiveAll');
    await page.click('#dcArchiveOk');
    await until(page, () => document.getElementById('dcArchiveConfirm').hidden);
    assert.deepEqual(st.posts.pop(), {body: {action: 'archive_all', confirm: 'ARCHIVE_ALL_CHATS'}, csrf: 'tok'});
    assert.equal(await page.textContent('#dcStatus'), '4 Chats archiviert.');
    assert.equal(await page.isDisabled('#dcArchiveAll'), true, 'nothing left to archive');
    assert.equal(await page.textContent('#dcArchivedNote'), '5 Chats im Archiv.');

    // Alle Chats löschen: the word first.
    await page.click('#dcDeleteAll');
    await page.waitForSelector('#dcDeleteConfirm:not([hidden])');
    assert.equal(await page.evaluate(() => document.activeElement.id), 'dcDeleteWord');
    assert.equal(await page.textContent('#dcDeleteText'),
      '5 Chats (davon 5 im Archiv) werden mit allen Nachrichten und hochgeladenen Dateien endgültig gelöscht. Das lässt sich nicht rückgängig machen. Gesperrte Chats bleiben erhalten.');
    assert.equal(await page.isDisabled('#dcDeleteOk'), true);
    await page.fill('#dcDeleteWord', 'loesch');
    assert.equal(await page.isDisabled('#dcDeleteOk'), true);
    await page.keyboard.press('Escape');
    assert.equal(await page.isHidden('#dcDeleteConfirm'), true, 'Esc closes');
    await page.click('#dcDeleteAll');
    assert.equal(await page.inputValue('#dcDeleteWord'), '', 'the word is asked again');
    await page.fill('#dcDeleteWord', 'löschen');
    assert.equal(await page.isDisabled('#dcDeleteOk'), false);
    if (shots) await page.screenshot({path: path.join(shots, 'data-controls-delete.png')});
    await page.keyboard.press('Enter');
    await until(page, () => document.getElementById('dcDeleteConfirm').hidden);
    assert.deepEqual(st.posts.pop(), {body: {action: 'delete_all', confirm: 'DELETE_ALL_CHATS'}, csrf: 'tok'});
    assert.equal(await page.textContent('#dcStatus'), '3 Chats gelöscht. 2 Chats, in denen ich noch arbeite, bleiben.');
    assert.equal(await page.textContent('#dcDeleteNote'), '2 Chats samt Nachrichten und Dateien. Ein gesperrter Chat bleibt unberührt.');
    // Archivierte Chats opens its page.
    await page.click('#view-datenkontrollen [data-goto="archivierte-chats"]');
    await until(page, () => !document.getElementById('view-archivierte-chats').hidden);
    assert.deepEqual(errors, []);
    await context.close();

    // Account erasure is a separate confirmation, with a password; cancellation forgets it.
    ({context,page,errors,st}=await open(browser));
    await until(page,()=>!document.getElementById('dcDeleteAccount').disabled);
    await page.click('#dcDeleteAccount');
    assert.equal(await page.evaluate(()=>document.activeElement.id),'dcAccountPassword');
    await page.fill('#dcAccountPassword','fixture-password');
    await page.fill('#dcAccountWord','wrong');
    assert.equal(await page.isDisabled('#dcAccountOk'),true);
    await page.keyboard.press('Escape');
    assert.equal(await page.inputValue('#dcAccountPassword'),'');
    assert.equal(st.posts.length,0,'cancel sends no deletion');
    await page.click('#dcDeleteAccount');
    await page.fill('#dcAccountWord','löschen');
    assert.equal(await page.isDisabled('#dcAccountOk'),true,'word alone is insufficient');
    await page.fill('#dcAccountPassword','fixture-password');
    await seedDevice(page);
    await page.click('#dcAccountOk');
    await page.waitForURL('https://coreui.test/login.html');
    assert.deepEqual(st.posts.pop(),{body:{action:'account_delete',password:'fixture-password',confirmation:'LÖSCHEN'},csrf:'tok'});
    let device = await deviceState(page);
    assert.deepEqual(device.owners,[OTHER_RECORDINGS],'only the deleted account\'s recordings leave this browser');
    assert.equal(device.local['emberCoreUI.activeSession.9'],undefined,'the deleted account\'s last chat is forgotten');
    assert.equal(device.local['emberCoreUI.activeSession.12'],'77','another account\'s last chat stays');
    assert.equal(device.local['coreai.shortcuts.v1'],'{"v":1,"items":[]}','settings of the device stay');
    assert.deepEqual(errors,[]);
    await context.close();

    // A server without the device hint (older version) still leads to the sign-in page and removes nothing;
    // a recording store that never answers holds the page back at most three seconds.
    ({context,page,errors,st}=await open(browser,{device:false}));
    await until(page,()=>!document.getElementById('dcDeleteAccount').disabled);
    await seedDevice(page);
    await page.click('#dcDeleteAccount');
    await page.fill('#dcAccountPassword','fixture-password');await page.fill('#dcAccountWord','LÖSCHEN');
    await page.click('#dcAccountOk');await page.waitForURL('https://coreui.test/login.html');
    device = await deviceState(page);
    assert.deepEqual(device.owners,[OTHER_RECORDINGS,OWN_RECORDINGS,OWN_RECORDINGS].sort(),'nothing removed without the hint');
    assert.equal(device.local['emberCoreUI.activeSession.9'],'41');
    assert.deepEqual(errors,[]);await context.close();

    ({context,page,errors,st}=await open(browser));
    await until(page,()=>!document.getElementById('dcDeleteAccount').disabled && !!window.CoreAIRecordings);
    await page.evaluate(()=>{ window.CoreAIRecordings.clear = () => new Promise(() => {}); });
    await page.click('#dcDeleteAccount');
    await page.fill('#dcAccountPassword','fixture-password');await page.fill('#dcAccountWord','LÖSCHEN');
    const started = Date.now();
    await page.click('#dcAccountOk');await page.waitForURL('https://coreui.test/login.html',{timeout:8000});
    const waited = Date.now() - started;
    assert(waited >= 2500 && waited < 7000, 'a hanging recording store delays the sign-in page about three seconds, got ' + waited);
    assert.deepEqual(errors,[]);await context.close();

    ({context,page,errors,st}=await open(browser,{language:'en'}));
    await until(page,()=>document.getElementById('dcDeleteAccount').textContent==='Delete account' && !document.getElementById('dcDeleteAccount').disabled);
    await page.click('#dcDeleteAccount');
    await page.fill('#dcAccountPassword','fixture-password');await page.fill('#dcAccountWord','DELETE');
    await page.click('#dcAccountOk');await page.waitForURL('https://coreui.test/login.html');
    assert.equal(st.posts.at(-1).body.confirmation,'DELETE','English confirmation reaches server unchanged');
    assert.deepEqual(errors,[]);await context.close();

    ({context,page,errors,st}=await open(browser,{selfDelete:{allowed:false,reason:'protected_account'}}));
    await until(page,()=>document.getElementById('dcAccountNote').textContent.includes('Systemkonten'));
    assert.equal(await page.isDisabled('#dcDeleteAccount'),true,'owner/system deletion is unavailable');
    assert.equal(st.posts.length,0);
    await context.close();

    ({context,page,errors,st}=await open(browser,{accountError:'invalid_current_password'}, {width:360,height:640}));
    await until(page,()=>!document.getElementById('dcDeleteAccount').disabled);
    await page.click('#dcDeleteAccount');
    await page.fill('#dcAccountPassword','bad');await page.fill('#dcAccountWord','LÖSCHEN');
    await page.click('#dcAccountOk');
    await until(page,()=>document.getElementById('dcAccountError').textContent!=='');
    assert.equal(await page.textContent('#dcAccountError'),'Das aktuelle Passwort stimmt nicht.');
    assert.equal(await page.inputValue('#dcAccountPassword'),'','failed request forgets password');
    assert.equal(await page.isVisible('#dcAccountConfirm'),true);
    const box=await page.locator('#dcAccountConfirm .sec-confirm-box').boundingBox();
    assert(box.y>=15 && box.y+box.height<=625,'account dialog stays inside a short phone viewport');
    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth-document.documentElement.clientWidth),0);
    assert.deepEqual(errors,[]);
    await context.close();

    // An error from the server stays in the dialog.
    ({context, page, errors, st} = await open(browser, {fail: true}));
    await until(page, () => !document.getElementById('dcDeleteAll').disabled);
    await page.click('#dcDeleteAll');
    await page.fill('#dcDeleteWord', 'LÖSCHEN');
    await page.click('#dcDeleteOk');
    await until(page, () => document.getElementById('dcDeleteError').textContent !== '');
    assert.equal(await page.textContent('#dcDeleteError'), 'Die Sitzung ist abgelaufen. Bitte lade die Seite neu.');
    assert.equal(await page.isVisible('#dcDeleteConfirm'), true);
    assert.equal(await page.textContent('#dcDeleteOk'), 'ALLE LÖSCHEN');
    await context.close();

    // Nothing to do; a phone.
    ({context, page, errors, st} = await open(browser, {summary: {active: 0, archived: 0, locked: 0}}, {width: 390, height: 844}));
    await until(page, () => document.getElementById('dcArchivedNote').textContent !== 'Wird geladen …');
    assert.equal(await page.textContent('#dcArchivedNote'), 'Keine archivierten Chats.');
    assert.equal(await page.textContent('#dcDeleteNote'), 'Keine Chats.');
    assert.equal(await page.isDisabled('#dcArchiveAll'), true);
    assert.equal(await page.isDisabled('#dcDeleteAll'), true);
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), 0);
    for (const [result, text] of [
      [{marked:true,valid:true,publisher_trust:'unverified',method:'C2PA',sha256:'fixture-hash'},'Die Herausgeberidentität ist nicht extern bestätigt.'],
      [{marked:true,valid:false},'Die Kennzeichnung ist ungültig'],
      [{marked:false,valid:false},'Das beweist nicht, dass die Datei ohne KI entstand.'],
      [{marked:false,valid:false,status:'matched_prior_output'},'Die Bildpixel stimmen mit einer signierten Ausgabe deines Kontos überein.'],
      [{marked:false,valid:false,status:'matched_prior_reply'},'Das ist ein Verlaufsabgleich, keine Signatur dieser Datei']
    ]) {
      st.originResult=result;
      await page.setInputFiles('#originCheckFile',{name:'private-input.png',mimeType:'image/png',buffer:Buffer.from('PRIVATE_FILE_BYTES')});
      await page.waitForFunction(expected => document.getElementById('originCheckResult').textContent.includes(expected),text);
      assert.equal(st.originChecks.at(-1).csrf,'origin-token','inspection keeps CSRF');
      assert(st.originChecks.at(-1).body.includes('PRIVATE_FILE_BYTES'),'selected file goes to the private server endpoint');
      assert.equal(await page.isVisible('#originCheckSave'),true,'result download is available');
      assert(!(await page.textContent('#originCheckResult')).includes('private-input.png'),'filename is not echoed into the result');
    }
    const pendingDownload=page.waitForEvent('download');
    await page.click('#originCheckSave');
    const download=await pendingDownload;
    assert.equal(download.suggestedFilename(),'coreai-herkunftspruefung.json');
    assert.equal(JSON.parse(fs.readFileSync(await download.path(),'utf8')).status,'matched_prior_reply');
    if (shots) await page.screenshot({path: path.join(shots, 'data-controls-phone.png')});
    assert.deepEqual(errors, []);
    await context.close();
  } finally {
    await browser.close();
  }
  console.log('CoreAI data controls UI: rows, export, Archivierte Chats, archiving all, deleting all (word, Esc, busy, locked, error), own account deleted and forgotten on this device, nothing to do, phone OK');
})().catch(error => {
  console.error(error);
  process.exit(1);
});
