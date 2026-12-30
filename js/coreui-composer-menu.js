/* CoreAI: TCI Interface 0.6.43: the + menu of the input field (operator, 07.11.2026).
   The paperclip becomes a + that opens a menu:
     ANHÄNGEN     Fotos, Kamera (devices with a camera), Dateien
     WERKZEUGE    Bild erstellen, Websuche, Recherche, Im Browser erledigen (0.8.96), Deep Research
     KONNEKTOREN  in Vorbereitung (roadmap P14); a later extension registers its entries
                  with CoreAIComposerMenu.registerConnector({id, label, detail, onSelect})
   A tool sets a chip in the input field ("Bild erstellen" with Normal / Groß). On sending,
   the chip becomes a short mark in front of the message ([[bild]], [[bild:gross]],
   [[websuche]], [[recherche]]); the server turns it into Mara's instruction
   (api/console_composer_intent.php), the bubble shows it as a chip again. Entries the
   account may not use (api/composer_tools.php) stay visible, greyed, with the reason.
   0.8.96: "Im Browser erledigen" ([[browser-aufgabe]], tool "task" here, a browse intent with
   write on the server): Mara may fill in forms on websites the person allows, and the person
   confirms every submit in the browser card.
   0.9.12 (#452): under Websuche, Recherche, Im Browser erledigen and Deep Research one more line
   says who gets the data on this installation (SearXNG, the fallbacks, Open-Meteo, websites). */
