/* CoreAI: TCI Interface 0.8.57: Settings > Passwörter.
   Saved sign-ins of Mara's browser (choose the account Mara uses on a site, revoke one or all) and the
   person's password manager connections (connect, check, remove). Data: api/browse_logins.php. Nothing
   secret comes back from the server: no cookies, no tokens, no passwords. Names are text, never markup. */
(function () {
  'use strict';

  var view = document.getElementById('view-passwoerter');
  if (!view) return;
  var $ = function (id) { return document.getElementById(id); };
  var API = './api/browse_logins.php';
  var state = {data: null, csrf: '', loading: null};

  var ERRORS = {
    browse_sessions_migration_required: 'Das Update ist noch nicht vollständig eingespielt (Datenbank-Migration 062).',
    browse_not_allowed: 'Research (Playwright) ist für dein Konto aus.',
    guest_not_allowed: 'Gäste können keine Anmeldungen speichern und keine Passwortmanager verbinden.',
    not_found: 'Diesen Eintrag gibt es nicht mehr.',
    pwm_provider_unknown: 'Diesen Dienst kennt CoreAI nicht.',
    pwm_token_required: 'Dieser Dienst braucht ein Zugangstoken.',
    pwm_token_invalid: 'Das Zugangstoken enthält Zeichen, die nicht erlaubt sind.',
    pwm_too_many: 'Es sind schon fünf Passwortmanager verbunden.',
    pwm_endpoint_invalid: 'Bitte eine Adresse wie https://vault.example.org angeben (ohne Benutzer, Parameter oder Anker).',
    pwm_endpoint_insecure: 'Eine Adresse im Internet braucht HTTPS.',
    pwm_endpoint_private: 'Eine Adresse im lokalen Netz muss der Betreiber für dein Konto freigeben (STU_EMBER_PWM_PRIVATE_HOSTS).',
    pwm_endpoint_unresolved: 'Diese Adresse ist unbekannt.',
    browse_logins_failed: 'Das hat nicht geklappt. Bitte später noch einmal.'
  };
  var CHECKED = {
    ok: 'Verbunden',
    locked: 'Gesperrt: entsperre den Tresor',
    signed_out: 'Abgemeldet',
    pwm_unreachable: 'Nicht erreichbar',
    pwm_auth: 'Zugang abgelehnt',
    pwm_bad_answer: 'Unerwartete Antwort',
    pwm_token_lost: 'Token lässt sich nicht mehr öffnen',
    pwm_locked: 'Gesperrt: entsperre den Tresor',
    pwm_endpoint_private: 'Adresse nicht freigegeben',
    pwm_endpoint_insecure: 'Braucht HTTPS',
    pwm_endpoint_unresolved: 'Adresse unbekannt'
  };

  function status(text, error) {
    var el = $('blStatus');
    if (!el) return;
    el.textContent = text || '';
    el.setAttribute('data-state', error ? 'error' : 'ok');
  }
  function errText(err) {
    var code = err && err.message;
    return ERRORS[code] || ('Fehler: ' + (code || 'unbekannt'));
  }
  function dateText(value) {
    if (!value) return '';
    var d = new Date(String(value).replace(' ', 'T'));
    if (isNaN(d.getTime())) return String(value);
    return d.toLocaleDateString('de-DE', {day: 'numeric', month: 'long', year: 'numeric'});
  }

  function accept(data) {
    if (data && data.csrf_token) state.csrf = data.csrf_token;
    if (data && data.ok) {
      state.data = data;
      render();
    }
    return data;
  }
  function load() {
    if (state.loading) return state.loading;
    state.loading = fetch(API, {credentials: 'include', cache: 'no-store', headers: {'Accept': 'application/json'}})
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (d) {
          if (!r.ok || !d.ok) throw new Error(d.error || ('HTTP_' + r.status));
          return accept(d);
        });
      })
      .catch(function (err) { status(errText(err), true); })
      .then(function () { state.loading = null; });
    return state.loading;
  }
  function post(action, body) {
    var payload = Object.assign({action: action}, body || {});
    return fetch(API, {method: 'POST', credentials: 'include', cache: 'no-store',
      headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CoreUI-CSRF': state.csrf},
      body: JSON.stringify(payload)}).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (d) {
        if (d.csrf_token) state.csrf = d.csrf_token;
        if (!r.ok || !d.ok) throw new Error(d.error || ('HTTP_' + r.status));
        return accept(d);
      });
    });
  }

  function button(text, className, handler) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'settings-action compact' + (className ? ' ' + className : '');
    b.textContent = text;
    b.addEventListener('click', handler);
    return b;
  }
  function empty(list, text) {
    var li = document.createElement('li');
    li.className = 'sec-empty';
    li.textContent = text;
    list.appendChild(li);
  }

  function renderSessions(d) {
    var list = $('blSessionList');
    list.textContent = '';
    var sessions = Array.isArray(d.sessions) ? d.sessions : [];
    $('blRevokeAll').hidden = sessions.length === 0;
    if (!sessions.length) {
      empty(list, d.guest ? 'Gäste behalten keine Anmeldungen.'
        : 'Noch keine gespeicherte Anmeldung. Wähle auf der Anmeldekarte im Chat „Angemeldet bleiben“.');
      return;
    }
    sessions.forEach(function (item) {
      var li = document.createElement('li');
      li.className = 'sec-item bl-session' + (item.active ? ' is-active' : '');
      li.setAttribute('data-session', String(item.id));
      li.innerHTML = '<svg aria-hidden="true"><use href="#i-key" /></svg>';
      var copy = document.createElement('div');
      var name = document.createElement('strong');
      name.textContent = String(item.site || '');
      var account = document.createElement('span');
      account.className = 'bl-account';
      account.textContent = String(item.account || '') || 'Selbst angemeldet';
      // 0.8.89: a website and an account name stay as they are in every interface language.
      name.setAttribute('data-no-translate', '');
      if (item.account) account.setAttribute('data-no-translate', '');
      var meta = document.createElement('small');
      var parts = ['Gespeichert: ' + dateText(item.saved_at)];
      if (item.used_at) parts.push('Zuletzt genutzt: ' + dateText(item.used_at));
      if (item.expires_at) parts.push('Gültig bis: ' + dateText(item.expires_at));
      if (Array.isArray(item.also) && item.also.length) parts.push('Mit ' + item.also.join(', '));
      meta.textContent = parts.join(' · ');
      copy.appendChild(name);
      copy.appendChild(account);
      copy.appendChild(meta);
      li.appendChild(copy);
      var actions = document.createElement('div');
      actions.className = 'sec-item-actions';
      if (item.active) {
        var badge = document.createElement('span');
        badge.className = 'bl-badge';
        badge.textContent = 'FÜR MARA AKTIV';
        actions.appendChild(badge);
      } else {
        var use = button('FÜR MARA VERWENDEN', '', function () {
          use.disabled = true;
          post('activate', {id: item.id}).then(function () { status('Mara nutzt jetzt dieses Konto auf ' + item.site + '.'); },
            function (err) { use.disabled = false; status(errText(err), true); });
        });
        use.disabled = !d.allowed;
        actions.appendChild(use);
      }
      var revoke = button('WIDERRUFEN', 'danger', function () {
        revoke.disabled = true;
        post('revoke', {id: item.id}).then(function () { status('Die Anmeldung bei ' + item.site + ' ist widerrufen.'); },
          function (err) { revoke.disabled = false; status(errText(err), true); });
      });
      actions.appendChild(revoke);
      li.appendChild(actions);
      list.appendChild(li);
    });
  }

  function renderManagers(d) {
    var list = $('blManagerList');
    list.textContent = '';
    var managers = Array.isArray(d.managers) ? d.managers : [];
    if (!managers.length) empty(list, 'Noch kein Passwortmanager verbunden.');
    managers.forEach(function (item) {
      var li = document.createElement('li');
      li.className = 'sec-item bl-manager';
      li.setAttribute('data-manager', String(item.id));
      li.innerHTML = '<svg aria-hidden="true"><use href="#i-shield" /></svg>';
      var copy = document.createElement('div');
      var name = document.createElement('strong');
      name.textContent = String(item.label || item.provider_name || '');
      // 0.8.89: the name someone gave a password manager stays as written.
      name.setAttribute('data-no-translate', '');
      var meta = document.createElement('small');
      meta.textContent = [String(item.provider_name || ''), String(item.endpoint || '')].filter(Boolean).join(' · ');
      var check = document.createElement('span');
      check.className = 'bl-check' + (item.status === 'ok' ? ' ok' : item.status ? ' warn' : '');
      check.textContent = item.status ? (CHECKED[item.status] || item.status) : 'Noch nicht geprüft';
      copy.appendChild(name);
      copy.appendChild(meta);
      copy.appendChild(check);
      li.appendChild(copy);
      var actions = document.createElement('div');
      actions.className = 'sec-item-actions';
      var test = button('PRÜFEN', '', function () {
        test.disabled = true;
        post('pwm_test', {id: item.id}).then(function (r) {
          status((item.label || item.provider_name) + ': ' + (CHECKED[r.checked] || r.checked), r.checked !== 'ok');
        }, function (err) { test.disabled = false; status(errText(err), true); });
      });
      test.disabled = !d.allowed;
      var remove = button('ENTFERNEN', 'danger', function () {
        remove.disabled = true;
        post('pwm_remove', {id: item.id}).then(function () { status('Die Verbindung ist entfernt.'); },
          function (err) { remove.disabled = false; status(errText(err), true); });
      });
      actions.appendChild(test);
      actions.appendChild(remove);
      li.appendChild(actions);
      list.appendChild(li);
    });
  }

  function providerHint() {
    var d = state.data || {};
    var id = $('blProvider').value;
    var provider = (Array.isArray(d.providers) ? d.providers : []).filter(function (p) { return p.id === id; })[0];
    if (!provider) return;
    $('blEndpoint').placeholder = String(provider.hint || '');
    $('blTokenLabel').textContent = provider.token ? 'ZUGANGSTOKEN' : 'ZUGANGSTOKEN (OPTIONAL)';
    $('blProviderHint').textContent = provider.id === 'bitwarden'
      ? 'Bitwarden und Vaultwarden: der Dienst „bw serve“ der Bitwarden-CLI mit entsperrtem Tresor. Ein Token nur, wenn ein Proxy davor eines verlangt.'
      : provider.id === 'onepassword'
        ? '1Password Connect: die Adresse deines Connect-Servers und ein Zugangstoken mit Lesezugriff auf die Tresore.'
        : '';
  }

  function render() {
    var d = state.data;
    if (!d) return;
    var notice = $('blNotice');
    if (d.guest) {
      notice.hidden = false;
      $('blNoticeTitle').textContent = 'Als Gast nicht verfügbar';
      $('blNoticeText').textContent = 'Gäste können keine Anmeldungen speichern und keine Passwortmanager verbinden.';
    } else if (!d.allowed) {
      notice.hidden = false;
      $('blNoticeTitle').textContent = 'Research (Playwright) ist für dein Konto aus';
      $('blNoticeText').textContent = 'Gespeicherte Anmeldungen und Passwortmanager werden dann nicht genutzt. Widerrufen und entfernen kannst du sie trotzdem.';
    } else {
      notice.hidden = true;
    }
    renderSessions(d);
    renderManagers(d);
    var select = $('blProvider');
    var chosen = select.value;
    select.textContent = '';
    (Array.isArray(d.providers) ? d.providers : []).forEach(function (provider) {
      var option = document.createElement('option');
      option.value = String(provider.id);
      option.textContent = String(provider.name);
      select.appendChild(option);
    });
    if (chosen) select.value = chosen;
    providerHint();
    var form = $('blManagerForm');
    form.hidden = !d.allowed;
  }

  $('blProvider').addEventListener('change', providerHint);
  $('blManagerForm').addEventListener('submit', function (event) {
    event.preventDefault();
    var add = $('blManagerAdd');
    var token = $('blToken');
    add.disabled = true;
    status('Verbinde …');
    post('pwm_add', {provider: $('blProvider').value, label: $('blLabel').value, endpoint: $('blEndpoint').value,
      token: token.value}).then(function (r) {
      token.value = '';
      $('blLabel').value = '';
      $('blEndpoint').value = '';
      add.disabled = false;
      status('Verbunden. Prüfung: ' + (CHECKED[r.checked] || r.checked), r.checked !== 'ok');
    }, function (err) {
      add.disabled = false;
      status(errText(err), true);
    });
  });
  $('blRevokeAll').addEventListener('click', function () {
    var all = $('blRevokeAll');
    if (!window.confirm('Alle gespeicherten Anmeldungen von Maras Browser widerrufen?')) return;
    all.disabled = true;
    post('revoke_all').then(function () { all.disabled = false; status('Alle Anmeldungen sind widerrufen.'); },
      function (err) { all.disabled = false; status(errText(err), true); });
  });

  document.addEventListener('coreai:view', function (event) {
    if (event && event.detail && event.detail.view === 'passwoerter') load();
  });
  if (!view.hidden) load();
})();
