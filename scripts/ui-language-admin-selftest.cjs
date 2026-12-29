'use strict';
// CoreAI 0.8.92: Admin Core in English, without a browser.
// The Admin Core page (admin/index.html: Übersicht, Benutzer, Zugang, Betrieb with the image A/B test, the image and
// voice samples, the fallback search and sending email, Memory, Lore, Protokoll, Audit, CoreAI entfernen) and the
// scripts behind it. Every German text of the page and of these scripts has an English text. A text the code
// builds from parts (a name, a number, a date, a code from the server) is listed in PARTS with examples of the
// whole text, which then have to translate with no German left. A German text the page never shows (a value
// that is compared or sent) is listed in NOT_SHOWN with the reason; a word or name the same in English in SAME.
// Also checked: German figures and dates the English way, what people wrote and what a test run recorded
// marked as written in the code and left as it is, the confirmation phrase staying German, and German staying
// German. The page itself is checked in a browser by scripts/ui-language-admin-ui-selftest.cjs.
// 0.9.54: also the team bridge page (team.html) with its scripts and the Admin Core card of the team bridge;
// scripts/team-bridge-ui-selftest.cjs checks both in a browser.
//   node scripts/ui-language-admin-selftest.cjs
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
  + 'anfrage abgelehnt konten kerne stimmen werkzeuge vorgaben begrüßung').split(' '));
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


// --- The Admin Core page, (0.9.54) the team bridge page and (0.9.57) its connect page ------------------
const html = new Map();
const blank = text => text.replace(/[^\n]/g, ' ');
const page = read('admin/index.html');
for (const file of ['admin/index.html', 'team.html', 'connect.html']) {
  const source = read(file);
  const bodyStart = source.indexOf('<body');
  const bodyEnd = source.indexOf('</body>');
  assert.ok(bodyStart > 0 && bodyEnd > bodyStart, file + ' has a body');
  const body = source.slice(bodyStart, bodyEnd).replace(/<script[\s\S]*?<\/script>/g, blank).replace(/<style[\s\S]*?<\/style>/g, blank);
  const addHtml = (raw, index) => {
    const text = raw.replace(/&gt;/g, '>').replace(/&lt;/g, '<').replace(/&amp;/g, '&').replace(/&nbsp;/g, ' ').replace(/\s+/g, ' ').trim();
    if (!text || (!/[A-Za-zÄÖÜäöüß]{2}/.test(text) && !german(text)) || html.has(text)) return;
    html.set(text, file + ':' + source.slice(0, bodyStart + index).split('\n').length);
  };
  for (const m of body.matchAll(/\b(?:placeholder|title|aria-label|alt)="([^"]+)"/g)) addHtml(m[1], m.index);
  for (const m of body.matchAll(/>([^<>]+)</g)) addHtml(m[1], m.index);
}
// Names, brands, codes, examples in fields and words that read the same in English.
const SAME_HTML = new Set(['Admin Core', 'ADMIN CORE', 'Start', 'NAME', 'Audit', 'Memory (global)', 'RAG-Lore', 'MEMORIES', 'ADMIN', 'ID', 'CORES',
  'CAPTCHA', 'BROWSER', 'PYTHON', 'Terra-Net', 'COREAI: TCI INTERFACE', 'CoreAI: TCI Interface', 'OPTIONAL', 'PORT', 'SYSTEM', 'SCOPE',
  'GLOBAL', 'USER', 'CHARACTER', 'Starlight Unit Studios', 'STΛRLIɢHT UNIT STUDIOS', 'COREAI: TCI INTERFACE // N-73',
  'https://api.example.com/v1', 'tvly-…', 'smtp.example.com', 'coreai@example.com',
  // The two encoders of the image A/B test.
  'Test A · Qwen3-4B', 'Test B · Magic Uncensored',
  // The commands that start the voice and the image test (marked translate="no").
  'sudo bash /opt/ember-coreui/scripts/tts-spike.sh', 'sudo bash /opt/ember-coreui/scripts/image-spike.sh',
  // The phrase that confirms removing CoreAI: the server compares it, so it is typed in German in every language.
  'COREAI ENTFERNEN', 'Privacy', 'Legal notice',
  // 0.9.15: the Deep Research card: its title, the MCP argument names and the placeholders.
  'Deep Research', 'query', 'text', 'search_query', 'https://mcp.example.com/mcp', 'search_web',
  // 0.9.16: the heading of its browser settings.
  'Browser',
  // 0.9.54: the team bridge page's tile of Mara's chat.
  'Chat',
  // 0.9.57: the form of a connection code, the placeholder of its field on the connect page.
  'XXXX-XXXX-XXXX',
  // 0.9.60: the team bridge page's sidebar on the PC, the same as in Mara's chat: its labels, the logo's names, the ticker.
  'CoreAI: TCI Interface Navigation', 'Navigation', 'NARU-YONE', 'IRENU-ATHAR', 'SEKHEN-KUN', 'QUANTUM SOFTWARE', 'COREAI:', 'TCI INTERFACE',
  'SHA ANU-RESH · IRENU-ATHAR SEKHEN-KUN · CORE N-73 ·', '© 2023-2026 Patrick Schildgen · Starlight Unit Studios']);
const usedSameHtml = new Set();
let htmlChecked = 0;
for (const [text, where] of html) {
  htmlChecked++;
  if (text === 'Datenschutz') {
    assert.ok(page.includes('<a href="../api/privacy_notice.php?lang=de" target="_blank" rel="noopener" lang="de">Datenschutz</a>'), 'German privacy link retains its own language');
    continue;
  }
  // The version in the head of the page (0.9.54: and in the team bridge page's chip; 0.9.60: and under its sidebar's logo).
  if (SAME_HTML.has(text) || /^COREAI: TCI INTERFACE \/\/ (?:N-73 \/\/ )?v\d+\.\d+\.\d+$/.test(text) || /^TERRA-NET MATRIX \/\/ N-73 \/\/ v\d+\.\d+\.\d+$/.test(text)) {
    if (SAME_HTML.has(text)) usedSameHtml.add(text);
    assert.equal(en(text), text, where + ': the same in English: ' + text);
    continue;
  }
  english(text, where);
}
assert.deepEqual([...SAME_HTML].filter(text => !usedSameHtml.has(text)), [], 'SAME_HTML the page no longer holds');

// Whole texts the code builds; what a person wrote, a figure, a date and a code from the server are examples.
const WHEN = '07.12.2026, 09:15 Uhr';
const PLAN_LINES = ['Plus: Websuche, Browser, Python, Bilder; 200 Nachrichten pro Tag; Kontextfenster bis 128K.',
  'Free: keine Werkzeuge; Nachrichten ohne Grenze; größtes Kontextfenster.', 'Go: Websuche; 1 Nachrichten pro Tag; Kontextfenster bis 1M.'];
const LIMITS = ['Konto 7: 200 Nachrichten pro Tag, Kontextfenster bis 128K, Speicher wie alle Konten.',
  'Konto 7: kein Tageslimit, Kontextfenster ohne Grenze, Speicher ohne Grenze.', 'Konto 7: 1 Nachrichten pro Tag, Kontextfenster bis 1M, Speicher 2,5 GB.'];
