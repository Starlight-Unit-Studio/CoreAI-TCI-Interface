'use strict';
// CoreAI 0.8.89: Settings in English, part 2, without a browser.
// The settings page from Sicherheit on (Sicherheit, Skills in the editor, Archivierte Chats, Datenkontrollen,
// Tastenkürzel, Stimme, Speicher, Pets, Nutzung, Browser-Anmeldungen and the herkunft check) and the
// scripts behind it. Every German text in that part of settings.html and in these scripts has an English
// text. A text the code builds from parts (a name, a number, a date, a code from the server) is listed in
// PARTS with examples of the whole text, which then have to translate with no German left. A German text
// the page never shows (a value that is compared) is listed in NOT_SHOWN with the reason; a word the same
// in English (Chat, Cloud, Audio) in SAME. Also checked: German figures and dates the English way, one
// call and one use, the chat draft for a new pet, what people wrote (a skill, a file, a chat title, a pet,
// a passkey, a website, a project, a person) marked as written in the code and left as it is, and German
// staying German. Part 1 (General to Notifications) is scripts/ui-language-settings-selftest.cjs; the
// page itself is checked in a browser by scripts/ui-language-settings2-ui-selftest.cjs.
//   node scripts/ui-language-settings2-selftest.cjs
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
const GERMAN = /[äöüÄÖÜß„]|\b(?:und|oder|der|die|das|den|dem|des|nicht|mit|für|ist|sind|ein|eine|einen|ich|wird|wurde|werden|noch|auch|bei|zu|vom|von|im|nach|kein|keine|Datei|Dateien|Bild|Fehler|gespeichert|gelöscht|entfernt|bereit|Einstellungen|Einstellung|Erinnerung|Erinnerungen|Gerät|Geräte|Konto|Profil|Speichern|Löschen|Entfernen|Ändern|Hinzufügen|Wissen|Quelle|Quellen|Kontextfenster|geschätzt|gewählt|Nachrichten|Tage|Woche|seit|heute|aktiv|neu|automatisch|FEHLT|FEHLGESCHLAGEN|GESPEICHERT|NICHT|ERREICHBAR|GELÖSCHT|WIDERRUFEN|GERÄT|GERÄTE|Mehr|Weniger|Keine|Gast|Nutzer|Inhaber|Begleitdatei|Begleitdateien|Kennung|Vorrang|Archiv|Speicher|Stimme|Begriff|Begriffen|Tasten|Uhr|Spalten|Anmeldung|Tresor|Verbunden|Gesperrt|Favorit|übrig|Fassung)\b/;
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
  // 0.8.89: days as a German short form after a figure ("7 T" on the usage page was missed without it).
  || /^\d+ T$/.test(text)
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

// --- The settings page from Sicherheit on ---------------------------------------------------------
const page = read('settings.html');
const bodyStart = page.indexOf('<body');
const body = page.slice(bodyStart);
const security = body.indexOf('<section class="cfg-view" id="view-sicherheit"');
const mainEnd = body.indexOf('</main>');
assert.ok(security > 0 && mainEnd > security, 'the page has the sections of part 2 after Benachrichtigungen');
// Scripts and styles are blanked, not cut, so a position still gives the right line.
const blank = text => text.replace(/[^\n]/g, ' ');
const part2 = body.slice(security, mainEnd).replace(/<script[\s\S]*?<\/script>/g, blank).replace(/<style[\s\S]*?<\/style>/g, blank);
const html = new Map();
const addHtml = (raw, index) => {
  const text = raw.replace(/&gt;/g, '>').replace(/&lt;/g, '<').replace(/&amp;/g, '&').replace(/&nbsp;/g, ' ').replace(/\s+/g, ' ').trim();
  // A text needs two letters in a row, or has to be a German short form ("7 T").
  if (!text || (!/[A-Za-zÄÖÜäöüß]{2}/.test(text) && !german(text)) || html.has(text)) return;
  html.set(text, 'settings.html:' + page.slice(0, bodyStart + security + index).split('\n').length);
};
for (const m of part2.matchAll(/\b(?:placeholder|title|aria-label|alt)="([^"]+)"/g)) addHtml(m[1], m.index);
for (const m of part2.matchAll(/>([^<>]+)</g)) addHtml(m[1], m.index);
// Names, brands, signs and words that read the same in English.
const SAME_HTML = new Set(['Chat', 'Chats', 'Cloud', 'Core', 'Name', 'Pets', 'Plugins', 'Eve', 'openpets.sh', 'NAME (OPTIONAL)',
  // A place name as an example of a term the voice input should know.
  'Bergisch Gladbach']);
const usedSameHtml = new Set();
let htmlChecked = 0;
for (const [text, where] of html) {
  htmlChecked++;
  if (SAME_HTML.has(text)) {
    usedSameHtml.add(text);
    assert.equal(en(text), text, where + ': the same in English: ' + text);
    continue;
  }
  english(text, where);
}
assert.deepEqual([...SAME_HTML].filter(text => !usedSameHtml.has(text)), [], 'SAME_HTML the page no longer holds');

// --- The scripts ---------------------------------------------------------------------------------
// The draft of "Pet mit Mara erstellen", as js/coreui-pets-settings.js builds it.
const PET_DRAFT = 'Hilf mir, ein eigenes Pet für CoreAI zu entwerfen. '
  + 'Ein Pet kann ein transparenter Streifen mit quadratischen Frames oder ein OpenPet v1/v2 Atlas mit 9 oder 11 Zustandszeilen sein. '
  + 'Ein OpenPet-Atlas hat 8 Spalten mit je 192 × 208 Pixeln. Mein Pet soll so aussehen: ';
