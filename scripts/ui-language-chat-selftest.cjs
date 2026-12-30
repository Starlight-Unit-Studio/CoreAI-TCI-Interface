'use strict';
// CoreAI 0.8.85: the chat page completely in English, without a browser.
// Every German text in the modules of app.html that no earlier test reads text by text (the chat
// logic, the project page and its file editor, the chat menus and dialogs, the shortcuts, the
// research, voice and composer modules) has an English text. A text the code builds from parts (a
// name, a number, a path put in) is listed in PARTS below with examples of the whole text, which
// then have to translate with no German left. A German text the page never shows (a code, a
// file name, a mark sent to the server) is listed in NOT_SHOWN with the reason. A word that is the
// same in English (Chat, Port) is listed in SAME. A new German text in one of these files without
// an English text fails here.
// Also checked: Sichern is Commit in the project files (data-ui-context="files") and Back up in
// the update window, German numbers the English way, what people wrote (file names, paths,
// commands, version descriptions, working state names) left as written, and German staying German.
// The project file editor itself is checked in a browser by scripts/ui-language-chat-ui-selftest.cjs.
//   node scripts/ui-language-chat-selftest.cjs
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
const en = (text, where) => ui.translate(text, 'en', where);
const GERMAN = /[äöüÄÖÜß„]|\b(?:und|oder|der|die|das|den|dem|des|nicht|mit|für|ist|sind|ein|eine|einen|ich|wird|wurde|werden|noch|auch|bei|zu|vom|von|im|nach|kein|keine|Datei|Dateien|Bild|Fehler|gestartet|fehlgeschlagen|gespeichert|gesichert|gelöscht|geändert|entfernt|bereit|Projekt|Stand|Arbeitsstand|Arbeitsstände|Arbeitsumgebung|Ausgabe|Eingabe|Befehl|Prozess|Prozesse|Läuft|Beendet|Sichern|Speichern|Verlauf|Vorschau|Zeile|Zeilen|Konflikt|Konflikte|Fassung|Zusammenführen|Zusammenführung|Änderungen|ungesichert|ungesicherte|Wiederherstellen|Vergleichen|Umbenennen|Löschen|Anlegen|Abbrechen|Schließen|Senden|Starten|Suche|Nachricht|Nachrichten|Anhang|Erinnerungen|heute|gestern|Sekunden|Minuten|aktiv|neu|automatisch|Fehlerausgabe)\b/;
const misses = [];
function english(source, where, ctx) {
  const shown = en(source, ctx);
  if (shown === source || GERMAN.test(shown)) misses.push(where + ': ' + JSON.stringify(source) + ' -> ' + JSON.stringify(shown));
  return shown;
}

// --- Which strings count as German text -------------------------------------------------------
const STOP = new Set(('der die das den dem des und nicht mit für ist ein eine einen einem einer wird kein keine keinen noch '
  + 'oder von zu zum zur im in auf bei als nach aus dein deine deinen deiner deinem ich wurde werden kann können bitte hier jetzt '
  + 'gerade alle alles schon erst nur auch sich sie du dich dir wir uns ihr es mehr weiter wieder ohne über unter vor seit bis neu '
  + 'neue neuer neues neuen erneut wie was wer wo wann warum dieser diese dieses diesen hat haben sind war wäre soll sollte muss '
  + 'musst geht läuft fertig fehlgeschlagen gespeichert gelöscht abbrechen speichern löschen schließen senden öffnen anzeigen '
  + 'ausblenden einblenden hinzufügen entfernen bearbeiten umbenennen kopieren kopiert herunterladen hochladen teilen suchen suche '
  + 'lädt laden wird datei dateien bild bilder projekt projekte chat chats antwort antworten nachricht nachrichten fehler stimme '
  + 'sprache einstellungen anmelden abmelden zurück ja nein aktiv aktuell heute gestern stunden minuten sekunden tage woche '
  + 'verbindung verbinden prüfen geprüft gestartet beendet ausgewählt auswählen wählen installiert installieren stufe stufen '
  + 'lizenz sichern neustart wiederholen später unbekannt '
  // Words of the project file editor and the chat dialogs the lists above do not catch.
  + 'stand stände arbeitsstand arbeitsstände arbeitsumgebung ausführen prozesse prozess beenden starten vorschau verlauf '
  + 'versionen vergleichen wiederherstellen zusammenführen zusammengeführt anlegen wechseln ausgabe eingabe befehl umgebung '
  + 'zurücksetzen gewählt angelegt bearbeitet umbenannt wechseln').split(' '));
const SUFFIX = /^[A-ZÄÖÜ][a-zäöüß]+(?:ung|ungen|keit|heit|lich|isch|iert|ieren|schaft|nis|tät|chen|lung)$/;
const german = text => /[äöüÄÖÜß]/.test(text)
  // 0.8.89: a German verb in -ieren ("Eingabefeld fokussieren" was missed without it).
  || /\b[a-zäöüß]{3,}ieren\b/.test(text)
  || (text.match(/[A-Za-zÄÖÜäöüß]+/g) || []).some(word => STOP.has(word.toLowerCase()) || SUFFIX.test(word));
// Class names, selectors, codes and paths ("chat-dialog-box", "[data-chat-close]", "chat_lock_status",
// "/chat.php"): words joined by signs with no space, or a list of class names.
const CODE = /^(?:[a-z0-9]+(?:[-_:.\/][a-z0-9]+)+|[.#:\[][\w\s.#:\[\]="'>*()-]*|\/[\w.\/?=&-]+|[a-z0-9]+(?:-[a-z0-9]+)+(?: [a-z0-9]+(?:-[a-z0-9]+)+)+)$/;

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
    // A tag starts with a letter, "/" or "!" ("<<<<<<<" is a conflict marker in a sentence); a literal may end inside one.
    const TAG = /<[a-z\/!][^>]*(?:>|$)/gi;
    const parts = /<[a-z\/!][^>]*(?:>|$)/i.test(value)
      ? [...value.matchAll(/(?:title|aria-label|placeholder|alt)="([^"]+)"/g)].map(x => x[1]).concat(value.split(TAG))
      : [value];
    for (const part of parts) {
      const text = part.replace(/\s+/g, ' ').trim();
      if (!/[A-Za-zÄÖÜäöüß]{2}/.test(text) || !german(text) || CODE.test(text)) continue;
      if (/^\s*(?:SELECT|INSERT|UPDATE|DELETE)\b/.test(text)) continue; // SQL
      out.push({file, line, text});
    }
  }
  return out;
}

// A fragment → examples of the whole text it is part of, or the fragment whose examples hold it.
const DELETED = ['Sitzung endgültig gelöscht. 12 Nachrichten und 2 Browser-Jobs wurden aus der Datenbank entfernt.'
  + ' Hinweis: 1 Datei(en) konnten nicht entfernt werden; bitte den Server-Preflight prüfen.',
  'Sitzung endgültig gelöscht. 0 Nachrichten und 0 Browser-Jobs wurden aus der Datenbank entfernt.'];
