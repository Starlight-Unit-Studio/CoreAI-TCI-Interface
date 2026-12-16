/* CoreAI 0.5.75: Core chip under the composer. The menu lists the Cores
   installed in Ollama (like the KI-Profil). The separate Denkaufwand picker
   controls the existing per-account Thinking API; both settings apply from
   the next message on. A running
   turn keeps what it started with. A chosen local Core is loaded right away
   by the server, the chip shows LÄDT until Ollama holds it in memory.
   0.5.76: Gemma tiers carry TCI names (Schnell, Normal, Pro, Premium; the
   server decides, see coreui_core_label). The technical names live in the
   legend next to the chip, together with formatting and commands.
   The list keeps a fixed order (Schnell, Normal, Plus, Pro, Premium, then
   Cores with their own name), one row per tier: a tier that also runs in
   the cloud gets a Lokal/Cloud switch in its row. A missing local tier
   stays greyed but opens the install window (coreui-core-install.js).
   Admins find "Cores verwalten" (updates) below the list.
   0.5.79: the dot tells the state: green is the Core in use, yellow an
   installed Core on standby, red one that is missing or not available;
   the gold pulse marks the Core that is loading.
   0.5.83: the Ollama list loads when the chat opens; the legend lists the
   TCI tiers only.
   0.6.34: a Core that hears audio shows a speaker, one the live conversation
   can run on the live waves, both left of the check mark.
   0.8.15: EXTERNE CORES below: the Cores of the external adapter this account
   may use ("extern:<name>"); they run at the provider and are never loaded. */