// The line of a saved browser sign-in (js/coreui-browser-logins.js), dates as dateText writes them.
const LOGIN_META = 'Gespeichert: 3. Dezember 2026 · Zuletzt genutzt: 7. Dezember 2026 · Gültig bis: 3. Januar 2027 · Mit github.com, gitlab.com';
const ARCHIVE_ALL = '3 Chats werden archiviert. Du findest sie unter Archivierte Chats und kannst sie dort wiederherstellen. Gesperrte Chats bleiben, wo sie sind.';
const ARCHIVE_ONE = '1 Chat wird archiviert. Du findest ihn unter Archivierte Chats und kannst ihn dort wiederherstellen.';
const DELETE_ALL = '15 Chats (davon 12 im Archiv) werden mit allen Nachrichten und hochgeladenen Dateien endgültig gelöscht. '
  + 'Das lässt sich nicht rückgängig machen. Gesperrte Chats bleiben erhalten.';
const DELETE_ONE = '1 Chat wird mit allen Nachrichten und hochgeladenen Dateien endgültig gelöscht. Das lässt sich nicht rückgängig machen.';
const DELETED = ['14 Chats gelöscht. 1 Chat, in dem ich noch arbeite, bleibt.',
  '13 Chats gelöscht. 2 Chats, in denen ich noch arbeite, bleiben. 1 Chat ließ sich nicht löschen.',
  'Es wurde kein Chat gelöscht. 3 Chats ließen sich nicht löschen.'];
const IMPORTED = ['„Wochenbericht“ ist importiert.', '„Wochenbericht“ ist als Revision 4 übernommen.',
  '„Wochenbericht“ ist importiert. Nicht übernommen: ../x.md (außerhalb des Skill-Ordners), notes.txt (außerhalb der vier Ordner). Übergangen: .DS_Store, __MACOSX/a.',
  '„Wochenbericht“ ist als Revision 4 übernommen. Übergangen: .DS_Store.'];
const STORE_DELETE = ['„rechnung-2026.pdf“ (1,2 MB) wird endgültig gelöscht.',
  '„rechnung-2026.pdf“ (1,2 MB) wird endgültig gelöscht. Im Chat „Steuern 2026“ bleibt ein Hinweis, dass die Datei gelöscht wurde.',
  '„rechnung-2026.pdf“ (1,2 MB) wird endgültig gelöscht. Im Chat „Steuern 2026“ ist die Datei danach nicht mehr zu sehen.',
  '„foto.png“ (845 KB) wird endgültig gelöscht. Im Chat „Urlaub“ ist das Bild danach nicht mehr zu sehen.'];
// A date range of the usage page (rangeLabel); the source writes it with an en dash.
const RANGES = ['3.\u20139. Dez. 2026', '28. Nov. \u2013 4. Dez. 2026', '28. Dez. 2026 \u2013 3. Jan. 2027', '1.\u20137. Feb. 2026',
  '1.\u20137. März 2026', '1.\u20137. Apr. 2026', '1.\u20137. Mai 2026', '1.\u20137. Juni 2026', '1.\u20137. Juli 2026', '1.\u20137. Aug. 2026',
  '1.\u20137. Sept. 2026', '1.\u20137. Okt. 2026', '1.\u20137. Nov. 2026', 'Letzte 7 Tage · 28. Juni \u2013 4. Juli 2026'];
