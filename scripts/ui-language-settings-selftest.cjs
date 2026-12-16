'use strict';
// CoreAI 0.8.88: Settings in English, part 1, without a browser.
// The settings page up to and including Benachrichtigungen (the header, the category list, Allgemein,
// Darstellung, Profil, KI-Profil, Personalisierung, Wissen, Skills, Memory, Konto, System and
// Benachrichtigungen, the crop window and the footer) and the scripts behind it. Every German text in
// that part of settings.html and in these scripts has an English text. A text the code builds from
// parts (a name, a number, a code from the server) is listed in PARTS with examples of the whole text,
// which then have to translate with no German left. A German text the page never shows (a value sent
// to the server) is listed in NOT_SHOWN with the reason; a word the same in English (Skills, Push) in
// SAME. The server texts of the plans (api/account_page_store.php) and of the profile overview
// (api/usage_store.php) are checked too. Also checked: German numbers the English way, what people
// wrote (a name, a username, an email, a memory fact, a source title, Mara's summary) marked as
// written in the code and left as it is, the note on the interface language, and German staying German.
// The page itself is checked in a browser by scripts/ui-language-settings-ui-selftest.cjs.
// The sections from Sicherheit on are checked by scripts/ui-language-settings2-selftest.cjs (0.8.89).
//   node scripts/ui-language-settings-selftest.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');

const win = {navigator: {language: 'en-US'}, CoreUIPreferences: {load: () => ({uiLanguage: 'en'})}, addEventListener() {}};
win.window = win;
const context = vm.createContext(win);
for (const file of ['js/coreui-ui-lang-en.js', 'js/coreui-ui-language.js']) {
  vm.runInContext(read(file), context, {filename: file});
}
const ui = win.CoreUIUiLanguage;
const en = text => ui.translate(text, 'en');
// German left in an English text: umlauts or words only German has.
const GERMAN = /[äöüÄÖÜß„]|\b(?:und|oder|der|die|das|den|dem|des|nicht|mit|für|ist|sind|ein|eine|einen|ich|wird|wurde|werden|noch|auch|bei|zu|vom|von|im|nach|kein|keine|Datei|Dateien|Bild|Fehler|gespeichert|gelöscht|entfernt|bereit|Einstellungen|Einstellung|Erinnerung|Erinnerungen|Gerät|Geräte|Konto|Profil|Speichern|Löschen|Entfernen|Ändern|Hinzufügen|Wissen|Quelle|Quellen|Kontextfenster|geschätzt|gewählt|Nachrichten|Tage|Woche|seit|heute|aktiv|neu|automatisch|FEHLT|FEHLGESCHLAGEN|GESPEICHERT|NICHT|ERREICHBAR|GELÖSCHT|WIDERRUFEN|GERÄT|GERÄTE|Mehr|Weniger|Keine|Gast|Nutzer|Inhaber)\b/;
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
  + 'serien aufgaben stammen verlauf bedarf').split(' '));
const SUFFIX = /^[A-ZÄÖÜ][a-zäöüß]+(?:ung|ungen|keit|heit|lich|isch|iert|ieren|schaft|nis|tät|chen|lung)$/;
const german = text => /[äöüÄÖÜß]/.test(text)
  // 0.8.89: a German verb in -ieren ("Eingabefeld fokussieren" was missed without it).
  || /\b[a-zäöüß]{3,}ieren\b/.test(text)
  || (text.match(/[A-Za-zÄÖÜäöüß]+/g) || []).some(word => STOP.has(word.toLowerCase()) || SUFFIX.test(word))
  // A label on its own ("Professionell", "Aufrichtig", "Skurril"): a capital word the English file must know.
  || (/^[A-ZÄÖÜ][a-zäöüß]+$/.test(text) && !CODE_WORDS.has(text))
  // A short form ("Mo.", "Std.", "Mrd.").
  || /^[A-ZÄÖÜ][a-zäöüß]{1,3}\.$/.test(text)
  // A status in capitals ("PROFILFEHLER:", "CHARAKTER"): a word of four capitals or more that is no code.
  || (/^[A-ZÄÖÜ0-9 \/:.-]+$/.test(text) && (text.match(/[A-ZÄÖÜ]{4,}/g) || []).some(word => !CAPS_CODE.has(word)));
// Header names, methods and key names in the code (never shown).
const CODE_WORDS = new Set(['Accept', 'Escape', 'Enter', 'Tab', 'Home', 'End', 'Dark']);
// Capitals in the code that are no German (methods, headers, file types).
const CAPS_CODE = new Set(['POST', 'HTTP', 'JSON', 'HTML', 'UUID', 'NULL', 'TRUE', 'FALSE']);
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

