/* CoreAI 0.6.71: explicit interface translations, never machine translate
   chat content, prompts, memory facts, account data or model output. */
(function(root){
  'use strict';
  var en = {
    "NUR INHABER":"OWNER ONLY",
    "Darstellung und Begrüßung":"Appearance and welcome",
    "Diese Vorgaben gelten für alle Konten. Persönliche Anzeige-Einstellungen bleiben getrennt.":"These defaults apply to all accounts. Personal display preferences remain separate.",
    "LOGIN-DESIGN":"LOGIN DESIGN",
    "Klassisch":"Classic",
    "Gemeinsame sichere Anmeldung":"Shared secure sign-in",
    "Terra-Net: Mara, Konsole und Funktionskacheln neben der Anmeldung.":"Terra-Net: Mara, console and feature tiles beside sign-in.",
    "BEGRÜSSUNG AUF DER CHAT-STARTSEITE":"GREETING ON THE CHAT START PAGE",
    "Leer lassen stellt die bisherige Begrüßung nach Tageszeit und Name wieder her. Nur Text, keine HTML-Vorlagen. Die Begrüßung gilt auch für Gäste.":"Leave blank to restore the time-of-day and name greeting. Plain text, no HTML templates. The greeting also applies to guests.",
    "VORGABEN SPEICHERN":"SAVE DEFAULTS",
    "BEGRÜSSUNG ZURÜCKSETZEN":"RESET GREETING",

    "SYSTEMMELDUNG FÜR ALLE SEITEN":"SYSTEM NOTICE ON EVERY PAGE",
    "Die Meldung läuft oben durch alle Ansichten. Sie aktiviert keine Wartung und beendet keine Anmeldung.":"The notice scrolls across every page. It does not enable maintenance or end logins.",
    "MELDUNG":"NOTICE",
    "DAUER IN MINUTEN (0 = BIS ZUR DEAKTIVIERUNG)":"DURATION IN MINUTES (0 = UNTIL DISABLED)",
    "VERÖFFENTLICHEN / AKTUALISIEREN":"PUBLISH / UPDATE",
    "DEAKTIVIEREN":"DISABLE",
    "ALLE ANMELDUNGEN BEENDEN":"END ALL LOGINS",
    "DIESE ANMELDUNG BEHALTEN":"KEEP THIS LOGIN",
    "Für Wartung zuerst den Wartungsmodus aktivieren und speichern. Laufende Serveraufträge können weiterlaufen; gespeicherte Arbeit bleibt erhalten.":"For maintenance, enable and save maintenance mode first. Server jobs can continue; saved work is retained.",

    'EINSTELLUNGEN':'SETTINGS',
    'KATEGORIEN':'CATEGORIES',
    'Kategorien':'Categories',
    'PERSÖNLICH':'PERSONAL',
    'Allgemein':'General',
    'Darstellung':'Appearance',
    'Anzeige':'Appearance',
    'Benachrichtigungen':'Notifications',
    'Profil':'Profile',
    'Sicherheit und Anmeldung':'Security and sign-in',
    'Konto':'Account',
    'Archivierte Chats':'Archived chats',
    'Stimme':'Voice',
    'Speicher':'Storage',
    'Personalisierung':'Personalization',
    'Pets':'Pets',
    'Tastatur':'Keyboard',
    'Nutzung':'Usage',
    'Datenkontrollen':'Data controls',
    'TEAMS':'TEAMS',
    'Startseite':'Home',
    'Dein erstes Team erstellen':'Create your first team',
    'INTEGRATIONEN':'INTEGRATIONS',
    'Plugins':'Plugins',
    'Passwörter':'Passwords',
    'Cloud-Computer':'Cloud computer',
    'PROGRAMMIERUNG':'PROGRAMMING',
    'Codex Cloud':'Codex Cloud',
    'Code Review':'Code review',
    'COREAI // FUNKTIONEN':'COREAI // FEATURES',
    'KI-Profil':'AI profile',
    'Wissen':'Knowledge',
    'Memory':'Memory',
    'COREAI // SYSTEM':'COREAI // SYSTEM',
    'VERWALTUNG':'MANAGEMENT',
    'Admin Core':'Admin Core',
    'GEPLANT':'PLANNED',
    'SEPARAT':'SEPARATE',
    'EXPERTENEINSTELLUNGEN':'EXPERT SETTINGS',
    'EXPERTENMODUS':'EXPERT MODE',
    'Sicherheit':'Security',
    'Daten exportieren':'Export data',
    'MEMORY-EINSTELLUNGEN SPEICHERN':'SAVE MEMORY SETTINGS',
    'Technische Optionen in jeder Kategorie ein- oder ausblenden':'Show or hide technical controls within each category',
    'Sprache':'Language',
    'Sprache der App-Oberfläche':'Application interface language',
    'Tastenkürzel zum Senden':'Send shortcut',
    'Lege fest, ob Enter die Nachricht sendet oder eine neue Zeile einfügt.':'Choose whether Enter sends a message or inserts a new line.',
    'Höhere Intelligenz':'Higher intelligence',
    'Bei komplexen Fragen automatisch auf einen leistungsfähigeren Core wechseln.':'Use a higher installed Core for complex text requests when available.',
    'Verfügbare Reasoning-Stufen':'Reasoning effort',
    'Wähle künftig aus, welche Aufwandsstufen in der Core-Steuerung angezeigt werden.':'Choose a thinking effort supported by your selected Core.',
    'Im Enter-Modus fügt Shift + Enter einen Zeilenumbruch ein. Im zweiten Modus schreibt Enter eine neue Zeile.':'In Enter mode, Shift + Enter inserts a line break. In the other mode, Enter inserts a line break.',
    'Grundlegende Bedienung deiner CoreAI. Technische Optionen bleiben in ihrer jeweiligen Kategorie.':'CoreAI basics. Technical options stay in their original categories.',
    'CORE':'CORE',
    'DENKEN':'THINKING',
    'SYSTEM':'SYSTEM',
    'WISSEN':'KNOWLEDGE',
    'DEIN PROFIL':'YOUR PROFILE',
    'MEIN COREAI':'MY COREAI',
    'ANZEIGE ZURÜCKSETZEN':'RESET APPEARANCE',
    'Tag- und Nachtmodus':'Light and dark mode',
    'Bewegung und Layout':'Motion and layout',
    'Chat und Live-Browser':'Chat and live browser',
    'Erscheinungsbild':'Appearance',
    'AKTUELL':'CURRENT',
    'IN VORBEREITUNG':'COMING LATER',
    'Diese Unterseite ist vorbereitet':'This settings page is ready for future features',
    'Es werden hier noch keine neuen Kontodaten gespeichert und keine zusätzlichen Dienste aktiviert.':'No new account data is stored here and no additional services are enabled.',
    'EINLOGGEN':'SIGN IN',
    'ALS GAST CHATTEN':'CHAT AS GUEST',
    'PASSWORT':'PASSWORD',
    'PASSWORT WIEDERHOLEN (MIN. 8 ZEICHEN)':'CONFIRM PASSWORD (MIN. 8 CHARACTERS)',
    'ANZEIGENAME (OPTIONAL)':'DISPLAY NAME (OPTIONAL)',
    'NOCH KEIN KONTO? REGISTRIEREN':'NEW HERE? REGISTER',
    // 0.8.41: the sign-in page (mode switch, passkey and the Terra-Net stage).
    'SCHON EIN KONTO? EINLOGGEN':'HAVE AN ACCOUNT? SIGN IN',
    'KONTO ERSTELLEN':'CREATE ACCOUNT',
    'MIT PASSKEY ANMELDEN':'SIGN IN WITH PASSKEY',
    'ZUGANG':'ACCESS',
    'TERRA-NET // AUTHENTIFIZIERUNG':'TERRA-NET // AUTHENTICATION',
    'TERRA-NET // VERBINDUNGSAUFBAU':'TERRA-NET // ESTABLISHING LINK',
    'Terra-Net-Uplink':'Terra-Net uplink',
    'STABIL':'STABLE',
    'Verschlüsselte Verbindung':'Encrypted connection',
    'AKTIV':'ACTIVE',
    'BEREIT':'READY',
    'Warte auf Anmeldung':'Waiting for sign-in',
    'PROJEKTE':'PROJECTS',
    'Dateien, Sandbox, Vorschau und Versionen. Mara baut und testet mit.':'Files, sandbox, preview and versions. Mara builds and tests with you.',
    'BILDER':'IMAGES',
    'Eigene Bilder mit pGen, Bilder verstehen und bearbeiten.':'Create images with pGen, understand and edit images.',
    'RECHERCHE':'RESEARCH',
    'Websuche und Deep Research mit Quellen.':'Web search and Deep Research with sources.',
    'STIMME':'VOICE',
    'Stimmsequenzen sprechen, Antworten vorlesen lassen.':'Speak voice sequences, have answers read aloud.',
    'NEUE VERBINDUNG':'NEW CONVERSATION',
    'SITZUNGSMATRIX':'CONVERSATIONS',
    'ARCHIV':'ARCHIVE',
    'EINSTELLUNGEN':'SETTINGS',
    'PROTOKOLLE':'LOGS',
    'ABMELDEN':'SIGN OUT',
    'Was möchtest du heute machen?':'What would you like to do today?',
    'CORE-STUFEN':'CORE TIERS',
    'FORMATIERUNG':'FORMATTING',
    'BEFEHLE UND TASTEN':'COMMANDS AND KEYS',
    'Cores verwalten':'Manage Cores',
    'Jetzt komprimieren':'Compress now',
    'Core installieren':'Install Core',
    'Jetzt aktualisieren':'Update now',
    'Verbindung prüfen':'Check connection',
    'Abbrechen':'Cancel',
    'Installieren':'Install',
    'CORE CHANNEL':'CORE CHANNEL',
    'ZURÜCK':'BACK',
    '← ZURÜCK':'← BACK',
    '← CORE CHANNEL':'← CORE CHANNEL',
    'Kategorien schließen':'Close categories'
  };
  var original = new WeakMap();
  // 0.8.41: the text this file last wrote into a node. A page that sets a new German text later
  // (the sign-in button after a mode switch) is taken as the new original on the next apply.
  var written = new WeakMap();
  var selectors = [
    '#cfgNav .cfg-nav-label', '#cfgNav .cfg-tab span',
    '#cfgNav .cfg-nav-state', '.cfg-menu-head strong',
    '.cfg-expert-toggle strong', '.cfg-expert-toggle small',
    '.settings-header h1', '.cfg-view-head h2', '.cfg-view-head p',
    '.cfg-general-copy label', '.cfg-general-copy p', '.cfg-general-control small',
    '.cfg-kicker', '.cfg-section-title', '.cfg-planned-state',
    '.cfg-header-expert > span:first-child', '.cfg-admin-shortcut',
    '.cfg-planned-card h3', '.cfg-planned-card p',
    '#loginBtn', '#guestBtn', '#loginModeToggle', '#passkeyBtn', '.login-card label', '[data-ui-text]',
    '#btnNewSession strong', '#btnNewSession span', '#sessionArchiveToggle',
    '#btnSettings', '#btnProtocols', '#btnLogout', '#welcomeQuestion',
    '#coreLegendTiers', '#coreLegendFormat', '#coreLegendKeys',
    '#coreModeManage', '#compactNow', '#coreInstallTitle',
    '#coreInstallUpdateNow', '#coreInstallToManage', '#coreInstallCloudCheck',
    '#coreInstallCancel', '#coreInstallGo', '#protoBack'
  ].join(',');
  function current() {
    var p = root.CoreUIPreferences && root.CoreUIPreferences.load();
    var choice = p && p.uiLanguage || 'auto';
    var browser = root.navigator && root.navigator.language || 'de';
    return choice === 'auto' ? (/^en(?:-|$)/i.test(browser) ? 'en' : 'de') : choice;
  }
  function apply(){
    if (!root.document || !root.document.querySelectorAll) return;
    var lang = current();
    root.document.documentElement.lang = lang;
    root.document.documentElement.setAttribute('data-coreui-ui-lang',lang);
    Array.prototype.forEach.call(root.document.querySelectorAll(selectors), function(node){
      if (!node || node.children && node.children.length) return;
      var now = String(node.textContent || '');
      if (!original.has(node) || (written.has(node) && written.get(node) !== now)) original.set(node, now);
      var de = original.get(node), key = de.trim();
      if (!Object.prototype.hasOwnProperty.call(en,key)) return;
      var replacement = lang === 'en' ? en[key] : key;
      node.textContent = de.replace(key,replacement);
      written.set(node, node.textContent);
    });
    var placeholders = [['settingsNavSearch','Einstellungen durchsuchen','Search settings'],
      ['inputMessage','Nachricht an CoreAI…','Message CoreAI…']];
    placeholders.forEach(function(entry){
      var input = root.document.getElementById(entry[0]);
      if(input && input.getAttribute('placeholder') !== null)
        input.setAttribute('placeholder',lang === 'en' ? entry[2] : entry[1]);
    });
  }
  root.CoreUIUiLanguage = Object.freeze({apply:apply,current:current});
  if (root.document) {
    if (root.document.readyState === 'loading') {
      root.document.addEventListener('DOMContentLoaded',apply);
    } else apply();
    root.addEventListener('coreui:preferences',apply);
  }
})(typeof window !== 'undefined' ? window : this);
