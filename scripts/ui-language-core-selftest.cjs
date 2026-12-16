'use strict';
// CoreAI 0.8.84: the Core install window, Manage Cores, the Core library, the update window and the
// CoreAI Update card, the image editor and the image viewer in English, without a browser.
// Every German text in these modules and in the server files whose messages they show has an
// English text. A text the code builds from parts (a name, a size, a count put in) is listed in
// PARTS below with examples of the whole text, which then have to translate with no German left.
// A German text the page never shows (the edit instruction sent to the image Core, file names) is
// listed in NOT_SHOWN with the reason. A new German text in one of these files without an English
// text fails here.
// Also checked: words with two meanings (Wiederholen is Redo in the editor and Retry in the update
// window), German numbers written the English way (9,6 GB as 9.6 GB), names, Cores and versions kept,
// the host updater's English steps and messages left as they are, and German staying German.
// The windows themselves (licence text and change notes untouched, back to German) are checked in a
// browser by scripts/ui-language-core-ui-selftest.cjs.
//   node scripts/ui-language-core-selftest.cjs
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
const GERMAN = /[äöüÄÖÜß„]|\b(?:und|oder|der|die|das|den|dem|des|nicht|mit|für|ist|sind|ein|eine|einen|ich|wird|wurde|werden|noch|auch|bei|zu|vom|von|im|nach|kein|keine|Datei|Bild|Stufe|Stufen|Fehler|gestartet|fehlgeschlagen|gespeichert|gesichert|installiert|entfernt|geprüft|bereit|herunter|laut|etwa|ca|gesamt|frei|braucht|flott|mittel|langsam|Grafikkarte|Arbeitsspeicher|Speicherplatz|Prozessor|Lizenz|Neustart|Sichern|Laden|Wiederholen|Später|Treffer|gefunden|Quelle|Fassung|Aktualisieren|Auflösung|Dateigröße|Aktion)\b/;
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
  // Words of these windows the lists above do not catch (found by the browser test).
  + 'ausgabe farbe zeichenfarbe zoomstufe umschalten prozent unerwarteter dateityp bildbetrachter vollbild vollbildmodus '
  + 'dateiinformationen variante grafikkarte arbeitsspeicher prozessor speicherplatz tempo').split(' '));