const DELETE_NOTE = 'Gelöscht werden alle Chats mit Nachrichten, Anhängen und Dateien, hochgeladenes Wissen, '
  + 'Erinnerungen deiner CoreAI an dieses Konto, Profil und Avatare, Einstellungen, Core-Freigaben und alle Anmeldungen. '
  + 'Das lässt sich nicht rückgängig machen. Im Audit bleiben Kontonummer, Rolle und protokollierte Aktionen ohne Namen oder E-Mail.';
const MISSING = 'Base-URL fehlt, API-Schlüssel fehlt (im Feld API-SCHLÜSSEL einfügen), noch kein externer Core angeboten (CORES VOM ANBIETER LADEN oder von Hand hinzufügen)';
const MODELS_HINT = 'Welche Cores des Anbieters CoreAI anbietet (höchstens 50). Kontextfenster optional nach Anbieterangabe eintragen; leer bleibt unbekannt. ';
const ACCOUNT = 'Tavily-Plan Researcher, Verbrauch laut Tavily 12 von 1.000, kein Pay-as-you-go (geprüft am ' + WHEN + ').';
const USAGE = '12 von 1.000 Anfragen in den letzten 31 Tagen';
const RUNS = ['Lauf vom ' + WHEN + ': 9 von 10 Bildern erzeugt, 1 Fehler (siehe report.md).', 'Lauf vom ' + WHEN + ': 10 von 10 Bildern erzeugt.',
  'Lauf vom ' + WHEN + ': 11 von 12 Stimmen gesprochen, Hörproben mit 4 Kernen, 2 Fehler (siehe report.md).',
  'Lauf vom ' + WHEN + ': 12 von 12 Stimmen gesprochen, Hörproben mit 1 Kernen.'];
