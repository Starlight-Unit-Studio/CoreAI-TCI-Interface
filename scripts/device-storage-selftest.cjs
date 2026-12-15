// CoreAI 0.9.10 (#452, #453): what the interface stores on visitors' devices.
//   node scripts/device-storage-selftest.cjs
// docs/DEVICE_STORAGE.md lists every cookie, local storage key, IndexedDB database, service worker and
// push subscription. This test finds them in the source (keys behind constants and helper functions
// included) and fails on one without a row, on a row nothing writes any more, on a storage kind the
// table does not cover (session storage, document.cookie, Cache Storage, a Set-Cookie header), and when
// the self-deletion no longer removes the account's recordings and last chat from the browser, and
// when a page loads a website's icon from that website instead of through this server.
'use strict';
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '..');
const read = rel => fs.readFileSync(path.join(root, rel), 'utf8');
const list = (dir, ext) => fs.readdirSync(path.join(root, dir)).filter(f => f.endsWith(ext)).map(f => path.posix.join(dir, f));

let checks = 0;
function check(ok, message) { checks++; assert.ok(ok, 'Device storage FAIL: ' + message); }

// --- The table -------------------------------------------------------------------------------------
const doc = read('docs/DEVICE_STORAGE.md');
const KINDS = [['cookie', /^Cookie\b/], ['local', /^Local storage$/], ['indexeddb', /^IndexedDB$/],
  ['worker', /^Service worker\b/], ['push', /^Push subscription\b/]];
const documented = new Map();
for (const line of doc.split('\n')) {
  const m = /^\| `([^`]+)` \| ([^|]+) \|/.exec(line);
  if (!m) continue;
  const kind = KINDS.find(([, re]) => re.test(m[2].trim()));
  check(kind, 'unknown kind "' + m[2].trim() + '" for ' + m[1]);
  check(!documented.has(m[1]), 'listed twice: ' + m[1]);
  check(line.split('|').length === 8, 'row ' + m[1] + ' needs six columns');
  documented.set(m[1], kind[0]);
}
check(documented.size >= 10, 'the table was not found');

// --- The source ------------------------------------------------------------------------------------
const scripts = list('js', '.js').filter(f => !/^js\/coreui-ui-lang-/.test(f)).concat(['sw.js']);
const pages = list('.', '.html').concat(list('admin', '.html'));
const php = list('api', '.php');
const found = new Map();
function add(name, kind, where) {
  check(!found.has(name) || found.get(name).kind === kind, name + ' used as two kinds');
  if (!found.has(name)) found.set(name, {kind, where});
}

// The first argument of a call, up to the comma or bracket that closes it.
function firstArg(src, from) {
  let depth = 0, i = from, quote = '';
  for (; i < src.length; i++) {
    const c = src[i];
    if (quote) { if (c === '\\') i++; else if (c === quote) quote = ''; continue; }
    if (c === '\'' || c === '"' || c === '`') { quote = c; continue; }
    if (c === '(' || c === '[' || c === '{') depth++;
    else if (c === ')' || c === ']' || c === '}') { if (depth === 0) break; depth--; }
    else if (c === ',' && depth === 0) break;
  }
  return src.slice(from, i).trim();
}