const SUFFIX = /^[A-ZÄÖÜ][a-zäöüß]+(?:ung|ungen|keit|heit|lich|isch|iert|ieren|schaft|nis|tät|chen|lung)$/;
const german = text => /[äöüÄÖÜß]/.test(text)
  // 0.8.89: a German verb in -ieren ("Eingabefeld fokussieren" was missed without it).
  || /\b[a-zäöüß]{3,}ieren\b/.test(text)
  || (text.match(/[A-Za-zÄÖÜäöüß]+/g) || []).some(word => STOP.has(word.toLowerCase()) || SUFFIX.test(word));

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
    value = value.replace(/\\u([0-9a-fA-F]{4})/g, (x, h) => String.fromCharCode(parseInt(h, 16))).replace(/\\(['"\\])/g, '$1');
    const line = src.slice(0, m.index).split('\n').length;
    const parts = /<[^>]+>/.test(value)
      ? [...value.matchAll(/(?:title|aria-label|placeholder|alt)="([^"]+)"/g)].map(x => x[1]).concat(value.split(/<[^>]*>/))
      : [value];
    for (const part of parts) {
      const text = part.replace(/\s+/g, ' ').trim();
      if (!/[A-Za-zÄÖÜäöüß]{2}/.test(text) || !german(text)) continue;
      if (/^\s*(?:SELECT|INSERT|UPDATE|DELETE)\b/.test(text)) continue; // SQL
      out.push({file, line, text});
    }
  }
  return out;
}

// --- Texts built from parts: each part with examples of the whole text ------------------------
const PARTS = {
  // js/coreui-core-install.js
  'ember-coreui:gen (aus': ['ember-coreui:gen (aus flux2-klein:9b)'],
  'Achtung:': ['Achtung: gemma4:latest ist nur ein zweiter Name für gemma4:e4b. Ein Update lädt das echte latest (ca. 9,6 GB).'],
  'ist nur ein zweiter Name für': 'Achtung:',
  '. Ein Update lädt das echte': 'Achtung:',
  '. Wer diesen Core gewählt hat, chattet danach mit dem Standard-Core.':
    ['Entfernt ember-coreui:e4b, ember-coreui:e4b-cloud. Wer diesen Core gewählt hat, chattet danach mit dem Standard-Core.'],
  'Nicht alles ließ sich entfernen:': ['Nicht alles ließ sich entfernen: ember-coreui:e4b.'],
  'Mit Ollama verbunden:': ['Mit Ollama verbunden: stellar.', 'Mit Ollama verbunden: bestehendes Konto.'],
  'ist für die optionalen Online-Funktionen zu alt (ab':
    ['Ollama 0.5.1 ist für die optionalen Online-Funktionen zu alt (ab 0.12.0). Bitte Ollama auf dem Server aktualisieren.'],
  'pGen Engine gespeichert. Neue Bilder verwenden': ['pGen Engine gespeichert. Neue Bilder verwenden pGen Engine Magic (9B).'],
  'ist bereit.': ['pGen Engine Standard (4B) ist bereit.', 'Fertig: TCI Core Plus ist bereit.'],
  'Zuletzt geprüft:': ['Zuletzt geprüft: 08.12.2026, 09:15. Nächstes Auto-Update ab 15.12.2026, 03:00. Ein Update prüft Core Schnell, Core Plus.',
    'Zuletzt geprüft: 08.12.2026, 09:15.', 'Noch kein Update gelaufen. Noch keine lokale Stufe installiert.'],
  'Nächstes Auto-Update ab': 'Zuletzt geprüft:',
  'Ein Update prüft': ['Noch kein Update gelaufen. Ein Update prüft Core Normal.'],
  'von': ['TCI Core Plus (2 von 3): Prüft auf eine neue Fassung …', 'Lädt herunter … 3,4 GB von 9,6 GB (35 %)',
    'TCI Core Plus (1 von 2): Lädt herunter … 1,2 GB von 9,6 GB (12 %)', 'Lädt herunter … · 1,2 von 9,6 GB',
    'Lädt herunter … · 0,4 von 9,6 GB Download fehlgeschlagen.'],
  'Ollama bringt die Gemma-Stufen in unregelmäßigen Abständen in neuen Fassungen.':
    ['Ollama bringt die Gemma-Stufen in unregelmäßigen Abständen in neuen Fassungen. Ein Update lädt nur geänderte Modell-Layer und baut die TCI Cores anschließend mit dem Modelfile neu.'],
  'Ein Update lädt nur geänderte Modell-Layer und baut die TCI Cores anschließend mit dem Modelfile neu.': 'Ollama bringt die Gemma-Stufen in unregelmäßigen Abständen in neuen Fassungen.',
  'Diese Stufe ist auf dem Server noch nicht installiert. Ollama lädt dafür ca.': [
    'Diese Stufe ist auf dem Server noch nicht installiert. Ollama lädt dafür ca. 9,6 GB herunter, danach baut CoreAI daraus den TCI Core mit dem Modelfile.',
    'Diese Stufe ist auf dem Server noch nicht installiert. Ollama lädt dafür ca. 20 GB herunter, danach baut CoreAI daraus den TCI Core mit dem Modelfile. Diese Stufe gibt es auch als Cloud-Core ohne Download (Ollama-Konto nötig): unter Cores verwalten.'],
  'GB herunter, danach baut CoreAI daraus den TCI Core mit dem Modelfile.': 'Diese Stufe ist auf dem Server noch nicht installiert. Ollama lädt dafür ca.',
  'Technisch:': ['Technisch: gemma4:e4b, angelegt als ember-coreui:e4b'],
  ', angelegt als': 'Technisch:',
  'Gerade wird': ['Gerade wird TCI Core Plus installiert. Bitte warte, bis das fertig ist.',
    'Gerade wird eine andere Stufe installiert. Bitte warte, bis das fertig ist.'],
  'eine andere Stufe': 'Gerade wird',
  'installiert. Bitte warte, bis das fertig ist.': 'Gerade wird',
  'Du kannst das Fenster schließen,': ['Du kannst das Fenster schließen, das Update läuft auf dem Server weiter.',
    'Du kannst das Fenster schließen, die Installation läuft auf dem Server weiter.'],
  'das Update': 'Du kannst das Fenster schließen,',
  'die Installation': 'Du kannst das Fenster schließen,',
  'läuft auf dem Server weiter.': 'Du kannst das Fenster schließen,',
  // js/coreui-model-library.js
  'installierte Cores im lokalen Ollama-Dienst.': ['4 installierte Cores im lokalen Ollama-Dienst.'],
  'Prüft ein Update für': ['Prüft ein Update für qwen3:8b …'],
  'Das Update konnte nicht gestartet werden (': ['Das Update konnte nicht gestartet werden (HTTP 500).'],
  'aus Ollama …': ['Entfernt qwen3:8b aus Ollama …'],
  'entfernt. Gespeicherte Auswahlen wurden zurückgesetzt.': ['qwen3:8b, llama3.2:3b entfernt. Gespeicherte Auswahlen wurden zurückgesetzt.'],
  'Downloadgröße laut': ['5,2 GB Downloadgröße laut Ollama. Stelle vor dem Herunterladen genügend freien Speicher bereit.',
    '812 MB Downloadgröße laut Hugging Face. Stelle vor dem Herunterladen genügend freien Speicher bereit.'],
  'Cores gefunden. Eine Quelle ist derzeit nicht erreichbar:': ['30 Cores gefunden. Eine Quelle ist derzeit nicht erreichbar: Hugging Face.'],
  'Treffer aus der Core-Bibliothek. Es werden nur lokale Varianten angeboten.': ['12 Treffer aus der Core-Bibliothek. Es werden nur lokale Varianten angeboten.'],
  'wechselnde aktuelle Core-Vorschläge aus Ollama und Hugging Face.': ['8 wechselnde aktuelle Core-Vorschläge aus Ollama und Hugging Face.'],
  'Update für': ['Update für qwen3:8b abgeschlossen.'],
  'Der Core': ['Der Core qwen3:8b ist jetzt lokal installiert.'],
  'ist jetzt lokal installiert.': 'Der Core',
  'benötigt laut': ['qwen3:8b benötigt laut Ollama etwa 5,2 GB für den Download. Prüfe die Modelllizenz. Der Server lädt den Core lokal herunter.',
    'unsloth/Qwen3-8B-GGUF:Q4_K_M benötigt laut Hugging Face etwa 5,0 GB für den Download. Prüfe die Modelllizenz. Der Server lädt den Core lokal herunter.'],
  'für den Download. Prüfe die Modelllizenz.': 'benötigt laut',
  'Startet die lokale Installation von': ['Startet die lokale Installation von qwen3:8b …'],
  'Die Installation konnte nicht gestartet werden (': ['Die Installation konnte nicht gestartet werden (HTTP 502).'],
  // js/coreui-update.js
  'Der Preflight hat Fehler gemeldet. Bitte versuche es in ein paar Minuten erneut.':
    ['Der Preflight hat Fehler gemeldet. Bitte versuche es in ein paar Minuten erneut. Die Details stehen im Update-Protokoll. Nach einem korrigierten Merge lässt sich das Update wiederholen.'],
  'Die Details stehen im Update-Protokoll. Nach einem korrigierten Merge lässt sich das Update wiederholen.': 'Der Preflight hat Fehler gemeldet. Bitte versuche es in ein paar Minuten erneut.',
  'Läuft seit': ['Läuft seit 3:07 Min. Die Seite lädt danach von selbst neu.'],
  'Min. Die Seite lädt danach von selbst neu.': 'Läuft seit',
  'Letztes Update fehlgeschlagen:': ['Letztes Update fehlgeschlagen: siehe Update-Protokoll.',
    'Letztes Update fehlgeschlagen: Das Update hat sich nicht zurückgemeldet. Bitte das Update-Protokoll prüfen. Zuletzt geprüft: 08.12.26, 09:15.'],
  'Neue Version': ['Neue Version 0.8.85 verfügbar.', 'Neue Version 0.8.85 verfügbar. Prüfung läuft ...'],
  'verfügbar.': 'Neue Version',
  '„Später“ aktiv: automatischer Start und Erinnerungsfenster pausieren noch etwa':
    ['„Später“ aktiv: automatischer Start und Erinnerungsfenster pausieren noch etwa 25 Minuten. Manuell aktualisieren ist möglich.',
      '„Später“ aktiv: automatischer Start und Erinnerungsfenster pausieren noch etwa 1 Minuten. Manuell aktualisieren ist möglich.'],
  'Minuten. Manuell aktualisieren ist möglich.': '„Später“ aktiv: automatischer Start und Erinnerungsfenster pausieren noch etwa',
  'Standardmäßig aus. Wenn aktiviert, installiert CoreAI neue GitHub-Merges nach der regelmäßigen Prüfung.':
    ['Standardmäßig aus. Wenn aktiviert, installiert CoreAI neue GitHub-Merges nach der regelmäßigen Prüfung. Dazu werden die Datenbank gesichert und Dienste neu gestartet.'],
  'Dazu werden die Datenbank gesichert und Dienste neu gestartet.': 'Standardmäßig aus. Wenn aktiviert, installiert CoreAI neue GitHub-Merges nach der regelmäßigen Prüfung.',
  'Automatische Updates konnten nicht geändert werden:': ['Automatische Updates konnten nicht geändert werden: Nur der Inhaber kann CoreAI aktualisieren.',
    'Automatische Updates konnten nicht geändert werden: Das Update konnte nicht gestartet werden (invalid_auto_setting).'],
  // js/coreui-image-editor.js and js/coreui-image-viewer.js
  'Farbe': ['Farbe #ff8800'],
  'Zeichenfarbe': ['Zeichenfarbe #ff8800'],
  'Prozent, umschalten': ['Zoom 56 Prozent, umschalten'],
  ': aktive Variante': ['TCI Core Normal: aktive Variante'],
  'Bild konnte nicht geladen werden:': ['Bild konnte nicht geladen werden: HTTP 404'],
  'Auflösung:': ['Auflösung: 1024 × 768 px', 'Auflösung: wird ermittelt'],
  'Dateigröße:': ['Dateigröße: 1,4 MB', 'Dateigröße: 812 KB'],
  'Aktion fehlgeschlagen:': ['Aktion fehlgeschlagen: Unbekannter Fehler'],
  // api/core_install.php: the hardware check rows, the job steps and messages
  ', das reicht nicht': ['31 GB gesamt, 12 GB frei · braucht ca. 9,6 GB, das reicht nicht', '12 GB frei · Download ca. 9,6 GB, das reicht nicht'],
  ', Ollama muss dafür andere Cores entladen': ['31 GB gesamt, 6,2 GB frei · braucht ca. 9,6 GB, Ollama muss dafür andere Cores entladen'],
  ', danach wird es eng': ['20 GB frei · Download ca. 9,6 GB, danach wird es eng'],
  'Grafikkarte im Einsatz,': ['Grafikkarte im Einsatz, mittel bis flott', 'Grafikkarte im Einsatz, langsam bis flott'],
  'bis flott': 'Grafikkarte im Einsatz,',
  '(ohne Grafikkarte)': ['flott (ohne Grafikkarte)', 'mittel (ohne Grafikkarte)'],
  '(Richtwert für den Prozessor)': ['mittel (Richtwert für den Prozessor)'],
  '(Core und Engine arbeiten nacheinander)': ['512×512: gemessen ca. 6.2 GiB RAM; 1024×1024: ca. 9.8 GiB (Core und Engine arbeiten nacheinander)',
    '512×512: gemessen ca. 6.2 GiB RAM (Core und Engine arbeiten nacheinander)'],
  'Das Update': ['Das Update wurde unterbrochen (Server neu gestartet?). Du kannst es neu starten.'],
  'Die Installation': ['Die Installation wurde unterbrochen (Server neu gestartet?). Du kannst es neu starten.'],
  'wurde unterbrochen (Server neu gestartet?). Du kannst es neu starten.': 'Das Update',
  'nicht. Entweder gibt es diese Stufe noch nicht oder Ollama ist zu alt für Gemma 4.':
    ['Ollama kennt gemma4:e4b nicht. Entweder gibt es diese Stufe noch nicht oder Ollama ist zu alt für Gemma 4.'],
  'Ollama hat den Download nicht abgeschlossen (HTTP': ['Ollama hat den Download nicht abgeschlossen (HTTP 500).'],
  '(Cloud) ist bereit.': ['Fertig: TCI Core Plus (Cloud) ist bereit.'],
  'Der Download ist da, aber Ollama konnte den TCI Core nicht bauen:': ['Der Download ist da, aber Ollama konnte den TCI Core nicht bauen: HTTP 500'],
  'Das Modelfile ließ sich nicht lesen (': ['Das Modelfile ließ sich nicht lesen (modelfile_missing).'],
  'Stufen hatten eine neue Fassung und wurden neu gebaut.': ['3 Stufen hatten eine neue Fassung und wurden neu gebaut.',
    '3 Stufen hatten eine neue Fassung und wurden neu gebaut. 2 Stufen schlug fehl.',
    'Eine Stufe hatte eine neue Fassung und wurde neu gebaut. Eine Stufe schlug fehl.', 'Alle Stufen sind aktuell. 2 Stufen schlug fehl.'],
  'Eine Stufe': 'Stufen hatten eine neue Fassung und wurden neu gebaut.',
  'Stufen': 'Stufen hatten eine neue Fassung und wurden neu gebaut.',
  'neu …': ['Baut ember-coreui:e4b neu …'],
  'nicht neu bauen:': ['Ollama konnte ember-coreui:e4b nicht neu bauen: HTTP 500']
};
// German strings these modules hold but never show.
const NOT_SHOWN = {
  'Lizenztext unvollständig': 'thrown and caught, the window shows its own English message',
  'CoreAI-Bild.png': 'a file name',
  'CoreAI-Bereichsmarkierung.png': 'a file name',
  'Erzeuge eine bearbeitete Version von Referenzbild 1, kein neues unabhängiges Motiv.': 'the edit instruction sent to the image Core',
  'Ändere:': 'the edit instruction sent to the image Core',
  '. Identität, Körperproportionen und übrige Bildbereiche möglichst bewahren.': 'the edit instruction sent to the image Core',
  'Referenzbild 2 enthält farbige Zeichnungen, Formen oder Text als Hinweise': 'the edit instruction sent to the image Core',
  'auf die gewünschten Änderungen. Die Markierungen dürfen NICHT im Ergebnis erscheinen,': 'the edit instruction sent to the image Core',
  'außer der Nutzer verlangt ausdrücklich sichtbare Schrift. Referenzbild 1 bleibt die Bildvorlage.': 'the edit instruction sent to the image Core',
  'STU_EMBER_CACHE_DIR': 'an environment variable',
  'request_dir_missing': 'an error code'
};
// Words with two meanings: in the update window they have their own text (data-ui-context="update").
const IN_UPDATE = {Sichern: 'Back up', Laden: 'Download', Installieren: 'Install', Neustart: 'Restart', Wiederholen: 'Retry'};

const FILES = ['js/coreui-core-install.js', 'js/coreui-model-library.js', 'js/coreui-update.js', 'js/coreui-image-editor.js',
  'js/coreui-image-viewer.js', 'api/core_install.php', 'api/core_generator_engine.php', 'api/pgen.php', 'api/installed_cores.php',
  'api/ollama_library.php', 'api/huggingface_library.php', 'api/update.php', 'api/update_store.php'];
const usedParts = new Set();
const usedNotShown = new Set();
let checked = 0;
function examplesOf(part) {
  let entry = PARTS[part];
  if (typeof entry === 'string') { usedParts.add(entry); entry = PARTS[entry]; }
  return entry;
}
for (const file of FILES) {
  for (const {line, text} of strings(file)) {
    checked++;
    const where = file + ':' + line;
    if (file === 'js/coreui-update.js' && own(IN_UPDATE, text)) {
      assert.equal(en(text, 'update'), IN_UPDATE[text], where + ': ' + text + ' in the update window');
      continue;
    }
    if (own(NOT_SHOWN, text)) { usedNotShown.add(text); continue; }
    if (own(PARTS, text)) {
      usedParts.add(text);
      const examples = examplesOf(text);
      assert.ok(Array.isArray(examples) && examples.length, where + ': examples for ' + JSON.stringify(text));
      const core = text.replace(/^[.,]\s*/, '').replace(/\s*\($/, '').trim();
      assert.ok(examples.some(example => example.includes(core)), where + ': no example holds ' + JSON.stringify(text));
      for (const example of examples) english(example, where + ' (built)');
      continue;
    }
    english(text, where);
  }
}
function own(object, key) { return Object.prototype.hasOwnProperty.call(object, key); }
// The labels of the hardware check rows hold no word the German test above knows: each one by itself.
const NAMES = new Set(['Ollama', 'Quantum Gen Engine', 'Update']);
const rowLabels = [...read('api/core_install.php').matchAll(/\$row\('[a-z_]+', '([^']+)'|'label'\s*=>\s*'([^']+)'/g)].map(m => m[1] || m[2]);
assert.ok(rowLabels.length >= 8, 'row labels found: ' + rowLabels.length);
for (const label of new Set(rowLabels)) {
  if (NAMES.has(label)) assert.equal(en(label), label, 'a name stays: ' + label);
  else english(label, 'api/core_install.php row label');
}
assert.deepEqual(misses, [], 'German left in these windows:\n' + misses.join('\n'));
assert.deepEqual(Object.keys(PARTS).filter(part => !usedParts.has(part)), [], 'PARTS no file holds any more');
assert.deepEqual(Object.keys(NOT_SHOWN).filter(text => !usedNotShown.has(text)), [], 'NOT_SHOWN no file holds any more');
assert.ok(checked > 400, 'German texts found in the files: ' + checked);

// --- Exact results ----------------------------------------------------------------------------
const EXPECT = [
  // The hardware check: German numbers the English way, names and versions kept.
  ['31 GB gesamt, 6,2 GB frei · braucht ca. 9,6 GB, Ollama muss dafür andere Cores entladen',
    '31 GB total, 6.2 GB free · needs about 9.6 GB, Ollama has to unload other Cores for it'],
  ['Technisch: gemma4:e4b, angelegt als ember-coreui:e4b', 'Technical: gemma4:e4b, created as ember-coreui:e4b'],
  ['Diese Stufe ist auf dem Server noch nicht installiert. Ollama lädt dafür ca. 9,6 GB herunter, danach baut CoreAI daraus den TCI Core mit dem Modelfile.',
    'This tier is not installed on the server yet. Ollama downloads about 9.6 GB for it, then CoreAI builds the TCI Core from it with the Modelfile.'],
  ['Gerade wird TCI Core Plus installiert. Bitte warte, bis das fertig ist.', 'TCI Core Plus is being installed right now. Please wait until it has finished.'],
  ['Fertig: TCI Core Plus (Cloud) ist bereit.', 'Done: TCI Core Plus (Cloud) is ready.'],
  ['3 Stufen hatten eine neue Fassung und wurden neu gebaut. 2 Stufen schlug fehl.', '3 tiers had a new version and were rebuilt. 2 tiers failed.'],
  ['Dateigröße: 1,4 MB', 'File size: 1.4 MB'],
  ['ember-coreui:e4b, ember-coreui:e2b entfernt.', 'ember-coreui:e4b, ember-coreui:e2b removed.'],
  ['Neue Version 0.8.85 verfügbar.', 'New version 0.8.85 available.'],
  ['Läuft seit 3:07 Min. Die Seite lädt danach von selbst neu.', 'Running for 3:07 min. The page reloads by itself afterwards.'],
  ['„Später“ aktiv: automatischer Start und Erinnerungsfenster pausieren noch etwa 1 Minuten. Manuell aktualisieren ist möglich.',
    '“Later” is on: the automatic start and the reminder window stay paused for about 1 more minute. Updating manually is possible.'],
  ['Farbe #ff8800', 'Colour #ff8800'],
  ['Lädt die Lizenz …', 'Loading the licence …'],
  ['Lädt den vollständigen Original-Lizenztext …', 'Loading the complete original licence text …'],
  ['Original-Lizenztext nicht verfügbar.', 'Original licence text not available.']
];
for (const [source, want] of EXPECT) assert.equal(en(source), want, source);

// Words with two meanings: the editor keeps Redo, the update window says Retry.
assert.equal(en('Wiederholen'), 'Redo', 'Wiederholen in the image editor');
assert.equal(en('Wiederholen', 'update'), 'Retry', 'Wiederholen in the update window');
// Sichern is Commit in the project files (still German there), Back up only in the update window.
assert.equal(en('Sichern'), 'Sichern', 'Sichern outside the update window has no English text yet');
assert.equal(en('Sichern', 'update'), 'Back up');
assert.equal(en('Rückgängig', 'update'), en('Rückgängig'), 'a context without its own text falls back to the plain text');

// The host updater's steps and messages are English already and stay as they are.
for (const host of ['Downloading the new version', 'Backing up the database (45 %)', 'Preflight failed: 2 checks red.']) {
  assert.equal(en(host), host, 'kept: ' + host);
}
assert.equal(en('Letztes Update fehlgeschlagen: Preflight failed: 2 checks red.'), 'Last update failed: Preflight failed: 2 checks red.');
assert.equal(en('Backing up the database (45 %)'), 'Backing up the database (45 %)');
assert.equal(en('Die Datenbank wird gesichert. (45 %)'), 'The database is being backed up. (45 %)');

// A pattern never writes half a sentence in English.
assert.equal(en('Läuft seit 3:07 Min. Etwas ganz anderes.'), 'Läuft seit 3:07 Min. Etwas ganz anderes.');
assert.equal(en('Diese Stufe ist auf dem Server noch nicht installiert. Ollama lädt dafür ca. 9,6 GB herunter, danach baut CoreAI daraus den TCI Core mit dem Modelfile. Etwas ganz anderes.'),
  'Diese Stufe ist auf dem Server noch nicht installiert. Ollama lädt dafür ca. 9,6 GB herunter, danach baut CoreAI daraus den TCI Core mit dem Modelfile. Etwas ganz anderes.');
// German stays German.
for (const source of ['Wiederholen', 'Technisch: gemma4:e4b, angelegt als ember-coreui:e4b', 'Dateigröße: 1,4 MB']) {
  assert.equal(ui.translate(source, 'de'), source);
  assert.equal(ui.translate(source, 'de', 'update'), source);
}

// --- The marks the windows set ----------------------------------------------------------------
const engine = read('js/coreui-ui-language.js');
assert.match(engine, /KEEP_INSIDE = 'textarea, pre:not\(\[data-ui-status\]\)/, 'a pre with a status text is translated, any other pre stays');
assert.match(engine, /'\.cu-notes > :not\(\.cu-more\)'/, 'the change notes stay as written');
assert.match(engine, /closest\('\[data-ui-context\]'\)/, 'the context comes from data-ui-context');
assert.match(read('js/coreui-update.js'), /root\.setAttribute\('data-ui-context', 'update'\)/, 'the update window sets its context');
assert.match(read('app.html'), /<pre class="core-generator-license-text" id="coreGeneratorLicenseText"[^>]*\bdata-ui-status\b/, 'the licence block starts with a status text');
const install = read('js/coreui-core-install.js');
assert.match(install, /licenseText\('Lädt den vollständigen Original-Lizenztext …', true\)/);
assert.match(install, /licenseText\(license\.text, false\)/, 'the licence itself is shown as written');
assert.match(install, /licenseText\('Original-Lizenztext nicht verfügbar\.', true\)/);

console.log('CoreAI Core install, library, update and image editor in English: ' + checked + ' German texts in '
  + FILES.length + ' files, ' + Object.keys(PARTS).length + ' built texts, two meanings, the host updater kept and German kept OK');
