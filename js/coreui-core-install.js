/* CoreAI 0.5.76: install window for a TCI tier that Ollama does not have.
   Opened from a greyed entry in the Core menu. It explains what is missing,
   shows the server's short hardware check with a recommendation and lets an
   admin install the tier: Ollama downloads the Gemma base, then CoreAI
   builds Mara's Core from her Modelfile (api/core_install.php). The job
   runs on the server; the window only follows its progress and may be
   closed meanwhile.
   The same window opens as "Cores verwalten" for admins: every tier with its
   Cores, "Jetzt aktualisieren" and the weekly auto-update switch (both also
   sit in the install view), and an optional Ollama account connection for
   operators who already use Ollama's online services. CoreAI's local
   TCI Cores do not depend on this connection. */
(function () {
  'use strict';

  var API = './api/user_settings.php';
  var POLL_MS = 1500;
  var VERDICT = {
    gut: ['Empfehlung: installieren', 'Der Server hat genug Reserven für diese Stufe.'],
    knapp: ['Möglich, aber knapp', 'Lies die gelben Punkte, bevor du installierst.'],
    abraten: ['Lieber nicht installieren', 'Die roten Punkte sprechen dagegen. Installieren geht nur mit Bestätigung.']
  };
  var ERRORS = {
    install_not_allowed: 'Installieren dürfen nur Admins.',
    insufficient_permissions: 'Das dürfen nur Admins.',
    already_installed: 'Diese Stufe ist inzwischen installiert.',
    install_blocked: 'Ollama ist nicht erreichbar, so kann nichts installiert werden.',
    install_running: 'Gerade läuft schon eine Installation oder ein Update.',
    install_confirm_required: 'Der Check rät ab. Bitte bestätige die Installation noch einmal.',
    license_accept_required: 'Bitte zuerst die FLUX Non-Commercial License im Lizenzfenster akzeptieren.',
    generator_license_version_changed: 'Die Lizenz hat sich geändert. Bitte erneut öffnen und prüfen.',
    generator_license_unavailable: 'Der Original-Lizenztext ist nicht erreichbar.',
    generator_license_unwritable: 'Die Zustimmung konnte auf dem Server nicht gespeichert werden.',
    pgen_hardware_insufficient: 'Die Quantum Gen Engine meldet zu wenig freien RAM oder Speicherplatz für 9B.',
    pgen_engine_unavailable: 'Quantum Gen Engine nicht bereit.',
    pgen_model_unavailable: 'Dieses Bildmodell ist noch nicht installiert oder nicht bereit.',
    pgen_magic_unavailable: 'pGen Engine Magic ist noch nicht bereit. Bitte die Vorbereitung starten oder den Serverzugang prüfen.',
    pgen_install_unavailable: 'Die 9B-Installation konnte nicht gestartet werden.',
    pgen_save_unavailable: 'Die pGen-Auswahl konnte nicht gespeichert werden.',
    nothing_to_update: 'Es ist noch keine lokale Stufe installiert, es gibt nichts zu aktualisieren.',
    cloud_signin_required: 'Für diese optionale Funktion zuerst ein bestehendes Ollama-Konto verbinden (Ollama-Verbindung, unten).',
    nothing_to_remove: 'Hier gibt es nichts zu entfernen; Der Standard-Core bleibt immer installiert.',
    unknown_tier: 'Diese Stufe kennt der Installer nicht.',
    invalid_tier: 'Unbekannte TCI-Stufe.',
    invalid_model_name: 'Ungültiger Ollama-Core.',
    model_not_installed: 'Diese Variante ist nicht mehr installiert.'
  };
  var RESULT = {updated: 'neue Fassung, neu gebaut', rebuilt: 'Modelfile-Text erneuert', current: 'aktuell'};
  var STATUS = {installed: 'installiert', cloud: 'nur Cloud', missing: 'nicht installiert'};

  function gb(bytes) {
    var n = Number(bytes) / 1073741824;
    if (!isFinite(n) || n <= 0) return '0 GB';
    return (n < 10 ? n.toFixed(1).replace('.', ',') : String(Math.round(n))) + ' GB';
  }
  function two(n) { return (n < 10 ? '0' : '') + n; }
  function when(seconds) {
    var d = new Date(Number(seconds) * 1000);
    return two(d.getDate()) + '.' + two(d.getMonth() + 1) + '.' + d.getFullYear() + ', ' + two(d.getHours()) + ':' + two(d.getMinutes());
  }

  function create(doc, fetchFn, schedule, hooks) {
    var root = doc.getElementById('coreInstall');
    if (!root || typeof fetchFn !== 'function') return null;
    schedule = schedule || function (fn, ms) { return window.setTimeout(fn, ms); };
    hooks = hooks || {};
    var el = {};
    ['Kicker', 'Title', 'Lead', 'Tech', 'Tiers', 'TierList', 'Check', 'Rows', 'Verdict', 'VerdictTitle', 'VerdictText',
      'Progress', 'BarWrap', 'Bar', 'Step', 'Maint', 'Auto', 'UpdateInfo', 'UpdateNow', 'ToManage', 'Results', 'LibraryEntry',
      'Cloud', 'CloudState', 'CloudSteps', 'CloudLink', 'CloudCheck', 'Note', 'Go', 'Cancel', 'Close',
      'GeneratorLicense', 'GeneratorLicenseOpen', 'GeneratorLicenseState', 'Pgen', 'PgenModel', 'PgenInfo',
      'PgenFeedback', 'PgenApply', 'PgenInstall', 'PgenLicense',
      'PgenLicenseGuard', 'PgenGuardOpen'].forEach(function (key) { el[key] = doc.getElementById('coreInstall' + key); });
    var licenseEl = {};
    ['Root', 'Panel', 'Text', 'Check', 'Note', 'Accept', 'Cancel', 'Close'].forEach(function (key) {
      licenseEl[key] = doc.getElementById(key === 'Root' ? 'coreGeneratorLicense' :
        key === 'Panel' ? 'coreGeneratorLicensePanel' : 'coreGeneratorLicense' + key);
    });
    var state = {mode: 'tier', tier: '', check: null, canInstall: false, install: null, confirm: false, busy: false,
      csrf: '', polling: false, error: '', auto: null, tiers: null, plan: null, cloud: null, cloudBusy: false,
      confirmRemove: null, notice: '', awaitingOllama: false, licenseAccepted: false,
      licenseHash: '', licenseLoaded: false, licenseBusy: false, licenseTrigger: null,
      pgen: null, pgenChoice: '', pgenBusy: false, pgenPoll: false, pgenPending: '', pgenMessage: ''};

    function isOpen() { return !root.hidden; }
    function clear(node) { while (node && node.firstChild) node.removeChild(node.firstChild); }
    function show(node, on) { if (node) node.hidden = !on; }
    function text(node, value) { if (node) node.textContent = value || ''; }
    function add(parent, tag, cls, value) {
      var node = doc.createElement(tag);
      if (cls) node.className = cls;
      if (value) node.textContent = value;
      parent.appendChild(node);
      return node;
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
            error.data = data || {};
            throw error;
          }
          return data;
        });
      });
    }

    // The original license is fetched only when its dialog opens. Server-side
    // acceptance is bound to that exact text via SHA-256.
    // 0.8.84: while the licence block shows a status text, it is marked so the interface language
    // translates it; the licence itself is shown exactly as written (js/coreui-ui-language.js).
    function licenseText(value, status) {
      if (!licenseEl.Text) return;
      if (status) licenseEl.Text.setAttribute('data-ui-status', '');
      else if (typeof licenseEl.Text.removeAttribute === 'function') licenseEl.Text.removeAttribute('data-ui-status');
      text(licenseEl.Text, value);
    }
    function closeLicense() {
      if (!licenseEl.Root || licenseEl.Root.hidden) return;
      licenseEl.Root.hidden = true;
      if (state.licenseTrigger && typeof state.licenseTrigger.focus === 'function') state.licenseTrigger.focus();
      state.licenseTrigger = null;
    }
    function openLicense(trigger) {
      if (!licenseEl.Root) return Promise.resolve();
      state.licenseTrigger = trigger || null;
      state.licenseHash = '';
      state.licenseLoaded = false;
      state.licenseBusy = true;
      licenseEl.Root.hidden = false;
      licenseText('Lädt den vollständigen Original-Lizenztext …', true);
      text(licenseEl.Note, '');
      if (licenseEl.Check) { licenseEl.Check.checked = false; licenseEl.Check.disabled = true; }
      if (licenseEl.Accept) { licenseEl.Accept.disabled = true; licenseEl.Accept.textContent = 'Lizenz akzeptieren'; }
      if (licenseEl.Panel && typeof licenseEl.Panel.focus === 'function') licenseEl.Panel.focus();
      return request(API + '?core_generator_license=1', 'GET').then(function (data) {
        var license = data.license || {};
        if (typeof license.text !== 'string' || !license.text ||
            typeof license.sha256 !== 'string' || license.sha256.length !== 64) {
          throw new Error('Lizenztext unvollständig');
        }
        if (data.csrf_token) state.csrf = String(data.csrf_token);
        state.licenseHash = license.sha256;
        state.licenseLoaded = true;
        state.licenseAccepted = license.accepted === true;
        licenseText(license.text, false);
        text(licenseEl.Note, state.licenseAccepted
          ? 'Diese Lizenzfassung hast du für dein Benutzerkonto bereits akzeptiert.'
          : 'Bitte lies den Originaltext und bestätige anschließend die Zustimmung.');
        if (licenseEl.Check) licenseEl.Check.disabled = state.licenseAccepted;
        if (licenseEl.Accept) {
          licenseEl.Accept.disabled = true;
          licenseEl.Accept.textContent = state.licenseAccepted ? 'Bereits akzeptiert' : 'Lizenz akzeptieren';
        }
      }).catch(function (error) {
        state.licenseLoaded = false;
        text(licenseEl.Note, ERRORS[error.code] || 'Lizenz konnte nicht geladen werden. Bitte erneut öffnen.');
        licenseText('Original-Lizenztext nicht verfügbar.', true);
      }).then(function () { state.licenseBusy = false; });
    }
    function acceptLicense() {
      if (!licenseEl.Check || !licenseEl.Check.checked || !state.licenseLoaded ||
          !state.licenseHash || state.licenseBusy || state.licenseAccepted) return Promise.resolve();
      state.licenseBusy = true;
      licenseEl.Accept.disabled = true;
      text(licenseEl.Note, 'Speichere die Zustimmung …');
      return request(API, 'POST', {
        action: 'core_generator_license_accept', accepted: true, sha256: state.licenseHash
      }).then(function (data) {
        if (!data.license || data.license.accepted !== true) throw new Error('license_accept_failed');
        state.licenseAccepted = true;
        closeLicense();
        var mode = window.CoreUICoreMode && window.CoreUICoreMode.instance;
        if (mode && typeof mode.refresh === 'function') mode.refresh();
        if (state.mode === 'manage') {
          return Promise.all([refreshManage(), refreshPgen()]).then(function () {
            render();
            var selected = selectedPgen();
            if (selected && selected.loading) {
              state.pgenPoll = true;
              schedule(pollPgen, 2000);
            }
          });
        }
        if (state.mode === 'tier' && state.tier === 'generator') {
          return request(API + '?core_install=generator', 'GET').then(function (result) {
            state.check = result.check || state.check;
            state.canInstall = result.can_install === true;
            render();
          });
        }
        render();
      }).catch(function (error) {
        text(licenseEl.Note, ERRORS[error.code] || 'Zustimmung konnte nicht gespeichert werden.');
        if (licenseEl.Accept) licenseEl.Accept.disabled = false;
      }).then(function () { state.licenseBusy = false; });
    }

    // The job this view follows: an install of this tier, an update in the
    // overview, or any job that is still running.
    function job() {
      var j = state.install;
      if (!j) return null;
      return j.running || ours(j) ? j : null;
    }
    // The overview follows updates and cloud Cores it added; the install view its tier.
    function ours(j) {
      if (!j) return false;
      if (state.mode === 'manage') return j.kind === 'update' || j.cloud === true;
      return j.kind !== 'update' && !j.cloud && j.tier === state.tier;
    }
    function connected() { return !!(state.cloud && state.cloud.account && state.cloud.account.state === 'connected'); }
    function admin() { return state.mode === 'manage' || state.canInstall; }

    function renderRows() {
      clear(el.Rows);
      ((state.check && state.check.rows) || []).forEach(function (row) {
        add(el.Rows, 'dt', '', row.label).setAttribute('data-state', row.state);
        add(el.Rows, 'dd', '', row.value).setAttribute('data-state', row.state);
      });
    }

    function renderTiers() {
      clear(el.TierList);
      (state.tiers || []).forEach(function (tier) {
        var li = add(el.TierList, 'li', 'core-install-tier');
        li.setAttribute('data-status', tier.status);
        var head = add(li, 'div', 'core-install-tier-head');
        add(head, 'strong', '', tier.label);
        add(head, 'span', 'core-install-tier-status', STATUS[tier.status] || tier.status);
        var cores = (tier.local || []).concat(tier.cloud || []);
        add(li, 'small', 'core-install-tier-cores', cores.length ? cores.join(', ')
          : tier.tier === 'generator' ? 'ember-coreui:gen (aus ' + tier.base + ')' : tier.base);
        if (tier.alias_of) {
          add(li, 'small', 'core-install-tier-alias', 'Achtung: ' + tier.base + ' ist nur ein zweiter Name für ' + tier.alias_of
            + '. Ein Update lädt das echte ' + tier.base.replace(/^.*:/, '') + ' (ca. ' + String(tier.download_gb).replace('.', ',') + ' GB).');
        }
        var actions = add(li, 'div', 'core-install-tier-actions');
        var busy = state.busy || !!(job() && job().running);
        if (tier.tier === 'generator') {
          var license = add(actions, 'button', 'core-install-tier-btn',
            tier.license_accepted ? 'Lizenz ansehen ✓' : 'Lizenz ansehen');
          license.type = 'button';
          license.addEventListener('click', function () { return openLicense(license); });
          if (!tier.license_accepted) {
            add(li, 'small', 'core-install-tier-alias', 'Vor Installation oder Aktualisierung muss die FLUX-Lizenz akzeptiert werden.');
          }
        }
        // 0.5.77: installed tiers can be updated one by one and removed (two taps).
        if (tier.status === 'installed') {
          var update = add(actions, 'button', 'core-install-tier-btn', 'Aktualisieren');
          update.type = 'button';
          update.disabled = busy || (tier.tier === 'generator' && !tier.license_accepted);
          update.addEventListener('click', function () { return start({action: 'core_update', tier: tier.tier}); });
          if ((tier.removable || []).length) actions.appendChild(removeButton(tier, false, busy));
          else add(li, 'small', 'core-install-tier-keep', 'Der Standard-Core bleibt immer installiert.');
        }
        if ((tier.cloud || []).length) actions.appendChild(removeButton(tier, true, busy));
        if (state.confirmRemove && state.confirmRemove.tier === tier.tier) {
          add(li, 'small', 'core-install-tier-alias', 'Entfernt ' + (state.confirmRemove.cloud ? tier.cloud : tier.removable).join(', ')
            + '. Wer diesen Core gewählt hat, chattet danach mit dem Standard-Core.');
        }
        if (tier.status !== 'installed') {
          var button = add(actions, 'button', 'core-install-tier-btn', tier.status === 'cloud' ? 'Lokal installieren' : 'Installieren');
          button.type = 'button';
          button.disabled = busy || (tier.tier === 'generator' && !tier.license_accepted);
          button.addEventListener('click', function () { return open(tier.tier); });
        }
        if (tier.cloud_missing) {
          var cloud = add(actions, 'button', 'core-install-tier-btn', 'Cloud hinzufügen');
          cloud.type = 'button';
          cloud.disabled = !connected() || state.busy || !!(job() && job().running);
          if (!connected()) cloud.setAttribute('title', 'Erst den Server mit einem Ollama-Konto verbinden');
          cloud.addEventListener('click', function () { return start({action: 'core_cloud_add', tier: tier.tier}); });
        }
        // Operator chooses the active local tag HERE, not in the chat menu.
        if (tier.tier !== 'generator' && (tier.local || []).length > 1) {
          var selector = add(actions, 'label', 'core-install-tier-variant');
          add(selector, 'span', 'core-install-tier-variant-label', 'VARIANTE');
          var select = add(selector, 'select', 'core-install-tier-variant-select');
          select.setAttribute('aria-label', tier.label + ': aktive Variante');
          select.disabled = busy;
          var names = tier.local.slice().sort(function (a, b) {
            var ucA = /uncensored/i.test(a) ? 1 : 0;
            var ucB = /uncensored/i.test(b) ? 1 : 0;
            return ucA - ucB || a.localeCompare(b);
          });
          names.forEach(function (name) {
            var uncensored = /uncensored/i.test(name);
            var mara = /^ember-core(?:ui)?:/i.test(name);
            var label = uncensored ? 'Uncensored' : mara ? 'Original · TCI' : 'Original';
            // More than two variants remain distinguishable in the native picker.
            if (names.filter(function (other) { return /uncensored/i.test(other) === uncensored; }).length > 1) {
              label += ' · ' + name.replace(/:latest$/i, '');
            }
            var option = add(select, 'option', '', label);
            option.value = name;
            option.setAttribute('value', name);
            option.selected = name === tier.selected_model;
          });
          select.value = tier.selected_model || names[0];
          select.setAttribute('title', select.value);
          select.addEventListener('change', function () {
            return selectTierVariant(tier.tier, String(select.value));
          });
        }
        if (!actions.firstChild) li.removeChild(actions);
      });
    }

    function selectTierVariant(tier, name) {
      if (state.busy || !name) return Promise.resolve();
      state.busy = true;
      state.error = '';
      state.notice = 'Core-Variante wird gespeichert …';
      render();
      return request(API, 'POST', {action: 'core_tier_variant', tier: tier, model: name})
        .then(function (data) {
          (state.tiers || []).forEach(function (t) {
            if (t.tier === tier) t.selected_model = String(data.model || name);
          });
          state.notice = 'Variante gespeichert. Ab der nächsten Nachricht aktiv.';
          // The chip can change immediately; the active Ollama model is chosen
          // only when a chat turn starts (no extra server work or queue lane).
          var current = window.CoreUICoreMode && window.CoreUICoreMode.instance;
          return current && typeof current.refresh === 'function'
            ? current.refresh().catch(function () {}) : Promise.resolve();
        }).catch(function (error) {
          state.error = ERRORS[error.code] || 'Die Core-Variante konnte nicht gespeichert werden.';
        }).then(function () {
          state.busy = false;
          render();
        });
    }

    function removeButton(tier, cloud, busy) {
      var asking = !!state.confirmRemove && state.confirmRemove.tier === tier.tier && state.confirmRemove.cloud === cloud;
      var button = doc.createElement('button');
      button.type = 'button';
      button.className = 'core-install-tier-btn core-install-tier-btn--remove';
      button.textContent = asking ? 'Wirklich entfernen?' : (cloud ? 'Cloud entfernen' : 'Deinstallieren');
      button.disabled = busy;
      button.addEventListener('click', function () { return removeTier(tier.tier, cloud); });
      return button;
    }

    function removeTier(tier, cloud) {
      var asking = !!state.confirmRemove && state.confirmRemove.tier === tier && state.confirmRemove.cloud === cloud;
      if (!asking) {
        state.confirmRemove = {tier: tier, cloud: cloud};
        render();
        return Promise.resolve();
      }
      state.confirmRemove = null;
      state.busy = true;
      state.error = '';
      render();
      return request(API, 'POST', {action: 'core_uninstall', tier: tier, cloud: cloud}).then(function (data) {
        state.notice = (data.removed || []).join(', ') + ' entfernt.';
      }).catch(function (error) {
        state.error = ERRORS[error.code] || (error.code === 'uninstall_partial'
          ? 'Nicht alles ließ sich entfernen: ' + ((error.data && error.data.failed) || []).join(', ') + '.'
          : 'Das Entfernen hat nicht geklappt. Bitte noch einmal versuchen.');
      }).then(function () {
        state.busy = false;
        if (typeof hooks.installed === 'function') hooks.installed('');
        return refreshManage().catch(function () {});
      }).then(render);
    }

    function renderCloud() {
      show(el.Cloud, state.mode === 'manage' && !!state.tiers);
      var c = state.cloud;
      var account = c && c.account ? c.account.state : '';
      var line = !c ? 'Prüft die optionale Ollama-Verbindung …'
        : account === 'connected' ? 'Mit Ollama verbunden: ' + (c.account.name || 'bestehendes Konto') + '.'
        : account === 'signed_out' ? 'Noch kein Ollama-Konto verbunden.'
          + (c.account.signin_url ? '' : ' Zurzeit liegt kein Verbindungslink vor. Bitte den Status erneut prüfen.')
        : account === 'unreachable' ? 'Ollama ist gerade nicht erreichbar.'
        : !c.version_ok ? 'Ollama ' + (c.version || '') + ' ist für die optionalen Online-Funktionen zu alt (ab ' + c.min_version + '). Bitte Ollama auf dem Server aktualisieren.'
        : account === 'unsupported' ? 'Diese Ollama-Version unterstützt die Konto-Verbindung nicht. Bitte Ollama auf dem Server aktualisieren.'
        : 'Die Ollama-Verbindung konnte nicht geprüft werden. Bitte später erneut versuchen.';
      text(el.CloudState, line);
      if (el.CloudState) el.CloudState.setAttribute('data-state', account === 'connected' ? 'ok' : c ? 'warn' : '');
      var link = account === 'signed_out' && c.account.signin_url ? c.account.signin_url : '';
      show(el.CloudSteps, !!link);
      show(el.CloudLink, !!link);
      if (el.CloudLink && link) el.CloudLink.setAttribute('href', link);
      if (el.CloudCheck) {
        el.CloudCheck.disabled = state.cloudBusy;
        el.CloudCheck.textContent = account === 'connected' ? 'Status aktualisieren' : 'Status prüfen';
      }
    }

    // pGen Engine: four named profiles over two diffusion models. The
    // underlying text encoder is selected and provisioned only by the worker.
    function refreshPgen() {
      return request(API + '?pgen=1', 'GET').then(function (data) {
        state.pgen = data.pgen || null;
        if (!state.pgenChoice || !state.pgen || !state.pgen.models.some(function (m) {
          return m.id === state.pgenChoice;
        })) state.pgenChoice = state.pgen ? state.pgen.active : 'flux2-klein-4b-standard';
        if (data.csrf_token) state.csrf = String(data.csrf_token);
      });
    }
    function selectedPgen() {
      return state.pgen && state.pgen.models &&
        state.pgen.models.filter(function (m) { return m.id === state.pgenChoice; })[0];
    }
    function renderPgen() {
      var visible = state.mode === 'manage';
      show(el.Pgen, visible);
      if (!visible || !el.Pgen) return;
      if (!state.pgen || !Array.isArray(state.pgen.models)) {
        text(el.PgenInfo, 'Lädt die Quantum Gen Engine …');
        if (el.PgenApply) el.PgenApply.disabled = true;
        show(el.PgenInstall, false);
        show(el.PgenLicense, false);
        return;
      }
      var model = selectedPgen() || state.pgen.models[0];
      if (!model) return;
      if (el.PgenModel) {
        el.PgenModel.value = model.id;
        el.PgenModel.disabled = state.pgenBusy;
      }
      var active = state.pgen.active === model.id;
      var engine = state.pgen.engine_ready;
      var nine = model.base_model === 'flux2-klein-9b';
      var license = model.license_required === true;
      var authorized = !license || state.pgen.license_accepted === true;
      var loading = model.loading || state.pgenBusy;
      var needsWeights = nine && !model.base_installed;
      var needsMagic = model.mode === 'magic' && model.prepare_required;
      var canPrepare = needsMagic && model.base_ready && !loading && authorized;
      var label = model.ready ? 'installiert und bereit' : loading ? 'Vorbereitung läuft'
        : model.installed ? 'installiert, noch nicht bereit' : 'noch nicht bereit';
      var report = model.label + ' · ' + label + (active ? ' · AKTIV' : '')
        + ' · 512 × 512 ca. ' + model.seconds_512 + ' s'
        + ' · RAM 1024 ca. ' + String(model.ram_1024_gb).replace('.', ',') + ' GB'
        + ' · ' + model.license;
      if (!engine) report += ' · Quantum Gen Engine nicht bereit';
      if (license && !authorized) report += ' · Lizenzzustimmung erforderlich';
      if (nine && state.pgen.can_install_9b === false) report += ' · Hardware reicht für 9B nicht aus';
      if (needsMagic) report += loading ? ' · Magic wird vorbereitet' : ' · Magic noch nicht vorbereitet';
      if (model.error) report += ' · ' + model.error;
      text(el.PgenInfo, report);
      text(el.PgenFeedback, state.pgenMessage);
      if (el.PgenFeedback) el.PgenFeedback.setAttribute('data-tone',
        /Fehler|fehl|nicht |gescheitert/i.test(state.pgenMessage) ? 'bad' : state.pgenMessage ? 'ok' : '');
      show(el.PgenLicenseGuard, license && !authorized);
      show(el.PgenLicense, license && authorized);
      if (el.PgenLicense) text(el.PgenLicense, 'Lizenz ansehen ✓');
      var installAction = needsWeights ? '9B installieren' : needsMagic ? 'Magic vorbereiten' : '';
      show(el.PgenInstall, !!installAction && !loading && (needsWeights || authorized));
      if (el.PgenInstall) {
        el.PgenInstall.textContent = installAction || 'Vorbereiten';
        el.PgenInstall.disabled = loading || !engine || state.pgenBusy
          || (nine && state.pgen.can_install_9b === false)
          || (!needsWeights && !authorized);
      }
      if (el.PgenApply) {
        el.PgenApply.textContent = canPrepare ? 'Magic vorbereiten und verwenden' : 'Als pGen verwenden';
        el.PgenApply.disabled = state.pgenBusy || !engine || !authorized || active
          || !(model.ready || canPrepare)
          || (nine && state.pgen.can_install_9b === false);
      }
    }
    function savePgen() {
      if (!state.pgen || state.pgenBusy) return Promise.resolve();
      var choice = state.pgenChoice;
      var model = selectedPgen();
      if (!model || !state.pgen.engine_ready || (model.license_required && !state.pgen.license_accepted)
          || (model.base_model === 'flux2-klein-9b' && !state.pgen.can_install_9b)) return Promise.resolve();
      if (!model.ready) {
        if (model.mode === 'magic' && model.prepare_required && model.base_ready) {
          state.pgenPending = choice;
          return installPgen();
        }
        return Promise.resolve();
      }
      state.pgenBusy = true;
      state.pgenPending = '';
      state.pgenMessage = '';
      renderPgen();
      return request(API, 'POST', {action: 'pgen_select', model: choice}).then(function (data) {
        state.pgen = data.pgen;
        state.pgenMessage = 'pGen Engine gespeichert. Neue Bilder verwenden ' + model.label + '.';
      }).catch(function (error) {
        state.pgenMessage = ERRORS[error.code] || 'pGen-Auswahl konnte nicht gespeichert werden.';
      }).then(function () { state.pgenBusy = false; renderPgen(); });
    }
    function pollPgen() {
      if (!state.pgenPoll || !isOpen() || state.mode !== 'manage') {
        state.pgenPoll = false;
        return Promise.resolve();
      }
      return refreshPgen().catch(function () { state.pgenMessage = 'Bildmodell-Status nicht erreichbar.'; })
        .then(function () {
          renderPgen();
          var model = selectedPgen();
          if (model && model.ready && state.pgenPending === model.id) {
            state.pgenPoll = false;
            return savePgen();
          }
          if (!model || model.ready || model.error || !model.loading) {
            state.pgenPoll = false;
            if (model && model.ready) state.pgenMessage = model.label + ' ist bereit.';
            if (model && !model.ready && !model.loading && state.pgenPending) {
              state.pgenMessage = 'Magic konnte nicht vorbereitet werden. Prüfe den Zugang und versuche es erneut.';
              state.pgenPending = '';
            }
            renderPgen();
          } else schedule(pollPgen, 2000);
        });
    }
    function installPgen() {
      if (!state.pgen || !state.pgen.engine_ready || state.pgenBusy) return Promise.resolve();
      var model = selectedPgen();
      if (!model) return Promise.resolve();
      var nine = model.base_model === 'flux2-klein-9b';
      var needsWeights = nine && !model.base_installed;
      var needsMagic = model.mode === 'magic' && model.prepare_required;
      if ((!needsWeights && !needsMagic) || (nine && !state.pgen.can_install_9b)
          || (!needsWeights && model.license_required && !state.pgen.license_accepted))
        return Promise.resolve();
      state.pgenBusy = true;
      state.pgenMessage = '';
      renderPgen();
      var action = needsWeights ? 'pgen_install' : 'pgen_prepare';
      var target = needsWeights ? 'flux2-klein-9b' : model.id;
      return request(API, 'POST', {action: action, model: target})
        .then(function (data) {
          state.pgen = data.pgen || state.pgen;
          state.pgenMessage = needsWeights
            ? '9B-Gewichte werden im Hintergrund geladen und geprüft.'
            : 'pGen Engine Magic wird im Hintergrund vorbereitet.';
          state.pgenPoll = true;
          schedule(pollPgen, 2000);
        }).catch(function (error) {
          state.pgenPending = '';
          state.pgenMessage = ERRORS[error.code] || 'pGen-Vorbereitung konnte nicht gestartet werden.';
        }).then(function () { state.pgenBusy = false; renderPgen(); });
    }

    function renderMaint() {
      var j = job();
      var running = !!(j && j.running);
      show(el.Maint, admin() && !!state.auto);
      show(el.ToManage, state.mode === 'tier' && state.canInstall);
      if (!state.auto) return;
      if (el.Auto) {
        el.Auto.checked = state.auto.enabled === true;
        el.Auto.disabled = state.busy;
      }
      var parts = [state.auto.last ? 'Zuletzt geprüft: ' + when(state.auto.last) + '.' : 'Noch kein Update gelaufen.'];
      if (state.auto.enabled && state.auto.next) parts.push('Nächstes Auto-Update ab ' + when(state.auto.next) + '.');
      if (state.plan) {
        parts.push(state.plan.length ? 'Ein Update prüft ' + state.plan.map(function (p) { return p.label.replace(/^TCI\s+/, ''); }).join(', ') + '.'
          : 'Noch keine lokale Stufe installiert.');
      }
      text(el.UpdateInfo, parts.join(' '));
      if (el.UpdateNow) el.UpdateNow.disabled = state.busy || running || (!!state.plan && !state.plan.length);
      clear(el.Results);
      var last = state.install && state.install.kind === 'update' && !state.install.running ? state.install.results || [] : [];
      show(el.Results, state.mode === 'manage' && last.length > 0);
      last.forEach(function (r) {
        add(el.Results, 'li', '', r.label + ': ' + (r.result === 'error' ? (r.message || 'Fehler')
          : (RESULT[r.result] || r.result) + (r.message ? ' · ' + r.message : '')))
          .setAttribute('data-state', r.result === 'error' ? 'bad' : r.message ? 'warn' : 'ok');
      });
    }

    function renderProgress(j) {
      var pct = Math.max(0, Math.min(100, Number(j.percent) || 0));
      if (el.Bar && el.Bar.style) el.Bar.style.width = pct + '%';
      if (el.BarWrap) el.BarWrap.setAttribute('aria-valuenow', String(pct));
      var sizes = j.phase === 'pull' && j.total > 0 ? ' ' + gb(j.completed) + ' von ' + gb(j.total) + ' (' + pct + ' %)' : '';
      var where = j.kind === 'update' && j.running && j.items ? j.label + ' (' + j.item + ' von ' + j.items + '): ' : '';
      text(el.Step, where + (j.step || '') + sizes);
    }

    function render() {
      var manage = state.mode === 'manage';
      var check = state.check;
      var j = job();
      var mine = ours(j);
      var running = !!(j && j.running);
      var done = mine && !running && j.phase === 'done';
      var failed = mine && !running && j.phase === 'error';
      text(el.Kicker, manage ? 'CORES VERWALTEN' : 'CORE INSTALLIEREN');
      show(el.Tiers, manage && !!state.tiers);
      renderPgen();
      show(el.LibraryEntry, manage && !!state.tiers);
      show(el.Tech, !manage);
      show(el.GeneratorLicense, !manage && !!check && check.tier === 'generator');
      if (el.GeneratorLicenseState) {
        text(el.GeneratorLicenseState, state.licenseAccepted ? 'Lizenz akzeptiert ✓' : 'Zustimmung erforderlich');
        el.GeneratorLicenseState.setAttribute('data-accepted', state.licenseAccepted ? 'true' : 'false');
      }
      if (manage) {
        text(el.Title, 'Cores verwalten');
        text(el.Lead, state.tiers ? 'Ollama bringt die Gemma-Stufen in unregelmäßigen Abständen in neuen Fassungen. '
          + 'Ein Update lädt nur geänderte Modell-Layer und baut die TCI Cores anschließend mit dem Modelfile neu.'
          : state.error || 'Lädt die Übersicht …');
        renderTiers();
        show(el.Check, false);
      } else {
        text(el.Title, check ? check.label : 'Core installieren');
        if (!check) {
          text(el.Lead, state.error || 'Der Hardware-Check läuft …');
          text(el.Tech, '');
          clear(el.Rows);
          show(el.Check, !state.error);
          show(el.Verdict, false);
        } else {
          text(el.Lead, done ? 'Der TCI Core ist fertig und steht im Core-Menü.'
            : check.tier === 'generator'
              ? (check.source_present
                ? 'Aus dem vorhandenen FLUX.2-Core wird ember-coreui:gen angelegt. Ein vorher vorhandener Basistag bleibt zum Schutz anderer Ollama-Clients erhalten.'
                : 'CoreAI lädt FLUX.2-klein 9B selbst herunter, erstellt ember-coreui:gen und entfernt den neu geladenen Basistag nach erfolgreicher Prüfung. Die vollständige Lizenz ist über den Lizenzbutton verfügbar.')
              : 'Diese Stufe ist auf dem Server noch nicht installiert. Ollama lädt dafür ca. '
              + String(check.download_gb).replace('.', ',') + ' GB herunter, danach baut CoreAI daraus den TCI Core mit dem Modelfile.'
              + (check.cloud_base && state.canInstall ? ' Diese Stufe gibt es auch als Cloud-Core ohne Download (Ollama-Konto nötig): unter Cores verwalten.' : ''));
          text(el.Tech, 'Technisch: ' + check.base + ', angelegt als ' + check.core);
          renderRows();
          // Only admins get the hardware check (the server sends no rows otherwise).
          var verdict = VERDICT[check.verdict] || ['', ''];
          show(el.Check, !!(check.rows && check.rows.length));
          show(el.Verdict, !done && !!VERDICT[check.verdict]);
          if (el.Verdict) el.Verdict.setAttribute('data-verdict', check.verdict || '');
          text(el.VerdictTitle, verdict[0]);
          text(el.VerdictText, verdict[1]);
        }
      }
      if (manage) show(el.Verdict, false);

      show(el.Progress, mine && (running || done));
      if (mine) renderProgress(j);
      renderMaint();
      renderCloud();

      var note = '';
      var go = '';
      if (running && !mine) {
        note = j.kind === 'update' ? 'Gerade läuft ein Update der Cores. Bitte warte, bis es fertig ist.'
          : 'Gerade wird ' + (j.label || 'eine andere Stufe') + ' installiert. Bitte warte, bis das fertig ist.';
      } else if (running) {
        note = 'Du kannst das Fenster schließen, ' + (j.kind === 'update' ? 'das Update' : 'die Installation') + ' läuft auf dem Server weiter.';
      } else if (done) {
        note = manage ? (j.kind === 'update' ? j.message || 'Update fertig.' : j.step || '') : (j.message || '');
        go = manage ? '' : 'Jetzt nutzen';
      } else if (failed) {
        note = j.message || (j.kind === 'update' ? 'Das Update ist fehlgeschlagen.' : 'Die Installation ist fehlgeschlagen.');
      }
      if (!manage && check && check.tier === 'generator' && !state.licenseAccepted && !done && !running)
        note = 'Vor der Installation bitte die vollständige FLUX Non-Commercial License im Lizenzfenster lesen und akzeptieren.';
      if (state.error && (check || manage)) note = state.error;
      else if (manage && !running && state.notice) note = state.notice;
      if (!manage && !running && !done && check) {
        if (!state.canInstall) note = note || 'Installieren dürfen nur Admins. Bitte deinen Admin, diese Stufe hier im Chat zu installieren.';
        else if (check.installed) note = note || 'Diese Stufe ist bereits installiert.';
        else go = state.confirm ? 'Wirklich installieren?' : failed ? 'Erneut versuchen'
          : check.verdict === 'abraten' ? 'Trotzdem installieren' : 'Installieren';
      }
      text(el.Note, note);
      if (el.Note) el.Note.setAttribute('data-tone', failed || state.error ? 'bad' : state.confirm ? 'warn' : '');
      if (el.Go) {
        show(el.Go, !!go);
        el.Go.textContent = go || 'Installieren';
        el.Go.disabled = state.busy || !!(check && check.blocked && !done)
          || !!(check && check.tier === 'generator' && !state.licenseAccepted && !done);
        el.Go.setAttribute('data-tone', state.confirm || (check && check.verdict === 'abraten') ? 'warn' : '');
      }
      text(el.Cancel, running || done || manage ? 'Schließen' : 'Abbrechen');
    }

    function poll() {
      if (!state.polling) return Promise.resolve();
      return request(API + '?core_install_status=1', 'GET').then(function (data) {
        var before = state.install;
        state.install = data.install || null;
        var now = state.install;
        if (before && before.running && now && !now.running && now.phase !== 'error' && typeof hooks.installed === 'function') {
          hooks.installed(now.core);
        }
        if (before && before.running && now && !now.running && state.mode === 'manage') return refreshManage().catch(function () {});
      }).catch(function () {}).then(function () {
        var j = job();
        state.polling = isOpen() && !!(j && j.running);
        if (state.polling) schedule(poll, POLL_MS);
        render();
      });
    }

    function follow() {
      var j = job();
      if (state.polling || !isOpen() || !(j && j.running)) return;
      state.polling = true;
      schedule(poll, POLL_MS);
    }

    function reset(mode) {
      state.mode = mode;
      state.check = null;
      state.error = '';
      state.notice = '';
      state.confirmRemove = null;
      state.awaitingOllama = false;
      state.confirm = false;
      state.busy = false;
      root.hidden = false;
      render();
      if (el.Close && typeof el.Close.focus === 'function') el.Close.focus();
    }

    function open(tier) {
      state.tier = String(tier || '');
      reset('tier');
      return request(API + '?core_install=' + encodeURIComponent(state.tier), 'GET').then(function (data) {
        state.check = data.check || null;
        state.licenseAccepted = !!(state.check && state.check.license_accepted);
        state.canInstall = data.can_install === true;
        state.install = data.install || null;
        state.auto = data.auto || null;
        if (data.csrf_token) state.csrf = String(data.csrf_token);
      }).catch(function (error) {
        state.error = ERRORS[error.code] || 'Der Hardware-Check ist gerade nicht erreichbar.';
      }).then(function () {
        render();
        follow();
      });
    }

    function refreshManage() {
      return request(API + '?core_manage=1', 'GET').then(function (data) {
        state.tiers = Array.isArray(data.tiers) ? data.tiers : [];
        var generatorTier = state.tiers.find(function (tier) { return tier.tier === 'generator'; });
        state.licenseAccepted = !!(generatorTier && generatorTier.license_accepted);
        state.plan = Array.isArray(data.plan) ? data.plan : [];
        state.auto = data.auto || null;
        state.install = data.install || null;
        if (data.csrf_token) state.csrf = String(data.csrf_token);
      });
    }

    // Asking ollama.com may take a moment: the overview does not wait for it.
    function loadCloud() {
      state.cloudBusy = true;
      render();
      return request(API + '?core_cloud=1', 'GET').then(function (data) {
        state.cloud = data.cloud || null;
      }).catch(function () {
        state.cloud = {version: null, version_ok: false, account: {state: 'unavailable'}};
      }).then(function () {
        state.cloudBusy = false;
        render();
      });
    }

    function manage() {
      state.tier = '';
      state.tiers = null;
      state.plan = null;
      reset('manage');
      state.pgen = null;
      state.pgenChoice = '';
      state.pgenPoll = false;
      state.pgenPending = '';
      var pgen = refreshPgen().catch(function (error) {
        state.pgenMessage = ERRORS[error.code] || 'pGen-Status nicht erreichbar.';
      }).then(function () {
        renderPgen();
        var selected = selectedPgen();
        if (selected && selected.loading && !state.pgenPoll) {
          state.pgenPoll = true;
          schedule(pollPgen, 2000);
        }
      });
      var overview = refreshManage().catch(function (error) {
        state.error = ERRORS[error.code] || 'Die Übersicht ist gerade nicht erreichbar.';
      }).then(function () {
        render();
        follow();
      });
      return Promise.all([overview, loadCloud(), pgen]);
    }

    function close() {
      if (!isOpen()) return;
      root.hidden = true;
      state.polling = false;
      state.pgenPoll = false;
      state.awaitingOllama = false;
      state.confirm = false;
      if (typeof hooks.closed === 'function') hooks.closed();
    }

    function install() {
      var check = state.check;
      var j = job();
      if (state.mode !== 'tier') return Promise.resolve();
      if (j && ours(j) && j.phase === 'done' && !j.running) {
        close();
        return Promise.resolve(typeof hooks.choose === 'function' ? hooks.choose(j.core) : null);
      }
      if (!check || state.busy || !state.canInstall || check.installed || check.blocked || (j && j.running)) return Promise.resolve();
      if (check.tier === 'generator' && !state.licenseAccepted) return Promise.resolve();
      if (check.verdict === 'abraten' && !state.confirm) {
        state.confirm = true;
        render();
        return Promise.resolve();
      }
      var body = {action: 'core_install', tier: state.tier};
      if (state.confirm) body.confirm = true;
      return start(body);
    }

    function start(body) {
      state.busy = true;
      state.error = '';
      state.notice = '';
      state.confirmRemove = null;
      render();
      return request(API, 'POST', body).then(function (data) {
        state.install = data.install || null;
      }).catch(function (error) {
        state.error = ERRORS[error.code] || (body.action === 'core_update' ? 'Das Update ließ sich nicht starten.'
          : 'Die Installation ließ sich nicht starten.') + (ERRORS[error.code] ? '' : ' Bitte noch einmal versuchen.');
        if (error.data && error.data.install) state.install = error.data.install;
        if (error.data && error.data.check) state.check = error.data.check;
      }).then(function () {
        state.busy = false;
        state.confirm = false;
        render();
        follow();
      });
    }

    function updateNow() {
      var j = job();
      if (state.busy || (j && j.running)) return Promise.resolve();
      if (state.mode === 'tier') state.mode = 'manage';
      return start({action: 'core_update'}).then(function () {
        if (!state.tiers) return refreshManage().catch(function () {}).then(render);
      });
    }

    function setAuto(on) {
      if (!state.auto || state.busy) return Promise.resolve();
      var before = state.auto.enabled === true;
      state.busy = true;
      state.error = '';
      state.auto.enabled = on === true;
      render();
      return request(API, 'POST', {action: 'core_auto_update', enabled: on === true}).then(function (data) {
        state.auto = data.auto || state.auto;
      }).catch(function () {
        state.auto.enabled = before;
        state.error = 'Der Auto-Update-Schalter wurde nicht gespeichert. Bitte noch einmal versuchen.';
      }).then(function () {
        state.busy = false;
        render();
      });
    }

    if (el.GeneratorLicenseOpen) el.GeneratorLicenseOpen.addEventListener('click', function () {
      return openLicense(el.GeneratorLicenseOpen);
    });
    if (licenseEl.Check) licenseEl.Check.addEventListener('change', function () {
      if (licenseEl.Accept) licenseEl.Accept.disabled = !licenseEl.Check.checked ||
        !state.licenseLoaded || state.licenseBusy || state.licenseAccepted;
    });
    if (licenseEl.Accept) licenseEl.Accept.addEventListener('click', acceptLicense);
    if (licenseEl.Cancel) licenseEl.Cancel.addEventListener('click', closeLicense);
    if (licenseEl.Close) licenseEl.Close.addEventListener('click', closeLicense);
    if (licenseEl.Root) licenseEl.Root.addEventListener('click', function (event) {
      if (event && event.target === licenseEl.Root) closeLicense();
    });
    if (el.PgenModel) el.PgenModel.addEventListener('change', function () {
      state.pgenChoice = el.PgenModel.value;
      state.pgenPending = '';
      state.pgenMessage = '';
      renderPgen();
    });
    if (el.PgenApply) el.PgenApply.addEventListener('click', savePgen);
    if (el.PgenInstall) el.PgenInstall.addEventListener('click', installPgen);
    if (el.PgenLicense) el.PgenLicense.addEventListener('click', function () {
      return openLicense(el.PgenLicense);
    });
    if (el.PgenGuardOpen) el.PgenGuardOpen.addEventListener('click', function () {
      return openLicense(el.PgenGuardOpen);
    });
    if (el.Go) el.Go.addEventListener('click', function () { return install(); });
    if (el.UpdateNow) el.UpdateNow.addEventListener('click', function () { return updateNow(); });
    if (el.ToManage) el.ToManage.addEventListener('click', function () { return manage(); });
    if (el.CloudCheck) el.CloudCheck.addEventListener('click', function () { return loadCloud(); });
    // The existing Ollama sign-in link opens a new tab. Refresh the account
    // state on return rather than requiring the operator to press Check.
    function checkOllamaOnReturn() {
      if (!state.awaitingOllama || state.cloudBusy || state.mode !== 'manage' || !isOpen()) return;
      state.awaitingOllama = false;
      return loadCloud();
    }
    if (el.CloudLink) el.CloudLink.addEventListener('click', function () { state.awaitingOllama = true; });
    if (typeof window.addEventListener === 'function') window.addEventListener('focus', checkOllamaOnReturn);
    doc.addEventListener('visibilitychange', function () {
      if (doc.visibilityState === 'visible') return checkOllamaOnReturn();
    });
    if (el.Auto) el.Auto.addEventListener('change', function () { return setAuto(el.Auto.checked); });
    if (el.Cancel) el.Cancel.addEventListener('click', function () { close(); });
    if (el.Close) el.Close.addEventListener('click', function () { close(); });
    root.addEventListener('click', function (event) { if (event && event.target === root) close(); });
    doc.addEventListener('keydown', function (event) {
      if (event.key !== 'Escape') return;
      if (licenseEl.Root && !licenseEl.Root.hidden) closeLicense();
      else if (isOpen()) close();
    });

    return {open: open, manage: manage, close: close, openLicense: openLicense,
      install: install, updateNow: updateNow, setAuto: setAuto,
      refreshManage: function () { return state.mode === 'manage'
        ? Promise.all([refreshManage(), refreshPgen()]).then(render)
          .catch(function () { /* next manual refresh can retry */ })
        : Promise.resolve(); },
      poll: poll, isOpen: isOpen,
      state: function () {
        return {mode: state.mode, tier: state.tier, check: state.check, install: state.install, confirm: state.confirm,
          polling: state.polling, auto: state.auto, cloud: state.cloud};
      }};
  }

  window.CoreUICoreInstall = {create: create, gb: gb};
  if (window.document && typeof window.fetch === 'function') {
    var start = function () {
      var doc = window.document;
      window.CoreUICoreInstall.instance = create(doc, window.fetch.bind(window), null, {
        installed: function () {
          var mode = window.CoreUICoreMode && window.CoreUICoreMode.instance;
          if (mode && typeof mode.refresh === 'function') mode.refresh();
        },
        choose: function (core) {
          var mode = window.CoreUICoreMode && window.CoreUICoreMode.instance;
          return mode && typeof mode.choose === 'function' ? mode.choose(core) : null;
        },
        closed: function () {
          var chip = doc.getElementById('coreModeChip');
          if (chip && typeof chip.focus === 'function') chip.focus();
        }
      });
    };
    if (window.document.readyState === 'loading') window.document.addEventListener('DOMContentLoaded', start);
    else start();
  }
})();