const PARTS = {
  // 0.9.64: js/coreui-admin-personal-tci.js, the switch and how many accounts have a personal TCI.
  'Konten haben eine persönliche TCI': ['Eingeschaltet · 3 Konten haben eine persönliche TCI', 'Ausgeschaltet · 1 Konto hat eine persönliche TCI'],
  // js/admin.js
  // 0.9.8 (#453): the leftover report and the cleanup result.
  'Reste von': ['Reste von 3 gelöschten Konten: 41 Datenbankzeilen in 6 Tabellen, 2 Protokolleinträge mit Namen, 1 Ordner.',
    'Reste von 1 gelöschten Konten: 1 Datenbankzeilen in 1 Tabellen, 0 Protokolleinträge mit Namen, 0 Ordner.'],
  'gelöschten Konten:': ['Reste von 3 gelöschten Konten: 41 Datenbankzeilen in 6 Tabellen, 2 Protokolleinträge mit Namen, 1 Ordner.',
    'Reste von 1 gelöschten Konten: 1 Datenbankzeilen in 1 Tabellen, 0 Protokolleinträge mit Namen, 0 Ordner.'],
  'Datenbankzeilen in': ['Reste von 3 gelöschten Konten: 41 Datenbankzeilen in 6 Tabellen, 2 Protokolleinträge mit Namen, 1 Ordner.',
    'Reste von 1 gelöschten Konten: 1 Datenbankzeilen in 1 Tabellen, 0 Protokolleinträge mit Namen, 0 Ordner.'],
  'Protokolleinträge mit Namen,': ['Reste von 3 gelöschten Konten: 41 Datenbankzeilen in 6 Tabellen, 2 Protokolleinträge mit Namen, 1 Ordner.',
    'Reste von 1 gelöschten Konten: 1 Datenbankzeilen in 1 Tabellen, 0 Protokolleinträge mit Namen, 0 Ordner.'],
  'Konten. Übersprungen:': ['Bereinigt: 3 Konten. Übersprungen: 1. Fehlgeschlagen: 0.', 'Bereinigt: 1 Konten. Übersprungen: 0. Fehlgeschlagen: 2.'],
  'Vorgemerkte Löschungen:': ['Vorgemerkte Löschungen: 4. Backups des Updaters: 5.',
    'Vorgemerkte Löschungen: 1. Die Backup-Liste des Updaters fehlt; alle Einträge bleiben erhalten.'],
  'Backups des Updaters:': ['Vorgemerkte Löschungen: 0. Backups des Updaters: 1.'],
  'Die Backup-Liste des Updaters fehlt; alle Einträge bleiben erhalten.': ['Vorgemerkte Löschungen: 12. Die Backup-Liste des Updaters fehlt; alle Einträge bleiben erhalten.'],
  'Erneut gelöscht:': ['Erneut gelöscht: 3 Konten. Übersprungen: 1. Fehlgeschlagen: 0.', 'Erneut gelöscht: 1 Konten. Übersprungen: 0. Fehlgeschlagen: 2.'],
  'Zurückgekehrte gelöschte Konten:': ['Zurückgekehrte gelöschte Konten: 2.'],
  'AKTIV: noch': ['AKTIV: noch 4:05', 'AKTIV: noch 0:59'],
  'registrierte Anmeldungen beendet. Ältere Sitzungen sind ebenfalls ungültig.': ['3 registrierte Anmeldungen beendet. Ältere Sitzungen sind ebenfalls ungültig.',
    '1 registrierte Anmeldungen beendet. Ältere Sitzungen sind ebenfalls ungültig.'],
  'FREIGABEN (': ['FREIGABEN (2)', 'FREIGABEN (0)'],
  'keine Werkzeuge': PLAN_LINES,
  'Nachrichten pro Tag': PLAN_LINES.concat(LIMITS),
  'Nachrichten ohne Grenze': PLAN_LINES,
  'Kontextfenster bis': PLAN_LINES.concat(LIMITS),
  'größtes Kontextfenster': PLAN_LINES,
  'Name und E-Mail gespeichert. Anmeldung ab jetzt mit': ['Konto 7: Name und E-Mail gespeichert. Anmeldung ab jetzt mit lea@example.com.'],
  ': neues Passwort gesetzt,': ['Konto 7: neues Passwort gesetzt, 2 Anmeldungen beendet.', 'Konto 7: neues Passwort gesetzt, 1 Anmeldungen beendet.'],
  'Anmeldungen beendet.': ['Konto 7: neues Passwort gesetzt, 2 Anmeldungen beendet.', 'Konto 7: 3 Anmeldungen beendet.', 'Konto 7: 0 Anmeldungen beendet.'],
  '(global aus)': ['Websuche (global aus)', 'Browser (global aus)', 'Python (global aus)', 'Bilder (global aus)'],
  'gesperrt:': ['Konto 7: gesperrt: Websuche, Bilder.', 'Konto 7: gesperrt: Python.'],
  'Heute gesendet:': ['Leer heißt ohne eigene Grenze. Das Tageslimit zählt 24 Stunden ab der ersten Nachricht. Heute gesendet: 3 von 50.'],
  'Belegt:': ['Belegt: 1,25 GB. Leer: Standard aller Konten. 0: ohne Grenze.', 'Belegt: 0 GB. Leer: Standard aller Konten. 0: ohne Grenze.'],
  'Speicher wie alle Konten': LIMITS,
  'Speicher ohne Grenze': LIMITS,
  'kein Tageslimit': LIMITS,
  'Kontextfenster ohne Grenze': LIMITS,
  'übernommen, Werkzeuge und Limits gesetzt.': ['Konto 7: Plan Plus übernommen, Werkzeuge und Limits gesetzt.'],
  'endgültig löschen?': ['Konto Lea Berg (lea@example.com) endgültig löschen?', 'Konto 12 endgültig löschen?'],
  'Gelöscht werden alle Chats mit Nachrichten, Anhängen und Dateien, hochgeladenes Wissen,': [DELETE_NOTE],
  'Erinnerungen deiner CoreAI an dieses Konto, Profil und Avatare, Einstellungen, Core-Freigaben und alle Anmeldungen.':
    'Gelöscht werden alle Chats mit Nachrichten, Anhängen und Dateien, hochgeladenes Wissen,',
  'Das lässt sich nicht rückgängig machen. Im Audit bleiben Kontonummer, Rolle und protokollierte Aktionen ohne Namen oder E-Mail.':
    'Gelöscht werden alle Chats mit Nachrichten, Anhängen und Dateien, hochgeladenes Wissen,',
  'Bestätigung:': ['Bestätigung: lea@example.com'],
  'Fremde Cores außerhalb von CoreAI und externe Cores für': ['Fremde Cores außerhalb von CoreAI und externe Cores für Lea Berg. Die Cores der TCI brauchen keine Freigabe.',
    'Fremde Cores außerhalb von CoreAI und externe Cores für Konto 7. Die Cores der TCI brauchen keine Freigabe.'],
  '. Die Cores der TCI brauchen keine Freigabe.': 'Fremde Cores außerhalb von CoreAI und externe Cores für',
  'Freigaben für Benutzer': ['Freigaben für Benutzer 7 gespeichert.'],
  'gespeichert.': ['Freigaben für Benutzer 7 gespeichert.', 'Benutzer 7 gespeichert.'],
  'Freigaben:': ['Freigaben: csrf_failed', 'Freigaben: HTTP_500'],
  'wurde mit eigenem CoreAI: TCI Interface-Profil angelegt.': ['Benutzer #12 wurde mit eigenem CoreAI: TCI Interface-Profil angelegt.'],
  'wirklich löschen?': ['Memory #12 wirklich löschen?'],
  'OpenAI-kompatibel': ['Bereit: OpenAI-kompatibel mit 2 externen Cores. Sie stehen im Core-Menü des Chats unter EXTERNE CORES (der Inhaber sieht alle, andere Konten ihre Freigaben).'],
  'Bereit:': ['Bereit: OpenAI-kompatibel mit 2 externen Cores. Sie stehen im Core-Menü des Chats unter EXTERNE CORES (der Inhaber sieht alle, andere Konten ihre Freigaben).',
    'Bereit: Cloud Lab mit 1 externen Core. Sie stehen im Core-Menü des Chats unter EXTERNE CORES (der Inhaber sieht alle, andere Konten ihre Freigaben). Einrichten kann den Adapter nur der Inhaber.'],
  'mit': 'Bereit:',
  'Aus. Alle Konten nutzen ihre lokalen Cores. Zum Einschalten fehlt noch:': ['Aus. Alle Konten nutzen ihre lokalen Cores. Zum Einschalten fehlt noch: ' + MISSING + '.',
    'Aus. Alle Konten nutzen ihre lokalen Cores. Zum Einschalten fehlt noch: Base-URL ungültig (HTTPS, oder http nur zu 127.0.0.1/localhost).'],
  'Aus, aber eingerichtet (': ['Aus, aber eingerichtet (2 externen Cores). Zum Nutzen den Schalter einschalten und ADAPTER SPEICHERN.',
    'Aus, aber eingerichtet (1 externen Core). Zum Nutzen den Schalter einschalten und ADAPTER SPEICHERN. Einrichten kann den Adapter nur der Inhaber.'],
  'Eingeschaltet, aber noch nicht vollständig:': ['Eingeschaltet, aber noch nicht vollständig: Base-URL fehlt. Bis dahin bleibt jedes Konto lokal.',
    'Eingeschaltet, aber noch nicht vollständig: gespeicherter API-Schlüssel nicht mehr lesbar (die Serverkonfiguration hat sich geändert); bitte neu einfügen. Bis dahin bleibt jedes Konto lokal.'],
  'Kontextfenster für': ['Kontextfenster für gpt-x-mini (Betreiberangabe)'],
  'Welche Cores des Anbieters CoreAI anbietet (höchstens 50). Kontextfenster optional nach Anbieterangabe eintragen; leer bleibt unbekannt.': [
    MODELS_HINT + '3 angeboten, 40 beim Anbieter. Ändern wirkt nach ADAPTER SPEICHERN.', MODELS_HINT + '3 angeboten. Mit Base-URL und Schlüssel lädt CORES VOM ANBIETER LADEN seine Liste.',
    MODELS_HINT + 'Mit Base-URL und Schlüssel lädt CORES VOM ANBIETER LADEN seine Liste.'],
  'angeboten,': 'Welche Cores des Anbieters CoreAI anbietet (höchstens 50). Kontextfenster optional nach Anbieterangabe eintragen; leer bleibt unbekannt.',
  'beim Anbieter. Ändern wirkt nach ADAPTER SPEICHERN.': 'Welche Cores des Anbieters CoreAI anbietet (höchstens 50). Kontextfenster optional nach Anbieterangabe eintragen; leer bleibt unbekannt.',
  'angeboten.': 'Welche Cores des Anbieters CoreAI anbietet (höchstens 50). Kontextfenster optional nach Anbieterangabe eintragen; leer bleibt unbekannt.',
  'Mit Base-URL und Schlüssel lädt CORES VOM ANBIETER LADEN seine Liste.': 'Welche Cores des Anbieters CoreAI anbietet (höchstens 50). Kontextfenster optional nach Anbieterangabe eintragen; leer bleibt unbekannt.',
  'Für die Liste fehlt noch:': ['Für die Liste fehlt noch: Base-URL fehlt, API-Schlüssel fehlt (im Feld API-SCHLÜSSEL einfügen).'],
  'Ergebnis:': ['Ergebnis: unbekannt', 'Ergebnis: tls_error (HTTP 495, 120 ms)'],
  'Anbieter:': ['Der Anbieter lehnt den Schlüssel ab. (HTTP 401, 88 ms) Anbieter: Invalid API key',
    'Der Anbieter antwortet mit einem Fehler. (HTTP 500) Anbieter: upstream failed'],
  'Cores beim Anbieter. Anhaken, was CoreAI anbieten soll, dann ADAPTER SPEICHERN.': ['40 Cores beim Anbieter. Anhaken, was CoreAI anbieten soll, dann ADAPTER SPEICHERN.'],
  'Liste nicht geladen:': ['Liste nicht geladen: HTTP_502', 'Liste nicht geladen: csrf_failed'],
  'Verbindung steht, aber diese angebotenen Cores stehen nicht in der Liste des Anbieters:': [
    'Verbindung steht, aber diese angebotenen Cores stehen nicht in der Liste des Anbieters: gpt-x-mini, llama-test. Bitte die Namen prüfen.'],
  '. Bitte die Namen prüfen.': 'Verbindung steht, aber diese angebotenen Cores stehen nicht in der Liste des Anbieters:',
  'Verbindung steht; der Anbieter listet': ['Verbindung steht; der Anbieter listet 40 Cores. Noch kein externer Core angeboten.',
    'Verbindung steht; der Anbieter listet 40 Cores. Noch kein externer Core angeboten. Der Adapter ist noch aus: zum Nutzen den Schalter einschalten und ADAPTER SPEICHERN.'],
  'Cores. Noch kein externer Core angeboten.': 'Verbindung steht; der Anbieter listet',
  'Der Adapter ist noch aus: zum Nutzen den Schalter einschalten und ADAPTER SPEICHERN.': 'Verbindung steht; der Anbieter listet',
  'Prüfung fehlgeschlagen:': ['Prüfung fehlgeschlagen: HTTP_500', 'Prüfung fehlgeschlagen: unbekannt'],
  'Protokoll geleert:': ['Protokoll geleert: 14 sichtbare Zeilen.', 'Protokoll geleert: 1 sichtbare Zeilen.'],
  'Admin-Initialisierung:': ['Admin-Initialisierung: HTTP_500'],
  // js/coreui-uninstall-admin.js
  'Anfrage abgelehnt:': ['Anfrage abgelehnt: invalid_password', 'Anfrage abgelehnt: HTTP_429'],
  // js/coreui-image-ab.js
  ', Schritt': ['Bildberechnung läuft · Phase: Bild berechnen, Schritt 3/8 · Encoder: Qwen3 · Laufzeit: 81.4 s · RAM-Spitze: 7,8 GiB'],
  'Laufzeit:': ['Bildberechnung läuft · Phase: Bild berechnen, Schritt 3/8 · Encoder: Qwen3 · Laufzeit: 81.4 s · RAM-Spitze: 7,8 GiB',
    'Bildberechnung fehlgeschlagen · Laufzeit: 12 s · Der sd-cli-Bildprozess wurde mit Fehler beendet. Exitcode 137. Typ: MemoryError.'],
  'RAM-Spitze:': ['Bildberechnung läuft · Phase: Bild berechnen, Schritt 3/8 · Encoder: Qwen3 · Laufzeit: 81.4 s · RAM-Spitze: 7,8 GiB'],
  'A/B-Diagnose:': ['A/B-Diagnose: Der Bilddienst ist bereits beschäftigt.', 'A/B-Diagnose: HTTP_500'],
  // js/coreui-image-samples.js and js/coreui-voice-samples.js
  'Uhr': [WHEN + ' (9 von 10)', 'Pause bis ' + WHEN + '.', 'Gespeichert am ' + WHEN + '.'].concat(RUNS),
  'Schritte': ['8 Schritte, 4 Threads', '8 Schritte', '1.234 s gesamt, Schritte 1.100 s'],
  'Threads': ['8 Schritte, 4 Threads', '4 Threads'],
  'in voller Größe öffnen': ['Z-Image-Turbo (6B, Q8_0), Foto · 512 × 512 in voller Größe öffnen'],
  'Kein Bild:': ['Kein Bild: Fehler', 'Kein Bild: out_of_memory'],
  's gesamt, Schritte': ['812 s gesamt, Schritte 790 s', '1.234 s gesamt, Schritte 1.100 s'],
  'Laden': ['Laden 12,4 s, Text 3,1 s, Schritte 790,2 s, Dekodieren 4,0 s, RAM 7,8 GB', 'Laden - s, Text - s, Schritte - s, Dekodieren - s, RAM - GB'],
  's, Schritte': 'Laden',
  's, Dekodieren': 'Laden',
  'Keine Bilder:': ['Keine Bilder: nicht gemessen', 'Keine Bilder: out_of_memory'],
  'Lauf vom': RUNS,
  'Bildern erzeugt': RUNS,
  'Fehler (siehe report.md)': RUNS,
  'Satz': ['Satz 3 fehlt'],
  'fehlt': ['Satz 3 fehlt'],
  ', Satz': ['Piper, Kerstin (low, 16 kHz), Satz 2 abspielen: Zahlen'],
  'abspielen:': ['Piper, Kerstin (low, 16 kHz), Satz 2 abspielen: Zahlen'],
  's, Echtzeitfaktor': ['Guten Morgen, Lea. (3,2 s, Echtzeitfaktor 0,41)', 'Hallo. (- s, Echtzeitfaktor -)'],
  'Keine Hörprobe:': ['Keine Hörprobe: nicht gemessen', 'Keine Hörprobe: piper_failed'],
  'Stimmen gesprochen, Hörproben mit': RUNS,
  'Kernen': RUNS,
  'Gesprochen als:': ['Gesprochen als: zweiundvierzig Komma drei'],
  // js/coreui-admin-websearch.js
  'Verbrauch laut Tavily': ['Aktiv: ' + USAGE + '. ' + ACCOUNT, 'Schlüssel gültig. ' + ACCOUNT + ' Die Prüfung hat keinen Credit gekostet.'],
  'Pay-as-you-go eingeschaltet': ['Pay-as-you-go ist in diesem Tavily-Konto eingeschaltet. CoreAI nutzt den Schlüssel nicht, bis es dort ausgeschaltet ist (dann VERBINDUNG PRÜFEN) oder '
    + 'ein anderer Schlüssel gespeichert ist. Pay-as-you-go eingeschaltet (geprüft am ' + WHEN + ').'],
  'kein Pay-as-you-go': ['Aktiv: ' + USAGE + '. kein Pay-as-you-go (geprüft am ' + WHEN + ').', 'Aktiv: ' + USAGE + '. ' + ACCOUNT],
  '(geprüft am': ['Aktiv: ' + USAGE + '. ' + ACCOUNT],
  'Anfragen in den letzten': ['Aktiv: ' + USAGE + '.', 'Schlüssel gespeichert, ausgeschaltet. ' + USAGE + '. ' + ACCOUNT, 'Grenze erreicht: 900 von 900 Anfragen in den letzten 31 Tagen.'],
  'Tagen': 'Anfragen in den letzten',
  'Nicht eingerichtet. Ohne Schlüssel fragt CoreAI': ['Nicht eingerichtet. Ohne Schlüssel fragt CoreAI Tavily nie.', 'Nicht eingerichtet. Ohne Schlüssel fragt CoreAI die Ollama-Websuche nie.'],
  'nie.': 'Nicht eingerichtet. Ohne Schlüssel fragt CoreAI',
  'hat den Schlüssel abgelehnt. Bitte einen neuen Schlüssel speichern.': ['Tavily hat den Schlüssel abgelehnt. Bitte einen neuen Schlüssel speichern.',
    'Die Ollama-Websuche hat den Schlüssel abgelehnt. Bitte einen neuen Schlüssel speichern.'],
  'Grenze erreicht:': ['Grenze erreicht: 900 von 900 Anfragen in den letzten 31 Tagen. CoreAI fragt die Ollama-Websuche erst wieder, wenn ältere Anfragen herausfallen.',
    'Grenze erreicht: 900 von 900 Anfragen in den letzten 31 Tagen. CoreAI fragt Tavily erst wieder, wenn ältere Anfragen herausfallen. ' + ACCOUNT],
  'erst wieder, wenn ältere Anfragen herausfallen.': 'Grenze erreicht:',
  'meldet, dass das kostenlose Kontingent des Kontos aufgebraucht ist. Pause bis': [
    'Tavily meldet, dass das kostenlose Kontingent des Kontos aufgebraucht ist. Pause bis 08.12.2026, 10:00 Uhr. ' + USAGE + '. ' + ACCOUNT,
    'Die Ollama-Websuche meldet, dass das kostenlose Kontingent des Kontos aufgebraucht ist. Pause bis 08.12.2026, 10:00 Uhr. ' + USAGE + '.'],
  'meldet zu viele Anfragen. Pause bis': ['Die Ollama-Websuche meldet zu viele Anfragen. Pause bis 08.12.2026, 10:00 Uhr. ' + USAGE + '.'],
  'Antwort des Dienstes: HTTP': ['Die Prüfung ist fehlgeschlagen; der Schlüssel bleibt gespeichert. Bitte später erneut versuchen. Antwort des Dienstes: HTTP 502 (Störung beim Dienst). '
    + 'Die Prüfung hat keinen Credit gekostet.', 'Antwort des Dienstes: HTTP 402 (Zahlung erforderlich).', 'Antwort des Dienstes: HTTP 418.'],
  '(Störung beim Dienst)': 'Antwort des Dienstes: HTTP',
  '(Zahlung erforderlich)': 'Antwort des Dienstes: HTTP',
  'Grund: Verbindungsfehler (curl': ['Grund: Verbindungsfehler (curl 56).', 'Die Prüfung ist fehlgeschlagen; der Schlüssel bleibt gespeichert. Bitte später erneut versuchen. '
    + 'Grund: Verbindungsfehler (curl 56). Die Anfrage wurde gezählt.'],
  'Verbindung steht:': ['Verbindung steht: 5 Treffer. Die Prüfung zählt als eine Anfrage.', 'Verbindung steht: 1 Treffer. Die Prüfung zählt als eine Anfrage.'],
  'Ausweichsuche:': ['Ausweichsuche: HTTP_500', 'Ausweichsuche: csrf_failed'],
  'Schlüssel entfernen? Danach fragt CoreAI': ['Schlüssel entfernen? Danach fragt CoreAI Tavily nicht mehr.', 'Schlüssel entfernen? Danach fragt CoreAI die Ollama-Websuche nicht mehr.'],
  'nicht mehr.': 'Schlüssel entfernen? Danach fragt CoreAI',
  // js/coreui-admin-mail.js
  'Festgelegt in der Serverkonfiguration (api/config.local.php oder COREUI_SMTP_*):': [
    'Festgelegt in der Serverkonfiguration (api/config.local.php oder COREUI_SMTP_*): smtp.example.com:587, STARTTLS. Ändern nur dort.',
    'Festgelegt in der Serverkonfiguration (api/config.local.php oder COREUI_SMTP_*): smtp.example.com:465, SSL/TLS. Ändern nur dort. Die Angaben dort sind unvollständig.'],
  ', Anmeldung als': ['Eingerichtet: smtp.example.com:587, STARTTLS, Anmeldung als coreai@example.com. Gespeichert am ' + WHEN + '.'],
  ', ohne Anmeldung': ['Eingerichtet: mail.example.net:25, ohne Verschlüsselung, ohne Anmeldung.'],
  'Gespeichert am': ['Eingerichtet: smtp.example.com:587, STARTTLS, Anmeldung als coreai@example.com. Gespeichert am ' + WHEN + '.'],
  'Geht an': ['Geht an lea@example.com'],
  'E-Mail-Versand:': ['E-Mail-Versand: csrf_failed', 'E-Mail-Versand: HTTP_500'],
  'Testmail an': ['Testmail an lea@example.com gesendet. Bitte Posteingang und Spam-Ordner prüfen.'],
  // js/coreui-admin-deep-research.js
  'Eigene Werte gespeichert am': ['Eigene Werte gespeichert am ' + WHEN + '.', 'Eigene Werte gespeichert am ' + WHEN + '. Werte aus api/config.local.php sind gesperrt.'],
  '(übergangen)': ['qwen3-coder:480b-cloud (übergangen)'],
  // 0.9.17: js/coreui-admin-browser-tasks.js, when the card cannot load.
  'Browser-Aufgaben:': ['Browser-Aufgaben: Fehler: HTTP 500', 'Browser-Aufgaben: Die Sitzung ist abgelaufen. Bitte die Seite neu laden.'],
  // 0.9.54: js/coreui-admin-team-bridge.js, the card's state, its counts and a log row without a name.
  'ausgeführt,': ['Letzte 24 Stunden: 1 ausgeführt, 1 wiederholt, 2 abgelehnt.', 'Letzte 24 Stunden: 0 ausgeführt, 0 wiederholt, 0 abgelehnt.'],
  'abgelehnt.': 'ausgeführt,',
  'Nr.': ['Nr. 99'],
  'Angehalten für Konto': ['Angehalten für Konto 5. Niemand sendet; das Konto liest weiter.'],
  '. Niemand sendet; das Konto liest weiter.': 'Angehalten für Konto',
  'Geöffnet für Konto': ['Geöffnet für Konto 1.'],
  // 0.9.54: js/coreui-team-bridge.js, texts built around a subject, a name, a number or a date.
  'Schreibe eine Nachricht an': ['Schreibe eine Nachricht an Test Abstimmung'],
  'unbestätigt': ['2 unbestätigt'],
  'Zuletzt aktiv:': ['Zuletzt aktiv: ' + WHEN],
  '“ abschalten? Der Teilnehmer liest und schreibt dann nicht mehr, auch nicht mit seinem Schlüssel.':
    ['„Test Beta“ abschalten? Der Teilnehmer liest und schreibt dann nicht mehr, auch nicht mit seinem Schlüssel.'],
  'Gültig bis': ['Gültig bis ' + WHEN],
  // 0.9.57: the sign-in of MCP applications: the Admin Core list, connection codes on the team page, the connect page.
  'Zugelassene Anwendungen:': ['Zugelassene Anwendungen: 2. Aktive Verbindungen: 1.',
    'Der Zugang von außen ist nicht freigegeben, deshalb meldet sich gerade keine Anwendung an. Zugelassene Anwendungen: 0. Aktive Verbindungen: 0.'],
  '. Aktive Verbindungen:': 'Zugelassene Anwendungen:',
  'Eine je Zeile, höchstens': ['Eine je Zeile, höchstens 4, jede genau so, wie die Anwendung sie angibt.'],
  ', jede genau so, wie die Anwendung sie angibt.': 'Eine je Zeile, höchstens',
  // 0.9.58: the optional client certificate of an application, with the number of issuer certificates.
  'Zwischen- und Wurzelzertifikat im PEM-Format, höchstens':
    ['Zwischen- und Wurzelzertifikat im PEM-Format, höchstens 4. Gilt zusätzlich zur Anmeldung und nur, wenn der Webserver davor das Zertifikat weiterreicht.'],
  '. Gilt zusätzlich zur Anmeldung und nur, wenn der Webserver davor das Zertifikat weiterreicht.': 'Zwischen- und Wurzelzertifikat im PEM-Format, höchstens',
  'Verbindung gilt': ['Verbindung gilt 3 Tage', 'Verbindungscode · Offen · Lesen, Schreiben · Verbindung gilt 7 Tage · Gültig bis ' + WHEN],
  'Tage': ['Verbindung gilt 3 Tage', '7 Tage']
};
// German texts the page never shows, with the reason.
const ID_PART = 'js/coreui-admin-websearch.js: the end of an element id (websearchTavilyForm, websearchOllamaStatus)';
const NOT_SHOWN = {
  'REVOKE': 'js/admin.js: the confirmation sent with sessions_revoke',
  'COREAI ENTFERNEN': 'js/coreui-uninstall-admin.js: compared with what was typed; the server compares the same German phrase',
  'Form': ID_PART, 'Enabled': ID_PART, 'Key': ID_PART, 'Cap': ID_PART, 'Save': ID_PART, 'Test': ID_PART, 'Delete': ID_PART, 'Hint': ID_PART
};
// Words and names that are the same in English.
const SAME = new Set(['ADMIN', 'Browser', 'Python', 'Limits', 'Plan', 'PLAN', 'EDIT', 'Tavily', 'STARTTLS', 'Engine', 'Status',
  // The names of the plans (api/plans.php).
  'Free', 'Go', 'Plus', 'Pro',
  // 0.9.12: the lore sources and chunks in js/admin.js (its check had read them as a comment before).
  'CHUNKS', '// CHUNK',
  // 0.9.58: the first line of a PEM certificate, the placeholder of the issuer field and what its check looks for.
  '-----BEGIN CERTIFICATE-----']);