// A fragment → examples of the whole text it is part of, or the fragment whose examples hold it.
const PARTS = {
  // js/coreui-archived-chats.js
  '“ ist wieder in deiner Chatliste.': ['„Projekt Alpha“ ist wieder in deiner Chatliste.'],
  '“ wird mit allen Nachrichten und hochgeladenen Dateien endgültig gelöscht. Das lässt sich nicht rückgängig machen.': [
    '„Projekt Alpha“ wird mit allen Nachrichten und hochgeladenen Dateien endgültig gelöscht. Das lässt sich nicht rückgängig machen.'],
  '“ wurde gelöscht.': ['„Projekt Alpha“ wurde gelöscht.', '„Pixel“ wurde gelöscht.'],
  // js/coreui-browser-logins.js
  'Gültig bis:': [LOGIN_META, 'Gültig bis: 3. Januar 2027'],
  'Mit': [LOGIN_META, 'Mit github.com, gitlab.com'],
  'Mara nutzt jetzt dieses Konto auf': ['Mara nutzt jetzt dieses Konto auf github.com.'],
  'Die Anmeldung bei': ['Die Anmeldung bei github.com ist widerrufen.'],
  'ist widerrufen.': 'Die Anmeldung bei',
  'Verbunden. Prüfung:': ['Verbunden. Prüfung: Verbunden', 'Verbunden. Prüfung: Gesperrt: entsperre den Tresor',
    'Verbunden. Prüfung: Abgemeldet', 'Verbunden. Prüfung: Nicht erreichbar'],
  // js/coreui-data-controls.js
  'gesperrte Chats bleiben unberührt.': ['15 Chats samt Nachrichten und Dateien. 2 gesperrte Chats bleiben unberührt.',
    '1 Chat samt Nachrichten und Dateien. Ein gesperrter Chat bleibt unberührt.'],
  'samt Nachrichten und Dateien.': 'gesperrte Chats bleiben unberührt.',
  'im Archiv.': ['12 Chats im Archiv.', '1 Chat im Archiv.'],
  'sind aktiv. Du kannst sie im Archiv wiederherstellen.': ['4 Chats sind aktiv. Du kannst sie im Archiv wiederherstellen.'],
  'archiviert. Du findest': [ARCHIVE_ALL, ARCHIVE_ONE],
  'unter Archivierte Chats und kannst': 'archiviert. Du findest',
  'Gesperrte Chats bleiben, wo sie sind.': 'archiviert. Du findest',
  'sie': 'archiviert. Du findest',
  'wird': [ARCHIVE_ONE, DELETE_ONE],
  'werden': [ARCHIVE_ALL, DELETE_ALL],
  'im Archiv)': [DELETE_ALL],
  'mit allen Nachrichten und hochgeladenen Dateien endgültig gelöscht. Das lässt sich nicht rückgängig machen.': [DELETE_ALL, DELETE_ONE],
  ', in dem ich noch arbeite, bleibt.': DELETED,
  ', in denen ich noch arbeite, bleiben.': DELETED,
  'ließ': DELETED,
  'ließen': DELETED,
  'sich nicht löschen.': DELETED,
  // js/coreui-keyboard-settings.js (an action's label comes from js/coreui-shortcuts.js)
  'Tasten für „': ['Tasten für „Neuer Chat“: Strg+Shift+O. Zum Ändern auswählen.'],
  '. Zum Ändern auswählen.': 'Tasten für „',
  '“ ist': ['„Neuer Chat“ ist an.', '„Neuer Chat“ ist aus.', '„Wochenbericht“ ist importiert.',
    '„rechnung-2026.pdf“ (1,2 MB) wird endgültig gelöscht. Im Chat „Steuern 2026“ ist die Datei danach nicht mehr zu sehen.'],
  '“ hat jetzt kein Tastenkürzel.': ['„Neuer Chat“ hat jetzt kein Tastenkürzel.', '„Neuer Chat“: Strg+Shift+O.'],
  // js/coreui-pets-settings.js
  '“ entfernen': ['System-Pet „Pixel“ entfernen'],
  '“ löschen': ['Pet „Pixel“ löschen'],
  'begleitet dich jetzt im Chat.': ['Pixel begleitet dich jetzt im Chat.'],
  'Hilf mir, ein eigenes Pet für CoreAI zu entwerfen.': [PET_DRAFT],
  'Ein Pet kann ein transparenter Streifen mit quadratischen Frames oder ein OpenPet v1/v2 Atlas mit 9 oder 11 Zustandszeilen sein.': [PET_DRAFT],
  'Ein OpenPet-Atlas hat 8 Spalten mit je 192 × 208 Pixeln. Mein Pet soll so aussehen:': [PET_DRAFT],
  'Zustandszeilen': ['OpenPet v2: 8 Spalten, 11 Zustandszeilen', 'OpenPet v1: 8 Spalten, 9 Zustandszeilen'],
  'Bilder mit je': ['6 Bilder mit je 64 Pixeln'],
  'Pixeln': 'Bilder mit je',
  '“ ist hochgeladen. Wähle es aus, damit es dich im Chat begleitet.': ['„Pixel“ ist hochgeladen. Wähle es aus, damit es dich im Chat begleitet.'],
  '“ wird aus der öffentlichen Standardauswahl entfernt. Die Lizenzdaten werden nicht mehr angezeigt.': [
    '„Pixel“ wird aus der öffentlichen Standardauswahl entfernt. Die Lizenzdaten werden nicht mehr angezeigt.'],
  '“ wird mit seinem Sprite-Sheet gelöscht.': ['„Pixel“ wird mit seinem Sprite-Sheet gelöscht.',
    '„Pixel“ wird mit seinem Sprite-Sheet gelöscht. Danach begleitet dich wieder Mara.'],
  'Danach begleitet dich wieder Mara.': '“ wird mit seinem Sprite-Sheet gelöscht.',
  // js/coreui-security-settings.js (and the hours of js/coreui-usage-settings.js)
  'Uhr': ['Hinzugefügt: 3. Dezember 2026 · Zuletzt benutzt: 7. Dezember 2026, 09:15 Uhr', '14 Uhr', 'Heute, 14\u201315 Uhr'],
  'Hinzugefügt:': ['Hinzugefügt: 3. Dezember 2026', 'Hinzugefügt: 3. Dezember 2026 · Zuletzt benutzt: 7. Dezember 2026, 09:15 Uhr'],
  'Erhalte 6-stellige Bestätigungscodes per E-Mail': ['Erhalte 6-stellige Bestätigungscodes per E-Mail an l***@example.test.',
    'Erhalte 6-stellige Bestätigungscodes per E-Mail.'],
  'von 10 übrig': ['7 von 10 übrig'],
  'Du hast': ['Du hast 2 Passkeys. Du kannst die erweiterte Kontosicherheit jetzt aktivieren.',
    'Du hast 1 Passkey. Du kannst die erweiterte Kontosicherheit jetzt aktivieren.'],
  'Wir haben einen Code an': ['Wir haben einen Code an l***@example.test geschickt. Er gilt 10 Minuten.',
    'Wir haben einen Code an deine E-Mail-Adresse geschickt. Er gilt 10 Minuten.'],
  'deine E-Mail-Adresse': 'Wir haben einen Code an',
  '“ kann danach nicht mehr zur Anmeldung genutzt werden.': ['„Laptop“ kann danach nicht mehr zur Anmeldung genutzt werden.'],
  // js/coreui-skills-settings.js
  'Das hat nicht geklappt (': ['Das hat nicht geklappt (skill_storage_failed).', 'Das hat nicht geklappt (unbekannter Fehler).',
    'Das hat nicht geklappt (skill_storage_failed). (references/plan.md)', 'Die Datei ist größer als 8.000 Bytes. (references/plan.md)'],
  'unbekannter Fehler': 'Das hat nicht geklappt (',
  'nur Projekt „': ['nur Projekt „Projekt Alpha“'],
  'Nur Projekt „': ['Nur Projekt „Projekt Alpha“'],
  'bearbeiten': ['Wochenbericht bearbeiten', 'templates/bericht.md bearbeiten'],
  'Referenzen': ['3 Referenzen'],
  'Und': ['Und 12 weitere. Suche nach einem Begriff, um sie zu finden.'],
  'weitere. Suche nach einem Begriff, um sie zu finden.': 'Und',
  'Dein eigener Skill „': ['Dein eigener Skill „Wochenbericht“ mit derselben Kennung geht vor.'],
  '“ mit derselben Kennung geht vor.': 'Dein eigener Skill „',
  'Der gemeinsame Skill „': ['Der gemeinsame Skill „Wochenbericht“ von Inhaber mit derselben Kennung geht vor.',
    'Der gemeinsame Skill „Wochenbericht“ von Lena mit derselben Kennung geht vor.'],
  'mit derselben Kennung geht vor.': 'Der gemeinsame Skill „',
  '“ ist für dich ausgeschaltet.': ['„Wochenbericht“ ist für dich ausgeschaltet.'],
  '“ wieder.': ['Mara nutzt „Wochenbericht“ wieder.'],
  'Bytes': ['1.234 Bytes', '845 Bytes'],
  'Geändert:': ['Geändert: Name, Beschreibung, Anleitung', 'Geändert: Vorrang, Gilt für, Aktiv, Geteilt', 'Geändert: Kennung, Auslöser, Voraussetzungen'],
  'Verlauf von „': ['Verlauf von „Wochenbericht“'],
  'Jede Änderung ist eine feste Revision. Wiederherstellen legt eine neue Revision obendrauf,': [
    'Jede Änderung ist eine feste Revision. Wiederherstellen legt eine neue Revision obendrauf, nichts geht verloren. Es bleiben die letzten 20.'],
  'nichts geht verloren. Es bleiben die letzten': 'Jede Änderung ist eine feste Revision. Wiederherstellen legt eine neue Revision obendrauf,',
  'wiederherstellen? Sie kommt als neue Revision obendrauf; alle anderen bleiben.': [
    'Revision 3 wiederherstellen? Sie kommt als neue Revision obendrauf; alle anderen bleiben.'],
  'ist wiederhergestellt, jetzt Revision': ['Revision 1 ist wiederhergestellt, jetzt Revision 4.'],
  'deine Fassung im Editor': ['Revision 2 → deine Fassung im Editor'],
  'Jemand hat diesen Skill inzwischen geändert (jetzt Revision': [
    'Jemand hat diesen Skill inzwischen geändert (jetzt Revision 5). Deine Änderungen stehen noch im Editor.',
    'Jemand hat diesen Skill inzwischen geändert (jetzt Revision 5). Deine Datei steht noch im Formular; speicherst du sie noch einmal, kommt sie auf die neue Revision.'],
  '). Deine Änderungen stehen noch im Editor.': 'Jemand hat diesen Skill inzwischen geändert (jetzt Revision',
  '). Deine Datei steht noch im Formular;': 'Jemand hat diesen Skill inzwischen geändert (jetzt Revision',
  'speicherst du sie noch einmal, kommt sie auf die neue Revision.': 'Jemand hat diesen Skill inzwischen geändert (jetzt Revision',
  '“ wird geprüft …': ['„wochenbericht.zip“ wird geprüft …'],
  'als Revision': IMPORTED,
  'übernommen.': IMPORTED,
  'Nicht übernommen:': IMPORTED,
  'Übergangen:': IMPORTED,
  'Den Skill „': ['Den Skill „Wochenbericht“ (wochenbericht) hast du schon. Wie soll „wochenbericht.zip“ übernommen werden?'],
  ') hast du schon. Wie soll „': 'Den Skill „',
  '“ übernommen werden?': 'Den Skill „',
  'Passen mehr Skills, als ins Kontextfenster passen, kommen die mit hohem Vorrang zuerst.': [
    'Passen mehr Skills, als ins Kontextfenster passen, kommen die mit hohem Vorrang zuerst. Haben zwei gemeinsame Skills dieselbe Kennung, gilt der mit höherem Vorrang.'],
  'Haben zwei gemeinsame Skills dieselbe Kennung, gilt der mit höherem Vorrang.': 'Passen mehr Skills, als ins Kontextfenster passen, kommen die mit hohem Vorrang zuerst.',
  'von 4.000 Bytes': ['1.234 von 4.000 Bytes', '4.312 von 4.000 Bytes'],
  'Die Anleitung nennt Dateien, die fehlen:': ['Die Anleitung nennt Dateien, die fehlen: templates/bericht.md, references/plan.md. Lege sie unten an oder ändere die Anleitung.'],
  '. Lege sie unten an oder ändere die Anleitung.': 'Die Anleitung nennt Dateien, die fehlen:',
  '“ mit allen Begleitdateien löschen? Mara kann ihn danach nicht mehr laden.': ['„Wochenbericht“ mit allen Begleitdateien löschen? Mara kann ihn danach nicht mehr laden.'],
  'Mara lädt eine Datei mit [SKILL:': [
    'Mara lädt eine Datei mit [SKILL: wochenbericht/ordner/name]. Referenzen liest sie, Vorlagen füllt sie aus, Daten nutzt sie. Ein Skript bekommt sie nur als Text: Es läuft nie von selbst.'],
  '/ordner/name]. Referenzen liest sie, Vorlagen füllt sie aus,': 'Mara lädt eine Datei mit [SKILL:',
  'Daten nutzt sie. Ein Skript bekommt sie nur als Text: Es läuft nie von selbst.': 'Mara lädt eine Datei mit [SKILL:',
  'löschen?': ['templates/bericht.md löschen?'],
  // js/coreui-storage-settings.js
  'Auf dem Server sind noch': ['Für dein Konto gibt es keine Speichergrenze. Auf dem Server sind noch 18,5 GB frei.'],
  'Nichts gefunden für „': ['Nichts gefunden für „rechnung“.'],
  'wird am': ['wird am 08.01.2027 gelöscht'],
  'Aktionen für': ['Aktionen für rechnung-2026.pdf'],
  '“ ist jetzt ein Favorit.': ['„rechnung-2026.pdf“ ist jetzt ein Favorit.'],
  '“ ist kein Favorit mehr.': ['„rechnung-2026.pdf“ ist kein Favorit mehr.'],
  ') wird endgültig gelöscht.': STORE_DELETE,
  'Im Chat „': STORE_DELETE,
  '“ bleibt ein Hinweis, dass die Datei gelöscht wurde.': STORE_DELETE,
  'danach nicht mehr zu sehen.': STORE_DELETE,
  'das Bild': STORE_DELETE,
  'die Datei': STORE_DELETE,
  'Dein Speicher ist voll': ['Dein Speicher ist voll (4,8 GB von 5 GB).', '„foto.png“: Dein Speicher ist voll (4,8 GB von 5 GB).'],
  'Zu groß (höchstens': ['„foto.png“: Zu groß (höchstens 50 MB).'],
  'Lade': ['Lade 2 von 5 hoch …'],
  // js/coreui-usage-settings.js
  'Jan.': RANGES, 'Feb.': RANGES, 'März': RANGES, 'Apr.': RANGES, 'Juni': RANGES, 'Juli': RANGES, 'Aug.': RANGES, 'Sept.': RANGES, 'Nov.': RANGES,
  'Bis zum Zurücksetzen:': ['Bis zum Zurücksetzen: 3 Std., 20 Min.', 'Bis zum Zurücksetzen: 45 Min.', 'Bis zum Zurücksetzen: gleich'],
  'Min.': 'Bis zum Zurücksetzen:',
  // The figures on the axis of a chart.
  'Mio.': ['1,2 Mio.', '3 Mio.'],
  'Tsd.': ['12 Tsd.', '450 Tsd.'],
  'Nachricht': ['1 Nachricht', '12 Nachrichten', '1 Nachricht von 50 verwendet.', '18 Nachrichten von 1.000 verwendet.'],
  'übrig': ['62,5 % übrig', '100 % übrig'],
  'Auf diesem Server aus:': ['Auf diesem Server aus: Websuche, Python', 'Auf diesem Server aus: Bilderstellung'],
  'Gezählt seit': ['So viele Tokens haben deine Cores gelesen und geschrieben. Gezählt seit 3. Dez. 2026.'],
  'Aufrufe': ['1.204 Aufrufe', '1 Aufrufe'],
  'Verwendungen': ['12 Verwendungen', '1 Verwendungen'],
  'Am häufigsten:': ['Am häufigsten: Wochenbericht (4), Protokoll (2)'],
  // js/coreui-voice-settings.js
  'gespeichert.': ['Stimme gespeichert.', 'Sprache gespeichert.', 'Diktierfunktion gespeichert.'],
  'Stimme wählen:': ['Stimme wählen: Anna', 'Stimme wählen: Deutsch Anna, Englisch Emma'],
  'ließ sich nicht speichern': ['Stimme ließ sich nicht speichern', 'Stimme ließ sich nicht speichern (HTTP_500)', 'Sprache ließ sich nicht speichern',
    'Diktierfunktion ließ sich nicht speichern'],
  'löschen': ['Stimmsequenz vom 07.12.2026, 09:15 löschen', 'Diktat vom 07.12.2026, 09:15 löschen'],
  // js/coreui-voice-terms.js
  'Begriff': ['1 von 40 Begriff'],
  'Begriffen': ['2 von 40 Begriffen', '0 von 40 Begriffen']
};
// German texts the page never shows, with the reason.
const NOT_SHOWN = {
  'du': 'js/coreui-skills-settings.js: a word of api/skill_revisions_store.php compared in ROLES; it is shown only after "von " (checked below)',
  'ein gelöschtes Konto': 'js/coreui-skills-settings.js: compared in ROLES like "du"; shown only after "von " (checked below)',
  'Backspace': 'js/coreui-keyboard-settings.js: a key name compared with event.key',
  'Delete': 'js/coreui-keyboard-settings.js: a key name compared with event.key'
};
// Words that are the same in English.
const SAME = new Set(['Chat', 'Chats', 'Cloud', 'Mara', 'Name', 'NAME', 'Normal', 'Admin', 'Skills', 'Uploads', 'Audio', 'Video',
  // "Revision 3" in the list of revisions and in the editor reads the same; the texts around it are checked in PARTS and below.
  'Revision',
  // The label of a day row on the usage page; a count with it ("12.400 Tokens") is checked below.
  'Tokens']);
