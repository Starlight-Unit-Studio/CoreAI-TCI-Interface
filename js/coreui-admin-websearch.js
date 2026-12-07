/* CoreAI: TCI Interface 0.8.79: Admin Core > Betrieb > Kostenlose Ausweichsuche.
   Tavily (free plan) and Ollama's web search answer when SearXNG finds nothing, is blocked or
   cannot be reached, before Wikipedia. The Inhaber switches each on, pastes its key and sets a
   hard limit over 31 days. Keys never come back from the server: an empty key field keeps the
   stored one. Admins never see the card; the server answers them owner_only anyway. */
(function () {
  'use strict';

  var apiRoot = window.EMBER_COREUI && window.EMBER_COREUI.apiUrl
    ? window.EMBER_COREUI.apiUrl : new URL('../api/', document.baseURI).href;
  var ADMIN_API = new URL('admin.php', apiRoot).href;

  var card = document.getElementById('websearchCard');
  if (!card) return;
  var PROVIDERS = ['tavily', 'ollama'];
  var NAMES = { tavily: 'Tavily', ollama: 'Die Ollama-Websuche' };
  var ERRORS = {
    websearch_key_required: 'Zum Einschalten bitte einen Schlüssel eingeben.',
    websearch_key_invalid: 'Der Schlüssel hat nicht die erwartete Form. Tavily-Schlüssel beginnen mit tvly- und enthalten keine Leerzeichen.',
    websearch_key_rejected: 'Der Dienst hat den Schlüssel abgelehnt. Bitte den Schlüssel prüfen.',
    websearch_key_unreadable: 'Der gespeicherte Schlüssel ist nicht mehr lesbar (Datenbank-Passwort des Servers geändert?). Bitte neu eingeben.',
    websearch_paygo_enabled: 'In diesem Tavily-Konto ist Pay-as-you-go eingeschaltet. CoreAI nutzt nur Konten ohne Bezahloption; der Schlüssel wird nicht verwendet.',
    websearch_check_failed: 'Die Prüfung ist fehlgeschlagen; der Schlüssel bleibt gespeichert. Bitte später erneut versuchen.',
    websearch_cap_invalid: 'Die Grenze muss eine ganze Zahl zwischen 1 und 1000 sein.',
    websearch_cap: 'Die Grenze ist erreicht; CoreAI fragt den Dienst gerade nicht.',
    websearch_paused_key: 'Der Dienst hat den Schlüssel abgelehnt. Bitte einen neuen Schlüssel speichern.',
    websearch_paused_limit: 'Der Dienst meldet, dass das kostenlose Kontingent des Kontos aufgebraucht ist; CoreAI pausiert ihn.',
    websearch_payment_required: 'Der Dienst verlangt eine Bezahlung (HTTP 402): das Konto hat kein kostenloses Kontingent für die Websuche (mehr). CoreAI bezahlt nie und fragt den Dienst erst nach 24 Stunden wieder.',
    websearch_paused_rate: 'Der Dienst meldet zu viele Anfragen; CoreAI pausiert ihn kurz.',
    websearch_paused_paygo: 'Pay-as-you-go ist eingeschaltet; CoreAI nutzt diesen Schlüssel nicht.',
    websearch_provider_invalid: 'Unbekannter Dienst.',
    websearch_failed: 'Das hat nicht geklappt. Details stehen im Fehlerprotokoll.',
    owner_only: 'Nur der Inhaber kann die Ausweichsuche einrichten.',
    csrf_failed: 'Die Sitzung ist abgelaufen. Bitte die Seite neu laden.'
  };

  function cap(provider) { return provider.charAt(0).toUpperCase() + provider.slice(1); }
  var el = {};
  PROVIDERS.forEach(function (p) {
    var P = cap(p);
    el[p] = {
      form: document.getElementById('websearch' + P + 'Form'),
      status: document.getElementById('websearch' + P + 'Status'),
      enabled: document.getElementById('websearch' + P + 'Enabled'),
      key: document.getElementById('websearch' + P + 'Key'),
      cap: document.getElementById('websearch' + P + 'Cap'),
      save: document.getElementById('websearch' + P + 'Save'),
      test: document.getElementById('websearch' + P + 'Test'),
      remove: document.getElementById('websearch' + P + 'Delete'),
      hint: document.getElementById('websearch' + P + 'Hint')
    };
  });

  var state = null;
  var csrf = '';
  var loaded = false;
  var loading = false;
  var busy = false;
  var dirty = { tavily: false, ollama: false };

  function request(action, body) {
    var opts = { credentials: 'include', cache: 'no-store', headers: { 'Accept': 'application/json' } };
    if (body) {
      opts.method = 'POST';
      opts.headers['Content-Type'] = 'application/json';
      opts.headers['X-CoreUI-CSRF'] = csrf;
      opts.body = JSON.stringify(body);
    }
    return fetch(ADMIN_API + '?action=' + action, opts).then(function (response) {
      return response.json().catch(function () { return {}; }).then(function (data) {
        if (data && data.csrf_token) csrf = data.csrf_token;
        if (!response.ok || !data.ok) {
          var err = new Error(ERRORS[data.error] || ('Fehler: ' + (data.error || ('HTTP ' + response.status))));
          err.status = response.status;
          err.code = data.error || '';
          err.data = data;
          throw err;
        }
        return data;
      });
    });
  }

  function hint(p, text, kind) {
    el[p].hint.textContent = text || '';
    if (kind) el[p].hint.setAttribute('data-state', kind); else el[p].hint.removeAttribute('data-state');
  }

  function when(iso) {
    var d = iso ? new Date(iso) : null;
    if (!d || isNaN(d.getTime())) return '';
    return d.toLocaleDateString('de-DE', { day: '2-digit', month: '2-digit', year: 'numeric' }) + ', '
      + d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' }) + ' Uhr';
  }

  function number(n) { return Number(n).toLocaleString('de-DE'); }

  /* What Tavily's own usage answer said, in one sentence (free plan, usage, no pay-as-you-go). */
  function accountLine(a) {
    if (!a || !a.checked_at) return '';
    var parts = [];
    if (a.plan) parts.push('Tavily-Plan ' + a.plan);
    if (a.plan_usage !== null && a.plan_usage !== undefined && a.plan_limit) {
      parts.push('Verbrauch laut Tavily ' + number(a.plan_usage) + ' von ' + number(a.plan_limit));
    }
    parts.push(a.paygo ? 'Pay-as-you-go eingeschaltet' : 'kein Pay-as-you-go');
    return parts.join(', ') + ' (geprüft am ' + when(a.checked_at) + ').';
  }

  function statusText(p, s) {
    var usage = number(s.used) + ' von ' + number(s.cap) + ' Anfragen in den letzten ' + s.window_days + ' Tagen';
    if (s.key_unreadable) return { text: ERRORS.websearch_key_unreadable, kind: 'warn' };
    if (!s.has_key) return { text: 'Nicht eingerichtet. Ohne Schlüssel fragt CoreAI ' + (p === 'tavily' ? 'Tavily' : 'die Ollama-Websuche') + ' nie.', kind: 'off' };
    var account = p === 'tavily' ? accountLine(s.account) : '';
    if (s.blocked === 'paused_paygo' || (s.account && s.account.paygo)) {
      return { text: 'Pay-as-you-go ist in diesem Tavily-Konto eingeschaltet. CoreAI nutzt den Schlüssel nicht, bis es dort ausgeschaltet ist (dann VERBINDUNG PRÜFEN) oder ein anderer Schlüssel gespeichert ist. ' + account, kind: 'warn' };
    }
    if (s.blocked === 'paused_key') return { text: NAMES[p] + ' hat den Schlüssel abgelehnt. Bitte einen neuen Schlüssel speichern.', kind: 'warn' };
    if (!s.enabled) return { text: 'Schlüssel gespeichert, ausgeschaltet. ' + usage + '. ' + account, kind: 'off' };
    if (s.blocked === 'cap') return { text: 'Grenze erreicht: ' + usage + '. CoreAI fragt ' + (p === 'tavily' ? 'Tavily' : 'die Ollama-Websuche') + ' erst wieder, wenn ältere Anfragen herausfallen. ' + account, kind: 'warn' };
    if (s.blocked === 'paused_limit') return { text: NAMES[p] + ' meldet, dass das kostenlose Kontingent des Kontos aufgebraucht ist. Pause bis ' + when(s.paused_until) + '. ' + usage + '. ' + account, kind: 'warn' };
    if (s.blocked === 'paused_rate') return { text: NAMES[p] + ' meldet zu viele Anfragen. Pause bis ' + when(s.paused_until) + '. ' + usage + '.', kind: 'warn' };
    return { text: 'Aktiv: ' + usage + '. ' + account, kind: 'ready' };
  }

  function render(data) {
    state = data.providers || state;
    if (!state) return;
    card.hidden = false;
    PROVIDERS.forEach(function (p) {
      var s = state[p];
      if (!s) return;
      var e = el[p];
      e.enabled.checked = !!s.enabled;
      e.cap.max = String(s.cap_max);
      e.cap.placeholder = String(s.cap_default);
      e.cap.value = String(s.cap);
      e.key.value = '';
      e.key.placeholder = s.has_key ? '•••••••• gespeichert' : (p === 'tavily' ? 'tvly-…' : 'Schlüssel einfügen');
      e.key.title = s.has_key ? 'Leer lassen behält den gespeicherten Schlüssel.' : '';
      e.remove.hidden = !s.has_key && !s.key_unreadable;
      e.test.disabled = !s.has_key;
      var st = statusText(p, s);
      e.status.textContent = st.text.trim();
      e.status.setAttribute('data-state', st.kind);
      dirty[p] = false;
    });
  }

  // Why a check failed, from the server's HTTP status or transport error (never the key).
  function reason(detail) {
    var d = String(detail || '');
    var http = /^http_(\d{3})$/.exec(d);
    if (http) return 'Antwort des Dienstes: HTTP ' + http[1] + (Number(http[1]) >= 500 ? ' (Störung beim Dienst)' : (http[1] === '402' ? ' (Zahlung erforderlich)' : '')) + '.';
    if (d === 'curl_28') return 'Grund: keine Antwort innerhalb der Wartezeit.';
    if (d === 'curl_6') return 'Grund: der Servername ließ sich nicht auflösen (DNS).';
    if (d === 'curl_7') return 'Grund: keine Verbindung zum Server.';
    if (/^curl_(35|51|58|60)$/.test(d)) return 'Grund: die TLS-Verbindung ist fehlgeschlagen.';
    var curl = /^curl_(\d{1,3})$/.exec(d);
    if (curl) return 'Grund: Verbindungsfehler (curl ' + curl[1] + ').';
    if (d === 'empty' || d === 'unreadable') return 'Grund: keine lesbare Antwort.';
    if (d === 'transport') return 'Grund: PHP kann keine HTTPS-Anfrage senden (curl fehlt).';
    return '';
  }

  function testDone(p, data) {
    var t = data.test || {};
    if (!t.ok) {
      // The reason only where the message itself does not already say it.
      var text = [ERRORS[t.error] || ('Prüfung fehlgeschlagen: ' + (t.error || 'unbekannt')), t.error === 'websearch_check_failed' ? reason(t.detail) : ''];
      if (p === 'ollama' && t.counted) text.push('Die Anfrage wurde gezählt.');
      if (p === 'tavily') text.push('Die Prüfung hat keinen Credit gekostet.');
      return { text: text.filter(Boolean).join(' '), kind: 'error' };
    }
    if (p === 'tavily') {
      return { text: 'Schlüssel gültig. ' + accountLine(t.account) + ' Die Prüfung hat keinen Credit gekostet.', kind: 'ok' };
    }
    return { text: 'Verbindung steht: ' + t.results + ' Treffer. Die Prüfung zählt als eine Anfrage.', kind: 'ok' };
  }

  function run(p, button, action, body, done) {
    if (busy) return;
    busy = true;
    button.disabled = true;
    hint(p, action === 'websearch_test' ? 'Wird geprüft …' : 'Wird gespeichert …');
    request(action, body).then(function (data) {
      render(data);
      var result = done(data);
      hint(p, result.text, result.kind);
    }).catch(function (error) {
      if (error.data && error.data.providers) render(error.data);
      hint(p, error.message, 'error');
    }).then(function () {
      busy = false;
      button.disabled = false;
      if (state && state[p]) el[p].test.disabled = !state[p].has_key;
    });
  }

  function load() {
    if (loading) return;
    loading = true;
    request('websearch_settings').then(function (data) {
      loaded = true;
      render(data);
    }).catch(function (error) {
      if (error.status === 403 || error.status === 401) { card.hidden = true; loaded = true; return; }
      card.hidden = false;
      PROVIDERS.forEach(function (p) {
        el[p].status.textContent = 'Ausweichsuche: ' + error.message;
        el[p].status.setAttribute('data-state', 'warn');
      });
    }).then(function () { loading = false; });
  }

  PROVIDERS.forEach(function (p) {
    var e = el[p];
    if (!e.form) return;
    e.form.addEventListener('submit', function (event) {
      event.preventDefault();
      var capValue = e.cap.value.trim();
      if (!/^\d{1,4}$/.test(capValue) || Number(capValue) < 1 || Number(capValue) > Number(e.cap.max || 1000)) {
        hint(p, ERRORS.websearch_cap_invalid, 'error');
        return;
      }
      var hadKey = e.key.value.trim() !== '';
      run(p, e.save, 'websearch_save', { provider: p, enabled: e.enabled.checked, cap: Number(capValue), key: e.key.value.trim() },
        function () {
          if (!hadKey) return { text: 'Gespeichert.', kind: 'ok' };
          return { text: p === 'tavily' ? 'Schlüssel bei Tavily geprüft und gespeichert.'
            : 'Schlüssel gespeichert. VERBINDUNG PRÜFEN testet ihn mit einer echten Suche.', kind: 'ok' };
        });
    });
    e.test.addEventListener('click', function () {
      if (dirty[p]) { hint(p, 'Bitte zuerst speichern. Die Prüfung nutzt den gespeicherten Schlüssel.', 'error'); return; }
      run(p, e.test, 'websearch_test', { provider: p }, function (data) { return testDone(p, data); });
    });
    e.remove.addEventListener('click', function () {
      if (!window.confirm('Schlüssel entfernen? Danach fragt CoreAI ' + (p === 'tavily' ? 'Tavily' : 'die Ollama-Websuche') + ' nicht mehr.')) return;
      run(p, e.remove, 'websearch_key_delete', { provider: p }, function () { return { text: 'Entfernt und ausgeschaltet.', kind: 'ok' }; });
    });
    e.form.addEventListener('input', function () { dirty[p] = true; });
    e.form.addEventListener('change', function () { dirty[p] = true; });
  });

  document.addEventListener('coreai:view', function (event) {
    var view = event && event.detail ? event.detail.view : '';
    if (view === 'admin-betrieb' && !loaded) load();
  });
  var tabs = window.CoreAISettingsTabs && window.CoreAISettingsTabs.instance;
  if (tabs && typeof tabs.current === 'function' && tabs.current() === 'admin-betrieb') load();
})();