const FILES = ['js/admin.js', 'js/coreui-admin-legal.js', 'js/coreui-uninstall-admin.js', 'js/coreui-image-ab.js', 'js/coreui-image-samples.js', 'js/coreui-voice-samples.js',
  'js/coreui-admin-websearch.js', 'js/coreui-admin-mail.js', 'js/coreui-admin-deep-research.js', 'js/coreui-admin-browser-tasks.js',
  // 0.9.54: the team bridge card, its shared texts and the team bridge page (team.html).
  'js/coreui-admin-team-bridge.js', 'js/coreui-team-bridge-texts.js', 'js/coreui-team-bridge.js', 'js/coreui-admin-personal-tci.js',
  // 0.9.57: the connect page of the team bridge's OAuth sign-in (connect.html).
  'js/coreui-team-connect.js'];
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
if (process.env.LIST) { console.log(misses.join('\n')); console.log(misses.length + ' missing'); process.exit(0); }
assert.deepEqual(misses, [], 'German left in Admin Core:\n' + misses.join('\n'));
assert.deepEqual(Object.keys(PARTS).filter(part => !usedParts.has(part)), [], 'PARTS no file holds any more');
assert.deepEqual(Object.keys(NOT_SHOWN).filter(text => !usedNotShown.has(text)), [], 'NOT_SHOWN no file holds any more');