const FILES = ['js/coreui-security-settings.js', 'js/coreui-skills-settings.js', 'js/coreui-archived-chats.js', 'js/coreui-data-controls.js',
  'js/coreui-keyboard-settings.js', 'js/coreui-voice-settings.js', 'js/coreui-voice-terms.js', 'js/coreui-storage-settings.js',
  'js/coreui-pets-settings.js', 'js/coreui-usage-settings.js', 'js/coreui-browser-logins.js', 'js/coreui-origin-check.js', 'js/coreui-qr.js'];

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
      assert.equal(en(text), text, where + ': the same in English: ' + text);
      continue;
    }
    if (own(NOT_SHOWN, text)) { usedNotShown.add(text); continue; }
    if (own(PARTS, text)) {
      usedParts.add(text);
      const examples = examplesOf(text);
      assert.ok(Array.isArray(examples) && examples.length, where + ': examples for ' + JSON.stringify(text));
      const core = text.replace(/^[.,·)]\s*/, '').replace(/\s*[(„"@]$/, '').replace(/^[“"]\s*/, '').replace(/:$/, '').trim();
      assert.ok(examples.some(example => example.includes(core)), where + ': no example holds ' + JSON.stringify(text));
      for (const example of examples) english(example, where + ' (built)');
      continue;
    }
    english(text, where);
  }
}