// --- The settings page up to Benachrichtigungen -----------------------------------------------
const page = read('settings.html');
const body = page.slice(page.indexOf('<body'));
const security = body.indexOf('<section class="cfg-view" id="view-sicherheit"');
const mainEnd = body.indexOf('</main>');
assert.ok(security > 0 && mainEnd > security, 'the page has the sections of part 2 after Benachrichtigungen');
const part1 = (body.slice(0, security) + body.slice(mainEnd)).replace(/<script[\s\S]*?<\/script>/g, '').replace(/<style[\s\S]*?<\/style>/g, '');
const html = new Map();
const addHtml = (raw, index) => {
  const text = raw.replace(/&gt;/g, '>').replace(/&lt;/g, '<').replace(/&amp;/g, '&').replace(/&nbsp;/g, ' ').replace(/\s+/g, ' ').trim();
  if (!text || !/[A-Za-zÄÖÜäöüß]{2}/.test(text) || html.has(text)) return;
  html.set(text, 'settings.html:' + page.slice(0, page.indexOf('<body') + index).split('\n').length);
};
for (const m of part1.matchAll(/\b(?:placeholder|title|aria-label|alt)="([^"]+)"/g)) addHtml(m[1], m.index);
for (const m of part1.matchAll(/>([^<>]+)</g)) addHtml(m[1], m.index);
// Names, brands, signs and words that read the same in English.
const SAME_HTML = new Set(['Teams', 'TEAMS', 'CoreAI', 'Starlight Unit Studios', 'STΛRLIɢHT UNIT STUDIOS', '← CORE CHANNEL', '⚿ ADMIN CORE',
  'Pets', 'Plugins', 'COREAI // SYSTEM', 'System', 'Memory', 'Skills', 'Admin Core', 'English (Beta)', 'THEME', 'SoftGlass UI',
  'CoreAI Holo', 'Cyan', 'px', 'OP', 'MA', 'Mara', 'Highlights', 'OPERATOR', 'TCI CORE', 'COREAI', '(Expert)', 'ENGLISH', 'Emoji',
  'Design', 'Marketing', 'RAG-LITE', 'PRIVATE CHUNKS', '0 CHUNKS', 'COREAI // SKILLS', 'Name', 'Plan', 'NAME', 'VERSION', 'CORE',
  'QUANTUM SOFTWARE', 'COREAI: TCI INTERFACE', 'PUSH', 'Push', 'COREAI: TCI INTERFACE // N-73', 'Privacy', 'Legal notice']);
// The footer links to the privacy notice in both languages, each named in its own language.
const KEPT_HTML = {'Impressum':'the German legal-notice link, named in its own language', 'Datenschutz': 'the link to the German privacy notice (lang="de"), next to the English one'};
let htmlChecked = 0;
for (const [text, where] of html) {
  htmlChecked++;
  if (SAME_HTML.has(text) || /^COREAI: TCI INTERFACE \/\/ v\d+\.\d+\.\d+$/.test(text)) {
    assert.equal(en(text), text, where + ': the same in English: ' + text);
    continue;
  }
  if (Object.prototype.hasOwnProperty.call(KEPT_HTML, text)) continue;
  english(text, where);
}
assert.match(page, /<a href="\.\/api\/privacy_notice\.php\?lang=de" lang="de">Datenschutz<\/a> \| <a href="\.\/api\/privacy_notice\.php\?lang=en" lang="en">Privacy<\/a>/);

assert.match(page, /<a href="\.\/api\/privacy_notice\.php\?document=imprint&amp;lang=de" lang="de">Impressum<\/a> \| <a href="\.\/api\/privacy_notice\.php\?document=imprint&amp;lang=en" lang="en">Legal notice<\/a>/);