// --- Whole texts, word for word ----------------------------------------------------------------
const EXPECT = [
  ['Übersicht', 'Overview'],
  ['Benutzer', 'Users'],
  ['Protokoll', 'Log'],
  ['AKTUALISIEREN', 'REFRESH'],
  ['INAKTIV', 'INACTIVE'],
  ['AKTIV BIS ZUR DEAKTIVIERUNG', 'ACTIVE UNTIL DISABLED'],
  ['AKTIV: noch 4:05', 'ACTIVE: 4:05 left'],
  ['Klassisch: zentrierte Karte, Studio-Logo und ursprünglicher Hintergrund.', 'Classic: centred card, studio logo and original background.'],
  ['Standard: Begrüßung nach Tageszeit und Name.', 'Default: greeting by time of day and name.'],
  ['3 registrierte Anmeldungen beendet. Ältere Sitzungen sind ebenfalls ungültig.', '3 registered logins ended. Older sessions are no longer valid either.'],
  ['1 registrierte Anmeldungen beendet. Ältere Sitzungen sind ebenfalls ungültig.', '1 registered login ended. Older sessions are no longer valid either.'],
  ['INHABER', 'OWNER'],
  ['ohne E-Mail', 'no email'],
  ['FREIGABEN (2)', 'ACCESS (2)'],
  ['FREIGABEN SPEICHERN', 'SAVE ACCESS'],
  ['(extern)', '(external)'],
  [' (extern)', ' (external)'],
  ['Bilder (global aus)', 'Images (off globally)'],
  ['Plus: Websuche, Browser, Python, Bilder; 200 Nachrichten pro Tag; Kontextfenster bis 128K.',
    'Plus: Web search, Browser, Python, Images; 200 messages per day; context window up to 128K.'],
  ['Free: keine Werkzeuge; Nachrichten ohne Grenze; größtes Kontextfenster.', 'Free: no tools; no message limit; largest context window.'],
  ['Konto 7: 1 Nachrichten pro Tag, Kontextfenster bis 1M, Speicher 2,5 GB.', 'Account 7: 1 message per day, context window up to 1M, storage 2.5 GB.'],
  ['Konto 7: gesperrt: Websuche, Bilder.', 'Account 7: locked: Web search, Images.'],
  ['Belegt: 1,25 GB. Leer: Standard aller Konten. 0: ohne Grenze.', 'Used: 1.25 GB. Empty: the default of all accounts. 0: no limit.'],
  ['Konto 7: Plan Plus übernommen, Werkzeuge und Limits gesetzt.', 'Account 7: plan Plus applied, tools and limits set.'],
  [DELETE_NOTE, 'Deleted are all chats with messages, attachments and files, uploaded knowledge, your CoreAI\'s memories of this account, profile and '
    + 'avatars, settings, Core access and all logins. This cannot be undone. Audit records retain the account number, role and recorded actions without names or email.'],
  ['Fremde Cores außerhalb von CoreAI und externe Cores für Konto 7. Die Cores der TCI brauchen keine Freigabe.',
    'Cores from outside CoreAI and external Cores for account 7. The Cores of the TCI need no access.'],
  ['Memory #12 wirklich löschen?', 'Really delete memory #12?'],
  ['Protokoll geleert: 1 sichtbare Zeilen.', 'Log cleared: 1 visible line.'],
  ['KEINE PROTOKOLLZEILEN', 'NO LOG LINES'],
  ['PROTOKOLL WIRD GELADEN...', 'LOADING THE LOG...'],
  ['Aus. Alle Konten nutzen ihre lokalen Cores. Zum Einschalten fehlt noch: ' + MISSING + '.',
    'Off. All accounts use their local Cores. Still missing to switch it on: base URL missing, API key missing (paste it in the API KEY field), '
    + 'no external Core on offer yet (LOAD CORES FROM THE PROVIDER or add one by hand).'],
  ['Der Anbieter lehnt den Schlüssel ab. (HTTP 401, 88 ms) Anbieter: Invalid API key', 'The provider refuses the key. (HTTP 401, 88 ms) Provider: Invalid API key'],
  ['Verbindung steht; der Anbieter listet 40 Cores. Noch kein externer Core angeboten.', 'Connected; the provider lists 40 Cores. No external Core on offer yet.'],
  ['Benutzer: csrf_failed', 'Users: csrf_failed'],
  ['Externer Adapter: HTTP_500', 'External adapter: HTTP_500'],
  ['Aktiv: ' + USAGE + '. ' + ACCOUNT, 'Active: 12 of 1,000 requests in the last 31 days. Tavily plan Researcher, usage according to Tavily 12 of 1,000, '
    + 'no pay-as-you-go (checked on 07/12/2026, 09:15).'],
  ['Aktiv: ' + USAGE + '. kein Pay-as-you-go (geprüft am ' + WHEN + ').', 'Active: 12 of 1,000 requests in the last 31 days. No pay-as-you-go (checked on 07/12/2026, 09:15).'],
  ['Die Ollama-Websuche meldet zu viele Anfragen. Pause bis 08.12.2026, 10:00 Uhr. ' + USAGE + '.',
    'Ollama web search reports too many requests. Paused until 08/12/2026, 10:00. 12 of 1,000 requests in the last 31 days.'],
  ['Antwort des Dienstes: HTTP 402 (Zahlung erforderlich).', 'Answer from the service: HTTP 402 (payment required).'],
  ['Eingerichtet: smtp.example.com:587, STARTTLS, Anmeldung als coreai@example.com. Gespeichert am ' + WHEN + '.',
    'Set up: smtp.example.com:587, STARTTLS, signing in as coreai@example.com. Saved on 07/12/2026, 09:15.'],
  ['Eingerichtet: mail.example.net:25, ohne Verschlüsselung, ohne Anmeldung.', 'Set up: mail.example.net:25, without encryption, without signing in.'],
  ['Bildberechnung läuft · Phase: Bild berechnen, Schritt 3/8 · Encoder: Qwen3 · Laufzeit: 81.4 s · RAM-Spitze: 7,8 GiB',
    'Image calculation running · Phase: Computing the image, step 3/8 · Encoder: Qwen3 · Run time: 81.4 s · RAM peak: 7.8 GiB'],
  ['Phase: Gewichte laden', 'Phase: Loading weights'],
  ['Lauf vom ' + WHEN + ': 9 von 10 Bildern erzeugt, 1 Fehler (siehe report.md).', 'Run of 07/12/2026, 09:15: 9 of 10 images created, 1 error (see report.md).'],
  ['Lauf vom ' + WHEN + ': 12 von 12 Stimmen gesprochen, Hörproben mit 1 Kernen.', 'Run of 07/12/2026, 09:15: 12 of 12 voices spoke, samples with 1 CPU core.'],
  [WHEN + ' (9 von 10)', '07/12/2026, 09:15 (9 of 10)'],
  ['1.234 s gesamt, Schritte 1.100 s', '1,234 s in total, steps 1,100 s'],
  ['1.234 s', '1,234 s'],
  ['7,8 GB', '7.8 GB'],
  ['Laden 12,4 s, Text 3,1 s, Schritte 790,2 s, Dekodieren 4,0 s, RAM 7,8 GB', 'Load 12.4 s, text 3.1 s, steps 790.2 s, decode 4.0 s, RAM 7.8 GB'],
  ['Satz 3 fehlt', 'Sentence 3 missing'],
  ['LADEN', 'LOAD'],
  ['Engines, Kerne und Ladezeiten', 'Engines, CPU cores and load times'],
  ['ZUR BESTÄTIGUNG COREAI ENTFERNEN EINGEBEN', 'TYPE COREAI ENTFERNEN TO CONFIRM'],
  // 0.8.92: "Benutzer &gt; Limits" in the page; a bare ">" cut the text in two.
  ['Gilt sofort für alle Konten außer dem Inhaber: Uploads und Bilder von Mara. Leer oder 0 heißt ohne Grenze. Einzelne Konten können unter Benutzer > Limits abweichen.',
    'Applies at once to every account except the owner: uploads and images from Mara. Empty or 0 means no limit. Single accounts can differ under Users > Limits.']
];
for (const [source, shown] of EXPECT) assert.equal(en(source), shown, JSON.stringify(source));
// The SMTP form says "BENUTZER" for the user name of the mail server, not for the accounts.
assert.equal(ui.translate('BENUTZER', 'en', 'mail'), 'USERNAME');
assert.equal(en('BENUTZER'), 'USERS');
assert.ok(page.includes('<form class="admin-form mail-form" id="mailForm" data-ui-context="mail" novalidate>'), 'the SMTP form has its context');
// Figures of the voice and image samples stand in elements with data-ui-context="number".
assert.equal(ui.translate('0,41', 'en', 'number'), '0.41');
assert.equal(ui.translate('1.234', 'en', 'number'), '1,234');
const imageSamples = read('js/coreui-image-samples.js');
const voiceSamples = read('js/coreui-voice-samples.js');
assert.match(imageSamples, /var metrics = el\('div', 'tts-metrics'\);\s+metrics\.setAttribute\('data-ui-context', 'number'\);/);
assert.match(voiceSamples, /var metrics = el\('div', 'tts-metrics'\);\s+metrics\.setAttribute\('data-ui-context', 'number'\);/);
assert.match(voiceSamples, /var table = el\('table', 'tts-table'\);\s+table\.setAttribute\('data-ui-context', 'number'\);/);