// --- What the server writes into the page --------------------------------------------------------
// The tools a skill needs (api/skill_packages_store.php): a box each in the editor, and "braucht …" in the lists.
const tools = [...read('api/skill_packages_store.php').match(/const COREUI_SKILLPKG_TOOLS = \[([\s\S]*?)\];/)[1].matchAll(/=> '([^']+)'/g)].map(m => m[1]);
assert.ok(tools.length >= 6, 'the tool names of a skill are found');
for (const tool of tools) {
  if (tool === 'Python') { assert.equal(en(tool), tool); continue; }
  english(tool, 'api/skill_packages_store.php (tool)');
}
english('braucht ' + tools.join(', '), 'api/skill_packages_store.php (tools a skill needs)');
assert.equal(en('braucht Teleporter'), 'braucht Teleporter', 'a tool CoreAI does not know is no "undefined"');
// The revisions (api/skill_revisions_store.php, api/skill_packages_store.php).
const revisions = read('api/skill_revisions_store.php');
const kinds = [...revisions.match(/const COREUI_SKILLREV_KINDS = \[([\s\S]*?)\];/)[1].matchAll(/=> '([^']+)'/g)].map(m => m[1]);
assert.deepEqual(kinds, ['Angelegt', 'Gespeichert', 'Begleitdatei', 'Wiederhergestellt', 'Importiert']);
for (const kind of kinds) english(kind, 'api/skill_revisions_store.php (kind)');
for (const note of ['Stand vor den Revisionen', 'Wiederhergestellt aus Revision 3', 'Importiert aus wochenbericht.zip',
  'templates/bericht.md umbenannt in templates/woche.md', 'templates/bericht.md gelöscht']) english(note, 'the note of a revision');
