/* CoreAI 0.6.71: explicit interface translations, never machine translate
   chat content, prompts, memory facts, account data or model output.
   0.8.82: German stays the source text of the interface. A language file
   (js/coreui-ui-lang-en.js) registers itself in window.CoreUIUiLocales with
   exact texts, optional patterns for texts with numbers or names, and is read
   here. Translated are the text of the page and the attributes placeholder,
   title and aria-label, also of everything the page draws later (a watcher
   follows the page while a language other than German is shown) and the
   texts of the browser's own alert, confirm and prompt boxes. Never touched:
   messages, Mara's answers and thinking, chat, project and file names, code
   and anything marked translate="no". German needs no file and no watcher. */
(function (root) {
  'use strict';
  var locales = root.CoreUIUiLocales = root.CoreUIUiLocales || {};
  var ATTRS = ['placeholder', 'title', 'aria-label', 'aria-valuetext'];
  // Places that hold what people, Mara or a Core wrote. Their text stays as it is.
  var SKIP = [
    'script', 'style', 'noscript', '[translate="no"]', '[data-no-translate]',
    '.msg-markdown', '.msg-row.user .msg-bubble', '.msg-row.ember:not(.is-failed) .msg-bubble:not(.msg-deep-research)',
    '.thinking-body', '.msg-core-persona', '.msg-operator-persona', '.msg-file-name', '.attach-name:not(#attachUploadName)',
    '.ember-suggested-reply', '.session-item-title', '.sc-switch-item > span',
    // 0.8.85: the chip "3 mehr" after the domains is CoreAI's own text.
    '.dr-step-text', '.dr-report-title', '.dr-toc-link', '.dr-src', '.dr-src-domain', '.dr-chip:not(.dr-chip-more)', '.dr-done-title',
    '#projectHomeName', '#projectHomeDescription', '#projectHomeBreadcrumbName', '.project-pinned-open .project-nav-label',
    '.project-directory-copy strong', '.project-chat-result-main strong', '.project-chat-result-main small:not(.project-chat-result-when)',
    '.project-source-filetext strong', '.project-nav-locked-chat',
    // 0.8.83: in the work steps, web page titles and addresses, file names and the technical values
    // of a step's details. Mara's own notes carry data-no-translate (js/coreui-work-events.js).
    '.work-site-title', '.work-site-host', '.work-research-url', '.work-source-file', '.work-task-name', '.work-flow dd',
    // 0.8.84: the change notes in the update window come from the CHANGELOG and stay as written;
    // only the window's own line under them ("Weitere Änderungen stehen im CHANGELOG.") is translated.
    '.cu-notes > :not(.cu-more)'
  ].join(',');
  // Fields and code: what is typed or shown inside stays, their placeholder and label are translated.
  // 0.8.84: a pre marked data-ui-status holds CoreAI's own status text for a moment ("Lädt die Lizenz …")
  // and is translated; once the page puts the real text in, the mark goes and the text stays as written.
  var KEEP_INSIDE = 'textarea, pre:not([data-ui-status]), [contenteditable="true"], [contenteditable=""]';
  var original = new WeakMap();   // node -> the German text
  var written = new WeakMap();    // node -> the text this file last wrote
  var attrOriginal = new WeakMap(); // element -> {attribute: German text}
  var attrWritten = new WeakMap();  // element -> {attribute: text this file last wrote}
  var cache = {};
  var upper = {};
  var shown = '';
  var observer = null;
  var LETTER = /[A-Za-zÀ-ÖØ-öø-ÿ]/;

  function own(object, key) { return Object.prototype.hasOwnProperty.call(object, key); }
  function supported(code) { return code === 'de' || (!!code && own(locales, code)); }

  // The language shown: the saved choice, or the one passed (a setting not saved yet).
  function current(wanted) {
    var p = wanted === undefined && root.CoreUIPreferences && root.CoreUIPreferences.load();
    var choice = (wanted === undefined ? p && p.uiLanguage : wanted) || 'auto';
    if (choice !== 'auto' && supported(choice)) return choice;
    if (choice !== 'auto') return 'de';
    // Automatic: the browser's language when CoreAI has it, German for German browsers,
    // otherwise English, so a visitor who does not read German is not met with German.
    var browser = String(root.navigator && root.navigator.language || 'de').toLowerCase();
    var base = browser.split('-')[0];
    if (supported(base)) return base;
    return supported('en') ? 'en' : 'de';
  }

  function upperTable(lang) {
    if (upper[lang]) return upper[lang];
    var table = {}, dict = locales[lang] && locales[lang].texts || {};
    Object.keys(dict).forEach(function (key) {
      var big = key.toUpperCase();
      if (big !== key && !own(dict, big) && !own(table, big)) table[big] = String(dict[key]).toUpperCase();
    });
    return (upper[lang] = table);
  }

  function exact(key, lang) {
    var dict = locales[lang] && locales[lang].texts;
    if (!dict) return null;
    if (own(dict, key)) return dict[key];
    if (LETTER.test(key) && key === key.toUpperCase()) {
      var big = upperTable(lang);
      if (own(big, key)) return big[key];
    }
    return null;
  }

  // One text in the chosen language, or null when the language file has none for it.
  // Signs around a text ("⚠ ", "…", ":", "(", ")", "**") stay and the text between them is looked up.
  function lookup(text, lang) {
    var key = String(text).replace(/\s+/g, ' ').trim();
    if (!key || !LETTER.test(key)) return null;
    var parts = /^([^A-Za-zÀ-ÖØ-öø-ÿ0-9]*)([\s\S]*?)([^A-Za-zÀ-ÖØ-öø-ÿ0-9]*)$/.exec(key) || ['', '', key, ''];
    var tries = [[key, '', ''], [parts[2] + parts[3], parts[1], ''], [parts[2], parts[1], parts[3]]];
    var hit, i;
    for (i = 0; i < tries.length; i++) {
      if (!tries[i][0] || (i > 0 && tries[i][0] === key)) continue;
      hit = exact(tries[i][0], lang);
      if (hit !== null) return tries[i][1] + hit + tries[i][2];
    }
    var patterns = locales[lang] && locales[lang].patterns || [];
    // 0.8.85: a text with line breaks (a prompt with a numbered list) is first matched as written,
    // so its English text keeps the lines; then as one line, like every other text.
    var raw = String(text).trim();
    var shapes = raw !== key && raw.indexOf('\n') !== -1 ? [[raw, '', ''], tries[0], tries[1]] : [tries[0], tries[1]];
    var seen = [];
    for (i = 0; i < shapes.length; i++) {
      if (!shapes[i][0] || seen.indexOf(shapes[i][0]) !== -1) continue;
      seen.push(shapes[i][0]);
      for (var j = 0; j < patterns.length; j++) {
        var match = patterns[j][0].exec(shapes[i][0]);
        if (!match) continue;
        var rule = patterns[j][1];
        var made = typeof rule === 'function'
          ? rule(match, function (inner) { return translate(inner, lang); })
          : shapes[i][0].replace(patterns[j][0], rule);
        if (typeof made === 'string') return shapes[i][1] + made;
      }
    }
    return null;
  }

  // 0.8.84: a word with two meanings gets a context. Inside an element with data-ui-context="update"
  // the key "update|Wiederholen" (Retry) comes before "Wiederholen" (Redo in the image editor).
  function contextOf(element) {
    var holder = element && element.closest && element.closest('[data-ui-context]');
    return holder ? String(holder.getAttribute('data-ui-context') || '') : '';
  }

  function translate(text, lang, context) {
    lang = lang || current();
    var value = String(text === null || text === undefined ? '' : text);
    if (lang === 'de' || !locales[lang]) return value;
    // 0.8.93: a numeric date on its own ("07.12.2026", "8.12.2026, 21:06:15", "14:32, 07.12.26") is written
    // the way the language writes dates ("07/12/2026"). The language file says which texts are dates.
    if (!LETTER.test(value) && typeof locales[lang].date === 'function') {
      var day = locales[lang].date(value.trim());
      if (typeof day === 'string') return value.match(/^\s*/)[0] + day + value.match(/\s*$/)[0];
    }
    // 0.8.88: a figure on its own ("4.321") in an element with data-ui-context="number" is written the
    // way the language writes figures ("4,321"). Other texts without letters stay as they are.
    if (context === 'number' && !LETTER.test(value) && typeof locales[lang].number === 'function') {
      var figure = locales[lang].number(value);
      if (typeof figure === 'string') return figure;
    }
    if (context) {
      var inContext = exact(context + '|' + value.replace(/\s+/g, ' ').trim(), lang);
      if (inContext !== null) return value.match(/^\s*/)[0] + inContext + value.match(/\s*$/)[0];
    }
    var store = cache[lang] || (cache[lang] = {count: 0, map: {}});
    var hit;
    if (own(store.map, value)) hit = store.map[value];
    else {
      if (store.count > 4000) { store.map = {}; store.count = 0; }
      var found = lookup(value, lang);
      // 0.8.93: a numeric date inside a translated text is written the language's way too ("Saved on 07/12/2026.").
      if (found !== null && typeof locales[lang].dates === 'function') found = locales[lang].dates(found);
      hit = found === null ? null : value.match(/^\s*/)[0] + found + value.match(/\s*$/)[0];
      store.map[value] = hit;
      store.count++;
    }
    return hit === null ? value : hit;
  }

  // True for a text inside people's words, a field or code.
  function skipped(element) {
    return !!(element && element.closest && (element.closest(SKIP) || element.closest(KEEP_INSIDE)));
  }
  // True for an element whose own placeholder, title and label stay.
  function skippedAttributes(element) {
    return !!(element && element.closest && (element.closest(SKIP)
      || (element.parentElement && element.parentElement.closest(KEEP_INSIDE))));
  }

  function textNode(node, lang) {
    var now = node.nodeValue;
    if (!original.has(node) || written.get(node) !== now) original.set(node, now);
    var source = original.get(node);
    var next = lang === 'de' ? source : translate(source, lang, contextOf(node.parentElement));
    if (next !== now) node.nodeValue = next;
    written.set(node, next);
  }

  function attribute(element, name, lang) {
    var now = element.getAttribute(name);
    var keep = attrOriginal.get(element), last = attrWritten.get(element);
    if (now === null) {
      if (keep) { delete keep[name]; if (last) delete last[name]; }
      return;
    }
    if (!keep) { keep = {}; attrOriginal.set(element, keep); }
    if (!last) { last = {}; attrWritten.set(element, last); }
    if (!own(keep, name) || last[name] !== now) keep[name] = now;
    var next = lang === 'de' ? keep[name] : translate(keep[name], lang, contextOf(element));
    last[name] = next;
    if (next !== now) element.setAttribute(name, next);
  }

  function attributes(element, lang) {
    for (var i = 0; i < ATTRS.length; i++) {
      if (element.hasAttribute(ATTRS[i]) || (attrOriginal.get(element) && own(attrOriginal.get(element), ATTRS[i]))) {
        attribute(element, ATTRS[i], lang);
      }
    }
  }

  // A part of the page and everything in it, except the places that hold people's own words.
  function walk(start, lang) {
    if (!start) return;
    if (start.nodeType === 3) {
      if (!skipped(start.parentElement)) textNode(start, lang);
      return;
    }
    if (start.nodeType !== 1 || skippedAttributes(start)) return;
    attributes(start, lang);
    if (start.matches(KEEP_INSIDE)) return;
    var doc = start.ownerDocument || root.document;
    var walker = doc.createTreeWalker(start, 5 /* elements and texts */, {
      acceptNode: function (node) {
        if (node.nodeType !== 1) return 1;
        if (node.matches(SKIP)) return 2; // rejected with everything in it
        if (node.matches(KEEP_INSIDE)) { attributes(node, lang); return 2; }
        return 1;
      }
    });
    var node;
    while ((node = walker.nextNode())) {
      if (node.nodeType === 1) attributes(node, lang);
      else textNode(node, lang);
    }
  }

  function changed(records) {
    if (shown === 'de') return;
    for (var i = 0; i < records.length; i++) {
      var record = records[i];
      if (record.type === 'childList') {
        for (var j = 0; j < record.addedNodes.length; j++) {
          var added = record.addedNodes[j];
          if (added.isConnected === false) continue;
          if (added.nodeType === 3) { if (!skipped(added.parentElement)) textNode(added, shown); }
          else if (added.nodeType === 1 && !skipped(added.parentElement)) walk(added, shown);
          else if (added.nodeType === 1 && !skippedAttributes(added)) attributes(added, shown);
        }
      } else if (record.type === 'characterData') {
        if (record.target.parentElement && !skipped(record.target.parentElement)) textNode(record.target, shown);
      } else if (record.type === 'attributes') {
        if (!skippedAttributes(record.target)) attribute(record.target, record.attributeName, shown);
      }
    }
  }

  function watch(on) {
    if (!root.MutationObserver || !root.document || !root.document.documentElement) return;
    if (on && !observer) {
      observer = new root.MutationObserver(changed);
      observer.observe(root.document.documentElement, {childList: true, subtree: true, characterData: true,
        attributes: true, attributeFilter: ATTRS});
    } else if (!on && observer) {
      observer.disconnect();
      observer = null;
    }
  }

  function apply() {
    if (!root.document || !root.document.documentElement) return;
    var lang = current();
    var html = root.document.documentElement;
    html.lang = lang;
    html.setAttribute('data-coreui-ui-lang', lang);
    if (lang === 'de' && shown === '') { shown = 'de'; return; } // German page as written: nothing to do
    if (observer) changed(observer.takeRecords());
    shown = lang;
    if (root.document.body) walk(root.document.body, lang);
    watch(lang !== 'de');
  }

  // The browser's own boxes show translated texts as well; what people typed stays.
  ['alert', 'confirm', 'prompt'].forEach(function (name) {
    var native = root[name];
    if (typeof native !== 'function' || native.coreuiTranslated) return;
    var box = function (message) {
      var args = Array.prototype.slice.call(arguments);
      if (args.length && message !== null && message !== undefined) args[0] = translate(String(message));
      return native.apply(root, args);
    };
    box.coreuiTranslated = true;
    root[name] = box;
  });

  function register(lang, locale) {
    if (!/^[a-z]{2}$/.test(String(lang)) || lang === 'de' || !locale || typeof locale.texts !== 'object') return false;
    locales[lang] = locale;
    delete cache[lang];
    delete upper[lang];
    if (root.document && root.document.readyState !== 'loading') apply();
    return true;
  }

  root.CoreUIUiLanguage = Object.freeze({apply: apply, current: current, translate: translate,
    t: function (text) { return translate(text); }, register: register,
    languages: function () { return ['de'].concat(Object.keys(locales)); }});
  if (root.document) {
    if (root.document.readyState === 'loading') {
      root.document.addEventListener('DOMContentLoaded', apply);
    } else apply();
    root.addEventListener('coreui:preferences', apply);
  }
})(typeof window !== 'undefined' ? window : this);