(function () {
  'use strict';

  var API = './api/user_settings.php';
  var MODELS = './api/models.php';
  var POLL_MS = 2000;
  var POLL_LIMIT = 45; // about 90 s

  function shortCore(name) {
    var s = String(name || '').trim().replace(/:latest$/, '');
    return s || 'Core';
  }
  function modelKey(name) {
    var s = String(name || '').trim().toLowerCase();
    return s && s.indexOf(':') < 0 ? s + ':latest' : s;
  }
  function isCloud(name) { return /(?:^|[:._-])cloud(?:$|[:._-])/i.test(String(name || '')); }
  // Tags from any vendor are distinguished by their *actual* Ollama name.
  // Installing a variant does not silently activate it.
  function isUncensored(name) { return /(?:^|[^a-z0-9])uncensored(?:$|[^a-z0-9])/i.test(String(name || '')); }
  function sameCore(a, b) { return !!modelKey(a) && modelKey(a) === modelKey(b); }
  function shortLabel(label) { return String(label || '').replace(/^TCI\s+/, '') || 'Core'; }
  function isGenerator(name) { return /^ember-coreui:gen$/i.test(String(name || '').trim()); }
  function isExternal(name) { return /^extern:/i.test(String(name || '').trim()); }

  // Mirror of coreui_core_tier() for names the server has not labelled yet.
  var TIER_KEYS = ['schnell', 'normal', 'plus', 'pro', 'premium'];
  var TIERS = [['e2b', 'TCI Core Schnell', 'Gemma 4 E2B'], ['e4b', 'TCI Core Normal', 'Gemma 4 E4B'],
    ['12b', 'TCI Core Plus', 'Gemma 4 12B'], ['26b', 'TCI Core Pro', 'Gemma 4 26B'],
    ['31b', 'TCI Core Premium', 'Gemma 4 31B']];
  function tierLabel(name) {
    var m = String(name || '').trim().toLowerCase();
    // 0.8.15: an external Core keeps its own name (never a TCI tier).
    if (/^extern:/.test(m)) return '';
    if (/^ember-core(?:ui)?:e2b$/.test(m)) return TIERS[0][1];
    if (/^ember-core(?:ui)?:e4b$/.test(m)) return TIERS[1][1];
    if (/^ember-core(?:ui)?:(?:12b|26b|31b)$/.test(m)) {
      var suffix = m.split(':')[1];
      for (var t = 2; t < TIERS.length; t++) {
        if (TIERS[t][0] === suffix) return TIERS[t][1];
      }
    }
    if (!/gemma-?4/.test(m)) return '';
    for (var i = 0; i < TIERS.length; i++) {
      if (new RegExp('(^|[^a-z0-9])' + TIERS[i][0] + '(?![a-z0-9])').test(m)) return TIERS[i][1];
    }
    return '';
  }

  function create(doc, fetchFn, schedule, opts) {
    var chip = doc.getElementById('coreModeChip');
    var menu = doc.getElementById('coreModeMenu');
    if (!chip || !menu || typeof fetchFn !== 'function') return null;
    schedule = schedule || function (fn, ms) { return window.setTimeout(fn, ms); };
    opts = opts || {};
    var installer = typeof opts.installer === 'function' ? opts.installer
      : function () { return window.CoreUICoreInstall && window.CoreUICoreInstall.instance; };
    var nameEl = doc.getElementById('coreModeName');
    var list = doc.getElementById('coreModeList');
    var status = doc.getElementById('coreModeStatus');
    var legendBtn = doc.getElementById('coreLegendBtn');
    var legend = doc.getElementById('coreLegend');
    var legendRows = doc.getElementById('coreLegendRows');
    var manageBtn = doc.getElementById('coreModeManage');
    var externalWrap = doc.getElementById('coreModeExternal');
    var externalList = doc.getElementById('coreModeExternalList');
    // 0.9.12 (#452): who gets the chat of a cloud or an external Core, one line each.
    var cloudFlow = doc.getElementById('coreModeCloudFlow');
    var externalFlow = doc.getElementById('coreModeExternalFlow');
    var state = {external: [], externalVia: null, thinking: true, override: '', defaultModel: '', defaultLabel: '', labels: {}, csrf: '',
      loaded: false, saving: false, models: null, inMemory: [], loading: '', polls: 0, listError: false,
      missing: [], install: null, mara: {}, selectedTiers: {}, admin: false, caps: {}, generatorEngine: null,
      generatorLicensed: false};

    function effective() { return state.override || state.defaultModel; }
    function labelOf(name) {
      if (isGenerator(name)) return 'TCI Core Generator';
      if (sameCore(name, state.defaultModel) && state.defaultLabel) return state.defaultLabel;
      return state.labels[modelKey(name)] || tierLabel(name) || shortCore(name);
    }
    function sizeOf(name) {
      var hit = (state.models || []).filter(function (m) { return m && sameCore(m.name, name); })[0];
      return hit && hit.parameter_size ? String(hit.parameter_size) : '';
    }
    function clear(node) { while (node && node.firstChild) node.removeChild(node.firstChild); }
    function say(text) { if (status) status.textContent = text || ''; }

    function render() {
      var core = shortLabel(labelOf(effective()));
      if (isUncensored(effective()) && tierLabel(effective())) core += ' · UC';
      if (isExternal(effective())) core += ' · extern';
      chip.setAttribute('data-state', state.loading ? 'loading' : 'ready');
      chip.setAttribute('aria-label', 'Core ' + core + (state.loading ? ', wird geladen' : '') + '. Core auswählen');
      if (nameEl) nameEl.textContent = core;
    }

    // dot: active (green), standby (yellow), loading (gold pulse), missing,
    // gone or unknown (red; the Ollama list was not read).
    function entry(label, meta, dot) {
      var button = doc.createElement('button');
      button.type = 'button';
      button.className = 'core-mode-option';
      button.setAttribute('role', 'radio');
      var mark = doc.createElement('span');
      mark.className = 'core-mode-dot';
      mark.setAttribute('data-state', dot);
      mark.setAttribute('aria-hidden', 'true');
      var name = doc.createElement('span');
      name.className = 'core-mode-option-name';
      name.textContent = label;
      var small = doc.createElement('small');
      small.textContent = meta;
      var check = doc.createElement('span');
      check.className = 'core-mode-check';
      check.setAttribute('aria-hidden', 'true');
      button.appendChild(name);
      button.appendChild(small);
      button.appendChild(check);
      button.appendChild(mark);
      return button;
    }

    // Confirmed local Ollama capabilities, shown left of the check mark.
    // No symbol for capabilities that are absent or unknown.
    function capsOf(core) {
      var c = state.caps[modelKey(core)] || {};
      if (!c.audio && !c.live && !c.vision && !c.imageGeneration) return null;
      var wrap = doc.createElement('span');
      wrap.className = 'core-mode-caps';
      if (c.vision) wrap.appendChild(capIcon('vision', 'Bildverständnis: Bilder und Videoframes'));
      if (c.imageGeneration) wrap.appendChild(capIcon('generate', 'Bildgenerierung: Bildaufträge vorbereiten'));
      if (c.audio) wrap.appendChild(capIcon('audio', 'Audioeingabe: Stimmsequenzen und Audiodateien'));
      if (c.live) wrap.appendChild(capIcon('live', 'Live-Gespräch möglich'));
      return wrap;
    }

    function capIcon(kind, text) {
      var icon = doc.createElement('span');
      icon.className = 'core-mode-cap core-mode-cap--' + kind;
      icon.setAttribute('role', 'img');
      icon.setAttribute('aria-label', text);
      icon.setAttribute('title', text);
      return icon;
    }

    function option(value, label, meta, disabled) {
      var checked = value === state.override;
      var core = value || state.defaultModel;
      var dot = disabled ? 'gone' : state.models === null ? 'unknown'
        : state.loading && state.loading === modelKey(core) ? 'loading'
        : checked ? 'active' : 'standby';
      var button = entry(label, meta, dot);
      button.setAttribute('aria-checked', checked ? 'true' : 'false');
      button.setAttribute('data-value', value);
      button.disabled = !!disabled || state.saving;
      button.children[2].textContent = checked ? '✓' : '';
      var caps = capsOf(core);
      if (caps) button.appendChild(caps);
      button.addEventListener('click', function (event) {
        // The list is rebuilt on choice; the click must not count as outside the menu.
        if (event && typeof event.stopPropagation === 'function') event.stopPropagation();
        return choose(value);
      });
      return button;
    }

    // A local tier Ollama does not have: greyed, but it opens the install window.
    function missingOption(miss) {
      var job = state.install && state.install.tier === miss.tier && state.install.running ? state.install : null;
      var meta = job ? 'wird installiert' + (job.percent > 0 ? ' · ' + job.percent + ' %' : ' …') : 'nicht installiert';
      var button = entry(miss.label, meta, 'missing');
      button.className = 'core-mode-option core-mode-option--missing';
      button.setAttribute('aria-checked', 'false');
      button.setAttribute('data-tier', miss.tier);
      button.setAttribute('aria-label', miss.label + ', ' + meta + '. Öffnet die Installation.');
      if (miss.tier === 'generator') {
        var genCap = capsOf('ember-coreui:gen');
        if (genCap) button.appendChild(genCap);
      }
      button.addEventListener('click', function (event) {
        if (event && typeof event.stopPropagation === 'function') event.stopPropagation();
        return openInstall(miss.tier);
      });
      return button;
    }

    function item(child) {
      var wrap = doc.createElement('div');
      wrap.className = 'core-mode-item';
      wrap.appendChild(child);
      return wrap;
    }

    // Lokal/Cloud switch of a tier row. A missing local Core is greyed and
    // opens the install window.
    function variants(label, local, cloud, useCloud, miss) {
      var group = doc.createElement('div');
      group.className = 'core-mode-variants';
      group.setAttribute('role', 'group');
      group.setAttribute('aria-label', shortLabel(label) + ': lokal oder in der Cloud');
      [['Lokal', local, !useCloud], ['Cloud', cloud, useCloud]].forEach(function (v) {
        var button = doc.createElement('button');
        button.type = 'button';
        button.className = 'core-mode-variant';
        button.textContent = v[0];
        button.setAttribute('aria-pressed', v[2] ? 'true' : 'false');
        if (v[1] === null) {
          button.className = 'core-mode-variant core-mode-variant--missing';
          button.setAttribute('aria-label', 'Lokal nicht installiert. Öffnet die Installation.');
          button.disabled = !miss;
        } else {
          button.setAttribute('aria-label', shortLabel(label) + (v[0] === 'Lokal' ? ' lokal' : ' in der Cloud'));
          button.disabled = state.saving;
        }
        button.addEventListener('click', function (event) {
          if (event && typeof event.stopPropagation === 'function') event.stopPropagation();
          if (v[1] === null) return miss ? openInstall(miss.tier) : Promise.resolve();
          return choose(v[1]);
        });
        group.appendChild(button);
      });
      return group;
    }

    function openManage() {
      var tool = installer();
      if (!tool || typeof tool.manage !== 'function') {
        say('Die Verwaltung ist gerade nicht verfügbar.');
        return Promise.resolve();
      }
      close(false);
      return Promise.resolve(tool.manage());
    }

    function openInstall(tier) {
      var tool = installer();
      if (!tool || typeof tool.open !== 'function') {
        say('Die Installation ist gerade nicht verfügbar.');
        return Promise.resolve();
      }
      close(false);
      return Promise.resolve(tool.open(tier));
    }

    function metaFor(name, size, prefix) {
      var parts = prefix ? [prefix] : [];
      if (size) parts.push(size);
      if (isCloud(name)) parts.push('Cloud');
      else if (state.inMemory.indexOf(modelKey(name)) >= 0) parts.push('geladen');
      if (state.loading && state.loading === modelKey(name)) parts.push('lädt …');
      return parts.join(' · ');
    }

    function renderList() {
      if (!list) return;
      clear(list);
      if (state.models === null) {
        var wait = doc.createElement('p');
        wait.className = 'core-mode-empty';
        wait.textContent = state.listError ? 'Ollama-Liste gerade nicht erreichbar.' : 'Ollama-Liste wird geladen …';
        list.appendChild(wait);
        if (!state.listError) return;
      }
      // Fixed order Schnell to Premium, then Cores with their own name. One
      // row per tier: Mara's own Core is the standard, her raw base and
      // further variants are listed in the legend. A tier that also runs in
      // the cloud gets a Lokal/Cloud switch; the row shows the cloud Core
      // when it is the current choice or the only one.
      var names = (state.models || []).map(function (m) { return String(m && m.name || ''); }).filter(Boolean);
      var tierLabels = TIERS.map(function (t) { return t[1]; });
      var standard = labelOf(state.defaultModel);
      var shown = {};
      // An external Core is listed under EXTERNE CORES (renderExternal).
      var found = state.override === '' || isExternal(state.override);
      function row(value, extra) {
        var core = value || state.defaultModel;
        shown[modelKey(core)] = true;
        if (value === state.override) found = true;
        var item = doc.createElement('div');
        item.className = 'core-mode-item';
        var isTier = tierLabels.indexOf(labelOf(core)) >= 0;
        var hint = !value ? 'Standard' : isTier && isUncensored(core) ? 'Uncensored' : '';
        item.appendChild(option(value, labelOf(core), metaFor(core, sizeOf(core), hint), false));
        if (extra) item.appendChild(extra);
        list.appendChild(item);
      }
      function cores(label, cloud) {
        return names.filter(function (n) {
          return isCloud(n) === cloud && labelOf(n) === label && !sameCore(n, state.defaultModel);
        });
      }
      // One visible Core per tier; the administrator decides its backing tag
      // in "Cores verwalten". An active old selection still has priority
      // until the account settings are refreshed from the server.
      function slot(label, cloud) {
        var pool = cores(label, cloud);
        if (state.override && labelOf(state.override) === label
            && isCloud(state.override) === cloud
            && names.some(function (n) { return sameCore(n, state.override); })) return state.override;
        var idx = TIERS.findIndex(function (t) { return t[1] === label; });
        var preferred = idx >= 0 ? state.selectedTiers[TIER_KEYS[idx]] : '';
        if (preferred && isCloud(preferred) === cloud && labelOf(preferred) === label
            && names.some(function (n) { return sameCore(n, preferred); })) {
          return sameCore(preferred, state.defaultModel) ? '' : preferred;
        }
        if (standard === label && isCloud(state.defaultModel) === cloud) return '';
        if (!pool.length) return null;
        return pool.filter(function (n) { return state.mara[modelKey(n)]; })[0] || pool[0];
      }
      TIERS.forEach(function (tier) {
        var miss = state.missing.filter(function (m) { return m.label === tier[1]; })[0];
        var local = slot(tier[1], false);
        var cloud = slot(tier[1], true);
        if (local === null && cloud === null) {
          if (miss) list.appendChild(item(missingOption(miss)));
          return;
        }
        var useCloud = cloud !== null && (local === null || cloud === state.override);
        row(useCloud ? cloud : local,
          cloud !== null ? variants(tier[1], local, cloud, useCloud, miss) : null);
      });
      if (tierLabels.indexOf(standard) < 0 && !isGenerator(state.defaultModel)) row('', null);

      // Generator is a permanent CoreAI slot. Unlike arbitrary Ollama Cores,
      // it never disappears when the Quantum Gen Engine is not installed.
      // Availability comes from the actual image service, not model tags alone.
      if (state.generatorEngine) {
        var generator = names.filter(isGenerator)[0] || 'ember-coreui:gen';
        var generatorInstalled = names.some(isGenerator);
        var engineReady = state.generatorEngine.ready === true;
        if (engineReady && !state.generatorLicensed && generatorInstalled) {
          var locked = entry('TCI Core Generator', 'Lizenz bitte zustimmen', 'gone');
          locked.className += ' core-mode-option--engine-missing';
          locked.setAttribute('aria-label', 'TCI Core Generator: Lizenz bitte zustimmen. Lizenz öffnen.');
          locked.addEventListener('click', function (event) {
            if (event && typeof event.stopPropagation === 'function') event.stopPropagation();
            var dialog = installer();
            if (dialog && typeof dialog.openLicense === 'function') {
              close(false);
              return dialog.openLicense(locked);
            }
            say('Bitte zuerst die FLUX-Lizenz bestätigen.');
          });
          list.appendChild(item(locked));
        } else if (!engineReady) {
          var explanation = state.generatorEngine.message || 'Quantum Gen Engine derzeit nicht erreichbar.';
          var disabledGenerator = option(generator, 'TCI Core Generator', explanation, true);
          disabledGenerator.className += ' core-mode-option--engine-missing';
          disabledGenerator.setAttribute('aria-label', 'TCI Core Generator nicht verfügbar. ' + explanation);
          list.appendChild(item(disabledGenerator));
        } else if (!generatorInstalled) {
          list.appendChild(item(missingOption({tier: 'generator', label: 'TCI Core Generator'})));
        } else if (!sameCore(generator, state.defaultModel)) {
          row(generator, null);
        } else {
          row('', null);
        }
        shown[modelKey(generator)] = true;
        if (sameCore(state.override, generator)) found = true;
      }

      names.forEach(function (n) {
        if (state.generatorEngine && isGenerator(n)) return;
        if (tierLabels.indexOf(labelOf(n)) < 0 && !shown[modelKey(n)] && !sameCore(n, state.defaultModel)) row(n, null);
      });
      if (!found && state.models !== null) list.appendChild(item(option(state.override, labelOf(state.override), 'nicht mehr installiert', true)));
      else if (!found) list.appendChild(item(option(state.override, labelOf(state.override), metaFor(state.override, ''), false)));
      if (manageBtn) manageBtn.hidden = !state.admin;
      // 0.9.12 (#452): a cloud Core in the list, or chosen, gets the line that its chat runs at Ollama.
      if (cloudFlow) cloudFlow.hidden = !(names.some(isCloud) || isCloud(state.override) || isCloud(state.defaultModel));
      renderExternal();
      renderLegend();
    }

    // 0.8.15: the external Cores (provider name and "extern" below the name). One the account
    // chose that is no longer offered shows greyed until another Core is chosen.
    function renderExternal() {
      if (!externalWrap || !externalList) return;
      clear(externalList);
      var rows = state.external || [];
      var chosen = isExternal(state.override);
      var listed = rows.some(function (row) { return row.name === state.override; });
      externalWrap.hidden = !rows.length && !chosen;
      rows.forEach(function (row) {
        externalList.appendChild(item(option(row.name, row.label, (row.provider ? row.provider + ' · ' : '') + 'extern', false)));
      });
      if (chosen && !listed && state.models !== null) {
        externalList.appendChild(item(option(state.override, labelOf(state.override), 'gerade nicht verfügbar', true)));
      }
      // 0.9.12 (#452): the provider the Inhaber named, with its host when that is a public name. The
      // default name "OpenAI-kompatibel" names no provider; without a name or host the line stays general.
      if (externalFlow) {
        var via = state.externalVia;
        var named = via ? via.label : rows.length ? rows[0].provider : '';
        if (named === 'OpenAI-kompatibel') named = '';
        var host = via ? via.host : '';
        var where = named && host && named.toLowerCase().indexOf(host.toLowerCase()) < 0 ? named + ' (' + host + ')' : named || host;
        externalFlow.textContent = (where ? 'Externe Cores laufen bei ' + where : 'Externe Cores laufen beim Anbieter, den der Inhaber eingerichtet hat')
          + ', nicht auf diesem Server: Deine Nachrichten und der Kontext dazu gehen für die Antwort dorthin.';
        externalFlow.hidden = !rows.length;
      }
    }

    function legendRow(label, core, note) {
      var tr = doc.createElement('tr');
      [label, core, note].forEach(function (text, i) {
        var cell = doc.createElement(i === 0 ? 'th' : 'td');
        if (i === 0) cell.setAttribute('scope', 'row');
        cell.textContent = text;
        tr.appendChild(cell);
      });
      legendRows.appendChild(tr);
    }

    // Legend: every TCI tier with the technical Cores behind it. 0.5.83: only
    // Mara's CoreAI tiers; other models in Ollama (own names, not Gemma) are no
    // part of CoreAI and show up in the Core menu only, below the tiers.
    function renderLegend() {
      if (!legendRows) return;
      clear(legendRows);
      var models = (state.models || []).map(function (m) { return String(m && m.name || ''); }).filter(Boolean);
      if (state.defaultModel && !models.some(function (n) { return sameCore(n, state.defaultModel); })) {
        models.unshift(state.defaultModel);
      }
      TIERS.forEach(function (tier) {
        var names = models.filter(function (n) { return labelOf(n) === tier[1]; });
        var core = names.length ? names.map(function (n) {
          return n + (sameCore(n, state.defaultModel) ? ' (Standard-Core)' : state.mara[modelKey(n)] ? ' (TCI Modelfile)' : '');
        }).join(', ') : tier[2];
        var note = !names.length ? (state.models === null ? '' : 'nicht installiert')
          : names.some(function (n) { return sameCore(n, state.defaultModel); }) ? 'Standard'
          : names.every(isCloud) ? 'Cloud' : 'installiert';
        legendRow(tier[1], core, note);
      });
      if (state.models === null && state.listError) legendRow('', 'Ollama-Liste gerade nicht erreichbar', '');
    }

    function request(url, method, body) {
      var init = {method: method, credentials: 'include', cache: 'no-store', headers: {'Accept': 'application/json'}};
      if (body) {
        init.headers['Content-Type'] = 'application/json';
        init.headers['X-CoreUI-CSRF'] = state.csrf;
        init.body = JSON.stringify(body);
      }
      return fetchFn(url, init).then(function (response) {
        return response.json().catch(function () { return {}; }).then(function (data) {
          if (!response.ok || !data || !data.ok) {
            var error = new Error((data && data.error) || ('HTTP_' + response.status));
            error.code = (data && data.error) || '';
            throw error;
          }
          return data;
        });
      });
    }

    function load() {
      return request(API, 'GET').then(function (data) {
        var s = data.settings || {};
        state.thinking = s.thinking_enabled !== false;
        state.override = String(s.model_override || '');
        state.defaultModel = String(data.default_model || '');
        state.defaultLabel = String(data.default_label || '');
        if (data.core_label) state.labels[modelKey(effective())] = String(data.core_label);
        state.csrf = String(data.csrf_token || '');
        state.admin = typeof data.permission_level === 'number' && data.permission_level <= 1;
        if (manageBtn) manageBtn.hidden = !state.admin;
        // 0.5.79: guests use the default Core (the RAM is shared by all accounts).
        state.guest = data.is_guest === true;
        state.loaded = true;
        say('');
        render();
      }).catch(function () {
        say('Einstellungen gerade nicht erreichbar.');
        render();
      });
    }

    function loadList() {
      state.listError = false;
      return Promise.all([request(MODELS, 'GET'), request(API + '?core_status=1', 'GET').catch(function () { return {loaded: []}; })])
        .then(function (both) {
          state.models = Array.isArray(both[0].models) ? both[0].models : [];
          state.external = (Array.isArray(both[0].external) ? both[0].external : []).filter(function (row) {
            return row && isExternal(row.name);
          }).map(function (row) {
            var label = String(row.label || row.model || row.name).trim();
            state.labels[modelKey(row.name)] = label;
            return {name: String(row.name), label: label, provider: String(row.provider || '')};
          });
          var via = both[0].external_via;
          state.externalVia = via && typeof via === 'object'
            ? {label: String(via.label || '').trim(), host: String(via.host || '').trim()} : null;
          if (both[0].default_model) state.defaultModel = String(both[0].default_model);
          if (both[0].default_label) state.defaultLabel = String(both[0].default_label);
          state.mara = {};
          state.caps = {};
          state.selectedTiers = both[0].selected_tiers && typeof both[0].selected_tiers === 'object'
            ? both[0].selected_tiers : {};
          state.generatorLicensed = both[0].generator_license_accepted === true;
          state.generatorEngine = both[0].generator_engine && typeof both[0].generator_engine === 'object'
            ? both[0].generator_engine : null;
          state.models.forEach(function (m) {
            if (m && m.name && m.label) state.labels[modelKey(m.name)] = String(m.label);
            if (m && m.name && m.mara) state.mara[modelKey(m.name)] = true;
            if (m && m.name) state.caps[modelKey(m.name)] = {vision: m.vision === true, audio: m.audio === true, live: m.live === true,
              imageGeneration: m.image_generation === true || isGenerator(m.name)};
          });
          if (state.generatorEngine) {
            var oldCaps = state.caps[modelKey('ember-coreui:gen')] || {};
            oldCaps.imageGeneration = true;
            state.caps[modelKey('ember-coreui:gen')] = oldCaps;
          }
          state.missing = (Array.isArray(both[0].missing_tiers) ? both[0].missing_tiers : []).filter(function (m) {
            return m && m.tier && m.label;
          });
          state.install = both[0].install && typeof both[0].install === 'object' ? both[0].install : null;
          state.inMemory = Array.isArray(both[1].loaded) ? both[1].loaded.map(modelKey) : [];
        })
        .catch(function () { state.models = null; state.external = []; state.missing = []; state.generatorEngine = null; state.listError = true; })
        .then(function () { renderList(); render(); });
    }

    function poll() {
      if (!state.loading) return Promise.resolve();
      return request(API + '?core_status=1', 'GET').then(function (data) {
        state.inMemory = Array.isArray(data.loaded) ? data.loaded.map(modelKey) : [];
      }).catch(function () {}).then(function () {
        if (state.inMemory.indexOf(state.loading) >= 0) {
          state.loading = '';
          say('Core geladen und bereit.');
        } else if (++state.polls >= POLL_LIMIT) {
          state.loading = '';
          say('Das Laden dauert länger. Spätestens mit der nächsten Nachricht ist der Core da.');
        } else {
          schedule(poll, POLL_MS);
        }
        renderList();
        render();
      });
    }

    function choose(value) {
      value = String(value || '');
      if (isGenerator(value) && !state.generatorLicensed) {
        var modal = installer();
        if (modal && typeof modal.openLicense === 'function') return modal.openLicense(chip);
        say('Lizenz bitte zustimmen');
        return Promise.resolve(state.override);
      }
      if (isGenerator(value) && state.generatorEngine && state.generatorEngine.ready !== true) {
        say(state.generatorEngine.message || 'Quantum Gen Engine nicht bereit.');
        return Promise.resolve(state.override);
      }
      if (state.guest && value !== state.override) {
        say('Als Gast chattest du mit dem Standard-Core. Mit einem eigenen Konto kannst du ihn wechseln.');
        return Promise.resolve(state.override);
      }
      if (!state.loaded || state.saving || value === state.override) return Promise.resolve(state.override);
      state.saving = true;
      say('Die Core-Auswahl wird gespeichert …');
      renderList();
      render();
      return request(API, 'POST', {action: 'core', model_override: value}).then(function (data) {
        state.override = String(data.model_override || '');
        if (data.label) state.labels[modelKey(data.model)] = String(data.label);
        // 0.6.14: the microphone button checks whether the new Core can hear.
        try { window.dispatchEvent(new CustomEvent('coreui:core', { detail: { model: String(data.model || '') } })); } catch (e) { /* old browser */ }
        if (data.preload === 'started') {
          state.loading = modelKey(data.model);
          state.polls = 0;
          say('Der Core wird geladen …');
          schedule(poll, POLL_MS);
        } else {
          state.loading = '';
          say(data.preload === 'external' ? 'Externer Core gewählt. Er läuft beim Anbieter und muss nicht geladen werden.'
            : data.preload === 'cloud' ? 'Cloud-Core gewählt, er muss nicht geladen werden.' : 'Der Core ist bereits geladen.');
        }
      }).catch(function (error) {
        say(error.code === 'generator_engine_unavailable' ? 'Quantum Gen Engine ist gerade nicht bereit.'
          : error.code === 'model_not_available' ? 'Dieser Core ist nicht mehr installiert.'
          : error.code === 'model_not_allowed' ? 'Dieser Core ist für dein Konto nicht freigegeben.'
          : error.code === 'external_not_available' ? 'Dieser externe Core ist gerade nicht verfügbar.'
          : error.code === 'guest_core_locked' ? 'Als Gast chattest du mit dem Standard-Core.'
          : 'Nicht gespeichert. Bitte noch einmal versuchen.');
      }).then(function () {
        state.saving = false;
        renderList();
        render();
        return state.override;
      });
    }

    function setThinking(on) {
      on = on === true;
      if (!state.loaded || state.saving || on === state.thinking) {
        render();
        return Promise.resolve(state.thinking);
      }
      var before = state.thinking;
      state.thinking = on;
      state.saving = true;
      say('');
      render();
      return request(API, 'POST', {action: 'thinking', thinking_enabled: on}).then(function (data) {
        state.thinking = data.thinking_enabled !== false;
        // Denkaufwand owns its visible state; never announce thinking in the Core picker.
      }).catch(function () {
        state.thinking = before;
        // The Denkaufwand selector receives false and reports a failed save.
      }).then(function () {
        state.saving = false;
        render();
        // Keep the composer effort label in sync with this original switch.
        try { window.dispatchEvent(new CustomEvent('coreui:thinking', {
          detail: {enabled: state.thinking}
        })); } catch (e) { /* old browser */ }
        return state.thinking;
      });
    }

    function isOpen() { return !menu.hidden; }
    function legendOpen() { return !!legend && !legend.hidden; }
    function closeLegend(focusButton) {
      if (!legendOpen()) return;
      legend.hidden = true;
      if (legendBtn) legendBtn.setAttribute('aria-expanded', 'false');
      if (focusButton && legendBtn && typeof legendBtn.focus === 'function') legendBtn.focus();
    }
    function openLegend() {
      if (!legend) return Promise.resolve();
      close(false);
      legend.hidden = false;
      if (legendBtn) legendBtn.setAttribute('aria-expanded', 'true');
      renderLegend();
      return loadList();
    }
    function open() {
      closeLegend(false);
      menu.hidden = false;
      chip.setAttribute('aria-expanded', 'true');
      renderList();
      return loadList();
    }
    function close(focusChip) {
      if (menu.hidden) return;
      menu.hidden = true;
      chip.setAttribute('aria-expanded', 'false');
      if (focusChip && typeof chip.focus === 'function') chip.focus();
    }
    function inside(node, target) {
      return !!target && (node === target || (typeof node.contains === 'function' && node.contains(target)));
    }

    chip.addEventListener('click', function (event) {
      if (event && typeof event.stopPropagation === 'function') event.stopPropagation();
      if (isOpen()) { close(false); return Promise.resolve(); }
      return open();
    });
    if (manageBtn) manageBtn.addEventListener('click', function (event) {
      if (event && typeof event.stopPropagation === 'function') event.stopPropagation();
      return openManage();
    });
    if (legendBtn) legendBtn.addEventListener('click', function (event) {
      if (event && typeof event.stopPropagation === 'function') event.stopPropagation();
      if (legendOpen()) { closeLegend(false); return Promise.resolve(); }
      return openLegend();
    });
    doc.addEventListener('click', function (event) {
      var path = event && typeof event.composedPath === 'function' ? event.composedPath() : [];
      if (isOpen() && path.indexOf(menu) < 0 && path.indexOf(chip) < 0
          && !inside(menu, event.target) && !inside(chip, event.target)) close(false);
      if (legendOpen() && path.indexOf(legend) < 0 && path.indexOf(legendBtn) < 0
          && !inside(legend, event.target) && !(legendBtn && inside(legendBtn, event.target))) closeLegend(false);
    });
    doc.addEventListener('keydown', function (event) {
      if (event.key !== 'Escape') return;
      if (isOpen()) close(true);
      if (legendOpen()) closeLegend(true);
    });

    render();
    return {
      // 0.5.83: the Ollama list loads with the chat, so the menu is current
      // right away; opening the menu or the legend fetches it again.
      ready: load().then(loadList),
      setThinking: setThinking,
      choose: choose,
      poll: poll,
      open: open,
      close: close,
      isOpen: isOpen,
      openLegend: openLegend,
      closeLegend: closeLegend,
      label: labelOf,
      refresh: function () { return load().then(loadList); },
      state: function () {
        return {thinking: state.thinking, override: state.override, core: effective(), loaded: state.loaded, loading: state.loading};
      }
    };
  }

  window.CoreUICoreMode = {create: create, shortCore: shortCore, modelKey: modelKey, tierLabel: tierLabel,
    label: function (name) {
      var mode = window.CoreUICoreMode.instance;
      return mode ? mode.label(name) : (isGenerator(name) ? 'TCI Core Generator' : tierLabel(name) || shortCore(name));
    }};
  if (window.document && typeof window.fetch === 'function') {
    var start = function () { window.CoreUICoreMode.instance = create(window.document, window.fetch.bind(window)); };
    if (window.document.readyState === 'loading') window.document.addEventListener('DOMContentLoaded', start);
    else start();
  }
})();