// --- The scripts ---------------------------------------------------------------------------------
// A fragment → examples of the whole text it is part of, or the fragment whose examples hold it.
const SLIDER = 'gewählt: 32K · für Anfragen verwendet: 32.768 Tokens · von Ollama geladen: derzeit nicht geladen · Trainingsfenster unbekannt · ungespeicherte Änderung';
const PARTS = {
  // js/settings.js
  'hochladen': ['Referenzbild 2 hochladen', 'Referenzbild 3 ersetzen'],
  'Dieses Mara-Referenzbild': ['Dieses Mara-Referenzbild wirklich entfernen?'],
  'Dein Profilbild': ['Dein Profilbild wirklich entfernen?'],
  'wirklich entfernen?': 'Dieses Mara-Referenzbild',
  '(mit diesem Core nicht verfügbar)': ['max (mit diesem Core nicht verfügbar)'],
  'Verfügbare Aufwandsstufen für': ['Verfügbare Aufwandsstufen für deinen Core. Denken aus im Chat hat immer Vorrang. Es werden keine unbekannten Stufen an Ollama gesendet.',
    'Verfügbare Aufwandsstufen für TCI Core Normal. Denken aus im Chat hat immer Vorrang. Es werden keine unbekannten Stufen an Ollama gesendet.'],
  'deinen Core': 'Verfügbare Aufwandsstufen für',
  '. Denken aus im Chat hat immer Vorrang. Es werden keine unbekannten Stufen an Ollama gesendet.': 'Verfügbare Aufwandsstufen für',
  'Core-Steuerung nicht erreichbar:': ['Core-Steuerung nicht erreichbar: HTTP_500'],
  'SPEICHERN FEHLGESCHLAGEN:': ['SPEICHERN FEHLGESCHLAGEN: HTTP_500'],
  'ZULETZT AKTIV:': ['ZULETZT AKTIV: 07.12.2026, 08:00:00 // LÄUFT AB: 06.01.2027, 08:00:00'],
  // 0.9.12: the second half of the same line (its check had read it as a comment before).
  '// LÄUFT AB:': 'ZULETZT AKTIV:',
  'LÖSCHEN FEHLGESCHLAGEN:': ['LÖSCHEN FEHLGESCHLAGEN: memory_not_found', 'RAG-LÖSCHEN FEHLGESCHLAGEN: HTTP_500'],
  'RAG-QUELLE MIT': ['RAG-QUELLE MIT 12 CHUNKS BEREIT'],
  'CHUNKS BEREIT': 'RAG-QUELLE MIT',
  'Wissensquelle "': ['Wissensquelle "Serverhandbuch" inklusive aller Chunks löschen?'],
  '" inklusive aller Chunks löschen?': 'Wissensquelle "',
  'PROFILFEHLER:': ['PROFILFEHLER: invalid_display_name'],
  'BILDUPLOAD FEHLGESCHLAGEN:': ['BILDUPLOAD FEHLGESCHLAGEN: file_too_large'],
  'ZUSCHNITT FEHLGESCHLAGEN:': ['ZUSCHNITT FEHLGESCHLAGEN: invalid_crop'],
  'ENTFERNEN FEHLGESCHLAGEN:': ['ENTFERNEN FEHLGESCHLAGEN: HTTP_500'],
  'ALLGEMEIN NICHT GESPEICHERT:': ['ALLGEMEIN NICHT GESPEICHERT: HTTP_500'],
  'MIGRATION 004 FEHLT': ['MIGRATION 004 FEHLT', 'MIGRATION 005 FEHLT', 'MIGRATION 006 FEHLT', 'MIGRATION 027 FEHLT'],
  'MIGRATION 027 FEHLT': 'MIGRATION 004 FEHLT',
  'MIGRATION 005 FEHLT': 'MIGRATION 004 FEHLT',
  'MIGRATION 006 FEHLT': 'MIGRATION 004 FEHLT',
  'PASSWORTÄNDERUNG FEHLGESCHLAGEN:': ['PASSWORTÄNDERUNG FEHLGESCHLAGEN: HTTP_500'],
  'WIDERRUF FEHLGESCHLAGEN:': ['WIDERRUF FEHLGESCHLAGEN: HTTP_500'],
  'ANDERE ANMELDUNGEN WIDERRUFEN': ['3 ANDERE ANMELDUNGEN WIDERRUFEN'],
  'ABMELDEN FEHLGESCHLAGEN:': ['ABMELDEN FEHLGESCHLAGEN: HTTP_500'],
  'DATENEXPORT FEHLGESCHLAGEN:': ['DATENEXPORT FEHLGESCHLAGEN: HTTP_429'],
  'MEMORY NICHT ERREICHBAR:': ['MEMORY NICHT ERREICHBAR: HTTP_500'],
  'MEMORY-FEHLER:': ['MEMORY-FEHLER: memory_fact_too_long'],
  'RAG-LITE NICHT ERREICHBAR:': ['RAG-LITE NICHT ERREICHBAR: HTTP_500'],
  'RAG-UPLOAD FEHLGESCHLAGEN:': ['RAG-UPLOAD FEHLGESCHLAGEN: HTTP_500'],
  'RAG-LÖSCHEN FEHLGESCHLAGEN:': 'LÖSCHEN FEHLGESCHLAGEN:',
  'AUS DEM ARCHIVIERTEN CHAT': ['AUS DEM ARCHIVIERTEN CHAT'],
  'CHARAKTER': ['CHARAKTER // REL.2 // 07.12.2026', 'PERSÖNLICH // REL.5'],
  // js/coreui-context-slider.js
  'zu wenig': ['zu wenig RAM?', 'zu wenig VRAM?'],
  'Für Cloud-Cores nicht anwendbar: das Kontextfenster bestimmt der Cloud-Anbieter.': [
    'Für Cloud-Cores nicht anwendbar: das Kontextfenster bestimmt der Cloud-Anbieter. CoreAI sendet dorthin nie num_ctx.'],
  'CoreAI sendet dorthin nie num_ctx.': 'Für Cloud-Cores nicht anwendbar: das Kontextfenster bestimmt der Cloud-Anbieter.',
  'Core-Standard:': ['Core-Standard: 32.768 Tokens · geschätzt: ca. 18,5 GB Arbeitsspeicher',
    'Core-Standard: 131.072 Tokens · geschätzt: RAM-Bedarf derzeit nicht zuverlässig schätzbar'],
  '· geschätzt:': 'Core-Standard:',
  'derzeit nicht zuverlässig schätzbar': ['geschätzt: Speicherbedarf derzeit nicht zuverlässig schätzbar', 'geschätzt: RAM-Bedarf derzeit nicht zuverlässig schätzbar'],
  'RAM-Bedarf': 'derzeit nicht zuverlässig schätzbar',
  'Speicherbedarf': 'derzeit nicht zuverlässig schätzbar',
  'geschätzt:': ['geschätzt: etwa 18 bis 21 GB VRAM'],
  'Möglicherweise zu wenig': ['Möglicherweise zu wenig RAM für diese Einstellung (verfügbar etwa 12,5 GB). Nichts wird gesperrt; im Zweifel ein kleineres Fenster wählen.',
    'Möglicherweise zu wenig VRAM für diese Einstellung. Nichts wird gesperrt; im Zweifel ein kleineres Fenster wählen.'],
  'für diese Einstellung': 'Möglicherweise zu wenig',
  '(verfügbar etwa': 'Möglicherweise zu wenig',
  '. Nichts wird gesperrt; im Zweifel ein kleineres Fenster wählen.': 'Möglicherweise zu wenig',
  'gewählt:': [SLIDER, 'gewählt: Core-Standard · gilt nur für lokale Cores',
    'gewählt: Core-Standard · für Anfragen verwendet: 32.768 Tokens · von Ollama geladen: 32.768 Tokens · Trainingsfenster: 131.072 Tokens'],
  '· gilt nur für lokale Cores': 'gewählt:',
  '· für Anfragen verwendet:': 'gewählt:',
  '· von Ollama geladen:': 'gewählt:',
  'derzeit nicht geladen': 'gewählt:',
  '· Trainingsfenster:': 'gewählt:',
  '· Trainingsfenster unbekannt': 'gewählt:',
  '· ungespeicherte Änderung': 'gewählt:',
  'Arbeitsspeicher': ['ca. 18 GB Arbeitsspeicher', 'etwa 18,5 bis 21 GB Arbeitsspeicher'],
  'ca.': 'Arbeitsspeicher',
  'etwa': 'Arbeitsspeicher',
  'bis': 'Arbeitsspeicher',
  'Tokens': ['32.768 Tokens', 'gewählt: 32K · für Anfragen verwendet: 32.768 Tokens · von Ollama geladen: derzeit nicht geladen · Trainingsfenster unbekannt'],
  // js/coreui-account-settings.js and the plan texts of api/account_page_store.php
  'Fehler:': ['Fehler: unbekannt', 'Fehler: HTTP_500'],
  'unbekannt': 'Fehler:',
  'Heute gesendet:': ['Heute gesendet: 3 von 50 Nachrichten. Das Tageslimit zählt 24 Stunden ab der ersten Nachricht.'],
  'von': 'Heute gesendet:',
  'Nachrichten. Das Tageslimit zählt 24 Stunden ab der ersten Nachricht.': 'Heute gesendet:',
  'Auf diesem Server gerade für alle aus:': ['Auf diesem Server gerade für alle aus: Websuche, Python.', 'Auf diesem Server gerade für alle aus: Bilderstellung.'],
  'Benutzername gespeichert: @': ['Benutzername gespeichert: @lena'],
  // js/coreui-profile-crop.js
  'Speichern fehlgeschlagen:': ['Speichern fehlgeschlagen: HTTP_500'],
  // js/coreui-personalization-settings.js
  'gespeichert.': ['Websuche gespeichert.', 'Schreibstil gespeichert.', 'Die Einstellung gespeichert.', 'Referenzfoto gespeichert.',
    'Benutzerdefinierte Anweisungen gespeichert.'],
  'konnte nicht gespeichert werden.': ['Frühere Stimmsequenzen konnte nicht gespeichert werden. (personalization_failed)',
    'Live-Gespräch konnte nicht gespeichert werden. (unbekannt)'],
  'Personalisierung konnte nicht geladen werden.': ['Personalisierung konnte nicht geladen werden. Fehler: HTTP_500',
    'Personalisierung konnte nicht geladen werden. Bitte melde dich erneut an.'],
  'Die Zusammenfassung konnte nicht geladen werden.': ['Die Zusammenfassung konnte nicht geladen werden.',
    'Die Zusammenfassung konnte nicht geladen werden. Fehler: HTTP_500', 'Die Zusammenfassung konnte nicht geladen werden. (summary_failed)'],
  'Erinnerungen gelöscht. Die Erinnerung ist ausgeschaltet.': ['12 Erinnerungen gelöscht. Die Erinnerung ist ausgeschaltet.'],
  'wird hochgeladen …': ['Referenzfoto wird hochgeladen …', 'Ganzkörper-Referenzfoto wird hochgeladen …'],
  'entfernt.': ['Referenzfoto entfernt.', 'Ganzkörper-Referenzfoto entfernt.'],
  'Die Erinnerung konnte nicht geändert werden.': ['Die Erinnerung konnte nicht geändert werden.', 'Die Erinnerung konnte nicht geändert werden. (core_busy)'],
  // js/coreui-notify-settings.js
  'Dieses Gerät ·': ['Dieses Gerät · seit 07.12.2026'],
  'seit': ['seit 07.12.2026'],
  'Push für': ['Push für dieses Gerät entfernen', 'Push für Android / Chrome entfernen'],
  'dieses Gerät': 'Push für',
  'entfernen': 'Push für',
  'E-Mails gehen an': ['E-Mails gehen an die E-Mail-Adresse deines Kontos.', 'E-Mails gehen an lena@example.test.'],
  'die E-Mail-Adresse deines Kontos': 'E-Mails gehen an',
  'TEST AN': ['TEST AN 1 GERÄT GESENDET', 'TEST AN 3 GERÄTE GESENDET'],
  'GERÄT': 'TEST AN',
  'GERÄTE': 'TEST AN',
  'GESENDET': 'TEST AN',
  // js/coreui-profile-stats.js
  'Tage': ['12 Tage', '1 Tag'],
  '1 Tag': 'Tage',
  'dabei seit': ['@lena · Nutzer · dabei seit Dezember 2026', '@lena · Inhaber · dabei seit März 2025'],
  'Von': ['Von Mara erstellt'],
  'erstellt': 'Von',
  'hat für dich noch keine Bilder oder Dateien erstellt.': ['Mara hat für dich noch keine Bilder oder Dateien erstellt.'],
  'Höchster Tag:': ['Höchster Tag: 07.12.2026'],
  'Tokens zählt CoreAI seit dem': ['Tokens zählt CoreAI seit dem 01.11.2026. Serien und Aufgaben stammen aus deinem ganzen Verlauf.',
    'Tokens zählt CoreAI seit dem Update auf 0.6.84. Serien und Aufgaben stammen aus deinem ganzen Verlauf.'],
  'Update auf 0.6.84': 'Tokens zählt CoreAI seit dem',
  '. Serien und Aufgaben stammen aus deinem ganzen Verlauf.': 'Tokens zählt CoreAI seit dem',
  'Woche:': ['Mo., 07.12.2026: Woche: 12.400 Tokens', 'Di., 08.12.2026: Woche: 900 Tokens', 'Mi., 02.12.2026: 4 Nachrichten',
    'Do., 03.12.2026: bis hier: 1.204 Tokens', 'Fr., 04.12.2026: bis hier: 820 Nachrichten', 'Sa., 05.12.2026: 1 Nachrichten', 'So., 06.12.2026: 3 Nachrichten'],
  'bis hier:': 'Woche:',
  'Nachrichten': 'Woche:',
  'So.': 'Woche:', 'Mo.': 'Woche:', 'Di.': 'Woche:', 'Mi.': 'Woche:', 'Do.': 'Woche:', 'Fr.': 'Woche:', 'Sa.': 'Woche:',
  'Tokens (gezählt seit': ['Tokens (gezählt seit 01.11.2026)'],
  'Bilder ·': ['3 Bilder · 2 Dateien'],
  'Dateien': 'Bilder ·',
  'Bild vom': ['Bild vom 07.12.2026'],
  '% der Durchläufe': ['40 % der Durchläufe'],
  'Mrd.': ['1,2 Mrd.', '3,4 Mio.', '12,5 Tsd.'],
  'Mio.': 'Mrd.',
  'Tsd.': 'Mrd.',
  'Std.': ['2 Std. 5 Min.', '1 Std.', '12 Min.', '40 Sek.'],
  'Min.': 'Std.',
  'Sek.': 'Std.',
  // js/coreui-update.js (the window was translated in 0.8.84; these are its built texts)
  'Das Update konnte nicht gestartet werden (': ['Das Update konnte nicht gestartet werden (update_busy).'],
  'Der Preflight hat Fehler gemeldet. Bitte versuche es in ein paar Minuten erneut.': [
    'Der Preflight hat Fehler gemeldet. Bitte versuche es in ein paar Minuten erneut. Die Details stehen im Update-Protokoll. Nach einem korrigierten Merge lässt sich das Update wiederholen.'],
  'Die Details stehen im Update-Protokoll. Nach einem korrigierten Merge lässt sich das Update wiederholen.':
    'Der Preflight hat Fehler gemeldet. Bitte versuche es in ein paar Minuten erneut.',
  'Läuft seit': ['Läuft seit 3:05 Min. Die Seite lädt danach von selbst neu.'],
  'Min. Die Seite lädt danach von selbst neu.': 'Läuft seit',
  'Letztes Update fehlgeschlagen:': ['Letztes Update fehlgeschlagen: siehe Update-Protokoll.'],
  'Neue Version': ['Neue Version 0.8.88 verfügbar.', 'Neue Version 0.8.88 verfügbar. Zuletzt geprüft: 08.12.26, 09:00.'],
  'verfügbar.': 'Neue Version',
  'Zuletzt geprüft:': ['CoreAI ist aktuell. Zuletzt geprüft: 08.12.26, 09:00.', 'CoreAI ist aktuell. Prüfung läuft ...'],
  '„Später“ aktiv: automatischer Start und Erinnerungsfenster pausieren noch etwa': [
    '„Später“ aktiv: automatischer Start und Erinnerungsfenster pausieren noch etwa 25 Minuten. Manuell aktualisieren ist möglich.'],
  'Minuten. Manuell aktualisieren ist möglich.': '„Später“ aktiv: automatischer Start und Erinnerungsfenster pausieren noch etwa',
  'Standardmäßig aus. Wenn aktiviert, installiert CoreAI neue GitHub-Merges nach der regelmäßigen Prüfung.': [
    'Standardmäßig aus. Wenn aktiviert, installiert CoreAI neue GitHub-Merges nach der regelmäßigen Prüfung. Dazu werden die Datenbank gesichert und Dienste neu gestartet.'],
  'Dazu werden die Datenbank gesichert und Dienste neu gestartet.': 'Standardmäßig aus. Wenn aktiviert, installiert CoreAI neue GitHub-Merges nach der regelmäßigen Prüfung.',
  'Automatische Updates konnten nicht geändert werden:': ['Automatische Updates konnten nicht geändert werden: Nur der Inhaber kann CoreAI aktualisieren.']
};
// German texts the page never shows, with the reason.
const NOT_SHOWN = {
  'mehr': 'js/coreui-personalization-settings.js: the value "mehr" sent to api/personalization.php (the label is "Mehr")',
  'keine': 'js/coreui-personalization-settings.js: the value "keine" sent to api/personalization.php (the label is "Keine")',
  'weniger': 'js/coreui-personalization-settings.js: the value "weniger" sent to api/personalization.php (the label is "Weniger")',
  'dokument': 'js/settings.js: the file name sent to the server when a file has none',
  'coreai-motiv-': 'js/settings.js: the start of the name of a downloaded motif file',
  'konto': 'js/coreui-account-settings.js: the name of the Konto view, compared and never shown',
  'profil': 'js/coreui-profile-stats.js: the name of the Profil view, compared and never shown',
  'Sichern': 'js/coreui-update.js: a step of the update window, translated there with data-ui-context="update" (0.8.85)',
  'Laden': 'js/coreui-update.js: a step of the update window, checked by scripts/ui-language-core-selftest.cjs',
  'Neustart': 'js/coreui-update.js: a step of the update window, checked by scripts/ui-language-core-selftest.cjs'
};
// Words that are the same in English.
const SAME = new Set(['Chat', 'Chats', 'Mara', 'Operator', 'Browser', 'Referenzbild', 'Referenzfoto', 'Max', 'Emoji', 'Commit', 'COREAI UPDATE',
  'ADMIN', 'GLOBAL', 'CHUNKS', 'VRAM',
  // 0.9.12: a knowledge source's line in js/settings.js (its check had read it as a comment before).
  'CHUNKS //',
  // Month names of the profile overview that are written the same way.
  'Jan', 'Feb', 'Apr', 'Jun', 'Jul', 'Aug', 'Sep', 'Nov']);
