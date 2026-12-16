'use strict';
// CoreAI 0.8.93: the sign-in page, the start page and the protocols page in English, and numeric dates
// the British way, without a browser.
// The pages login.html (with js/coreui-login-security.js, js/coreui-captcha.js, js/coreui-login-layout.js and
// js/coreui-login-stage.js), index.html and protocols.html, each with its inline script. Every German text of
// the pages and of these scripts has an English text. A text the code builds from parts (a time, a number, an
// address) is listed in PARTS with examples of the whole text, which then have to translate with no German
// left. A text a script already writes in each language itself (Mara's greeting, the HTTPS state) is listed in
// PAIRED; its English twin has to stand in the same file. Brands, names and examples are in SAME.
// Also checked: numeric dates on their own and inside a translated text the British way ("07.12.2026" is
// "07/12/2026"), versions, figures and addresses left as they are, German staying German, Mara's greeting
// and the title of a chat marked as written, the start page showing its statuses. The pages are checked in a browser by
// scripts/ui-language-login-ui-selftest.cjs.
//   node scripts/ui-language-login-selftest.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '..');
// The inline scripts of the pages are read like files under a name of their own ("login.html <script>").
const inline = new Map();
const read = file => inline.has(file) ? inline.get(file) : fs.readFileSync(path.join(root, file), 'utf8');

const win = {navigator: {language: 'en-US'}, CoreUIPreferences: {load: () => ({uiLanguage: 'en'})}, addEventListener() {}};
win.window = win;
const context = vm.createContext(win);
for (const file of ['js/coreui-ui-lang-en.js', 'js/coreui-ui-language.js']) {
  vm.runInContext(read(file), context, {filename: file});
}
const ui = win.CoreUIUiLanguage;
const en = text => ui.translate(text, 'en');
// German left in an English text: umlauts or words only German has.
const GERMAN = /[äöüÄÖÜß„]|\b(?:und|oder|der|die|das|den|dem|des|nicht|mit|für|ist|sind|ein|eine|einen|ich|wird|wurde|werden|noch|auch|bei|zu|vom|von|im|nach|kein|keine|Datei|Dateien|Bild|Fehler|gespeichert|gelöscht|entfernt|bereit|Einstellungen|Einstellung|Erinnerung|Erinnerungen|Gerät|Geräte|Konto|Profil|Speichern|Löschen|Entfernen|Ändern|Hinzufügen|Wissen|Quelle|Quellen|Kontextfenster|geschätzt|gewählt|Nachrichten|Tage|Woche|seit|heute|aktiv|neu|automatisch|FEHLT|FEHLGESCHLAGEN|GESPEICHERT|NICHT|ERREICHBAR|GELÖSCHT|WIDERRUFEN|GERÄT|GERÄTE|Mehr|Weniger|Keine|Gast|Nutzer|Inhaber|Begleitdatei|Begleitdateien|Kennung|Vorrang|Archiv|Speicher|Stimme|Begriff|Begriffen|Tasten|Uhr|Spalten|Anmeldung|Tresor|Verbunden|Gesperrt|Favorit|übrig|Fassung|Benutzer|Freigaben|Freigabe|Protokoll|Anbieter|Schlüssel|Grenze|Kerne|Schritte|Schritt|Satz|Lauf|Laufzeit|Stimmen|Bilder|Bildern|Gelöscht|Sperrgrund|Anfrage|Anfragen|Pause|Grund|Belegt|Konten|Werkzeuge|Begrüßung|Vorgaben|Hörprobe|Hörproben|Testmail)\b/;
const misses = [];
function english(source, where) {
  const shown = en(source);
  if (shown === source || GERMAN.test(shown)) misses.push(where + ': ' + JSON.stringify(source) + ' -> ' + JSON.stringify(shown));
  return shown;
}