// --- What people wrote and what a test run recorded stay as written ----------------------------------
for (const [source, shown] of [
  ['Konto Jörg Müller (jörg@example.com) endgültig löschen?', 'Delete the account Jörg Müller (jörg@example.com) for good?'],
  ['Bestätigung: jörg@example.com', 'Confirmation: jörg@example.com'],
  ['Fremde Cores außerhalb von CoreAI und externe Cores für Jörg Müller. Die Cores der TCI brauchen keine Freigabe.',
    'Cores from outside CoreAI and external Cores for Jörg Müller. The Cores of the TCI need no access.'],
  ['Konto 7: Name und E-Mail gespeichert. Anmeldung ab jetzt mit jörg@müller.example.', 'Account 7: Name and email saved. From now on sign in with jörg@müller.example.'],
  ['Kontextfenster für größe-test (Betreiberangabe)', 'Context window for größe-test (operator value)'],
  ['Bereit: Mein Anbieter mit 2 externen Cores. Sie stehen im Core-Menü des Chats unter EXTERNE CORES (der Inhaber sieht alle, andere Konten ihre Freigaben).',
    'Ready: Mein Anbieter with 2 external Cores. They are in the chat\'s Core menu under EXTERNAL CORES (the owner sees all of them, other accounts the ones granted to them).'],
  ['Konto 7: Plan Plus übernommen, Werkzeuge und Limits gesetzt.', 'Account 7: plan Plus applied, tools and limits set.'],
  ['Testmail an jörg@müller.example gesendet. Bitte Posteingang und Spam-Ordner prüfen.', 'Test mail sent to jörg@müller.example. Please check the inbox and the spam folder.'],
  ['Z-Image-Turbo (6B, Q8_0), Gesicht nach Referenz · 512 × 512 in voller Größe öffnen', 'Open Z-Image-Turbo (6B, Q8_0), Gesicht nach Referenz · 512 × 512 in full size'],
  ['Piper, Kerstin (low, 16 kHz), Satz 1 abspielen: Begrüßung', 'Play Piper, Kerstin (low, 16 kHz), sentence 1: Begrüßung'],
  ['Heute ist Montag, der 7. Dezember. (3,2 s, Echtzeitfaktor 0,41)', 'Heute ist Montag, der 7. Dezember. (3.2 s, real-time factor 0.41)'],
  ['Gesprochen als: neun Uhr fünfzehn', 'Spoken as: neun Uhr fünfzehn']
]) assert.equal(en(source), shown, 'kept as written: ' + source);
// The marks in the code: the engine leaves [data-no-translate] alone (js/coreui-ui-language.js).
assert.match(read('js/coreui-ui-language.js'), /'\[data-no-translate\]'/, 'the engine skips what is marked as written');
const WRITTEN = /function written\(tag, className, text\) \{\s+var node = el\(tag, className, text\);\s+node\.setAttribute\('data-no-translate', ''\);\s+return node;\s+\}/;
const admin = read('js/admin.js');
assert.match(admin, WRITTEN, 'js/admin.js marks what was written');
assert.ok(!admin.includes('operationText'), 'Admin Core keeps no texts of its own per language; the English file translates them');
for (const mark of [
  /welcome\.appendChild\(greeting \? written\('span', '', greeting\) : document\.createTextNode\('Standard: Begrüßung nach Tageszeit und Name\.'\)\);/, // the owner's greeting
  /preview\.appendChild\(written\('span', '', document\.getElementById\('systemNoticeText'\)\.value\)\);/,     // the owner's notice
  /identity\.appendChild\(data\.username \? written\('span', '', data\.username\) : el\('span', '', 'ADMIN'\)\);/, // who is signed in
  /account\.appendChild\(shownName \? written\('strong', '', shownName\) : el\('strong', '', 'ohne E-Mail'\)\);/,   // an account
  /account\.appendChild\(written\('small', '', \(user\.username \|\| ''\) \+ \(user\.character_name/,
  /if \(user\.banned_reason\) until\.setAttribute\('data-no-translate', ''\);/,                              // why an account is banned
  /label\.appendChild\(written\('code', '', accountName\(user\)\)\);/,                                       // the confirmation
  /label\.appendChild\(written\('span', '', external \? name\.replace\(\/\^extern:\/i, ''\) : name\)\);\s+if \(external\) label\.appendChild\(document\.createTextNode\(' \(extern\)'\)\);/,
  /body\.appendChild\(written\('p', '', item\.fact \|\| ''\)\);/,                                             // a memory
  /sourceBox\.appendChild\(written\('span', 'lore-source', source\.source/,                                    // lore
  /var option = written\('option', '', source\.source\);/,
  /body\.appendChild\(written\('p', '', item\.chunk_text \|\| ''\)\);/,
  /body\.appendChild\(written\('p', '', item\.action_name/,                                                   // the audit
  /body\.appendChild\(written\('small', '', \(item\.actor/,
  /label\.appendChild\(written\('span', '', name\)\);\s+if \(ticked && providerModels/                          // a Core of the provider
]) assert.match(admin, mark, String(mark));
// The log: the lines stay as the server wrote them; only CoreAI's own note in their place is translated.
assert.match(admin, /if \(lines\) out\.removeAttribute\('data-ui-status'\); else out\.setAttribute\('data-ui-status', ''\);/);
assert.ok(page.includes('<pre class="log-output" id="logOutput" data-ui-status>PROTOKOLL WIRD GELADEN...</pre>'));
// The test runs: names, origins, licences, captions, prompts and sentences as the run recorded them.
assert.match(imageSamples, WRITTEN, 'js/coreui-image-samples.js marks what the run recorded');
for (const mark of [/name\.appendChild\(written\('strong', '', group\.label\)\);/, /figcaption\.appendChild\(written\('b', '', caption\)\);/,
  /if \(group\.origin\) row\.appendChild\(written\('p', 'tts-note', group\.origin\)\);/, /var item = written\('li'\);\s+item\.appendChild\(el\('b', '', group\.label/,
  /box\.appendChild\(written\('p', 'tts-engine-note', 'stable-diffusion\.cpp '/, /var item = written\('li'\);\s+item\.lang = 'en';/]) {
  assert.match(imageSamples, mark, String(mark));
}
assert.match(voiceSamples, WRITTEN, 'js/coreui-voice-samples.js marks what the run recorded');
for (const mark of [/name\.appendChild\(written\('strong', '', voice\.label\)\);/, /name\.appendChild\(written\('small', '', \[voice\.gender, voice\.model\]/,
  /license\.appendChild\(written\('dd', '', pair\[1\]\)\);/, /if \(voice\.note\) row\.appendChild\(written\('p', 'tts-note', voice\.note\)\);/,
  /tr\.appendChild\(index === 0 \? written\('td', '', cell\) : el\('td', '', cell\)\);/, /box\.appendChild\(written\('p', 'tts-engine-note', group\.engine_label/,
  /item\.appendChild\(written\('b', '', sentence\.topic \+ ': '\)\);/, /item\.appendChild\(written\('span', '', sentence\.text\)\);/]) {
  assert.match(voiceSamples, mark, String(mark));
}
// The commands that start a test run, and the owner's notice on every page.
for (const script of ['tts-spike.sh', 'image-spike.sh']) assert.ok(page.includes('<code translate="no">sudo bash /opt/ember-coreui/scripts/' + script + '</code>'), script);
assert.match(read('js/coreui-shell.js'), /ticker\.setAttribute\('data-no-translate', ''\);/, 'the system notice stays as the owner wrote it');
// The phrase that confirms removing CoreAI stays German: the page and the server compare it.
assert.match(read('js/coreui-uninstall-admin.js'), /if \(phrase\.value !== 'COREAI ENTFERNEN' \|\| !password\.value\) \{/);
assert.ok(page.includes('placeholder="COREAI ENTFERNEN"'), 'the field shows the phrase to type');

// --- German stays German -----------------------------------------------------------------------
for (const source of ['Übersicht', 'AKTIV: noch 4:05', DELETE_NOTE, 'Konto 7: gesperrt: Websuche, Bilder.', 'Aktiv: ' + USAGE + '. ' + ACCOUNT, RUNS[0],
  'Belegt: 1,25 GB. Leer: Standard aller Konten. 0: ohne Grenze.']) {
  assert.equal(ui.translate(source, 'de'), source);
}
assert.equal(ui.translate('BENUTZER', 'de', 'mail'), 'BENUTZER');
assert.equal(ui.translate('0,41', 'de', 'number'), '0,41', 'German keeps its figures');

console.log('CoreAI Admin Core in English: ' + htmlChecked + ' page texts and ' + checked + ' German texts in ' + FILES.length + ' files, '
  + Object.keys(PARTS).length + ' built texts, ' + Object.keys(NOT_SHOWN).length + ' never shown, German figures and dates the English way, '
  + 'what people wrote and what a test run recorded kept, the confirmation phrase and German kept OK');