const SAME_ALIAS = {'Referenzbild': 'hochladen', 'Referenzfoto': 'entfernt.'};
const FILES = ['js/settings.js', 'js/coreui-context-slider.js', 'js/coreui-account-settings.js', 'js/coreui-settings-menu.js',
  'js/coreui-settings-tabs.js', 'js/coreui-profile-crop.js', 'js/coreui-profile-editors.js', 'js/coreui-personalization-settings.js',
  'js/coreui-notify-settings.js', 'js/coreui-profile-stats.js', 'js/coreui-update.js'];

const usedParts = new Set();
const usedNotShown = new Set();
let checked = 0;
function own(object, key) { return Object.prototype.hasOwnProperty.call(object, key); }
function examplesOf(part) {
  let entry = PARTS[part];
  if (typeof entry === 'string') { usedParts.add(entry); entry = PARTS[entry]; }
  return entry;
}
for (const file of FILES) {
  for (const {line, text} of strings(file)) {
    checked++;
    const where = file + ':' + line;
    if (SAME.has(text)) {
      // A word in a built text ("Referenzbild 2 hochladen") is checked with the whole text.
      if (own(SAME_ALIAS, text)) { usedParts.add(SAME_ALIAS[text]); continue; }
      assert.equal(en(text), text, where + ': the same in English: ' + text);
      continue;
    }
    if (own(NOT_SHOWN, text)) { usedNotShown.add(text); continue; }
    if (own(PARTS, text)) {
      usedParts.add(text);
      const examples = examplesOf(text);
      assert.ok(Array.isArray(examples) && examples.length, where + ': examples for ' + JSON.stringify(text));
      const core = text.replace(/^[.,·]\s*/, '').replace(/\s*[(„"@]$/, '').replace(/^[“"]\s*/, '').replace(/:$/, '').trim();
      assert.ok(examples.some(example => example.includes(core)), where + ': no example holds ' + JSON.stringify(text));
      for (const example of examples) english(example, where + ' (built)');
      continue;
    }
    english(text, where);
  }
}

// --- What the server writes into the page --------------------------------------------------------
// api/account_page_store.php: plan names, notes, taglines and what a plan's rules mean.
const store = read('api/account_page_store.php');
const SERVER = [];
for (const m of store.matchAll(/'((?:[^'\\]|\\.)*)'/g)) {
  const text = m[1];
  if (!/[A-Za-zÄÖÜ]{2}/.test(text) || !/[A-ZÄÖÜ]/.test(text.charAt(0)) || !/ |[äöüß]/.test(text + ' ') || /^(?:SELECT|UPDATE|INSERT|DELETE)\b/.test(text)) continue;
  if (/%|\$|\\|^[A-Z_]+$/.test(text)) continue;
  SERVER.push(text);
}
for (const text of ['Free', 'Go', 'Plus', 'Pro', 'Python']) assert.equal(en(text), text, 'a plan or tool name: ' + text);
const PLAN_TEXTS = ['Für den Einstieg: unbegrenzt schreiben, mit Websuche.', 'Mehr Gedächtnis im Chat und Bilder erstellen.', 'Das volle Werkzeugpaket.',
  'Alles, mit dem größten Kontextfenster dieses Servers.', 'Unbegrenzte Textchats', 'Bis zu 1.000 Nachrichten pro Tag',
  'Alle Werkzeuge: Websuche, Recherche im Browser, Python und Bilderstellung', 'Websuche und Bilderstellung', 'Ohne Recherche im Browser und Python',
  'Größtes Kontextfenster dieses Servers (10M)', 'Größtes Kontextfenster dieses Servers', 'Kontextfenster bis 64K', 'Gastzugang', 'Inhaber', 'Kein Plan',
  'Individuell', 'Plus (angepasst)', 'Der Gastzugang hat eigene Grenzen und keinen Plan.',
  'Für dich als Inhaber gelten keine Limits. Pläne vergibst du in Admin Core unter Benutzer.',
  'Deinen Plan legt der Inhaber oder ein Admin in Admin Core fest. Alle Pläne sind kostenlos.', 'Für dein Konto gelten keine eigenen Limits.',
  'Für dein Konto gelten eigene Regeln des Inhabers oder eines Admins.', 'Gast', 'Nutzer', 'Admin'];