assert.match(revisions, /if \(\$userId === null\) return 'ein gelöschtes Konto';\s+if \(\(int\)\$userId === \$viewer\) return 'du';/);
assert.match(read('api/skill_packages_store.php'), /return \$level === 0 \? 'Inhaber' : 'Admin';/);

if (process.env.LIST) { console.log(misses.join('\n')); console.log(misses.length + ' missing'); process.exit(0); }
assert.deepEqual(misses, [], 'German left on the settings page (part 2):\n' + misses.join('\n'));
assert.deepEqual(Object.keys(PARTS).filter(part => !usedParts.has(part)), [], 'PARTS no file holds any more');
assert.deepEqual(Object.keys(NOT_SHOWN).filter(text => !usedNotShown.has(text)), [], 'NOT_SHOWN no file holds any more');

// --- Whole texts, word for word ----------------------------------------------------------------
const EXPECT = [
  // Skills.
  ['Revision 3 · Gespeichert · aktuell', 'Revision 3 · Saved · current'],
  ['Revision 2 · Wiederhergestellt aus Revision 1', 'Revision 2 · Restored from revision 1'],
  ['Revision 2 → Revision 3', 'Revision 2 → Revision 3'],
  ['von du', 'by you'],
  ['von ein gelöschtes Konto', 'by a deleted account'],
  ['von Inhaber', 'by the owner'],
  ['gemeinsamer Skill von Admin', 'shared skill by an admin'],
  ['Der gemeinsame Skill „Wochenbericht“ von Admin mit derselben Kennung geht vor.', 'The shared skill “Wochenbericht” by an admin with the same identifier comes first.'],
  ['braucht Websuche, Browser-Recherche, Python', 'needs web search, browser research, Python'],
  ['Geändert: Name, Beschreibung, Anleitung', 'Changed: Name, Description, Instructions'],
  ['Dateien: 1 neu, 2 geändert, 1 entfernt', 'Files: 1 new, 2 changed, 1 removed'],
  ['„Wochenbericht“ ist importiert. Nicht übernommen: ../x.md (außerhalb des Skill-Ordners), notes.txt (außerhalb der vier Ordner). Übergangen: .DS_Store, __MACOSX/a.',
    '“Wochenbericht” is imported. Not imported: ../x.md (outside the skill folder), notes.txt (outside the four folders). Skipped: .DS_Store, __MACOSX/a.'],
  ['Das hat nicht geklappt (skill_storage_failed). (references/plan.md)', 'That did not work (skill_storage_failed). (references/plan.md)'],
  ['1.234 von 4.000 Bytes', '1,234 of 4,000 bytes'],
  ['(keine)', '(none)'],
  ['VON', 'FROM'],
  // Data controls, archive, keyboard.
  ['1 Chat ist aktiv. Du kannst ihn im Archiv wiederherstellen.', '1 chat is active. You can restore it from the archive.'],
  ['4 Chats sind aktiv. Du kannst sie im Archiv wiederherstellen.', '4 chats are active. You can restore them from the archive.'],
  [ARCHIVE_ONE, '1 chat will be archived. You find it under Archived chats and can restore it there.'],
  ['13 Chats gelöscht. 2 Chats, in denen ich noch arbeite, bleiben. 1 Chat ließ sich nicht löschen.',
    '13 chats deleted. 2 chats I am still working in stay. 1 chat could not be deleted.'],
  ['Tasten für „Neuer Chat“: Strg+Shift+O. Zum Ändern auswählen.', 'Keys for “New chat”: Ctrl+Shift+O. Select to change.'],
  ['„Projekt Alpha“ ist wieder in deiner Chatliste.', '“Projekt Alpha” is back in your chat list.'],
  // Storage, usage: German figures and dates the English way.
  ['Für dein Konto gibt es keine Speichergrenze. Auf dem Server sind noch 18,5 GB frei.',
    'There is no storage limit for your account. There are still 18.5 GB free on the server.'],
  ['„foto.png“ (845 KB) wird endgültig gelöscht. Im Chat „Urlaub“ ist das Bild danach nicht mehr zu sehen.',
    '“foto.png” (845 KB) will be deleted for good. The image will no longer show in the chat “Urlaub”.'],
  ['Lade 2 von 5 hoch …', 'Uploading 2 of 5 …'],
  ['3.\u20139. Dez. 2026', '3-9 Dec 2026'],
  ['28. Dez. 2026 \u2013 3. Jan. 2027', '28 Dec 2026 - 3 Jan 2027'],
  ['Letzte 7 Tage · 28. Juni \u2013 4. Juli 2026', 'Previous 7 days · 28 June - 4 July 2026'],
  ['Bis zum Zurücksetzen: 3 Std., 20 Min.', 'Until reset: 3 h 20 min'],
  ['62,5 % übrig', '62.5 % left'],
  ['18 Nachrichten von 1.000 verwendet.', '18 messages of 1,000 used.'],
  ['Heute, 14\u201315 Uhr', 'Today, 14:00-15:00'],
  ['1.204 Aufrufe', '1,204 calls'],
  ['1 Aufrufe', '1 call'],
  ['1 Verwendungen', '1 use'],
  ['1 Tokens', '1 token'],
  ['12.400 Tokens', '12,400 tokens'],
  ['Heute · 12.400 Tokens', 'Today · 12,400 tokens'],
  ['Tokenverlauf 3.\u20139. Dez. 2026: 12.400 Tokens', 'Token history 3-9 Dec 2026: 12,400 tokens'],
  ['12 Tsd.', '12k'],
  ['1,2 Mio.', '1.2 m'],
  ['So viele Tokens haben deine Cores gelesen und geschrieben. Gezählt seit 3. Dez. 2026.',
    'This is how many tokens your Cores have read and written. Counted since 3 Dec 2026.'],
  // Security, browser sign-ins, voice, pets.
  ['Hinzugefügt: 3. Dezember 2026 · Zuletzt benutzt: 7. Dezember 2026, 09:15 Uhr', 'Added: 3 December 2026 · Last used: 7 December 2026, 09:15'],
  ['7 von 10 übrig', '7 of 10 left'],
  [LOGIN_META, 'Saved: 3 December 2026 · Last used: 7 December 2026 · Valid until: 3 January 2027 · With github.com, gitlab.com'],
  ['Verbunden. Prüfung: Gesperrt: entsperre den Tresor', 'Connected. Check: Locked: unlock the vault'],
  ['2 von 40 Begriffen', '2 of 40 terms'],
  ['Stimmsequenz vom 07.12.2026, 09:15 löschen', 'Delete voice sequence from 07/12/2026, 09:15'],
  ['6 Bilder mit je 64 Pixeln', '6 frames of 64 pixels each'],
  [PET_DRAFT, 'Help me design my own pet for CoreAI. A pet can be a transparent strip of square frames or an OpenPet v1/v2 atlas with 9 or 11 '
    + 'state rows. An OpenPet atlas has 8 columns of 192 × 208 pixels each. My pet should look like this: ']
];
for (const [source, shown] of EXPECT) assert.equal(en(source), shown, JSON.stringify(source));
// The figures of the usage page stand in an element with data-ui-context="number".
assert.equal(ui.translate('12.400', 'en', 'number'), '12,400');
assert.ok(page.includes('<section class="cfg-view" id="view-nutzung" role="tabpanel" aria-labelledby="tab-nutzung" tabindex="-1" data-ui-context="number" hidden>'),
  'the usage page marks its figures');