// --- Which strings count as German text -------------------------------------------------------
const STOP = new Set(('der die das den dem des und nicht mit für ist ein eine einen einem einer wird kein keine keinen noch '
  + 'oder von zu zum zur im in auf bei als nach aus dein deine deinen deiner deinem ich wurde werden kann können bitte hier jetzt '
  + 'gerade alle alles schon erst nur auch sich sie du dich dir wir uns ihr es mehr weiter wieder ohne über unter vor seit bis neu '
  + 'neue neuer neues neuen erneut wie was wer wo wann warum dieser diese dieses diesen hat haben sind war wäre soll sollte muss '
  + 'geht läuft fertig fehlgeschlagen gespeichert gelöscht abbrechen speichern löschen schließen senden öffnen anzeigen '
  + 'ausblenden hinzufügen entfernen bearbeiten kopieren kopiert herunterladen hochladen teilen suchen suche laden datei dateien '
  + 'bild bilder antwort antworten nachricht nachrichten fehler stimme sprache einstellungen anmelden abmelden zurück aktiv aktuell '
  + 'heute tage woche verbindung prüfen geprüft gestartet ausgewählt auswählen wählen installiert stufe stufen sichern neustart '
  + 'später unbekannt '
  // Words of the settings page the lists above do not catch.
  + 'fehlt fehlgeschlagen gespeichert erreichbar entfernt gelöscht widerrufen gerät geräte konto profil gast nutzer inhaber '
  + 'weniger keine gering ändern wissen quelle quellen kontextfenster geschätzt gewählt erinnerung erinnerungen zuschnitt '
  + 'ausschnitt bereit widerruf anmeldung anmeldungen ermittelt anwendbar schätzbar trainingsfenster ungespeicherte '
  + 'fakt fakten dokument kopieren motiv persönlich charakter kern kernmodule etwa ca sendet dorthin nie erstellt tag gesendet '
  + 'serien aufgaben stammen verlauf bedarf '
  // 0.8.92: words of Admin Core the lists above do not catch.
  + 'abgebrochen abgeschlossen eingerichtet erreicht grenze laufzeit spitze schritt schritte lauf belegt freigaben benutzer '
  + 'sperrgrund geleert angeboten anbieter externer gesperrt protokoll verbrauch eingeschaltet grund unbekannter dienst '
  + 'ausweichsuche testmail versand gesamt erzeugt bildern abspielen echtzeitfaktor satz kompatibel auftrag vergleich diagnose '
  + 'anfrage abgelehnt konten kerne stimmen werkzeuge vorgaben begrüßung '
  // 0.8.93: words of the sign-in, start and protocols pages the lists above do not catch.
  + 'verbinden verbindung verbindungsfehler einloggen registrieren passwort passwörter zeichen versuche versuch minuten '
  + 'gast-zugang wartungsmodus zugang starte erstelle lade vorhanden protokolle schicken stimmt gilt').split(' '));
const SUFFIX = /^[A-ZÄÖÜ][a-zäöüß]+(?:ung|ungen|keit|heit|lich|isch|iert|ieren|schaft|nis|tät|chen|lung)$/;
const german = text => /[äöüÄÖÜß]/.test(text)
  // 0.8.89: a German verb in -ieren ("Eingabefeld fokussieren" was missed without it).
  || /\b[a-zäöüß]{3,}ieren\b/.test(text)
  || (text.match(/[A-Za-zÄÖÜäöüß]+/g) || []).some(word => STOP.has(word.toLowerCase()) || SUFFIX.test(word))
  // A label on its own ("Professionell", "Aufrichtig", "Skurril"): a capital word the English file must know.
  || (/^[A-ZÄÖÜ][a-zäöüß]+$/.test(text) && !CODE_WORDS.has(text))
  // A short form ("Mo.", "Std.", "Mrd.").
  || /^[A-ZÄÖÜ][a-zäöüß]{1,3}\.$/.test(text)
  // 0.8.89: days as a German short form after a figure ("7 T" on the usage page was missed without it).
  || /^\d+ T$/.test(text)
  // A status in capitals ("PROFILFEHLER:", "CHARAKTER"): a word of four capitals or more that is no code.
  // 0.8.93: also with an ellipsis or a percent sign at its end ("COREAI VERBINDEN…" was missed without it).
  || (/^[A-ZÄÖÜ0-9 \/:.%…-]+$/.test(text) && (text.match(/[A-ZÄÖÜ]{4,}/g) || []).some(word => !CAPS_CODE.has(word)));