for (const text of PLAN_TEXTS) {
  if (text === 'Admin') { assert.equal(en(text), 'Admin'); continue; }
  english(text, 'api/account_page_store.php (plan)');
}
for (const text of SERVER) {
  if (['Free', 'Go', 'Plus', 'Pro', 'Python', 'Admin'].includes(text)) continue;
  assert.ok(PLAN_TEXTS.some(example => example.includes(text.replace(/ \($/, '').trim())), 'api/account_page_store.php: a plan text with no example: ' + text);
}
// api/usage_store.php: the tool names and thinking levels of the profile overview.
for (const text of ['Websuche', 'Recherche im Browser', 'Bilder', 'Dateien', 'Ohne Denken', 'Standard', 'Niedrig', 'Mittel', 'Hoch', 'Maximal',
  'Hoch · 40 %']) english(text, 'api/usage_store.php');
// api/auth_session_store.php names a device without umlauts.
for (const text of ['Unbekanntes Geraet', 'Unbekanntes Geraet / Firefox']) english(text, 'api/auth_session_store.php');

if (process.env.LIST) { console.log(misses.join('\n')); console.log(misses.length + ' missing'); process.exit(0); }
assert.deepEqual(misses, [], 'German left on the settings page (part 1):\n' + misses.join('\n'));
assert.deepEqual(Object.keys(PARTS).filter(part => !usedParts.has(part)), [], 'PARTS no file holds any more');
assert.deepEqual(Object.keys(NOT_SHOWN).filter(text => !usedNotShown.has(text)), [], 'NOT_SHOWN no file holds any more');

// --- Whole texts, word for word ----------------------------------------------------------------
const EXPECT = [
  ['TERRANISCHE SYSTEMKONFIGURATION', 'TERRAN SYSTEM CONFIGURATION'],
  ['In Vorbereitung', 'Coming later'],
  ['BILDUPLOAD FEHLGESCHLAGEN: file_too_large', 'IMAGE UPLOAD FAILED: file_too_large'],
  ['MIGRATION 017 FEHLT: KONTEXTFENSTER NICHT GESPEICHERT', 'MIGRATION 017 MISSING: CONTEXT WINDOW NOT SAVED'],
  ['Das Foto konnte nicht gespeichert werden. (file_too_large)', 'The photo could not be saved. (file_too_large)'],
  ['Websuche konnte nicht gespeichert werden. (unbekannt)', 'Web search could not be saved. (unknown)'],
  ['Websuche gespeichert.', 'Web search saved.'],
  ['Ganzkörper-Referenzfoto entfernt.', 'Full-body reference photo removed.'],
  ['Referenzfoto wird hochgeladen …', 'Uploading reference photo …'],
  // German numbers the English way.
  ['Core-Standard: 32.768 Tokens · geschätzt: ca. 18,5 GB Arbeitsspeicher', 'Core default: 32,768 tokens · estimate: about 18.5 GB memory'],
  [SLIDER, 'chosen: 32K · used for requests: 32,768 tokens · loaded by Ollama: not loaded at the moment · training window unknown · unsaved change'],
  ['Möglicherweise zu wenig RAM für diese Einstellung (verfügbar etwa 12,5 GB). Nichts wird gesperrt; im Zweifel ein kleineres Fenster wählen.',
    'Possibly too little RAM for this setting (about 12.5 GB available). Nothing is blocked; if in doubt, choose a smaller window.'],
  ['Bis zu 1.000 Nachrichten pro Tag', 'Up to 1,000 messages a day'],
  ['Mo., 07.12.2026: Woche: 12.400 Tokens', 'Mon, 07/12/2026: week: 12,400 tokens'],
  ['1,2 Mio.', '1.2 m'],
  ['So., 06.12.2026: 1 Nachrichten', 'Sun, 06/12/2026: 1 message'],
  ['Sa., 05.12.2026: bis hier: 1 Tokens', 'Sat, 05/12/2026: so far: 1 token'],
  ['1 Bilder · 1 Dateien', '1 image · 1 file'],
  ['44 Bilder · 9 Dateien', '44 images · 9 files'],
  // Plans.
  ['Alle Werkzeuge: Websuche, Recherche im Browser, Python und Bilderstellung', 'All tools: web search, research in the browser, Python and image creation'],
  ['Websuche und Bilderstellung', 'Web search and image creation'],
  ['Heute gesendet: 3 von 50 Nachrichten. Das Tageslimit zählt 24 Stunden ab der ersten Nachricht.',
    'Sent today: 3 of 50 messages. The daily limit counts 24 hours from the first message.'],
  ['Plus (angepasst)', 'Plus (adjusted)'],
  ['Auf diesem Server gerade für alle aus: Python.', 'Off for everyone on this server right now: Python.'],
  ['Auf diesem Server gerade für alle aus: Websuche, Bilderstellung.', 'Off for everyone on this server right now: web search and image creation.'],
  // Profile, memory, devices.
  ['@lena · Nutzer · dabei seit Dezember 2026', '@lena · User · member since December 2026'],
  ['PERSÖNLICH // REL.5 // 21.11.2026', 'PERSONAL // REL.5 // 21/11/2026'],
  ['AUS DEM ARCHIVIERTEN CHAT', 'FROM THE ARCHIVED CHAT'],
  ['ZULETZT AKTIV: 07.12.2026, 08:00:00 // LÄUFT AB: 06.01.2027, 08:00:00', 'LAST ACTIVE: 07/12/2026, 08:00:00 // EXPIRES: 06/01/2027, 08:00:00'],
  ['Unbekanntes Geraet / Firefox', 'Unknown device / Firefox'],
  ['TEST AN 1 GERÄT GESENDET', 'TEST SENT TO 1 DEVICE'],
  ['Verfügbare Aufwandsstufen für deinen Core. Denken aus im Chat hat immer Vorrang. Es werden keine unbekannten Stufen an Ollama gesendet.',
    'Available effort levels for your Core. Thinking off in the chat always comes first. No unknown levels are sent to Ollama.'],
  // The note on the interface language (0.8.88; 0.8.92 with Admin Core).
  ['Die Auswahl wirkt sofort und bleibt in diesem Browser gespeichert. Englisch gilt für alle Seiten der Oberfläche; Benachrichtigungen und E-Mails vom Server folgen. Maras Antwortsprache bleibt separat.',
    'The choice takes effect at once and is saved in this browser. English covers every page of the interface; notifications and emails from the server follow. Mara\'s answer language stays separate.'],
  ['Hauptsprache für die Antworten deiner CoreAI und das Vorlesen. Schreibst du in einer anderen Sprache, antwortet deine CoreAI in dieser. Die Sprache der Knöpfe und Menüs wählst du unter Allgemein.',
    'Main language for your CoreAI\'s answers and for reading aloud. If you write in another language, your CoreAI answers in that one. You choose the language of buttons and menus under General.']
];
for (const [source, shown] of EXPECT) assert.equal(en(source), shown, JSON.stringify(source));
// A figure on its own, in an element with data-ui-context="number" (the tools and insights of the profile overview).
assert.equal(ui.translate('4.321', 'en', 'number'), '4,321');
assert.equal(ui.translate('1.204×', 'en', 'number'), '1,204×');
assert.equal(ui.translate('4.321', 'en'), '4.321', 'a figure without that context stays as it is');
assert.equal(ui.translate('192.168.100.200', 'en'), '192.168.100.200', 'an address stays as it is');
assert.equal(ui.translate('4.321', 'de', 'number'), '4.321', 'German keeps its figures');
assert.ok(page.includes('<ul class="po-tools" id="poTools" data-ui-context="number">')
  && page.includes('<dl class="po-insights" id="poInsights" data-ui-context="number">'), 'the profile overview marks its figures');
assert.ok(page.includes('Die Sprache der Knöpfe und Menüs wählst du unter Allgemein.') && !page.includes('Knöpfe und Menüs bleiben vorerst deutsch.'),
  'the note says where the interface language is chosen');

// --- What people wrote stays as written --------------------------------------------------------
for (const [source, shown] of [
  ['Wissensquelle "Einstellungen für den Server" inklusive aller Chunks löschen?', 'Delete the knowledge source "Einstellungen für den Server" with all its chunks?'],
  ['E-Mails gehen an lena.müller@example.test.', 'Emails go to lena.müller@example.test.'],
  ['Benutzername gespeichert: @hell', 'Username saved: @hell'],
  ['Von Hell erstellt', 'Made by Hell'],
  ['Hell hat für dich noch keine Bilder oder Dateien erstellt.', 'Hell has not made any images or files for you yet.']
]) assert.equal(en(source), shown, 'kept as written: ' + source);
// The marks in the code: the engine leaves [data-no-translate] alone (js/coreui-ui-language.js).
const settings = read('js/settings.js');
assert.match(settings, /function asWritten\(node, written\) \{/);
for (const mark of [
  /var fact = asWritten\(document\.createElement\('p'\)\);/,                                   // a memory fact
  /var title = asWritten\(document\.createElement\('q'\)\);\s+title\.textContent = chat\.title \|\| 'Chat';/, // the chat a memory comes from
  /var title = asWritten\(document\.createElement\('strong'\), !!\(source\.title \|\| source\.original_name\)\);/, // a source title
  /asWritten\(knowledgeFileName, !!file\)/,                                                    // a chosen file name
  /asWritten\(assistantSummaryName\)/,                                                         // Mara's name
  /asWritten\(healthModel, !!data\.model\)/                                                    // the Core's name
]) assert.match(settings, mark, String(mark));
const account = read('js/coreui-account-settings.js');
assert.match(account, /written\(\$\('acctName'\), !!a\.display_name\)/, 'the name is kept as written');
assert.match(account, /written\(user, !!a\.username\)/, 'the username is kept as written');
const stats = read('js/coreui-profile-stats.js');
assert.match(stats, /if \(profile\.display_name\) head\.setAttribute\('data-no-translate', ''\);/, 'the name in the profile overview is kept as written');
assert.match(stats, /if \(item\.name\) fileName\.setAttribute\('data-no-translate', ''\);/, 'a file Mara made keeps its name');
for (const mark of ['<span id="acctEmail" data-no-translate>', '<div class="pz-summary-text" id="pzSummaryText" data-no-translate>',
  '<ul class="pz-summary" id="pzSummaryList" data-no-translate hidden>']) assert.ok(page.includes(mark), 'settings.html: ' + mark);
assert.match(read('js/coreui-ui-language.js'), /'\[data-no-translate\]'/, 'the engine skips what is marked as written');

// --- German stays German -----------------------------------------------------------------------
// A tool CoreAI does not know is no "undefined": the text stays as it is.
assert.equal(en('Auf diesem Server gerade für alle aus: Teleporter.'), 'Auf diesem Server gerade für alle aus: Teleporter.');
for (const source of ['In Vorbereitung', 'BILDUPLOAD FEHLGESCHLAGEN: file_too_large', SLIDER, 'Websuche gespeichert.', 'Hell', 'Mehr']) {
  assert.equal(ui.translate(source, 'de'), source);
}

console.log('CoreAI settings in English (part 1): ' + htmlChecked + ' page texts and ' + checked + ' German texts in ' + FILES.length + ' files, '
  + Object.keys(PARTS).length + ' built texts, ' + Object.keys(NOT_SHOWN).length + ' never shown, plan and server texts, '
  + 'German numbers the English way, what people wrote kept and German kept OK');