const PARTS = {
  // js/console-app.js: the chat logic.
  'ist eine KI und kann Fehler machen. Bricht ein Lauf ab, tippe unter der Antwort auf ↻.': ['Mara ist eine KI und kann Fehler machen. Bricht ein Lauf ab, tippe unter der Antwort auf ↻.'],
  'Nachricht an': ['Nachricht an Mara…', 'Nachricht an CoreAI…'],
  '" archivieren? Der Verlauf bleibt erhalten.': ['Sitzung "Reiseplanung" archivieren? Der Verlauf bleibt erhalten.'],
  '" endgültig löschen? Nachrichten, Browser-Recherchen und zugehörige Uploads werden aus CoreAI: TCI Interface entfernt.':
    ['Sitzung "Reiseplanung" endgültig löschen? Nachrichten, Browser-Recherchen und zugehörige Uploads werden aus CoreAI: TCI Interface entfernt.'],
  'Sitzung endgültig gelöscht.': DELETED,
  'Nachrichten und': 'Sitzung endgültig gelöscht.',
  'Browser-Jobs wurden aus der Datenbank entfernt.': 'Sitzung endgültig gelöscht.',
  'Datei(en) konnten nicht entfernt werden; bitte den Server-Preflight prüfen.': 'Sitzung endgültig gelöscht.',
  'Aktionen für': ['Aktionen für Reiseplanung', 'Aktionen für Chat'],
  'arbeitet in diesem Chat': ['Mara arbeitet in diesem Chat'],
  '⚠ Der Lauf wurde unterbrochen, bevor Mara eine Antwort speichern konnte.': [
    '⚠ Der Lauf wurde unterbrochen, bevor Mara eine Antwort speichern konnte. Bereits gesicherte Dateien bleiben erhalten.',
    '⚠ Der Lauf wurde unterbrochen, bevor Mara eine Antwort speichern konnte. Der Grund steht im Arbeitsweg darüber.'],
  'Bereits gesicherte Dateien bleiben erhalten.': '⚠ Der Lauf wurde unterbrochen, bevor Mara eine Antwort speichern konnte.',
  'Der Grund steht im Arbeitsweg darüber.': '⚠ Der Lauf wurde unterbrochen, bevor Mara eine Antwort speichern konnte.',
  'Der zuletzt bestätigte Verlauf bleibt sichtbar.': ['⚠ Die Verbindung zum Server ist gerade gestört. Der zuletzt bestätigte Verlauf bleibt sichtbar.'],
  'Abzweigen geht nur an einer Antwort von': ['Abzweigen geht nur an einer Antwort von Mara.'],
  'Abgezweigt von „': ['Abgezweigt von „Reiseplanung“', 'Abgezweigt von „Reiseplanung“ (archiviert)'],
  '-Antwort': ['Aktionen fuer Mara-Antwort'],
  'vergrößern': ['Bild vergrößern', 'urlaub.png vergrößern'],
  'entfernen': ['Anhang entfernen', 'urlaub.png entfernen'],
  'anzeigen': ['Bild anzeigen', 'urlaub.png anzeigen'],
  'Upload fehlgeschlagen (': ['Upload fehlgeschlagen (HTTP_500)'],
  'Datei ist zu gross (max.': ['Datei ist zu gross (max. 25 MB).'],
  'Dein Speicher ist voll': ['Dein Speicher ist voll (1,2 GB von 2 GB). Unter Einstellungen > Speicher kannst du Dateien oder Bilder löschen.',
    'Dein Speicher ist voll. Unter Einstellungen > Speicher kannst du Dateien oder Bilder löschen.'],
  '. Unter Einstellungen > Speicher kannst du Dateien oder Bilder löschen.': 'Dein Speicher ist voll',
  'antwortet gerade… Anhaenge bitte danach.': ['⌛ Mara antwortet gerade… Anhaenge bitte danach.'],
  '⚠ Pro Nachricht sind maximal': ['⚠ Pro Nachricht sind maximal 10 Dateien möglich.'],
  'Dateien möglich.': '⚠ Pro Nachricht sind maximal',
  'ältere Nachrichten sind zusammengefasst und im Archiv.': ['12 ältere Nachrichten sind zusammengefasst und im Archiv.'],
  'Noch nichts zusammengefasst: der Chat passt in das Kontextfenster von': ['Noch nichts zusammengefasst: der Chat passt in das Kontextfenster von Mara.'],
  'fasst den älteren Verlauf zusammen … auf dem Prozessor kann das eine Minute dauern.':
    ['Mara fasst den älteren Verlauf zusammen … auf dem Prozessor kann das eine Minute dauern.'],
  'Chat komprimiert:': ['Chat komprimiert: 12 ältere Nachrichten zusammengefasst, insgesamt 40. Die Mitschrift liegt im Archiv (.md).'],
  'ältere Nachrichten zusammengefasst, insgesamt': 'Chat komprimiert:',
  'Noch nichts zu komprimieren: alles passt in das Kontextfenster von': ['Noch nichts zu komprimieren: alles passt in das Kontextfenster von Mara.'],
  'Wieder möglich ab': ['⚠ Dein Tageslimit an Nachrichten ist erreicht. Wieder möglich ab Mo., 14:30.'],
  'noch': ['noch 2:05'],
  'fragt nach einem Bestätigungscode.': ['github.com fragt nach einem Bestätigungscode.', 'Die Seite fragt nach einem Bestätigungscode.'],
  'möchte einen Passkey.': ['github.com möchte einen Passkey.'],
  'möchte prüfen, ob hier ein Mensch ist.': ['github.com möchte prüfen, ob hier ein Mensch ist.'],
  'Dieser Eintrag gehört nicht zu': ['Dieser Eintrag gehört nicht zu github.com.', 'Dieser Eintrag gehört nicht zu dieser Seite.'],
  'Browser von': ['Browser von Mara'],
  'macht ohne Anmeldung weiter …': ['Mara macht ohne Anmeldung weiter …'],
  'macht ohne diese Prüfung weiter …': ['Mara macht ohne diese Prüfung weiter …'],
  'Bei': ['Bei github.com anmelden'],
  'anmelden': 'Bei',
  'Das ist dein CoreAI-Passwort. Soll es wirklich an': ['Das ist dein CoreAI-Passwort. Soll es wirklich an github.com gehen?',
    'Das ist dein CoreAI-Passwort. Soll es wirklich an diese Seite gehen?'],
  'Den aktuellen Code von „': ['Den aktuellen Code von „GitHub private“ in die Seite tippen? Klicke vorher in das Code-Feld.'],
  '“ in die Seite tippen? Klicke vorher in das Code-Feld.': 'Den aktuellen Code von „',
  'Anmeldung bei': ['Anmeldung bei github.com mit „GitHub private“ ausfüllen? Die Werte gehen verschlüsselt direkt an den Browser.'],
  'mit „': 'Anmeldung bei',
  '“ ausfüllen? Die Werte gehen verschlüsselt direkt an den Browser.': 'Anmeldung bei',
  'Suche Einträge für': ['Suche Einträge für github.com …'],
  'Keine Einträge für': ['Keine Einträge für github.com.'],
  'überlegt': ['Mara überlegt'],
  'WARTET AUF': ['WARTET AUF MARA'],
  'ist noch beschäftigt, die Recherche startet gleich.': ['Mara ist noch beschäftigt, die Recherche startet gleich.'],
  'Aktuelle Ansicht im Browser von': ['Aktuelle Ansicht im Browser von Mara'],
  'Verschlüsselt direkt an den Browser.': ['Verschlüsselt direkt an den Browser. Mara liest nicht mit.'],
  'liest nicht mit.': 'Verschlüsselt direkt an den Browser.',
  'wartet und liest nicht mit.': ['Mara wartet und liest nicht mit.'],
  'GAST · NOCH': ['GAST · NOCH 3 VON 10 NACHRICHTEN'],
  'VON': 'GAST · NOCH',
  '⚠ Charakter-Load fehlgeschlagen:': ['⚠ Charakter-Load fehlgeschlagen: HTTP 500', '⚠ Charakter-Load fehlgeschlagen: storage.php Fehler'],
  // 0.9.64: the personal TCI (js/console-app.js, js/coreui-personal-tci.js); its name stays as written.
  'Schreibe eine Nachricht an': ['Schreibe eine Nachricht an Nova…', 'Schreibe eine Nachricht an deine TCI…'],
  'deine TCI': 'Schreibe eine Nachricht an',
  'ist pausiert. Setze sie fort, um ihr wieder zu schreiben.': ['\u26a0 Nova ist pausiert. Setze sie fort, um ihr wieder zu schreiben.',
    '\u26a0 Deine TCI ist pausiert. Setze sie fort, um ihr wieder zu schreiben.'],
  'ist pausiert und nimmt keine neuen Nachrichten an. Über das Menü setzt du sie fort.':
    ['Nova ist pausiert und nimmt keine neuen Nachrichten an. Über das Menü setzt du sie fort.'],
  'Ich bin': ['Ich bin Nova, deine persönliche TCI. Schreib mir, womit ich dir helfen kann.'],
  ', deine persönliche TCI. Schreib mir, womit ich dir helfen kann.': 'Ich bin',
  'Menü von': ['Menü von Nova'],
  'Deine TCI': ['Deine TCI Nova ist pausiert.', 'Deine TCI Nova arbeitet wieder.', 'Deine TCI Nova wurde gelöscht. Eine neue, leere TCI ist da.'],
  'ist pausiert.': 'Deine TCI',
  'arbeitet wieder.': 'Deine TCI',
  // 0.9.65: after a deletion a new, empty TCI named TCI is there.
  'wurde gelöscht. Eine neue, leere TCI ist da.': 'Deine TCI',
  'ist jetzt dein Startbildschirm.': ['Nova ist jetzt dein Startbildschirm.'],
  'wird mit allen Unterhaltungen, Erinnerungen und dem Bild endgültig gelöscht.':
    ['Nova wird mit allen Unterhaltungen, Erinnerungen und dem Bild endgültig gelöscht. Das lässt sich nicht rückgängig machen. Danach ist eine neue, leere TCI mit dem Namen TCI da. Maras Chats bleiben, wie sie sind.'],
  'Das lässt sich nicht rückgängig machen. Danach ist eine neue, leere TCI mit dem Namen TCI da. Maras Chats bleiben, wie sie sind.': 'wird mit allen Unterhaltungen, Erinnerungen und dem Bild endgültig gelöscht.',
  // 0.9.65: the fixed pet with the name opens the TCI's overview (0.9.67: without a list of conversations).
  'Übersicht von': ['Übersicht von Nova öffnen', 'Übersicht von TCI öffnen'],
  'öffnen': 'Übersicht von',
  'Das hat sich': ['Das hat sich Nova über dich gemerkt. Maras Erinnerungen findest du unter Einstellungen > Memory.'],
  'über dich gemerkt. Maras Erinnerungen findest du unter Einstellungen > Memory.': 'Das hat sich',
  // 0.9.66: the profile page's cards and the personality dialog name the TCI.
  'Persönlichkeit von': ['Persönlichkeit von Nova öffnen'],
  'Gedächtnis von': ['Gedächtnis von Nova öffnen'],
  'Beschreibe in eigenen Worten, wie': ['Beschreibe in eigenen Worten, wie Nova mit dir spricht. Eine Vorlage füllt das Feld, danach kannst du es anpassen.'],
  'mit dir spricht.': 'Beschreibe in eigenen Worten, wie',
  'Eine Vorlage füllt das Feld, danach kannst du es anpassen.': 'Beschreibe in eigenen Worten, wie',
  // 0.9.67: an answer of the TCI that could not be saved names the TCI, and there is no work path to point to.
  'Diese Nachricht wurde nicht bearbeitet;': ['Diese Nachricht wurde nicht bearbeitet; Nova hat noch nicht daran gearbeitet. Du kannst sie erneut senden.'],
  'hat noch nicht daran gearbeitet. Du kannst sie erneut senden.': 'Diese Nachricht wurde nicht bearbeitet;',
  'hat auf deinen Wunsch aufgehört, bevor eine Antwort gespeichert war.': ['Abgebrochen: Nova hat auf deinen Wunsch aufgehört, bevor eine Antwort gespeichert war.'],
  'wurde unterbrochen, bevor eine Antwort gespeichert war. Du kannst die Nachricht erneut senden.':
    ['\u26a0 Nova wurde unterbrochen, bevor eine Antwort gespeichert war. Du kannst die Nachricht erneut senden.'],
  'konnte gerade nicht antworten. Du kannst die Nachricht erneut senden.': ['\u26a0 Nova konnte gerade nicht antworten. Du kannst die Nachricht erneut senden.',
    '\u26a0 TCI konnte gerade nicht antworten. Du kannst die Nachricht erneut senden.'],
  // 0.9.68: how many of its activities the TCI's profile page shows.
  'Hier stehen die': ['Hier stehen die 50 zuletzt aktualisierten von 63 Aktivitäten.'],
  'zuletzt aktualisierten von': 'Hier stehen die',
  // Words several files put together with a name or a number.
  'von': ['Dein Speicher ist voll (1,2 GB von 2 GB). Unter Einstellungen > Speicher kannst du Dateien oder Bilder löschen.',
    'web-recherche · gemeinsam von anna', 'Quelle 1 von 3 wird verarbeitet: notizen.pdf', '2 von 5 Projekten', '2 von 3 gewählt',
    '3 Dateien · 12,4 KB von 10,0 MB'],
  'Das hat nicht geklappt (': ['Das hat nicht geklappt (unbekannter Fehler).', 'Das hat nicht geklappt (vcs_locked).'],
  'unbekannter Fehler': ['Das hat nicht geklappt (unbekannter Fehler).', 'Aktion fehlgeschlagen: unbekannter Fehler'],
  'Vorschau von': ['Vorschau von foto.png', 'Vorschau von index.html'],
  // The smaller modules of the chat page.
  'Scrollbare Markdown-Vorschau:': ['Scrollbare Markdown-Vorschau: notizen.md'],
  '· wechselt mit der nächsten Anfrage': ['8.192 Tokens · wechselt mit der nächsten Anfrage'],
  'weitere wählt deine CoreAI selbst': ['Skills: Werkzeuge (Pflicht), 12 weitere wählt deine CoreAI selbst'],
  'Fertiges Bild': ['Fertiges Bild 2 im Betrachter öffnen', 'Fertiges Bild 2'],
  'im Betrachter öffnen': 'Fertiges Bild',
  'Der Server meldet einen Fehler (HTTP': ['Der Server meldet einen Fehler (HTTP 502).'],
  'Der Server konnte den Verlauf nicht liefern': ['Der Server konnte den Verlauf nicht liefern (bad_state).', 'Der Server konnte den Verlauf nicht liefern.'],
  'Sie liegt unter Einstellungen > Stimme > Zuletzt verwendete Aufnahmen.': [
    'Die Stimmsequenz ließ sich nicht senden. Sie liegt unter Einstellungen > Stimme > Zuletzt verwendete Aufnahmen.',
    'Es sind schon zehn Anhänge ausgewählt. Bitte erst einen entfernen. Sie liegt unter Einstellungen > Stimme > Zuletzt verwendete Aufnahmen.'],
  'startet in': ['startet in 12 Sekunden'],
  'Sekunden': 'startet in',
  'Suchvorgänge': ['3 Suchvorgänge', '1.234 Suchvorgänge'],
  'Recherche abgeschlossen in': ['Recherche abgeschlossen in 4 Min. · 12 Quellenangaben · 8 Suchen'],
  'Nicht belegbare Recherche aus': ['Nicht belegbare Recherche aus 45 Sek. · 0 Quellenangaben · 1 Suche'],
  'Suche': 'Nicht belegbare Recherche aus',
  'Aktivität ·': ['Aktivität · 4 Min.', 'Aktivität · 1 Std. 5 Min.'],
  // 0.9.69: the decisions in an activity and the website permissions of the Freigaben area.
  'Darf ich auf': ['Darf ich auf shop.example etwas ändern?', 'Darf ich auf dieser Seite etwas ändern?'],
  'etwas ändern?': 'Darf ich auf',
  'Widerrufen. Auf': ['Widerrufen. Auf shop.example ändere ich nichts mehr.', 'Widerrufen. Auf dieser Website ändere ich nichts mehr.'],
  'dieser Website': 'Widerrufen. Auf',
  'ändere ich nichts mehr.': 'Widerrufen. Auf',
  // The search words are Mara's own and stay as she wrote them.
  'Suche:': ['Suche: ollama web search api'],
  'mehr': ['3 mehr'],
  'hat geantwortet': ['Mara hat geantwortet'],
  'Schon belegt: „': ['Schon belegt: „Neuer Chat“. Ändere zuerst dort die Tasten.'],
  '“. Ändere zuerst dort die Tasten.': 'Schon belegt: „',
  'Kombiniere die Taste mit': ['Kombiniere die Taste mit Strg, Alt oder Win, sonst stört das Kürzel beim Schreiben.',
    'Kombiniere die Taste mit ⌘, Alt oder ⌃, sonst stört das Kürzel beim Schreiben.'],
  ', Alt oder': 'Kombiniere die Taste mit',
  ', sonst stört das Kürzel beim Schreiben.': 'Kombiniere die Taste mit',
  '· LANGER TEXT ALS .MD': ['SENDEN ÜBER DEN KNOPF · ENTER ZEILENUMBRUCH · LANGER TEXT ALS .MD',
    'ENTER SENDEN · SHIFT+ENTER ZEILENUMBRUCH · LANGER TEXT ALS .MD', 'STRG+ENTER SENDEN · ENTER ZEILENUMBRUCH · LANGER TEXT ALS .MD'],
  'SENDEN ÜBER DEN KNOPF · ENTER ZEILENUMBRUCH': '· LANGER TEXT ALS .MD',
  'ENTER SENDEN · SHIFT+ENTER ZEILENUMBRUCH': '· LANGER TEXT ALS .MD',
  'wartet auf Eingabe': ['Pixel: wartet auf Eingabe. Antippen oder verschieben.'],
  'prüft das Ergebnis': ['Pixel: prüft das Ergebnis. Antippen oder verschieben.'],
  'März': ['Dienstag, 3. März 2026', 'März 2026'],
  'heute': ['heute 14:30'],
  'gestern': ['gestern 09:05'],
  ', wird geladen': ['Core gpt-oss:20b, wird geladen. Core auswählen'],
  '. Öffnet die Installation.': ['TCI Core Generator, nicht installiert. Öffnet die Installation.',
    'TCI Core Generator, wird installiert · 40 %. Öffnet die Installation.'],
  '. Stufe auswählen': ['Denken: Mittel. Stufe auswählen', 'Denken: Lädt …. Stufe auswählen'],
  // js/coreui-artifacts.js: files Mara made.
  '“ wurde': ['„bericht.pdf“ wurde am 03.12.2026 gelöscht, weil die Aufbewahrungsfrist abgelaufen war.', '„bericht.pdf“ wurde gelöscht (von dir).'],
  ', weil die Aufbewahrungsfrist abgelaufen war.': '“ wurde',
  'Wird am': ['Wird am 03.12.2026 automatisch gelöscht.'],
  'automatisch gelöscht.': 'Wird am',
  'Bleibt im Projekt „': ['Bleibt im Projekt „Website“.'],
  '“ endgültig löschen? Im Chat bleibt ein Hinweis, dass die Datei gelöscht wurde.': [
    '„bericht.pdf“ endgültig löschen? Im Chat bleibt ein Hinweis, dass die Datei gelöscht wurde.',
    '„bericht.pdf“ endgültig löschen? Im Chat bleibt ein Hinweis, dass die Datei gelöscht wurde. Sie ist als behalten markiert.'],
  'Projektübernahme fehlgeschlagen:': ['Projektübernahme fehlgeschlagen: project_limit'],
  // js/coreui-chat-skills.js, js/coreui-chat-menu.js, js/coreui-chat-lock.js, js/coreui-shortcuts-app.js.
  'aus diesem Chat nehmen': ['Reiseplaner aus diesem Chat nehmen'],
  'Bis zu drei Skills, die Mara in diesem Chat immer nutzt. Gibt es eine Kennung mehrfach,': [
    'Bis zu drei Skills, die Mara in diesem Chat immer nutzt. Gibt es eine Kennung mehrfach, nimmt sie genau die gewählte Fassung. Ohne Auswahl wählt Mara selbst.'],
  'nimmt sie genau die gewählte Fassung. Ohne Auswahl wählt Mara selbst.': 'Bis zu drei Skills, die Mara in diesem Chat immer nutzt. Gibt es eine Kennung mehrfach,',
  'Nicht mehr verfügbar und beim Speichern entfernt:': ['Nicht mehr verfügbar und beim Speichern entfernt: 2 Skills.', 'Nicht mehr verfügbar und beim Speichern entfernt: 1 Skill.'],
  'gewählt': ['2 von 3 gewählt'],
  'Chat als Datei gespeichert:': ['Chat als Datei gespeichert: reise.md'],
  'Auch die': ['Auch die 3 Erinnerungen löschen, die ich mir in diesem Chat gemerkt habe'],
  'Erinnerungen löschen, die ich mir in diesem Chat gemerkt habe': 'Auch die',
  '“ wird mit allen Nachrichten und hochgeladenen Dateien endgültig gelöscht. Das lässt sich nicht rückgängig machen.': [
    '„Reiseplanung“ wird mit allen Nachrichten und hochgeladenen Dateien endgültig gelöscht. Das lässt sich nicht rückgängig machen.'],
  'Chat und': ['Chat und 3 Erinnerungen gelöscht.'],
  'Erinnerungen gelöscht.': 'Chat und',
  'Aktion fehlgeschlagen:': ['Aktion fehlgeschlagen: unbekannter Fehler', 'Aktion fehlgeschlagen: locked'],
  'Kein Chat mit „': ['Kein Chat mit „reise“ im Titel.'],
  '“ im Titel.': 'Kein Chat mit „',
  // js/coreui-projects.js.
  'Projekt öffnen:': ['Projekt öffnen: Website'],
  'Nachrichten': ['12 Nachrichten'],
  'Chat "': ['Chat "Reise" unwiderruflich löschen?', 'Chat "Chat" unwiderruflich löschen?'],
  '" unwiderruflich löschen?': 'Chat "',
  '" aus diesem Projekt löschen?': ['Quelle "notizen.pdf" aus diesem Projekt löschen?'],
  'wird verarbeitet:': ['Quelle 1 von 3 wird verarbeitet: notizen.pdf'],
  'Quelle(n) hinzugefügt.': ['2 Quelle(n) hinzugefügt.'],
  'hochgeladen. Fehler:': ['1 hochgeladen. Fehler: HTTP 500'],
  'Projekt loslösen:': ['Projekt loslösen: Website'],
  '" löschen? Projektquellen und Anweisungen werden gelöscht. Die Chats bleiben erhalten und werden aus dem Projekt gelöst.': [
    'Projekt "Website" löschen? Projektquellen und Anweisungen werden gelöscht. Die Chats bleiben erhalten und werden aus dem Projekt gelöst.'],
  'Chat zu einem Projekt hinzufügen. Nummer wählen oder 0 zum Entfernen: 0. Kein Projekt': [
    'Chat zu einem Projekt hinzufügen. Nummer wählen oder 0 zum Entfernen:\n0. Kein Projekt\n1. Website (Standard)\n2. Reise (isoliert)'],
  // js/coreui-project-files.js: the file editor (translated with data-ui-context="files").
  'Gespeichert als Stand': ['Gespeichert als Stand 4.'],
  'Umbenannt in': ['Umbenannt in src/app.js.'],
  '“ mit seinem ganzen Verlauf löschen? Das lässt sich nicht rückgängig machen.': ['„src/app.js“ mit seinem ganzen Verlauf löschen? Das lässt sich nicht rückgängig machen.'],
  'Ungespeicherte Änderungen verwerfen und Stand': ['Ungespeicherte Änderungen verwerfen und Stand 3 wiederherstellen?'],
  'wiederherstellen?': 'Ungespeicherte Änderungen verwerfen und Stand',
  'Stand': ['Stand 3 ist wiederhergestellt (jetzt Stand 5).', 'Stand 3 (aktuell)', 'Stand 2', 'Stand 2 → aktueller Stand 5'],
  'ist wiederhergestellt (jetzt Stand': 'Stand',
  '→ aktueller Stand': 'Stand',
  '· Stand': ['12,4 KB · Stand 3 · heute 14:05', '12,4 KB · Stand 3 · heute 14:05 · ungespeichert'],
  '· Entwicklungsserver auf Port': ['index.html · Entwicklungsserver auf Port 5173'],
  'Arbeitsumgebung:': ['Arbeitsumgebung: aktiv · mit Systempaketen (root) · 1,2 GB · Pause nach 30 Min ohne Nutzung, gelöscht nach 14 Tagen',
    'Arbeitsumgebung: aktiv · Pause nach 30 Min ohne Nutzung'],
  'Pause nach': 'Arbeitsumgebung:',
  'Min ohne Nutzung': 'Arbeitsumgebung:',
  ', gelöscht nach': 'Arbeitsumgebung:',
  'Arbeitsumgebung zurücksetzen? Alles, was Befehle installiert oder angelegt haben,': [
    'Arbeitsumgebung zurücksetzen? Alles, was Befehle installiert oder angelegt haben, wird gelöscht. Die gespeicherten Projektdateien bleiben.'],
  'wird gelöscht. Die gespeicherten Projektdateien bleiben.': 'Arbeitsumgebung zurücksetzen? Alles, was Befehle installiert oder angelegt haben,',
  'nach': ['Abgebrochen nach 3,4 s.'],
  'Beendet mit Exitcode': ['Beendet mit Exitcode 1'],
  'Im Editor ist eine Änderung an „': ['Im Editor ist eine Änderung an „src/app.js“ noch nicht gespeichert. Ohne sie sichern?'],
  '“ noch nicht gespeichert. Ohne sie sichern?': 'Im Editor ist eine Änderung an „',
  'Arbeitsstand „': ['Arbeitsstand „neuer-titel“ löschen? Versionen, die nur dort liegen, gehen mit.'],
  '“ löschen? Versionen, die nur dort liegen, gehen mit.': 'Arbeitsstand „',
  // The version description is what the person wrote: it stays as written.
  '“ wiederherstellen?': ['„Fix login“ wiederherstellen?',
    '„Fix login“ wiederherstellen? Ungesicherte Änderungen werden vorher als eigene Version gesichert.'],
  '“ in „': ['„neuer-titel“ in „main“ zusammenführen'],
  '“ zusammenführen': ['„neuer-titel“ in „main“ zusammenführen', 'In „main“ zusammenführen'],
  'In „': '“ zusammenführen',
  'Ungesicherte Änderungen von „': ['Ungesicherte Änderungen von „neuer-titel“ kommen nicht mit, nur seine gesicherten Versionen.'],
  '“ kommen nicht mit, nur seine gesicherten Versionen.': 'Ungesicherte Änderungen von „',
  'An den Dateien ändert sich nichts; die Versionen von „': ['An den Dateien ändert sich nichts; die Versionen von „neuer-titel“ kommen trotzdem dazu.'],
  'Änderung in „': ['Änderung in „neuer-titel“'],
  'Zeilenweise zusammengeführt:': ['Zeilenweise zusammengeführt: src/app.js, README.md'],
  '“ gegenüber „': ['„main“ gegenüber „neuer-titel“'],
  'Meine Fassung („': ['Meine Fassung („main“)'],
  'Löschen wie in „': ['Löschen wie in „neuer-titel“'],
  'Fassung von „': ['Fassung von „neuer-titel“'],
  'Lösung für': ['Lösung für src/app.js'],
  'Zusammengeführter Inhalt von': ['Zusammengeführter Inhalt von src/app.js'],
  'Zwischen <<<<<<< und ======= steht deine Fassung, darunter bis >>>>>>> die andere.': [
    'Zwischen <<<<<<< und ======= steht deine Fassung, darunter bis >>>>>>> die andere. Lass stehen, was bleiben soll, und lösche die Markerzeilen.'],
  'Lass stehen, was bleiben soll, und lösche die Markerzeilen.': 'Zwischen <<<<<<< und ======= steht deine Fassung, darunter bis >>>>>>> die andere.',
  'Noch': ['Noch 3 Konflikte ohne Lösung.'],
  'Konflikte ohne Lösung.': 'Noch',
  'Versionen von': ['Versionen von main'],
  'unveränderte Zeilen': ['14 unveränderte Zeilen'],
  'Es bleiben die letzten': ['Es bleiben die letzten 20 Stände.'],
  'Stände.': 'Es bleiben die letzten',
  'Inhalt von': ['Inhalt von src/app.js'],
  'Ungespeicherte Änderungen an „': ['Ungespeicherte Änderungen an „src/app.js“ verwerfen?'],
  // 0.8.94: the write cards of Mara's browser.
  'Änderungen auf': ['Änderungen auf forum.example erlauben?', 'Änderungen auf dieser Seite erlauben?'],
  'auf': ['Senden auf forum.example?', 'Löschen auf forum.example?', 'Ausführen auf dieser Seite?'],
  'führt das genau einmal aus, nur mit diesem Inhalt.': ['Mara führt das genau einmal aus, nur mit diesem Inhalt.'],
  'möchte auf': ['Mara möchte auf forum.example Felder ausfüllen und Auswahlen treffen. Was andere sehen (Absenden, Veröffentlichen, Löschen),'
    + ' bestätigst du jedes Mal einzeln. Die Erlaubnis gilt nur für diese Seite und höchstens 30 Minuten.'],
  'Felder ausfüllen und Auswahlen treffen. Was andere sehen': 'möchte auf',
  '(Absenden, Veröffentlichen, Löschen), bestätigst du jedes Mal einzeln. Die Erlaubnis gilt nur für diese Seite': 'möchte auf',
  'und höchstens 30 Minuten.': 'möchte auf',
  'Zeichen insgesamt': ['900 Zeichen insgesamt'],
  'bereitet die Änderungen vor …': ['Erlaubt. Mara bereitet die Änderungen vor …'],
  'Bestätigt.': ['Bestätigt. Mara führt es genau einmal aus …'],
  'führt es genau einmal aus …': 'Bestätigt.',
  'Schreiben beendet.': ['Schreiben beendet. Mara ändert in diesem Auftrag nichts mehr …'],
  'ändert in diesem Auftrag nichts mehr …': 'Schreiben beendet.',
  'Nicht ausgeführt.': ['Nicht ausgeführt. Mara macht ohne diese Änderung weiter …'],
  'macht ohne diese Änderung weiter …': 'Nicht ausgeführt.',
  'Nicht erlaubt.': ['Nicht erlaubt. Mara ändert hier nichts …'],
  'ändert hier nichts …': 'Nicht erlaubt.',
  // 0.9.12: js/coreui-composer-menu.js, the guest image count (its check had missed it).
  'Gastbilder heute: noch': ['Gastbilder heute: noch 2 von 3'],
  // 0.9.12 (#452): js/coreui-composer-menu.js, who gets the data of a web tool (flowLine).
  'das SearXNG dieser Installation': [
    'Suchbegriffe gehen an das SearXNG dieser Installation, ersatzweise an Tavily, Ollama-Websuche und Wikipedia, Wetterfragen an Open-Meteo.',
    'Suchbegriffe gehen an das SearXNG dieser Installation, Wetterfragen an Open-Meteo.',
    'Suchbegriffe gehen an das SearXNG dieser Installation, ersatzweise an Wikipedia und DuckDuckGo; Webseiten sehen die Adresse dieses Servers, nicht deine.'],
  'SearXNG unter': ['Suchbegriffe gehen an SearXNG unter search.example.org, ersatzweise an Tavily; Webseiten sehen die Adresse dieses Servers, nicht deine.'],
  'ein externes SearXNG': ['Suchbegriffe gehen an ein externes SearXNG; Webseiten sehen die Adresse dieses Servers, nicht deine.'],
  '; Webseiten sehen die Adresse dieses Servers, nicht deine.': 'das SearXNG dieser Installation',
  'und': 'das SearXNG dieser Installation',
  // 0.9.13: Deep Research names the MCP tool it also asks.
  'das MCP-Werkzeug unter': ['Suchbegriffe gehen an das SearXNG dieser Installation, ersatzweise an Wikipedia und DuckDuckGo, außerdem an das MCP-Werkzeug unter mcp.example.org; Webseiten sehen die Adresse dieses Servers, nicht deine.'],
  'einen externen MCP-Server': ['Suchbegriffe gehen an ein externes SearXNG, außerdem an einen externen MCP-Server; Webseiten sehen die Adresse dieses Servers, nicht deine.'],
  'einen MCP-Server dieser Installation': ['Suchbegriffe gehen an SearXNG unter search.example.org, ersatzweise an Tavily, außerdem an einen MCP-Server dieser Installation; Webseiten sehen die Adresse dieses Servers, nicht deine.'],
  ', außerdem an': 'das MCP-Werkzeug unter',
  // 0.9.12 (#452): js/coreui-core-mode.js, who gets the chat of an external Core.
  'Externe Cores laufen bei': [
    'Externe Cores laufen bei Acme KI (api.acme.example), nicht auf diesem Server: Deine Nachrichten und der Kontext dazu gehen für die Antwort dorthin.',
    'Externe Cores laufen bei api.acme.example, nicht auf diesem Server: Deine Nachrichten und der Kontext dazu gehen für die Antwort dorthin.'],
  'Externe Cores laufen beim Anbieter, den der Inhaber eingerichtet hat': [
    'Externe Cores laufen beim Anbieter, den der Inhaber eingerichtet hat, nicht auf diesem Server: Deine Nachrichten und der Kontext dazu gehen für die Antwort dorthin.'],
  ', nicht auf diesem Server: Deine Nachrichten und der Kontext dazu gehen für die Antwort dorthin.': 'Externe Cores laufen bei'
};
// German texts the page never shows, with the reason.
const NOT_SHOWN = {
  'ANFRAGE ANALYSIERT KONTEXT ABGEGLICHEN AUSGABE GEPRUEFT ANTWORT BEREIT': 'js/console-app.js: the old thinking status (buildThinkingPanel has no caller); each line has its own English text',
  '-Bild.png': 'js/console-app.js: the file name a picture without a name gets for saving (data-file-name)',
  'CoreAI-Bild.png': 'js/console-app.js: the file name a picture without a name gets for saving (data-file-name)',
  'bild': 'js/coreui-composer-menu.js: the typed command /bild, compared and never shown',
  'chat': 'a code: a menu kind, a section id or the "chat" request of api/chat_skills.php',
  'chats': 'js/coreui-projects.js: the id of the project tab "Chats"',
  'CoreAI Spracheingabe: Status nicht lesbar (': 'js/coreui-voice-input.js: a note in the browser console for the operator',
  'Diese Anfrage geht in der Vorschau nicht.': 'js/coreui-project-files.js: the answer to a request of the preview page, for its own code',
  'Zu viele Anfragen gleichzeitig.': 'js/coreui-project-files.js: the answer to a request of the preview page, for its own code',
  'system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial': 'js/coreui-preferences.js: a list of fonts for CSS',
  // js/coreui-shell.js holds both texts and picks one itself (checked below).
  'Your session has ended. Maintenance may be in progress. Saved work is retained; server jobs can continue. Sign in again when access is available.':
    'js/coreui-shell.js: the English text, shown when the interface language is English',
  'Deine Anmeldung wurde beendet. Möglicherweise läuft eine Wartung. Gespeicherte Arbeit bleibt erhalten; Serveraufträge können weiterlaufen. Melde dich erneut an, sobald der Zugang verfügbar ist.':
    'js/coreui-shell.js: the German text, shown when the interface language is German'
};
// Words that are the same in English.
const SAME = new Set(['Chat', 'Chats']);
const FILES = ['js/console-app.js', 'js/coreui-shell.js', 'js/coreui-markdown.js', 'js/coreui-markdown-preview.js',
  'js/coreui-chat-follow.js', 'js/coreui-insights.js', 'js/coreui-pets.js', 'js/coreui-image-progress.js',
  'js/coreui-net.js', 'js/coreui-voice-read.js', 'js/coreui-recordings.js', 'js/coreui-voice-input.js',
  'js/coreui-voice-live.js', 'js/coreui-composer-menu.js', 'js/coreui-deep-research.js', 'js/coreui-notify.js',
  'js/coreui-smart-punctuation.js', 'js/coreui-send-keys.js', 'js/coreui-shortcuts.js', 'js/coreui-pet-dock.js',
  'js/coreui-time.js', 'js/coreui-core-mode.js', 'js/coreui-reasoning-effort.js', 'js/coreui-artifacts.js',
  'js/coreui-chat-skills.js', 'js/coreui-project-files.js', 'js/coreui-chat-dev.js', 'js/coreui-projects.js',
  'js/coreui-sidebar-fold.js', 'js/coreui-chat-menu.js', 'js/coreui-chat-lock.js', 'js/coreui-shortcuts-app.js',
  'js/coreui-preferences.js', 'js/coreui-composer-phone.js',
  // 0.9.64: the personal TCI's page.
  'js/coreui-personal-tci.js'];