// Header names, methods and key names in the code (never shown).
const CODE_WORDS = new Set(['Accept', 'Escape', 'Enter', 'Tab', 'Home', 'End', 'Dark']);
// Capitals in the code that are no German (methods, headers, file types).
const CAPS_CODE = new Set(['POST', 'HTTP', 'JSON', 'HTML', 'UUID', 'NULL', 'TRUE', 'FALSE', 'COREAI', 'TERRA', 'HTTPS', 'MARA', 'THORNE']);
// Code: ids, selectors (never ". " like a sentence after a name), paths, header names, error code heads ("HTTP_").
const CODE = /^(?:[a-z0-9]+(?:[-_:.\/][a-z0-9]+)+|[.#:\[](?! )[\w\s.#:\[\]="'>*()-]*|\/[\w.\/?=&-]+|[a-z0-9]+(?:-[a-z0-9]+)+(?: [a-z0-9]+(?:-[a-z0-9]+)+)+|Content-Type|Content-Disposition|X-[\w-]+|[A-Z]+_|[A-Z]{1,3})$/;

// String literals of a file (comments left out), with HTML split into its texts and labels.
function strings(file) {
  const php = file.endsWith('.php');
  // 0.9.12: strings first, then comments, in one pass from the left. "image/*" in a string started a
  // comment before and hid the texts up to the next real comment end from this check.
  const blank = m => m.replace(/[^\n]/g, ' ');
  const src = read(file).replace(php
    ? /'(?:[^'\\]|\\.)*'|"(?:[^"\\]|\\.)*"|\/\*[\s\S]*?\*\/|(?:\/\/|#)[^\n]*/g
    : /'(?:[^'\\\n]|\\.)*'|"(?:[^"\\\n]|\\.)*"|\/\*[\s\S]*?\*\/|\/\/[^\n]*/g, m => /^(?:\/[\/*]|#)/.test(m) ? blank(m) : m);
  const out = [];
  const literal = /'((?:[^'\\\n]|\\.)*)'|"((?:[^"\\\n]|\\.)*)"/g;
  let m;
  while ((m = literal.exec(src))) {
    let value = m[1] !== undefined ? m[1] : m[2];
    value = value.replace(/\\u([0-9a-fA-F]{4})/g, (x, h) => String.fromCharCode(parseInt(h, 16))).replace(/\\[nt]/g, ' ')
      .replace(/\\(['"\\])/g, '$1');
    const line = src.slice(0, m.index).split('\n').length;
    const TAG = /<[a-z\/!][^>]*(?:>|$)/gi;
    const parts = /<[a-z\/!][^>]*(?:>|$)/i.test(value)
      ? [...value.matchAll(/(?:title|aria-label|placeholder|alt)="([^"]+)"/g)].map(x => x[1]).concat(value.split(TAG))
      : [value];
    for (const part of parts) {
      const text = part.replace(/\s+/g, ' ').trim();
      if (!/[A-Za-zÄÖÜäöüß]{2}/.test(text) || CODE.test(text) || !german(text)) continue;
      if (/^\s*(?:SELECT|INSERT|UPDATE|DELETE)\b/.test(text)) continue; // SQL
      out.push({file, line, text});
    }
  }
  return out;
}




// --- The pages ---------------------------------------------------------------------------------------
const PAGES = ['login.html', 'index.html', 'protocols.html'];
const blank = text => text.replace(/[^\n]/g, ' ');
const html = new Map();
for (const file of PAGES) {
  const page = read(file);
  const bodyStart = page.indexOf('<body');
  const bodyEnd = page.indexOf('</body>');
  assert.ok(bodyStart > 0 && bodyEnd > bodyStart, file + ' has a body');
  const scripts = [...page.matchAll(/<script>([\s\S]*?)<\/script>/g)];
  assert.equal(scripts.length, 1, file + ' has one inline script');
  inline.set(file + ' <script>', scripts[0][1]);
  const body = page.slice(bodyStart, bodyEnd).replace(/<script[\s\S]*?<\/script>/g, blank).replace(/<style[\s\S]*?<\/style>/g, blank);
  const add = (raw, index) => {
    const text = raw.replace(/&gt;/g, '>').replace(/&lt;/g, '<').replace(/&amp;/g, '&').replace(/&nbsp;/g, ' ').replace(/\s+/g, ' ').trim();
    if (!text || !/[A-Za-zÄÖÜäöüß]{2}/.test(text) || html.has(text)) return;
    html.set(text, file + ':' + page.slice(0, bodyStart + index).split('\n').length);
  };
  for (const m of body.matchAll(/\b(?:placeholder|title|aria-label|alt)="([^"]+)"/g)) add(m[1], m.index);
  for (const m of body.matchAll(/>([^<>]+)</g)) add(m[1], m.index);
}
// Brands, names, versions and examples that read the same in English.
const SAME_HTML = new Set(['Starlight Unit Studios', 'name@domain.tld', 'COREAI:', 'TCI INTERFACE', 'TCI Core Mara Thorne', 'TCI CORE // ONLINE',
  'MARA THORNE', 'MARA', 'CODE', 'TERRA-NET MATRIX INIT…', 'Privacy', 'Legal notice']);
// The two links to the privacy notice: one German (lang="de"), one English (lang="en"), in every interface language.
const OWN_LANGUAGE = {'Impressum':'<a href="./api/privacy_notice.php?document=imprint&amp;lang=de" lang="de">Impressum</a>', 'Datenschutz': '<a href="./api/privacy_notice.php?lang=de" lang="de">Datenschutz</a>'};
// Mara's greeting: js/coreui-login-stage.js writes it in the interface language; the span is marked as written.
const GREETING = 'Schön, dass du da bist. Melde dich an, dann legen wir los.';
const VERSION_LINE = /^(?:QUANTUM SOFTWARE \/\/ N-73 \/\/ v|COREAI: TCI INTERFACE \/\/ N-73 \/\/ v|© 2023-2026 Patrick Schildgen · Starlight Unit Studios \/\/ CoreAI: TCI Interface v)\d+\.\d+\.\d+$/;
const usedSameHtml = new Set();
let htmlChecked = 0;
for (const [text, where] of html) {
  htmlChecked++;
  if (SAME_HTML.has(text) || VERSION_LINE.test(text)) {
    if (SAME_HTML.has(text)) usedSameHtml.add(text);
    assert.equal(en(text), text, where + ': the same in English: ' + text);
    continue;
  }
  if (Object.prototype.hasOwnProperty.call(OWN_LANGUAGE, text)) {
    assert.ok(read('login.html').includes(OWN_LANGUAGE[text]), where + ': ' + text + ' keeps its own language');
    continue;
  }
  if (text === GREETING) {
    assert.ok(read('login.html').includes('<span id="loginMaraGreeting" data-no-translate>' + GREETING + '</span>'), where + ': Mara\'s greeting is marked');
    continue;
  }
  english(text, where);
}
assert.deepEqual([...SAME_HTML].filter(text => !usedSameHtml.has(text)), [], 'SAME_HTML the pages no longer hold');

// --- The scripts -------------------------------------------------------------------------------------
const PARTS = {
  // login.html: when a guest may try again, how long an account waits after too many wrong passwords.
  'Wieder möglich ab': ['Die Gast-Nachrichten für dein Netzwerk sind für heute aufgebraucht. Wieder möglich ab 23:15 Uhr. Mit einem eigenen Konto geht es sofort weiter.',
    'Der Gast-Zugang ist für heute ausgelastet. Wieder möglich ab 06:00 Uhr. Mit einem eigenen Konto geht es sofort weiter.'],
  'Uhr.': 'Wieder möglich ab',
  'Zu viele falsche Passwörter für dieses Konto. Bitte in': ['Zu viele falsche Passwörter für dieses Konto. Bitte in 15 Minuten noch einmal versuchen.',
    'Zu viele falsche Passwörter für dieses Konto. Bitte in 1 Minuten noch einmal versuchen.'],
  'Minuten noch einmal versuchen.': 'Zu viele falsche Passwörter für dieses Konto. Bitte in',
  'SICHERHEITSPRÜFUNG': ['SICHERHEITSPRÜFUNG', 'SICHERHEITSPRÜFUNG 42 %', 'SICHERHEITSPRÜFUNG 99 %'],
  // js/coreui-login-security.js: tries left after a wrong code, the address the code went to.
  'Noch': ['Der Code stimmt nicht. Noch 2 Versuche.', 'Der Code stimmt nicht. Noch 1 Versuch.'],
  'Versuche.': 'Noch',
  'deine E-Mail-Adresse': ['Code an deine E-Mail-Adresse gesendet. Er gilt 10 Minuten.', 'Code an l***@example.test gesendet. Er gilt 10 Minuten.'],
  'gesendet. Er gilt 10 Minuten.': 'deine E-Mail-Adresse'
};
// Texts a script writes in each language itself; the English twin stands in the same file.
const PAIRED = {
  'Guten Morgen. Ich bin bereit, wenn du es bist. Melde dich an, dann legen wir los.': ['js/coreui-login-stage.js', 'Good morning. I’m ready when you are. Sign in and let’s get started.'],
  'Schön, dass du da bist. Melde dich an, dann legen wir los.': ['js/coreui-login-stage.js', 'Good to see you. Sign in and let’s get started.'],
  'Guten Abend. Melde dich an, dann machen wir gemeinsam weiter.': ['js/coreui-login-stage.js', 'Good evening. Sign in and we’ll carry on together.'],
  'Noch wach? Ich auch. Melde dich an, dann legen wir los.': ['js/coreui-login-stage.js', 'Still up? So am I. Sign in and let’s get started.'],
  'OHNE HTTPS': ['js/coreui-login-stage.js', 'NO HTTPS']
};
// The English twins themselves.
const SAME = new Set(Object.values(PAIRED).map(pair => pair[1]).concat(['CODE']));
const FILES = ['login.html <script>', 'index.html <script>', 'protocols.html <script>', 'js/coreui-login-security.js', 'js/coreui-captcha.js',
  'js/coreui-login-layout.js', 'js/coreui-login-stage.js'];
const usedParts = new Set();
const usedPaired = new Set();
let checked = 0;
const own = (object, key) => Object.prototype.hasOwnProperty.call(object, key);
for (const file of FILES) {
  for (const {line, text} of strings(file)) {
    checked++;
    const where = file + ':' + line;
    if (SAME.has(text)) continue;
    if (own(PAIRED, text)) {
      usedPaired.add(text);
      assert.ok(read(PAIRED[text][0]).includes(PAIRED[text][1]), where + ': the English twin of ' + JSON.stringify(text));
      continue;
    }
    if (own(PARTS, text)) {
      usedParts.add(text);
      let examples = PARTS[text];
      if (typeof examples === 'string') { usedParts.add(examples); examples = PARTS[examples]; }
      assert.ok(examples.some(example => example.includes(text.replace(/^\s+|\s+$/g, ''))), where + ': no example holds ' + JSON.stringify(text));
      for (const example of examples) english(example, where + ' (built)');
      continue;
    }
    english(text, where);
  }
}
if (process.env.LIST) { console.log(misses.join('\n')); console.log(misses.length + ' missing'); process.exit(0); }
assert.deepEqual(misses, [], 'German left on the sign-in, start and protocols pages:\n' + misses.join('\n'));
assert.deepEqual(Object.keys(PARTS).filter(part => !usedParts.has(part)), [], 'PARTS no file holds any more');
assert.deepEqual(Object.keys(PAIRED).filter(text => !usedPaired.has(text)), [], 'PAIRED no file holds any more');
// The session-ended notice of js/coreui-shell.js is also written in each language by the script itself.
const shell = read('js/coreui-shell.js');
assert.ok(shell.includes("'Your session has ended. Maintenance may be in progress.") && shell.includes("'Deine Anmeldung wurde beendet."),
  'the session-ended notice in both languages');

// --- Whole texts, word for word ---------------------------------------------------------------------
const EXPECT = [
  ['So nennt dich deine CoreAI', 'What your CoreAI calls you'],
  ['ZWEITER SCHRITT', 'SECOND STEP'],
  ['WIEDERHERSTELLUNGSCODE', 'RECOVERY CODE'],
  ['CODE PER E-MAIL SENDEN', 'SEND CODE BY EMAIL'],
  ['SICHERHEITSPRÜFUNG…', 'SECURITY CHECK…'],
  ['SICHERHEITSPRÜFUNG 42 %', 'SECURITY CHECK 42 %'],
  ['ERSTELLE KONTO…', 'CREATING ACCOUNT…'],
  ['STARTE GAST-ZUGANG…', 'STARTING GUEST ACCESS…'],
  ['PASSKEY WIRD GEPRÜFT…', 'CHECKING PASSKEY…'],
  ['Bitte E-Mail und Passwort eingeben.', 'Please enter your email and password.'],
  ['Passwort zu kurz (min. 8 Zeichen).', 'Password too short (at least 8 characters).'],
  ['E-Mail oder Passwort falsch.', 'Wrong email or password.'],
  ['Die Gast-Nachrichten für dein Netzwerk sind für heute aufgebraucht. Wieder möglich ab 23:15 Uhr. Mit einem eigenen Konto geht es sofort weiter.',
    'The guest messages for your network are used up for today. Possible again from 23:15. With your own account you can carry on at once.'],
  ['Zu viele falsche Passwörter für dieses Konto. Bitte in 15 Minuten noch einmal versuchen.',
    'Too many wrong passwords for this account. Please try again in 15 minutes.'],
  ['Zu viele falsche Passwörter für dieses Konto. Bitte in 1 Minuten noch einmal versuchen.',
    'Too many wrong passwords for this account. Please try again in 1 minute.'],
  ['Der Code stimmt nicht. Noch 2 Versuche.', 'The code is not correct. 2 attempts left.'],
  ['Der Code stimmt nicht. Noch 1 Versuch.', 'The code is not correct. 1 attempt left.'],
  ['Fehler: mfa_unknown', 'Error: mfa_unknown'],
  ['Code an l***@example.test gesendet. Er gilt 10 Minuten.', 'Code sent to l***@example.test. It is valid for 10 minutes.'],
  ['Code an deine E-Mail-Adresse gesendet. Er gilt 10 Minuten.', 'Code sent to your email address. It is valid for 10 minutes.'],
  ['Die Sicherheitsprüfung ließ sich nicht lösen. Bitte Seite neu laden.', 'The security check could not be solved. Please reload the page.'],
  ['Für dieses Konto ist die erweiterte Kontosicherheit aktiv: Anmeldung nur mit Passkey oder Sicherheitsschlüssel.',
    'Advanced account security is on for this account: sign-in only with a passkey or security key.'],
  ['TERRA-NET VERBINDUNG…', 'TERRA-NET CONNECTION…'],
  ['COREAI VERBINDEN…', 'CONNECTING COREAI…'],
  ['SICHERHEITSPROTOKOLL AKTIV…', 'SECURITY PROTOCOL ACTIVE…'],
  ['BEREIT.', 'READY.'],
  ['EINSATZ-PROTOKOLLE', 'MISSION LOGS'],
  ['LADE ARCHIV…', 'LOADING ARCHIVE…'],
  ['KEINE PROTOKOLLE VORHANDEN.', 'NO LOGS YET.'],
  ['VERBINDUNGSFEHLER.', 'CONNECTION ERROR.'],
  ['SESSION-ID: 9f2c41', 'SESSION ID: 9f2c41'],
  ['← ZURÜCK', '← BACK']
];
for (const [source, shown] of EXPECT) assert.equal(en(source), shown, JSON.stringify(source));

// --- Numeric dates the British way ------------------------------------------------------------------
const DATES = [
  // On their own: the protocols page (toLocaleString), the chat (time first, a year with two figures), lists.
  ['8.12.2026, 21:06:15', '08/12/2026, 21:06:15'],
  ['07.12.2026', '07/12/2026'],
  ['14:32, 07.12.26', '14:32, 07/12/26'],
  ['1.1.2027', '01/01/2027'],
  // With "Uhr".
  ['07.12.2026, 09:15 Uhr', '07/12/2026, 09:15'],
  ['09:15 Uhr', '09:15'],
  // Inside a translated text.
  ['Gespeichert am 07.12.2026, 09:15 Uhr.', 'Saved on 07/12/2026, 09:15.'],
  ['Pause bis 08.12.2026, 10:00 Uhr.', 'Paused until 08/12/2026, 10:00.'],
  ['Mo., 07.12.2026: Woche: 12.400 Tokens', 'Mon, 07/12/2026: week: 12,400 tokens'],
  // Not dates: a version, a figure, an address, a day or month that does not exist, a short year after one figure.
  ['0.8.92', '0.8.92'],
  ['1.2.26', '1.2.26'],
  ['1.234.567', '1.234.567'],
  ['192.168.1.10', '192.168.1.10'],
  ['32.12.2026', '32.12.2026'],
  ['07.13.2026', '07.13.2026'],
  ['00.12.2026', '00.12.2026']
];
for (const [source, shown] of DATES) assert.equal(en(source), shown, 'date: ' + source);
// A figure in a number context is still a figure; a date there is still a date.
assert.equal(ui.translate('4.321', 'en', 'number'), '4,321');
assert.equal(ui.translate('07.12.2026', 'en', 'number'), '07/12/2026');
// German stays German.
for (const [source] of DATES.concat(EXPECT)) assert.equal(ui.translate(source, 'de'), source, 'German stays: ' + source);
// The engine asks the language file which texts are dates (js/coreui-ui-language.js).
const engine = read('js/coreui-ui-language.js');
assert.match(engine, /if \(!LETTER\.test\(value\) && typeof locales\[lang\]\.date === 'function'\)/, 'a date on its own');
assert.match(engine, /if \(found !== null && typeof locales\[lang\]\.dates === 'function'\) found = locales\[lang\]\.dates\(found\);/, 'a date inside a text');
assert.match(read('js/coreui-ui-lang-en.js'), /number: enDigits, date: enDate, dates: enDates\}/, 'the English file has both');

// --- The start page shows its statuses ------------------------------------------------------------
// A global "var status" is the browser's window.status, which keeps only a string: the statuses never
// reached the page. The script runs in its own scope and shows every status, the first one included.
const splash = inline.get('index.html <script>');
assert.match(splash, /^\s*\/\/[^\n]*\n(?:\s*\/\/[^\n]*\n)*\s*\(function\(\) \{[\s\S]*\}\)\(\);\s*$/, 'the start page script runs in its own scope');
assert.match(splash, /if \(i < msgs\.length\) status\.textContent = msgs\[i\];\s*i\+\+;/, 'the first status is shown too');
assert.ok(!/^ {4}var /m.test(splash), 'no global variable on the start page');

// --- What people wrote stays as written ------------------------------------------------------------
const protocols = read('protocols.html');
assert.ok(protocols.includes(`'<span class="proto-entry-title" data-no-translate>' + esc(s.title) + '</span>'`), 'the title of a chat is marked');
assert.ok(read('login.html').includes('<span id="loginMaraGreeting" data-no-translate>'), 'Mara\'s greeting is marked; her script writes it per language');
assert.match(read('js/coreui-ui-language.js'), /'\[data-no-translate\]'/, 'the engine skips what is marked as written');

console.log('CoreAI sign-in, start and protocols pages in English: ' + htmlChecked + ' page texts and ' + checked + ' German texts in '
  + FILES.length + ' scripts, ' + Object.keys(PARTS).length + ' built texts, ' + Object.keys(PAIRED).length + ' written per language by the script, '
  + 'numeric dates the British way, versions and figures kept, German kept OK');