// A storage key expression: a literal, 'prefix' + something, a constant, or a helper returning either.
function resolveKey(expr, src, file) {
  let m = /^(['"])([^'"]+)\1$/.exec(expr);
  if (m) return m[2];
  m = /^(['"])([^'"]+)\1\s*\+/.exec(expr);
  if (m) return m[2] + '<';
  m = /^([A-Za-z_$][\w$]*)$/.exec(expr);
  if (m) {
    const decl = new RegExp('(?:var|let|const)\\s+' + m[1] + '\\s*=\\s*([\'"][^\'"]+[\'"])').exec(src);
    check(decl, 'cannot find the key behind ' + expr + ' in ' + file);
    return resolveKey(decl[1], src, file);
  }
  m = /^([A-Za-z_$][\w$]*)\(\)$/.exec(expr);
  if (m) {
    const body = new RegExp('function\\s+' + m[1] + '\\s*\\(\\)\\s*\\{\\s*return\\s+([^;]+);').exec(src);
    check(body, 'cannot read the key helper ' + expr + ' in ' + file);
    return resolveKey(body[1].trim(), src, file);
  }
  check(false, 'storage key expression "' + expr + '" in ' + file + ' is not resolvable; use a constant or a literal');
}

const inlineScripts = html => (html.match(/<script(?![^>]*\bsrc=)[^>]*>[\s\S]*?<\/script>/g) || []).join('\n');
for (const file of scripts.concat(pages)) {
  const src = file.endsWith('.html') ? inlineScripts(read(file)) : read(file);
  for (const [re, what] of [[/\bsessionStorage\b/, 'session storage'], [/\bdocument\.cookie\b/, 'document.cookie'],
    [/\bcaches\.(open|match|keys|delete)\b|\bCacheStorage\b/, 'Cache Storage']]) {
    check(!re.test(src), file + ' uses ' + what + ', which docs/DEVICE_STORAGE.md does not cover yet');
  }
  if (/\blocalStorage\b/.test(src)) {
    const calls = /\.(getItem|setItem|removeItem)\(/g;
    let m;
    while ((m = calls.exec(src))) add(resolveKey(firstArg(src, m.index + m[0].length), src, file), 'local', file);
  }
  let m;
  const idb = /indexedDB\.open\(/g;
  while ((m = idb.exec(src))) add(resolveKey(firstArg(src, m.index + m[0].length), src, file), 'indexeddb', file);
  const sw = /serviceWorker\.register\(\s*['"]\.?\/?([^'"]+)['"]/g;
  while ((m = sw.exec(src))) add(m[1], 'worker', file);
  if (/pushManager\.subscribe\(/.test(src)) add('push subscription', 'push', file);
}

// Cookies from PHP: setcookie with a literal or a constant, and the session cookie.
const phpConst = name => {
  for (const file of php) {
    const src = read(file);
    const m = new RegExp('(?:const\\s+' + name + '\\s*=|define\\(\\s*[\'"]' + name + '[\'"]\\s*,)\\s*[\'"]([^\'"]+)[\'"]').exec(src);
    if (m) return m[1];
  }
  return null;
};
const sessionDefault = /coreui_define\('STU_SESSION_NAME',\s*coreui_env\('COREUI_SESSION_NAME',\s*'([^']+)'\)\)/.exec(read('api/config.php'));
check(sessionDefault, 'the session cookie name default is not readable in api/config.php');
const sessionCookie = sessionDefault[1];
for (const installer of ['scripts/install.sh', 'scripts/install-native.sh']) {
  check(read(installer).includes("define('STU_SESSION_NAME', '" + sessionCookie + "')"), installer + ' writes another session cookie name');
}
for (const file of php) {
  const src = read(file);
  check(!/header\(\s*['"]Set-Cookie/i.test(src), file + ' sets a cookie by header; use setcookie() so this test sees it');
  if (/\bsession_start\(\)/.test(src)) add(sessionCookie, 'cookie', file);
  const sets = /\bsetcookie\(/g;
  let m;
  while ((m = sets.exec(src))) {
    const arg = firstArg(src, m.index + m[0].length);
    let name = null;
    if (/^session_name\(\)$/.test(arg)) name = sessionCookie;
    else if (/^(['"])[^'"]+\1$/.test(arg)) name = arg.slice(1, -1);
    else if (/^[A-Z_][A-Z0-9_]*$/.test(arg)) name = phpConst(arg);
    check(name, 'cannot resolve the cookie name ' + arg + ' in ' + file);
    add(name, 'cookie', file);
  }
}

// --- Both sides agree ------------------------------------------------------------------------------
const docName = name => name.replace(/<[^>]*>$/, '<');
const docByKey = new Map([...documented].map(([name, kind]) => [docName(name), {name, kind}]));
for (const [name, {kind, where}] of found) {
  const row = docByKey.get(name);
  check(row, where + ' stores "' + name.replace(/<$/, '<...>') + '" (' + kind + '), which docs/DEVICE_STORAGE.md does not list');
  check(row.kind === kind, row.name + ' is listed as ' + row.kind + ' but used as ' + kind);
}
for (const [key, {name}] of docByKey) check(found.has(key), 'docs/DEVICE_STORAGE.md lists ' + name + ', which nothing in the source stores any more');

// --- Leaving the browser clean after the own account is deleted ------------------------------------
const endpoint = read('api/console_sessions.php');
const branch = endpoint.slice(endpoint.indexOf("$action === 'account_delete'"));
const keyAt = branch.indexOf('coreui_voice_recordings_key((int)$uid)');
const deleteAt = branch.indexOf('coreui_account_self_delete(');
check(keyAt > 0 && deleteAt > keyAt, 'the recordings key is worked out before the deletion');
check(/'device'=>\$device/.test(branch.slice(0, branch.indexOf('if ($method', 10))), 'the deletion answer carries the device hint');
check(/function coreui_voice_recordings_key\(int \$uid\): string \{\s*return substr\(hash\('sha256', 'coreai-recordings\|' \. \$uid\), 0, 24\);/.test(read('api/voice_store.php')),
  'the recordings key is the one docs/DEVICE_STORAGE.md describes');
const controls = read('js/coreui-data-controls.js');
check(/return forgetDevice\(data && data\.device\)\.then\(function \(\) \{ window\.location\.assign\('login\.html'\); \}\);/.test(controls),
  'the page forgets the account on this device before it leaves');
check(/CoreAIRecordings\.clear\(device\.recordings_key\)/.test(controls) && /setTimeout\(done, 3000\)/.test(controls),
  'recordings are cleared, at most three seconds');
const activePrefix = /return '(emberCoreUI\.activeSession\.)' \+/.exec(read('js/console-app.js'));
check(activePrefix && controls.includes("'" + activePrefix[1] + "' + device.account"), 'the last-chat key removed is the one the chat page writes');
const settingsPage = read('settings.html');
const scriptAt = name => settingsPage.indexOf('<script src="./js/' + name);
check(scriptAt('coreui-recordings.js') > 0 && scriptAt('coreui-recordings.js') < scriptAt('coreui-data-controls.js'),
  'the recordings module loads before the data controls');
check(/## Deleting an account/.test(doc) && /not anonymous/.test(doc), 'the table explains deletion and the recordings key');

// --- Website icons (0.9.10): the browser asks this server, never the website ----------------------
// scripts/site-icon-selftest.php checks the fetch itself; here the device-facing side and its description.
for (const rel of scripts.concat(pages)) {
  check(!/\.origin\s*\+\s*['"`]\/favicon\.ico/.test(read(rel)), rel + ' loads no icon from other websites');
}
check(/`api\/site_icon\.php`/.test(doc) && /websites see the server's address, never the visitor's/.test(doc)
  && /also contacts websites that only appeared as search hits/.test(doc), 'the icon fetch through the server is described');

// --- Documentation points here ---------------------------------------------------------------------
for (const rel of ['README.md', 'docs/PRIVACY_OPERATOR_GUIDE.md']) check(read(rel).includes('DEVICE_STORAGE.md'), rel + ' links docs/DEVICE_STORAGE.md');

console.log('CoreAI device storage: ' + found.size + ' cookies and storage entries match docs/DEVICE_STORAGE.md, '
  + 'no undeclared storage kinds, and self-deletion clears this browser (' + checks + ' checks) OK');