const usedParts = new Set();
const usedNotShown = new Set();
let checked = 0;
let keywordLists = 0;
function own(object, key) { return Object.prototype.hasOwnProperty.call(object, key); }
function examplesOf(part) {
  let entry = PARTS[part];
  if (typeof entry === 'string') { usedParts.add(entry); entry = PARTS[entry]; }
  return entry;
}
for (const file of FILES) {
  const where0 = file;
  const ctx = file === 'js/coreui-project-files.js' ? 'files' : '';
  for (const {line, text} of strings(file)) {
    checked++;
    const where = where0 + ':' + line;
    // The word lists of the code highlighting in Mara's answers (return, while, select ...): code, never a text.
    if (file === 'js/coreui-markdown.js' && /^[A-Za-z]+(?: [A-Za-z]+){15,}$/.test(text) && / (?:return|select) /.test(text)) { keywordLists++; continue; }
    if (SAME.has(text)) { assert.equal(en(text, ctx), text, where + ': the same in English: ' + text); continue; }
    if (own(NOT_SHOWN, text)) { usedNotShown.add(text); continue; }
    if (own(PARTS, text)) {
      usedParts.add(text);
      const examples = examplesOf(text);
      assert.ok(Array.isArray(examples) && examples.length, where + ': examples for ' + JSON.stringify(text));
      const core = text.replace(/^[.,·]\s*/, '').replace(/\s*[(„]$/, '').replace(/^[“"]\s*/, '').trim();
      assert.ok(examples.some(example => example.replace(/\s+/g, ' ').includes(core)), where + ': no example holds ' + JSON.stringify(text));
      for (const example of examples) english(example, where + ' (built)', ctx);
      continue;
    }
    english(text, where, ctx);
  }
}
if (process.env.LIST) { console.log(misses.join('\n')); console.log(misses.length + ' missing'); process.exit(0); }
assert.deepEqual(misses, [], 'German left on the chat page:\n' + misses.join('\n'));
assert.deepEqual(Object.keys(PARTS).filter(part => !usedParts.has(part)), [], 'PARTS no file holds any more');
assert.deepEqual(Object.keys(NOT_SHOWN).filter(text => !usedNotShown.has(text)), [], 'NOT_SHOWN no file holds any more');
assert.ok(keywordLists >= 5, 'the word lists of the code highlighting are found and left as code');

// --- Whole texts, word for word ----------------------------------------------------------------
const EXPECT = [
  ['Sichern', 'files', 'Commit'],
  ['Sichern', 'update', 'Back up'],
  ['Arbeitsumgebung: aktiv · mit Systempaketen (root) · 1,2 GB · Pause nach 30 Min ohne Nutzung, gelöscht nach 14 Tagen', 'files',
    'Environment: active · with system packages (root) · 1.2 GB · Pause after 30 min without use, deleted after 14 days'],
  ['3 Dateien · 12,4 KB von 10,0 MB', 'files', '3 files · 12.4 KB of 10.0 MB'],
  ['„neuer-titel“ in „main“ zusammenführen', 'files', 'Merge “neuer-titel” into “main”'],
  ['Stand 2 → aktueller Stand 5', 'files', 'Revision 2 → current revision 5'],
  ['Vorschau von index.html', 'files', 'Preview of index.html'],
  ['Noch 1 Konflikt ohne Lösung.', 'files', '1 conflict still has no resolution.'],
  ['Im Text stehen noch Konfliktmarker (<<<<<<< oder >>>>>>>). Bitte die Stelle fertig zusammenführen.', 'files',
    'The text still holds conflict markers (<<<<<<< or >>>>>>>). Please finish merging that part.'],
  ['Dein Speicher ist voll (1,2 GB von 2 GB). Unter Einstellungen > Speicher kannst du Dateien oder Bilder löschen.', '',
    'Your storage is full (1.2 GB of 2 GB). You can delete files or images under Settings > Storage.'],
  ['KOPIEREN', '', 'COPY'],
  ['KOPIERT', '', 'COPIED'],
  ['Code kopieren', '', 'Copy code'],
  ['3 mehr', '', '3 more'],
  ['Mara hat geantwortet', '', 'Mara answered'],
  ['Deine Antwort ist fertig.', '', 'Your answer is ready.'],
  ['Mara-Projekt', '', 'Mara project'],
  ['fertig · 2,4 KB', '', 'final · 2.4 KB'],
  ['Fertiges Bild 2', '', 'Finished image 2'],
  ['Chataktionen: Reise', '', 'Chat actions: Reise'],
  ['Mara arbeitet. Zum aktuellen Fortschritt springen', '', 'Mara is working. Jump to the current progress'],
  // 0.9.12 (#452): who gets the data, word for word.
  ['Suchbegriffe gehen an das SearXNG dieser Installation, ersatzweise an Tavily, Ollama-Websuche und Wikipedia, Wetterfragen an Open-Meteo.', '',
    'Search terms go to this installation\'s SearXNG, failing that to Tavily, Ollama web search and Wikipedia, weather questions to Open-Meteo.'],
  ['Suchbegriffe gehen an SearXNG unter search.example.org, ersatzweise an Wikipedia und DuckDuckGo; Webseiten sehen die Adresse dieses Servers, nicht deine.', '',
    'Search terms go to SearXNG at search.example.org, failing that to Wikipedia and DuckDuckGo; websites see this server\'s address, not yours.'],
  ['Suchbegriffe gehen an ein externes SearXNG; Webseiten sehen die Adresse dieses Servers, nicht deine.', '',
    'Search terms go to an external SearXNG; websites see this server\'s address, not yours.'],
  // 0.9.13: and the MCP tool Deep Research also asks.
  ['Suchbegriffe gehen an das SearXNG dieser Installation, ersatzweise an Wikipedia und DuckDuckGo, außerdem an das MCP-Werkzeug unter mcp.example.org; Webseiten sehen die Adresse dieses Servers, nicht deine.', '',
    'Search terms go to this installation\'s SearXNG, failing that to Wikipedia and DuckDuckGo, and also to the MCP tool at mcp.example.org; websites see this server\'s address, not yours.'],
  ['Suchbegriffe gehen an ein externes SearXNG, außerdem an einen externen MCP-Server; Webseiten sehen die Adresse dieses Servers, nicht deine.', '',
    'Search terms go to an external SearXNG, and also to an external MCP server; websites see this server\'s address, not yours.'],
  ['Suchbegriffe gehen an SearXNG unter search.example.org, ersatzweise an Tavily, außerdem an einen MCP-Server dieser Installation; Webseiten sehen die Adresse dieses Servers, nicht deine.', '',
    'Search terms go to SearXNG at search.example.org, failing that to Tavily, and also to an MCP server of this installation; websites see this server\'s address, not yours.'],
  ['Cloud-Cores laufen bei Ollama (ollama.com), nicht auf diesem Server: Deine Nachrichten und der Kontext dazu gehen für die Antwort dorthin.', '',
    'Cloud Cores run at Ollama (ollama.com), not on this server: your messages and their context go there for the answer.'],
  ['Externe Cores laufen bei Acme KI (api.acme.example), nicht auf diesem Server: Deine Nachrichten und der Kontext dazu gehen für die Antwort dorthin.', '',
    'External Cores run at Acme KI (api.acme.example), not on this server: your messages and their context go there for the answer.'],
  ['Externe Cores laufen beim Anbieter, den der Inhaber eingerichtet hat, nicht auf diesem Server: Deine Nachrichten und der Kontext dazu gehen für die Antwort dorthin.', '',
    'External Cores run at the provider the owner set up, not on this server: your messages and their context go there for the answer.'],
  ['Gastbilder heute: noch 2 von 3', '', 'Guest images today: 2 of 3 left'],
  ['Aktuelles aus dem Netz', '', 'The latest from the web'],
  ['Für dein Konto gerade nicht freigegeben', '', 'Not enabled for your account right now'],
  // A prompt with a list keeps its lines.
  ['Chat zu einem Projekt hinzufügen. Nummer wählen oder 0 zum Entfernen:\n0. Kein Projekt\n1. Website (Standard)\n2. Reise (isoliert)', '',
    'Add the chat to a project. Choose a number, or 0 to remove it:\n0. No project\n1. Website (default)\n2. Reise (isolated)']
];
for (const [source, ctx, shown] of EXPECT) assert.equal(en(source, ctx), shown, JSON.stringify(source));
// Outside the project files "Sichern" is no commit.
assert.notEqual(en('Sichern'), 'Commit');
// Half a sentence is never English: the voice note only with an English sentence before it.
assert.equal(en('Etwas ganz anderes. Sie liegt unter Einstellungen > Stimme > Zuletzt verwendete Aufnahmen.'),
  'Etwas ganz anderes. Sie liegt unter Einstellungen > Stimme > Zuletzt verwendete Aufnahmen.');

// --- What people wrote stays as written --------------------------------------------------------
for (const [source, ctx, shown] of [
  ['Umbenannt in src/äpfel-übersicht.js.', 'files', 'Renamed to src/äpfel-übersicht.js.'],
  ['„Titel geändert“ wiederherstellen?', 'files', 'Restore “Titel geändert”?'],
  ['Arbeitsstand „neue-übersicht“ löschen? Versionen, die nur dort liegen, gehen mit.', 'files',
    'Delete the branch “neue-übersicht”? Versions that exist only there go with it.'],
  ['Versionen von Überarbeitung', 'files', 'Versions of Überarbeitung'],
  ['Suche: Wanderwege im Allgäu', '', 'Search: Wanderwege im Allgäu'],
  ['Kein Chat mit „Rezepte für Ostern“ im Titel.', '', 'No chat with “Rezepte für Ostern” in its title.'],
  ['Chat als Datei gespeichert: Gespräch über Bäume.md', '', 'Chat saved as a file: Gespräch über Bäume.md']
]) assert.equal(en(source, ctx), shown, 'kept as written: ' + source);
// A name that is a German word stays a name, the word around it is translated.
assert.equal(en('Läuft · Port 5173', 'files'), 'Running · Port 5173');

// --- German stays German -----------------------------------------------------------------------
for (const source of ['Sichern', 'Gespeichert als Stand 4.', 'KOPIEREN', 'Mara hat geantwortet',
  'Chat zu einem Projekt hinzufügen. Nummer wählen oder 0 zum Entfernen:\n0. Kein Projekt\n1. Website (Standard)']) {
  assert.equal(ui.translate(source, 'de'), source);
  assert.equal(ui.translate(source, 'de', 'files'), source);
}

// --- The marks in the code ---------------------------------------------------------------------
const files = read('js/coreui-project-files.js');
assert.match(files, /panel\.setAttribute\('data-ui-context', 'files'\)/, 'the project files set their context');
assert.match(files, /function asWritten\(node\) \{ node\.setAttribute\('data-no-translate', ''\); return node; \}/);
for (const mark of [
  /asWritten\(el\('strong', '', f\.path\.split\('\/'\)\.pop\(\)\)\)/,   // a file name in the list
  /asWritten\(el\('strong', '', f\.path\)\)/,                         // the path above the editor
  /uiText\('… ältere Ausgabe ist nicht mehr gespeichert …'\)/          // the cut in the stored output
]) assert.match(files, mark, String(mark));
assert.ok((files.match(/asWritten\(/g) || []).length >= 12, 'paths, names, commands and version descriptions are marked as written');
const engine = read('js/coreui-ui-language.js');
assert.match(engine, /'\.dr-chip:not\(\.dr-chip-more\)'/, 'the research domains stay, the chip "3 mehr" is translated');
// 0.9.46: the completion line under a research card, its label translated, the research's title as written.
assert.match(engine, /'\.dr-done-title'/, 'the research title in its completion line stays as written');
assert.equal(en('Recherche abgeschlossen'), 'Research finished');
assert.equal(en('Recherche konnte nicht abgeschlossen werden'), 'The research could not be finished');
assert.equal(en('Bericht öffnen'), 'Open report');
assert.match(engine, /raw\.indexOf\('\\n'\) !== -1/, 'a text with line breaks is matched as written first');
const markdown = read('js/coreui-markdown.js');
for (const label of ['KOPIEREN', 'KOPIERT', 'FEHLER', 'Code kopieren']) {
  assert.ok(markdown.includes("uiText('" + label + "')"), 'the copy button in Mara\'s answers is translated when drawn: ' + label);
  assert.ok(!markdown.includes("= '" + label + "'"), 'no German copy label is set directly: ' + label);
}
const notify = read('js/coreui-notify.js');
assert.match(notify, /uiText\(String\(info\.name \|\| 'Mara'\) \+ ' hat geantwortet'\)/, 'the system notification gets the interface language');
assert.match(notify, /uiText\('Deine Antwort ist fertig\.'\)/);
assert.match(read('js/coreui-artifacts.js'), /ui\.t\('Mara-Projekt'\)/, 'the suggested project name follows the interface language');
assert.match(read('js/coreui-shell.js'), /function english\(\) \{ return root\.CoreUIUiLanguage && root\.CoreUIUiLanguage\.current\(\) === 'en'; \}/,
  'the shell picks its own English text by the interface language');

console.log('CoreAI chat page in English: ' + checked + ' German texts in ' + FILES.length + ' files, '
  + Object.keys(PARTS).length + ' built texts, ' + Object.keys(NOT_SHOWN).length + ' never shown, the project file editor, what people wrote kept and German kept OK');