// --- What people wrote stays as written --------------------------------------------------------
for (const [source, shown] of [
  ['„Neuer Chat“ wurde gelöscht.', '“Neuer Chat” was deleted.'],
  ['Mara nutzt „Einstellungen prüfen“ wieder.', 'Mara uses “Einstellungen prüfen” again.'],
  ['Der gemeinsame Skill „Bericht“ von Jörg Müller mit derselben Kennung geht vor.', 'The shared skill “Bericht” by Jörg Müller with the same identifier comes first.'],
  ['Nichts gefunden für „Rechnung März“.', 'Nothing found for “Rechnung März”.'],
  ['Mara nutzt jetzt dieses Konto auf bürgeramt.example.', 'Mara now uses this account on bürgeramt.example.'],
  ['Am häufigsten: Wochenbericht (4), Protokoll (2)', 'Most often: Wochenbericht (4), Protokoll (2)'],
  ['Wochenbericht bearbeiten', 'Edit Wochenbericht']
]) assert.equal(en(source), shown, 'kept as written: ' + source);
// The marks in the code: the engine leaves [data-no-translate] alone (js/coreui-ui-language.js).
const skills = read('js/coreui-skills-settings.js');
assert.match(skills, /function written\(text, tag, cls\) \{\s+var node = el\(tag \|\| 'span', cls \|\| '', text\);\s+node\.setAttribute\('data-no-translate', ''\);/);
assert.match(skills, /var ROLES = \['Inhaber', 'Admin', 'du', 'ein gelöschtes Konto'\];/);
assert.match(skills, /if \(ROLES\.indexOf\(who\) >= 0\) \{ node\.textContent = prefix \+ who; return node; \}\s+node\.appendChild\(document\.createTextNode\(prefix\)\);\s+node\.appendChild\(written\(who\)\);/);
for (const mark of [
  /var title = written\(sk\.title, 'strong'\);/,                                          // an own skill
  /var meta = \[written\(sk\.slug\),/,                                                     // its identifier
  /copy\.appendChild\(written\(b\.title, 'strong'\)\);/,                                   // a built-in skill
  /copy\.appendChild\(written\(b\.description, 'small', 'sk-desc'\)\);/,
  /by\('von ', sk\.owner\)/,                                                               // who shared a skill
  /joined\(el\('small'\), \[by\('von ', r\.by\), when\(r\.created_at\)\]\)/,              // who made a revision
  /var box = subPage\(written\(sk\.title\), function \(\) \{ renderEdit\(\); \}, 'Verlauf von „' \+ sk\.title \+ '“'\);/,
  /heading\.appendChild\(sk\.id \? written\(sk\.title\) : document\.createTextNode\('Neuer Skill'\)\);/,
  /copy\.appendChild\(written\(f\.path, 'strong'\)\);/                                     // a companion file
]) assert.match(skills, mark, String(mark));
const storage = read('js/coreui-storage-settings.js');
assert.match(storage, /function asWritten\(text\) \{\s+var node = document\.createElement\('span'\);\s+node\.textContent = text;\s+node\.setAttribute\('data-no-translate', ''\);/);
for (const mark of [/name\.appendChild\(asWritten\(item\.name\)\);/, /if \(item\.chat && item\.chat\.project\) parts\.push\(asWritten\(item\.chat\.project\)\);/,
  /if \(item\.chat\) parts\.push\(item\.chat\.title \? asWritten\(item\.chat\.title\) : document\.createTextNode\('Chat'\)\);/,
  /crumbText\.appendChild\(asWritten\(state\.project\.name\)\);/]) {
  assert.match(storage, mark, String(mark));
}
assert.match(read('js/coreui-usage-settings.js'), /if \(c\.title !== 'Neuer Chat'\) a\.setAttribute\('data-no-translate', ''\);/,
  'a chat title on the usage page is kept; only "Neuer Chat" from the server is translated');
const pets = read('js/coreui-pets-settings.js');
assert.match(pets, /petName\.textContent = pet\.name;\s+petName\.setAttribute\('data-no-translate', ''\);/, 'a pet keeps its name');
assert.match(pets, /if \(pet\.own \|\| pet\.library\) small\.setAttribute\('data-no-translate', ''\);/, 'the description of an own or shared pet is kept');
assert.match(pets, /if \(pair\[0\]\) part\.setAttribute\('data-no-translate', ''\);/, 'the author and licence of a pet are kept');
assert.match(pets, /if \(window\.CoreUIUiLanguage\) draft = window\.CoreUIUiLanguage\.translate\(draft\);/, 'the pet draft follows the interface language');
const sec = read('js/coreui-security-settings.js');
assert.match(sec, /if \(ev\.kind === 'passkey_added' \|\| ev\.kind === 'passkey_renamed'\) \{\s+detail\.textContent = ev\.detail;\s+detail\.setAttribute\('data-no-translate', ''\);/,
  'the name of a passkey in the sign-in history is kept');
assert.match(sec, /label\.textContent = ev\.detail\.slice\(named\[0\]\.length\);\s+label\.setAttribute\('data-no-translate', ''\);/);
assert.ok((sec.match(/name\.setAttribute\('data-no-translate', ''\);/g) || []).length >= 1, 'the name of a passkey is kept');
const logins = read('js/coreui-browser-logins.js');
assert.ok((logins.match(/name\.setAttribute\('data-no-translate', ''\);/g) || []).length >= 2, 'a website and a password manager keep their names');
assert.match(logins, /if \(item\.account\) account\.setAttribute\('data-no-translate', ''\);/, 'an account name is kept');
assert.match(read('js/coreui-archived-chats.js'), /if \(s\.title\) title\.setAttribute\('data-no-translate', ''\);/, 'an archived chat keeps its title');
assert.match(read('js/coreui-ui-language.js'), /'\[data-no-translate\]'/, 'the engine skips what is marked as written');

// --- German stays German -----------------------------------------------------------------------
for (const source of ['Revision 3 · Gespeichert · aktuell', 'von du', ARCHIVE_ALL, '1.204 Aufrufe', '62,5 % übrig', PET_DRAFT, 'Stimme wählen: Anna']) {
  assert.equal(ui.translate(source, 'de'), source);
}
assert.equal(ui.translate('12.400', 'de', 'number'), '12.400', 'German keeps its figures');

console.log('CoreAI settings in English (part 2): ' + htmlChecked + ' page texts and ' + checked + ' German texts in ' + FILES.length + ' files, '
  + Object.keys(PARTS).length + ' built texts, ' + Object.keys(NOT_SHOWN).length + ' never shown, skill tools and revisions, '
  + 'German figures and dates the English way, what people wrote kept and German kept OK');
