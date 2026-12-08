/* Shared public operational shell. Polling does not use Mara or the model queue. */
(function (root) {
  'use strict';
  var app = root.EMBER_COREUI;
  if (!app || !root.document) return;
  var ticker, moving, readable, lastText = '', notice = null, serverClock = 0, receivedAt = 0;
  var busy = false, authBusy = false, redirecting = false;
  var page = new URL(root.location.href).pathname;
  var protectedPage = /\/(?:app|settings|protocols)\.html$|\/admin\/(?:index\.html)?$/.test(page);
  function english() { return root.CoreUIUiLanguage && root.CoreUIUiLanguage.current() === 'en'; }
  function url(path) { return new URL(path, app.projectUrl).href; }
  function render() {
    if (!ticker) return;
    var active = notice && notice.active && (!notice.expires_at || serverClock + (performance.now() - receivedAt) < notice.expires_at * 1000);
    ticker.hidden = !active;
    if (!active) return;
    var text = String(notice.text || '');
    if (text !== lastText) {
      lastText = text;
      moving.textContent = text;
      readable.textContent = text;
      moving.style.setProperty('--notice-duration', Math.max(20, text.length / 5) + 's');
    }
  }
  function refresh() {
    if (busy) return;
    busy = true;
    fetch(url('api/public_shell.php'), {credentials:'include', cache:'no-store'})
      .then(function (r) { if (!r.ok) throw new Error('shell_unavailable'); return r.json(); })
      .then(function (data) {
        if (!data.ok || !data.notice || !Number.isFinite(data.server_time)) return;
        serverClock = data.server_time * 1000; receivedAt = performance.now();
        notice = data.notice;
        render();
        root.dispatchEvent(new CustomEvent('coreui:notice', {detail:data}));
      }).catch(function () {}).finally(function () { busy = false; });
  }
  function checkSession() {
    if (!protectedPage || authBusy || redirecting) return;
    authBusy = true;
    fetch(url('api/auth.php?action=me'), {credentials:'include', cache:'no-store'})
      .then(function (r) { if (!r.ok) throw new Error('auth_unavailable'); return r.json(); })
      .then(function (data) {
        if (data.ok) root.dispatchEvent(new CustomEvent('coreui:account-state', {detail:data}));
        if (!data.ok && (data.error === 'not_authenticated' || data.maintenance === true)) {
          redirecting = true;
          root.location.replace(url('login.html?session=ended'));
        }
      }).catch(function () {}).finally(function () { authBusy = false; });
  }
  function init() {
    ticker = document.createElement('aside'); ticker.className = 'coreui-system-ticker'; ticker.hidden = true;
    readable = document.createElement('span'); readable.className = 'coreui-system-ticker-readable';
    readable.setAttribute('role','status'); readable.setAttribute('aria-live','polite');
    var track = document.createElement('span'); track.className = 'coreui-system-ticker-motion'; track.setAttribute('aria-hidden','true');
    moving = document.createElement('span'); moving.className = 'coreui-system-ticker-text';
    // 0.8.92: the notice is the owner's own text and stays as written in every interface language.
    ticker.setAttribute('data-no-translate', '');
    track.appendChild(moving); ticker.appendChild(track); ticker.appendChild(readable); document.body.appendChild(ticker);
    if (/\/login\.html$/.test(page) && new URL(root.location.href).searchParams.get('session') === 'ended') {
      var ended = document.createElement('p'); ended.className = 'coreui-session-ended'; ended.setAttribute('role','status');
      ended.textContent = english()
        ? 'Your session has ended. Maintenance may be in progress. Saved work is retained; server jobs can continue. Sign in again when access is available.'
        : 'Deine Anmeldung wurde beendet. Möglicherweise läuft eine Wartung. Gespeicherte Arbeit bleibt erhalten; Serveraufträge können weiterlaufen. Melde dich erneut an, sobald der Zugang verfügbar ist.';
      document.body.insertBefore(ended, document.body.firstChild);
    }
    refresh();
    setInterval(refresh, 5000); setInterval(render, 250); setInterval(checkSession, 5000);
    root.addEventListener('pageshow', refresh);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { refresh(); checkSession(); } });
  }
  root.CoreUIShell = {refresh:refresh};
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})(window);
