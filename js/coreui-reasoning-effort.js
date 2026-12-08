/* CoreAI 0.6.75: real, per-account Denkaufwand below the composer.
 * Uses the same General API and the existing Core Thinking switch.
 * No synthetic levels: named efforts are offered ONLY when /api/show lists
 * them for the active, authorized Core. Without named levels the muted slider
 * keeps the existing account switch available as Off / Normal.
 * Does not touch Modelfiles, num_ctx, model queues, or other accounts.
 */
(function () {
  'use strict';
  var API = './api/user_settings.php';
  var ORDER = ['low', 'medium', 'high', 'max'];
  var LABEL = {low: 'Gering', medium: 'Mittel', high: 'Hoch', max: 'Max'};
  function create(doc, fetchFn, mode) {
    var trigger = doc.getElementById('reasonEffortChip');
    var menu = doc.getElementById('reasonEffortMenu');
    var list = doc.getElementById('reasonEffortOptions');
    var label = doc.getElementById('reasonEffortLabel');
    var note = doc.getElementById('reasonEffortNote');
    var status = doc.getElementById('reasonEffortStatus');
    var slider = doc.getElementById('reasonEffortSlider');
    var value = doc.getElementById('reasonEffortValue');
    var factory = doc.getElementById('reasonEffortFactory');
    var reset = doc.getElementById('reasonEffortDefault');
    var ticks = doc.getElementById('reasonEffortTicks');
    var scale = doc.getElementById('reasonEffortScale');
    if (!trigger || !menu || !list || !label || !slider || !value || !reset || !ticks || !scale || typeof fetchFn !== 'function') return null;
    var state = {busy: false, loading: true, ready: false, available: false, levels: [],
      level: '', factoryLevel: '', csrf: '', core: '', sequence: 0, error: '', pending: null};
    function thinking() {
      return mode && typeof mode.state === 'function' ? mode.state().thinking !== false : true;
    }
    function adjustable() { return state.ready && state.available && state.levels.length > 0; }
    function choices() { return adjustable() ? ['off'].concat(state.levels) : ['off', '']; }
    function selected() {
      if (state.pending !== null) return state.pending;
      if (!thinking()) return 'off';
      return adjustable() && state.levels.indexOf(state.level) !== -1 ? state.level : '';
    }
    function title(key) {
      return key === 'off' ? 'Aus' : key === '' ? 'Normal' : (LABEL[key] || 'Normal');
    }
    function showValue(key) {
      value.textContent = title(key);
      if (factory) factory.hidden = key !== '';
      slider.setAttribute('aria-valuetext', key === '' ? 'Normal · Core-Werkseinstellung' : title(key));
      reset.setAttribute('aria-pressed', key === '' ? 'true' : 'false');
    }
    function paint(key) {
      var items = choices(), position = items.indexOf(key === '' && adjustable() ? state.factoryLevel : key);
      var percent = position < 0 ? 0 : 100 * position / (items.length - 1);
      slider.setAttribute('style', '--effort-fill: ' + percent + '%');
      slider.setAttribute('data-default', key === '' ? 'true' : 'false');
      slider.setAttribute('data-unpositioned', adjustable() && key === '' && position < 0 ? 'true' : 'false');
      showValue(key);
    }
    function render() {
      var active = selected(), named = adjustable();
      label.textContent = state.loading ? 'Lädt …' : title(active);
      trigger.disabled = !state.ready || state.busy;
      trigger.setAttribute('aria-label', 'Denken: ' + label.textContent + '. Stufe auswählen');
      slider.disabled = !state.ready || state.loading || state.busy;
      slider.min = '0';
      slider.max = String(choices().length - 1);
      slider.step = '1';
      slider.value = String(Math.max(0, choices().indexOf(active === '' && named ? state.factoryLevel : active)));
      slider.setAttribute('aria-disabled', slider.disabled ? 'true' : 'false');
      slider.setAttribute('data-binary', named ? 'false' : 'true');
      reset.disabled = !named || state.loading || state.busy || active === '';
      reset.hidden = !named;
      // Factory default has no invented position among increasing effort levels.
      // Its thumb is hidden until a real level is chosen; the reset stays separate.
      paint(active);
      while (ticks.firstChild) ticks.removeChild(ticks.firstChild);
      while (scale.firstChild) scale.removeChild(scale.firstChild);
      choices().forEach(function (choice, index, items) {
        var mark = doc.createElement('span');
        mark.setAttribute('style', 'left: ' + (items.length === 1 ? 50 : 100 * index / (items.length - 1)) + '%');
        ticks.appendChild(mark);
        var caption = doc.createElement('span');
        caption.textContent = title(choice);
        scale.appendChild(caption);
      });
      if (note) note.textContent = !state.ready ? 'Core-Einstellungen sind derzeit nicht erreichbar.'
        : named ? 'Nur die vom aktuellen Core unterstützten Stufen. Gilt für deine nächste Nachricht.'
          : 'Keine wählbaren Denkstufen gemeldet. Du kannst zwischen Aus und Normal wechseln.';
      if (status) status.textContent = state.error || '';
    }
    slider.addEventListener('input', function () {
      if (slider.disabled) return;
      var key = choices()[Number(slider.value)];
      if (typeof key === 'string') paint(key);
    });
    slider.addEventListener('change', function () {
      if (slider.disabled) return;
      var key = choices()[Number(slider.value)];
      if (typeof key === 'string') choose(key);
    });
    slider.addEventListener('pointerup', function () {
      // Selecting the first stop from an unspecified factory default can leave
      // the native numeric value unchanged, so no change event would fire.
      if (!slider.disabled && adjustable() && selected() === '') choose(choices()[Number(slider.value)]);
    });
    slider.addEventListener('keydown', function (event) {
      if (!slider.disabled && adjustable() && selected() === ''
          && (event.key === 'Home' || event.key === 'ArrowLeft')) {
        event.preventDefault();
        choose(choices()[0]);
      }
    });
    reset.addEventListener('click', function () { return choose(''); });
    function request(url, body) {
      var init = {credentials: 'include', cache: 'no-store', method: body ? 'POST' : 'GET',
        headers: {'Accept': 'application/json'}};
      if (body) {
        init.headers['Content-Type'] = 'application/json';
        init.headers['X-CoreUI-CSRF'] = state.csrf;
        init.body = JSON.stringify(body);
      }
      return fetchFn(url, init).then(function (response) {
        return response.json().catch(function () { return {}; }).then(function (data) {
          if (!response.ok || !data || data.ok !== true) {
            throw new Error((data && data.error) || ('HTTP_' + response.status));
          }
          return data;
        });
      });
    }
    function reload() {
      var seq = ++state.sequence;
      state.loading = true;
      state.error = '';
      render();
      return request(API + '?general=1').then(function (data) {
        if (seq !== state.sequence) return;
        state.ready = true;
        state.available = data.available === true;
        state.core = String(data.model || '');
        state.csrf = String(data.csrf_token || '');
        var named = data.reasoning && Array.isArray(data.reasoning.levels) ? data.reasoning.levels : [];
        state.levels = ORDER.filter(function (x) { return named.indexOf(x) !== -1; });
        var declaredDefault = data.reasoning && data.reasoning.default_level;
        state.factoryLevel = state.levels.indexOf(declaredDefault) !== -1 ? declaredDefault : '';
        state.level = data.general && typeof data.general.thinking_level === 'string'
          ? data.general.thinking_level : '';
        state.loading = false;
        render();
      }).catch(function () {
        if (seq !== state.sequence) return;
        // Keep the menu reachable, but never invent selectable levels when
        // the model-capabilities endpoint is temporarily unreachable.
        state.ready = !!(mode && mode.state && mode.state().loaded);
        state.available = false;
        state.levels = [];
        state.loading = false;
        state.error = 'Zusätzliche Denkstufen momentan nicht erreichbar.';
        render();
      });
    }
    function choose(key) {
      if (!state.ready || state.loading || state.busy) return Promise.resolve(false);
      var instance = mode || window.CoreUICoreMode && window.CoreUICoreMode.instance;
      if (!instance || typeof instance.setThinking !== 'function') return Promise.resolve(false);
      if (key !== 'off' && key !== '' && (!adjustable() || state.levels.indexOf(key) === -1))
        return Promise.resolve(false);
      state.busy = true;
      state.pending = key;
      state.error = '';
      render();
      var action;
      if (key === 'off') {
        // Reuse the existing account Thinking API and its established rollback.
        action = instance.setThinking(false).then(function (actual) {
          if (actual !== false) throw new Error('thinking_not_saved');
          return true;
        });
      } else if (!adjustable()) {
        // Binary Normal restores only the existing switch. Keep a saved effort
        // for the next Core that supports it; no General-schema write is needed.
        action = instance.setThinking(true).then(function (actual) {
          if (actual !== true) throw new Error('thinking_not_saved');
          return true;
        });
      } else {
        action = request(API, {action: 'general', settings: {thinking_level: key}})
          .then(function () {
            // A named effort is an explicit request to think.
            // Keep the original Core switch as source of truth.
            return instance.setThinking(true);
          }).then(function (actual) {
            if (actual !== true) throw new Error('thinking_not_saved');
            return true;
          });
      }
      return action.then(function () {
        return reload().then(function () { return true; });
      }).catch(function (error) {
        state.error = error && error.message === 'thinking_level_not_supported'
          ? 'Diese Stufe unterstützt dein aktueller Core nicht.'
          : 'Die Denkstufe konnte nicht gespeichert werden.';
        return reload().then(function () { state.error = 'Bitte erneut versuchen.'; return false; });
      }).then(function (ok) {
        state.busy = false;
        state.pending = null;
        render();
        return ok;
      });
    }
    function isOpen() { return !menu.hidden; }
    function close(focus) {
      menu.hidden = true;
      trigger.setAttribute('aria-expanded', 'false');
      if (focus && typeof trigger.focus === 'function') trigger.focus();
    }
    function open() {
      if (mode && typeof mode.close === 'function') mode.close(false);
      menu.hidden = false;
      trigger.setAttribute('aria-expanded', 'true');
      render();
    }
    trigger.addEventListener('click', function (ev) {
      if (ev && ev.stopPropagation) ev.stopPropagation();
      if (isOpen()) close(false); else open();
    });
    doc.addEventListener('click', function (ev) {
      if (isOpen() && ev.target && !menu.contains(ev.target) && !trigger.contains(ev.target)) close(false);
    });
    doc.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && isOpen()) { close(true); ev.preventDefault(); }
    });
    window.addEventListener('coreui:core', function () { close(false); reload(); });
    window.addEventListener('coreui:thinking', render);
    state.loading = true;
    render();
    var start = mode && mode.ready && typeof mode.ready.then === 'function' ? mode.ready : Promise.resolve();
    start.then(reload);
    return {reload: reload, choose: choose, open: open, close: close,
      state: function () { return {level: state.level, levels: state.levels.slice(),
        available: state.available, ready: state.ready, thinking: thinking()}; }};
  }
  window.CoreUIReasoningEffort = {create: create};
  if (window.document && typeof window.fetch === 'function') {
    var init = function () {
      window.CoreUIReasoningEffort.instance = create(window.document,
        window.fetch.bind(window), window.CoreUICoreMode && window.CoreUICoreMode.instance);
    };
    if (window.document.readyState === 'loading') window.document.addEventListener('DOMContentLoaded', init);
    else init();
  }
})();