(function () {
  'use strict';

  var btn = document.getElementById('btnAttach');
  var input = document.getElementById('fileInput');
  var textarea = document.getElementById('inputMessage');
  var field = textarea ? textarea.closest('.composer-field') : null;
  var frame = btn ? btn.closest('.composer-frame') : null;
  if (!btn || !input || !field || !frame) return;

  // 0.7.38: [[deep-research]], and [[deep-research-edit:ID]] for a change to plan ID.
  var MARK_RE = /^\s*\[\[(bild(?::gross)?(?::[124])?(?::(?:edit|edit-kreativ|real|kreativ|disclose|edit-disclose))?|websuche|recherche|browser-aufgabe|deep-research(?:-edit:\d{1,18})?)\]\]\s*/;
  var MARKS = { image: '[[bild]]', imageLarge: '[[bild:gross]]', web: '[[websuche]]', browse: '[[recherche]]', task: '[[browser-aufgabe]]', deep: '[[deep-research]]' };
  var LABEL = { image: 'Bild erstellen', web: 'Websuche', browse: 'Recherche', task: 'Im Browser erledigen', deep: 'Deep Research' };
  var DEFAULT_ACCEPT = input.getAttribute('accept') || '';
  var ICONS = {
    photo: '<rect x="3.5" y="4.5" width="17" height="15" rx="1"/><circle cx="9" cy="10" r="1.8"/><path d="M4 18l5.5-5.5 4 4 2.5-2.5 4.5 4.5"/>',
    camera: '<path d="M4 8h3.2l1.6-2.5h6.4L16.8 8H20v11H4z"/><circle cx="12" cy="13.3" r="3.3"/>',
    file: '<path d="M21.44 11.05 12.25 20.24a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/>',
    image: '<path d="M12 3l1.8 4.6L18.5 9l-4.7 1.5L12 15l-1.8-4.5L5.5 9l4.7-1.4z"/><path d="M18.5 15.5l.8 2 2 .8-2 .8-.8 2-.8-2-2-.8 2-.8z"/>',
    web: '<circle cx="12" cy="12" r="8.5"/><path d="M3.5 12h17M12 3.5c2.6 2.4 3.6 5.2 3.6 8.5s-1 6.1-3.6 8.5c-2.6-2.4-3.6-5.2-3.6-8.5s1-6.1 3.6-8.5z"/>',
    browse: '<rect x="3.5" y="4.5" width="17" height="15"/><path d="M3.5 8.5h17"/><circle cx="11" cy="14" r="2.6"/><path d="M13 16l2.6 2.6"/>',
    task: '<rect x="3.5" y="4.5" width="17" height="15"/><path d="M3.5 8.5h17"/><path d="M8 15.5l2.3 2.3L16 12"/>',
    deep: '<path d="M4 16l7.5-7.5 2.5 2.5L6.5 18.5z"/><path d="M11.5 8.5l2-2 3.5 3.5-2 2"/><path d="M17 6l2-2M9 20h7M12.5 15.5V20"/>',
    plug: '<path d="M9 3.5v4M15 3.5v4"/><path d="M6.5 7.5h11v3a5.5 5.5 0 0 1-11 0z"/><path d="M12 16v4.5"/>',
    book: '<path d="M12 6.5C10 4.8 7 4.5 3.5 5v14c3.5-.5 6.5-.2 8.5 1.5 2-1.7 5-2 8.5-1.5V5C17 4.5 14 4.8 12 6.5zM12 6.5v14"/>',
    plus: '<path d="M12 5v14M5 12h14"/>',
    close: '<path d="M6.5 6.5l11 11M17.5 6.5l-11 11"/>'
  };

  var current = null;      // {tool, size}
  var tools = null;        // answer of api/composer_tools.php
  var toolsAt = 0;
  var filesAvailable = true;
  var connectors = [];
  var skillsEntry = null;  // 0.7.84 (P12 B): "Skills für diesen Chat" (js/coreui-chat-skills.js)
  var menu = null;

  function svg(name, cls) {
    return '<svg class="' + (cls || 'cm-icon') + '" viewBox="0 0 24 24" aria-hidden="true">' + ICONS[name] + '</svg>';
  }
  function el(tag, cls, text) {
    var node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text != null) node.textContent = String(text);
    return node;
  }

  /** The tool of a message and its text without the mark (pure). */
  function parse(text) {
    var value = String(text == null ? '' : text);
    var m = MARK_RE.exec(value);
    if (!m) return { intent: null, text: value, label: '' };
    var deepMatch = /^deep-research(?:-edit:(\d+))?$/.exec(m[1]);
    if (deepMatch) {
      var deepIntent = { tool: 'deep', size: 'normal' };
      if (deepMatch[1]) deepIntent.edit = Number(deepMatch[1]);
      return { intent: deepIntent, text: value.slice(m[0].length), label: label(deepIntent) };
    }
    var intent = m[1] === 'bild' ? { tool: 'image', size: 'normal' }
      : m[1] === 'bild:gross' ? { tool: 'image', size: 'large' }
      : m[1] === 'websuche' ? { tool: 'web', size: 'normal' }
      : m[1] === 'browser-aufgabe' ? { tool: 'task', size: 'normal' } : { tool: 'browse', size: 'normal' };
    if (m[1].indexOf('bild') === 0) {
      intent = { tool: 'image', size: m[1].indexOf(':gross') !== -1 ? 'large' : 'normal' };
      var countMatch = /:([124])(?=:|$)/.exec(m[1]);
      if (countMatch) intent.count = Number(countMatch[1]);
      var modeMatch = /:(edit|edit-kreativ|real|kreativ|disclose|edit-disclose)$/.exec(m[1]);
      if (modeMatch) intent.image_mode = modeMatch[1];
    }
    return { intent: intent, text: value.slice(m[0].length), label: label(intent) };
  }
  function label(intent) {
    if (!intent) return '';
    if (intent.tool === 'deep' && intent.edit) return 'Deep Research · Plan ändern';
    if (intent.tool === 'image') return (String(intent.image_mode || '').indexOf('edit') === 0 ? 'Bild bearbeiten' : 'Bild erstellen')
      + (intent.count ? ' · ' + intent.count + (intent.count === 1 ? ' Bild' : ' Bilder') : '')
      + (intent.size === 'large' ? ' · Groß' : '');
    return LABEL[intent.tool];
  }
  function mark(intent) {
    if (!intent) return '';
    if (intent.tool === 'image') return '[[bild' + (intent.size === 'large' ? ':gross' : '') + (intent.count ? ':' + intent.count : '')
      + (['edit','edit-kreativ','real','kreativ','disclose','edit-disclose'].indexOf(intent.image_mode) !== -1 ? ':' + intent.image_mode : '') + ']]';
    if (intent.tool === 'deep' && intent.edit) return '[[deep-research-edit:' + intent.edit + ']]';
    return MARKS[intent.tool] || '';
  }

  // --- The chip in the input field ----------------------------------------------------------
  var chip = el('div', 'composer-intent');
  chip.hidden = true;
  chip.setAttribute('aria-live', 'polite');
  var chipLabel = el('span', 'composer-intent-label');
  var sizeBox = el('span', 'composer-intent-size');
  var sizeNormal = el('button', 'composer-intent-size-btn', 'Normal');
  var sizeLarge = el('button', 'composer-intent-size-btn', 'Groß');
  [sizeNormal, sizeLarge].forEach(function (b) { b.type = 'button'; });
  sizeNormal.title = '512 × 512, etwa eine Minute';
  sizeLarge.title = '1024 × 1024, drei bis vier Minuten';
  sizeBox.appendChild(sizeNormal);
  sizeBox.appendChild(sizeLarge);
  var countBox = el('span', 'composer-intent-size');
  countBox.setAttribute('role', 'group');
  countBox.setAttribute('aria-label', 'Anzahl der Bilder');
  var countButtons = [1, 2, 4].map(function (n) {
    var b = el('button', 'composer-intent-size-btn', String(n));
    b.type = 'button';
    b.setAttribute('aria-label', n + (n === 1 ? ' Bild' : ' Bilder'));
    b.addEventListener('click', function () { if (current) { current.count = n; renderChip(); } });
    countBox.appendChild(b);
    return b;
  });
  var chipClose = el('button', 'composer-intent-close');
  var disclosure = el('select', 'composer-intent-disclosure');
  disclosure.setAttribute('aria-label', 'KI-Offenlegung');
  [['none','Nur Herkunftsdaten'],['required','Offenlegung erforderlich']].forEach(function (entry) {
    var option = el('option', '', entry[1]); option.value = entry[0]; disclosure.appendChild(option);
  });
  disclosure.title = 'Sichtbaren Hinweis nur bei festgestellter Offenlegungspflicht aktivieren. Nutzung, Publikum und Kontext sind entscheidend; ein Fotostil allein genügt nicht.';
  disclosure.addEventListener('change', function () {
    if (!current || current.tool !== 'image') return;
    var editing = String(current.image_mode || '').indexOf('edit') === 0;
    current.image_mode = editing ? (disclosure.value === 'required' ? 'edit-disclose' : 'edit')
      : (disclosure.value === 'required' ? 'disclose' : '');
    renderChip();
  });
  chipClose.type = 'button';
  chipClose.setAttribute('aria-label', 'Werkzeug entfernen');
  chipClose.innerHTML = svg('close');
  chip.appendChild(chipLabel);
  chip.appendChild(sizeBox);
  chip.appendChild(countBox);
  chip.appendChild(disclosure);
  chip.appendChild(chipClose);
  field.insertBefore(chip, textarea);

  function renderChip() {
    chip.hidden = !current;
    if (!current) return;
    chip.setAttribute('data-tool', current.tool);
    chipLabel.innerHTML = svg(current.tool === 'image' ? 'image' : current.tool) + '<span></span>';
    chipLabel.lastChild.textContent = current.tool === 'deep' && current.edit ? (current.title || 'Plan ändern') : LABEL[current.tool];
    chip.setAttribute('data-edit', current.edit ? 'true' : 'false');
    sizeBox.hidden = current.tool !== 'image';
    countBox.hidden = current.tool !== 'image';
    disclosure.hidden = current.tool !== 'image';
    disclosure.value = ['disclose','edit-disclose'].indexOf(current.image_mode) !== -1 ? 'required' : 'none';
    if (String(current.image_mode || '').indexOf('edit') === 0) chipLabel.lastChild.textContent = 'Bild bearbeiten';
    countButtons.forEach(function (b, i) { b.setAttribute('aria-pressed', (current.count || 1) === [1, 2, 4][i] ? 'true' : 'false'); });
    sizeNormal.setAttribute('aria-pressed', current.size === 'large' ? 'false' : 'true');
    sizeLarge.setAttribute('aria-pressed', current.size === 'large' ? 'true' : 'false');
  }
  function setIntent(tool, size, count, deepEdit, imageMode) {
    current = tool ? { tool: tool, size: size === 'large' ? 'large' : 'normal' } : null;
    if (current && tool === 'image' && [1, 2, 4].indexOf(count) !== -1) current.count = count;
    if (current && tool === 'image' && ['edit','edit-kreativ','real','kreativ','disclose','edit-disclose'].indexOf(imageMode) !== -1) current.image_mode = imageMode;
    // 0.7.38: Bearbeiten on a Deep Research plan: the chip names the plan, the message changes it.
    if (current && tool === 'deep' && deepEdit && deepEdit.id) { current.edit = Number(deepEdit.id); current.title = String(deepEdit.title || ''); }
    renderChip();
  }
  sizeNormal.addEventListener('click', function () { if (current) { current.size = 'normal'; renderChip(); } });
  sizeLarge.addEventListener('click', function () { if (current) { current.size = 'large'; renderChip(); } });
  chipClose.addEventListener('click', function () { setIntent(null); textarea.focus(); });

  // --- The + button and the menu -------------------------------------------------------------
  btn.innerHTML = svg('plus');
  btn.classList.add('composer-plus-btn');
  btn.setAttribute('aria-label', 'Anhängen und Werkzeuge');
  btn.setAttribute('aria-haspopup', 'menu');
  btn.setAttribute('aria-expanded', 'false');

  function loadTools(force) {
    // Guest image credits can change after every generated picture. Do not
    // reuse a stale tool menu that still offers image generation at zero left.
    if (!force && tools && !tools.guest && Date.now() - toolsAt < 60000) return Promise.resolve(tools);
    return fetch('./api/composer_tools.php', { credentials: 'include', cache: 'no-store', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) {
        if (data && data.ok && data.tools) { tools = data; toolsAt = Date.now(); }
        return tools;
      })
      .catch(function () { return tools; });
  }
  function toolState(id) {
    // Unknown (older server, no answer): offered; the server checks anyway.
    var entry = tools && tools.tools ? tools.tools[id] : null;
    return entry
      ? { on: !!entry.on, why: String(entry.why || ''), limit: Number(entry.limit), left: Number(entry.left) }
      : { on: true, why: '' };
  }
  // 0.9.12 (#452): one line under the web tools that says who gets the data, from this
  // installation's configuration (api/composer_tools.php, "flow"). An older server sends no
  // flow: no line. The names come from the server; the sentence is built here in German and the
  // language file translates it whole.
  function names(list) {
    list = (Array.isArray(list) ? list : []).map(String).filter(Boolean);
    return list.length < 2 ? (list[0] || '') : list.slice(0, -1).join(', ') + ' und ' + list[list.length - 1];
  }
  function flowLine(id) {
    var flow = tools && tools.flow;
    if (!flow || !flow.searxng) return '';
    var where = String(flow.searxng.where || ''), host = String(flow.searxng.host || '');
    var search = where === 'host' && host ? 'SearXNG unter ' + host
      : where === 'external' ? 'ein externes SearXNG' : 'das SearXNG dieser Installation';
    var then = names(id === 'deep' ? flow.deep_fallback : flow.fallback);
    var line = 'Suchbegriffe gehen an ' + search + (then ? ', ersatzweise an ' + then : '');
    // 0.9.13: Deep Research also asks the MCP tool the owner switched on, with every search.
    var mcp = id === 'deep' && flow.mcp ? flow.mcp : null;
    if (mcp) {
      var mcpHost = String(mcp.host || '');
      line += ', außerdem an ' + (mcp.where === 'host' && mcpHost ? 'das MCP-Werkzeug unter ' + mcpHost
        : mcp.where === 'external' ? 'einen externen MCP-Server' : 'einen MCP-Server dieser Installation');
    }
    if (id !== 'web') return line + '; Webseiten sehen die Adresse dieses Servers, nicht deine.';
    var weather = names(flow.weather);
    return line + (weather ? ', Wetterfragen an ' + weather : '') + '.';
  }
  function hasCamera() {
    try {
      return !!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches) || 'ontouchstart' in window;
    } catch (e) { return false; }
  }

  function pick(accept, capture) {
    input.setAttribute('accept', accept);
    if (capture) input.setAttribute('capture', capture); else input.removeAttribute('capture');
    close();
    input.click();
  }
  // After the picker, the input is the plain "Dateien" input again.
  input.addEventListener('change', function () {
    setTimeout(function () { input.setAttribute('accept', DEFAULT_ACCEPT); input.removeAttribute('capture'); }, 0);
  });

  function item(def) {
    var b = el('button', 'cm-item' + (def.disabled ? ' is-off' : ''));
    b.type = 'button';
    b.setAttribute('role', 'menuitem');
    if (def.id) b.setAttribute('data-id', def.id);
    if (def.disabled) b.setAttribute('aria-disabled', 'true');
    b.innerHTML = svg(def.icon);
    var text = el('span', 'cm-text');
    text.appendChild(el('span', 'cm-label', def.label));
    if (def.detail) text.appendChild(el('span', 'cm-detail', def.detail));
    if (def.flow && !def.disabled) text.appendChild(el('span', 'cm-flow', def.flow));
    b.appendChild(text);
    if (def.badge) b.appendChild(el('span', 'cm-badge', def.badge));
    if (current && def.tool && current.tool === def.tool) b.classList.add('is-active');
    b.addEventListener('click', function () {
      if (def.disabled) return;
      def.run();
    });
    return b;
  }
  function section(title, items) {
    var box = el('div', 'cm-section');
    box.setAttribute('role', 'group');
    box.setAttribute('aria-label', title);
    box.appendChild(el('div', 'cm-title', title));
    items.forEach(function (i) { box.appendChild(item(i)); });
    return box;
  }

  // 0.9.69 (operator, 30.12.2026): in the chat of the person's own TCI (html.coreui-tci-mode, js/console-app.js) the +
  // menu only attaches. The TCI picks its tools itself and starts a thorough research or a browser task on its own or
  // when the person asks for it (api/personal_tci_rights.php), so there is nothing to choose here.
  function tciChat() {
    return document.documentElement.classList.contains('coreui-tci-mode');
  }

  function build() {
    var image = toolState('image'), web = toolState('web'), browse = toolState('browse'), task = toolState('task'), deep = toolState('deep');
    // An older server does not know the browser task: offered only where the server names it.
    if (tools && tools.tools && !tools.tools.task) task = { on: false, why: 'Auf diesem Server noch nicht eingerichtet' };
    var attach = [
      { id: 'photos', icon: 'photo', label: 'Fotos', detail: 'Bilder aus deiner Galerie', disabled: !filesAvailable,
        run: function () { pick('image/*', null); } }
    ];
    if (hasCamera()) {
      attach.push({ id: 'camera', icon: 'camera', label: 'Kamera', detail: 'Foto aufnehmen und deiner CoreAI zeigen', disabled: !filesAvailable,
        run: function () { pick('image/*', 'environment'); } });
    }
    attach.push({ id: 'files', icon: 'file', label: 'Dateien', detail: filesAvailable ? 'PDF, Audio, Video, Dokumente' : 'Zehn Anhänge sind schon gewählt',
      disabled: !filesAvailable, run: function () { pick(DEFAULT_ACCEPT, null); } });
    var work = [
      { id: 'image', tool: 'image', icon: 'image', label: 'Bild erstellen',
        detail: image.on && Number.isFinite(image.left) && Number.isFinite(image.limit)
          ? 'Gastbilder heute: noch ' + Math.max(0, image.left) + ' von ' + Math.max(0, image.limit)
          : image.on ? 'Deine CoreAI malt ein Bild zu deiner Nachricht' : image.why,
        disabled: !image.on, run: function () { choose('image'); } },
      { id: 'web', tool: 'web', icon: 'web', label: 'Websuche', detail: web.on ? 'Aktuelles aus dem Netz' : web.why,
        flow: flowLine('web'), disabled: !web.on, run: function () { choose('web'); } },
      { id: 'browse', tool: 'browse', icon: 'browse', label: 'Recherche', detail: browse.on ? 'Deine CoreAI liest selbst Webseiten' : browse.why,
        flow: flowLine('browse'), disabled: !browse.on, run: function () { choose('browse'); } },
      { id: 'task', tool: 'task', icon: 'task', label: 'Im Browser erledigen',
        detail: task.on ? 'Füllt Formulare aus, du bestätigst jedes Absenden' : task.why,
        flow: flowLine('task'), disabled: !task.on, run: function () { choose('task'); } },
      { id: 'deep', tool: 'deep', icon: 'deep', label: 'Deep Research', detail: deep.on ? 'Ein Bericht aus vielen Quellen, mit Plan vorab' : deep.why,
        flow: flowLine('deep'), disabled: !deep.on, run: function () { choose('deep'); } }
    ];
    var links = connectors.length ? connectors.map(function (c) {
      return { id: 'connector-' + c.id, icon: 'plug', label: c.label, detail: c.detail || '', disabled: !!c.disabled,
        run: function () { close(); try { c.onSelect(); } catch (e) {} } };
    }) : [{ id: 'connectors', icon: 'plug', label: 'Konnektoren', detail: 'Externe Dienste anbinden', badge: 'In Vorbereitung',
      disabled: true, run: function () {} }];
    var box = el('div', 'composer-menu');
    box.id = 'composerMenu';
    box.setAttribute('role', 'menu');
    box.setAttribute('aria-label', tciChat() ? 'Anhängen' : 'Anhängen und Werkzeuge');
    box.appendChild(section('Anhängen', attach));
    if (tciChat()) {
      box.addEventListener('keydown', onKey);
      return box;
    }
    box.appendChild(section('Werkzeuge', work));
    if (skillsEntry) {
      var skillDetail = '', skillOff = false;
      try { skillDetail = String(skillsEntry.detail() || ''); skillOff = !!skillsEntry.disabled(); } catch (e) { skillOff = true; }
      box.appendChild(section('Skills', [{ id: 'skills', icon: 'book', label: 'Skills für diesen Chat', detail: skillDetail, disabled: skillOff,
        run: function () { close(); try { skillsEntry.onSelect(); } catch (e) {} } }]));
    }
    box.appendChild(section('Konnektoren', links));
    box.addEventListener('keydown', onKey);
    return box;
  }

  function choose(tool) {
    setIntent(tool, current && current.tool === tool ? current.size : 'normal', current && current.count);
    close();
    textarea.focus();
  }

  function focusables() {
    return menu ? Array.prototype.slice.call(menu.querySelectorAll('.cm-item:not(.is-off)')) : [];
  }
  function onKey(event) {
    var list = focusables();
    var index = list.indexOf(document.activeElement);
    if (event.key === 'Escape') { event.preventDefault(); close(); btn.focus(); return; }
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      if (!list.length) return;
      var next = event.key === 'ArrowDown' ? (index + 1) % list.length : (index - 1 + list.length) % list.length;
      list[next].focus();
    }
    if (event.key === 'Tab') close();
  }

  function open() {
    if (menu) return;
    btn.setAttribute('aria-label', tciChat() ? 'Anhängen' : 'Anhängen und Werkzeuge');
    menu = build();
    frame.appendChild(menu);
    btn.setAttribute('aria-expanded', 'true');
    btn.classList.add('is-open');
    var first = focusables()[0];
    if (first) first.focus();
    // The answer may come a moment later: rebuild with what the account may use, without
    // playing the opening again and with the focus on the same entry.
    var shown = menu;
    if (tciChat()) return;
    loadTools(false).then(function () {
      if (!menu || menu !== shown) return;
      var focusedId = menu.contains(document.activeElement) ? document.activeElement.getAttribute('data-id') : null;
      var fresh = build();
      fresh.classList.add('is-settled');
      frame.replaceChild(fresh, menu);
      menu = fresh;
      var list = focusables();
      var again = list.filter(function (b) { return b.getAttribute('data-id') === focusedId; })[0] || list[0];
      if (again && (focusedId !== null || !frame.contains(document.activeElement))) again.focus();
    });
  }
  function close() {
    if (!menu) return;
    if (menu.parentNode) menu.parentNode.removeChild(menu);
    menu = null;
    btn.setAttribute('aria-expanded', 'false');
    btn.classList.remove('is-open');
  }
  btn.addEventListener('click', function (event) {
    event.preventDefault();
    if (menu) close(); else open();
  });
  document.addEventListener('pointerdown', function (event) {
    if (menu && !menu.contains(event.target) && !btn.contains(event.target)) close();
  });
  document.addEventListener('keydown', function (event) {
    if (menu && event.key === 'Escape') { close(); btn.focus(); }
  });

  window.CoreAIComposerMenu = {
    parse: parse,
    label: label,
    /** The text to send: the chosen tool's mark in front (once), then the chip is cleared.
        Without text only when files go along (a Stimmsequenz, a photo). */
    consume: function (text, withFiles) {
      var value = String(text == null ? '' : text);
      var out = window.CoreAIComposerMenu.marked(value, withFiles);
      if (out !== value) setIntent(null);
      return out;
    },
    /** Like consume, but the chip stays (an edit keeps it until it is saved). */
    marked: function (text, withFiles) {
      var value = String(text == null ? '' : text);
      if (!current || MARK_RE.test(value) || (!value.trim() && !withFiles)) return value;
      var rest = value.replace(/^\s+/, '');
      return mark(current) + (rest ? ' ' + rest : '');
    },
    /** The small symbol of a tool, for the chip in the person's bubble. */
    icon: function (tool) { return ICONS[tool] ? svg(tool, 'msg-intent-icon') : ''; },
    /** For an edit: the chip from the stored message, its text without the mark. */
    loadFrom: function (stored, text) {
      var parsed = parse(stored);
      setIntent(parsed.intent ? parsed.intent.tool : null, parsed.intent ? parsed.intent.size : null,
        parsed.intent && parsed.intent.count, null, parsed.intent && parsed.intent.image_mode);
      return parse(text).text;
    },
    current: function () { return current ? Object.assign({}, current) : null; },
    /** Bearbeiten on a Deep Research plan (js/coreui-deep-research.js): the chip names the plan. */
    editDeep: function (id, title) { setIntent('deep', 'normal', null, { id: id, title: title }); textarea.focus(); },
    set: setIntent,
    clear: function () { setIntent(null); },
    open: open,
    close: close,
    filesAvailable: function (yes) { filesAvailable = !!yes; },
    /** Roadmap P14: a connector appears in the menu once an extension registers it. */
    registerConnector: function (def) {
      if (!def || !/^[a-z0-9_-]{1,40}$/.test(String(def.id || '')) || typeof def.onSelect !== 'function') return false;
      connectors = connectors.filter(function (c) { return c.id !== def.id; });
      connectors.push({ id: String(def.id), label: String(def.label || def.id), detail: String(def.detail || ''),
        disabled: !!def.disabled, onSelect: def.onSelect });
      return true;
    },
    refresh: function () { return loadTools(true); },
    /** 0.7.84 (P12 B): the entry "Skills für diesen Chat"; detail() and disabled() are read when the menu opens. */
    registerSkills: function (def) {
      if (!def || typeof def.onSelect !== 'function' || typeof def.detail !== 'function' || typeof def.disabled !== 'function') return false;
      skillsEntry = def;
      return true;
    }
  };
})();
