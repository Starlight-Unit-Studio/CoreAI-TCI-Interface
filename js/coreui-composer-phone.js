/* CoreAI 0.9.63: the input box on the phone, after the reference screenshots.
 * Below 900 pixels the box holds the text on top and one row below it: plus, the Core with
 * its thinking level, microphone and send. A tap on the Core opens the thinking bar above the
 * box; a tap on the Core name in the bar opens the Core list. The list keeps the check mark at
 * the chosen Core, folds the external Cores away and ends with the legend and Fertig.
 * The Core picker (js/coreui-core-mode.js) and the thinking level (js/coreui-reasoning-effort.js)
 * stay the only ones that read or save anything; this file only opens, closes and mirrors them.
 */
(function () {
  'use strict';

  function create(doc, win) {
    var button = doc.getElementById('composerCoreBtn');
    var nameOut = doc.getElementById('composerCoreName');
    var levelOut = doc.getElementById('composerCoreLevel');
    var coreName = doc.getElementById('coreModeName');
    var effortLabel = doc.getElementById('reasonEffortLabel');
    var effortMenu = doc.getElementById('reasonEffortMenu');
    var coreMenu = doc.getElementById('coreModeMenu');
    var legend = doc.getElementById('coreLegend');
    if (!button || !nameOut || !levelOut || !coreName || !effortLabel || !effortMenu || !coreMenu) return null;
    var barCore = doc.getElementById('reasonEffortCore');
    var barName = doc.getElementById('reasonEffortCoreName');
    var barLevel = doc.getElementById('reasonEffortCoreLevel');
    var legendLink = doc.getElementById('coreModeLegend');
    var coreDone = doc.getElementById('coreModeDone');
    var legendDone = doc.getElementById('coreLegendDone');
    var fold = doc.getElementById('coreModeExternalToggle');
    var external = doc.getElementById('coreModeExternal');
    var externalList = doc.getElementById('coreModeExternalList');

    function mode() { return win.CoreUICoreMode && win.CoreUICoreMode.instance; }
    function effort() { return win.CoreUIReasoningEffort && win.CoreUIReasoningEffort.instance; }
    function shown(node) { return !!node && typeof node.getClientRects === 'function' && node.getClientRects().length > 0; }
    function open(node) { return !!node && !node.hidden; }
    function quiet(event) { if (event && typeof event.stopPropagation === 'function') event.stopPropagation(); }
    function put(node, text) { if (node && node.textContent !== text) node.textContent = text; }

    // The Core name and the thinking level as the picker and the bar show them (also translated).
    function sync() {
      var core = String(coreName.textContent || '').trim() || 'Core';
      var level = String(effortLabel.textContent || '').trim();
      put(nameOut, core);
      put(levelOut, level);
      put(barName, core);
      put(barLevel, level);
      var label = core + (level ? ', Denken: ' + level : '') + '. Denken und Core wählen';
      if (button.getAttribute('aria-label') !== label) button.setAttribute('aria-label', label);
    }

    // External Cores fold away like the older entries of the reference; the chosen one stays in view.
    function setFold(folded) {
      if (!external || !fold) return;
      external.setAttribute('data-folded', folded ? 'true' : 'false');
      fold.setAttribute('aria-expanded', folded ? 'false' : 'true');
    }
    function chosenExternal() {
      return !!(externalList && externalList.querySelector('[aria-checked="true"]'));
    }

    function state() {
      button.setAttribute('aria-expanded', open(effortMenu) || open(coreMenu) ? 'true' : 'false');
    }

    // On a project's start page the windows open below the box, inside the page's own scroll area;
    // a window that reaches past its end is scrolled fully into view, so Done is never cut off.
    function reveal(node) {
      if (!node || !shown(button) || !doc.body || !doc.body.classList.contains('project-home-active')) return;
      win.setTimeout(function () {
        if (open(node) && typeof node.scrollIntoView === 'function') node.scrollIntoView({block: 'nearest'});
      }, 0);
    }

    function openBar() {
      var picker = mode();
      if (picker && typeof picker.closeLegend === 'function') picker.closeLegend(false);
      var bar = effort();
      if (bar && typeof bar.open === 'function') bar.open();
      else effortMenu.hidden = false;
      state();
      reveal(effortMenu);
    }
    function closeBar() {
      var bar = effort();
      if (bar && typeof bar.close === 'function') bar.close(false);
      else effortMenu.hidden = true;
      state();
    }
    function openList() {
      closeBar();
      setFold(!chosenExternal());
      var picker = mode();
      var done = picker && typeof picker.open === 'function' ? picker.open() : null;
      if (done && typeof done.then === 'function') done.then(function () { if (chosenExternal()) setFold(false); reveal(coreMenu); });
      state();
      reveal(coreMenu);
    }

    button.addEventListener('click', function (event) {
      quiet(event);
      var picker = mode();
      if (open(effortMenu)) { closeBar(); return; }
      if (open(coreMenu)) { if (picker && typeof picker.close === 'function') picker.close(false); state(); return; }
      openBar();
    });
    if (barCore) barCore.addEventListener('click', function (event) { quiet(event); openList(); });
    if (coreDone) coreDone.addEventListener('click', function (event) {
      quiet(event);
      var picker = mode();
      if (picker && typeof picker.close === 'function') picker.close(false);
      state();
      if (shown(button)) button.focus();
    });
    if (legendLink) legendLink.addEventListener('click', function (event) {
      quiet(event);
      var picker = mode();
      if (picker && typeof picker.openLegend === 'function') picker.openLegend();
      state();
      reveal(legend);
    });
    if (legendDone) legendDone.addEventListener('click', function (event) {
      quiet(event);
      var picker = mode();
      if (picker && typeof picker.closeLegend === 'function') picker.closeLegend(false);
      if (shown(button)) button.focus();
    });
    if (fold) fold.addEventListener('click', function (event) {
      quiet(event);
      setFold(external.getAttribute('data-folded') !== 'true');
      reveal(coreMenu);
    });

    // Escape closes the bar, the list or the legend (their own listeners); on the phone the
    // focus then goes back to the Core in the box, since the chips below the box are hidden.
    doc.addEventListener('keydown', function (event) {
      if (event.key !== 'Escape' || !shown(button)) return;
      if (!open(effortMenu) && !open(coreMenu) && !open(legend)) return;
      win.setTimeout(function () { state(); button.focus(); }, 0);
    }, true);

    if (typeof win.MutationObserver === 'function') {
      var watch = new win.MutationObserver(sync);
      watch.observe(coreName, {childList: true, characterData: true, subtree: true});
      watch.observe(effortLabel, {childList: true, characterData: true, subtree: true});
      var menus = new win.MutationObserver(state);
      [effortMenu, coreMenu].forEach(function (node) { menus.observe(node, {attributes: true, attributeFilter: ['hidden']}); });
    }
    setFold(true);
    sync();
    state();
    return {sync: sync, openBar: openBar, closeBar: closeBar, openList: openList, setFold: setFold};
  }

  window.CoreUIComposerPhone = {create: create};
  if (window.document && window.document.getElementById) {
    var start = function () { window.CoreUIComposerPhone.instance = create(window.document, window); };
    if (window.document.readyState === 'loading') window.document.addEventListener('DOMContentLoaded', start);
    else start();
  }
})();
