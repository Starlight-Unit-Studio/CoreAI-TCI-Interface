/* CoreAI: TCI Interface 0.9.60: the way around CoreAI in Mara's chat (app.html), as on the team bridge page.
   From 900 pixels on the sidebar holds every area (Protokolle and, for Inhaber and Admin, Admin Core next
   to the team bridge). Below 900 pixels, where the sidebar folds away, three tabs at the bottom: Start is the
   chat, the middle tab goes to the team bridge, the tab on the right opens the areas in place of the chat.
   Nothing here sends a message or talks to a Core. The Admin Core entries appear only after the signed-in
   role says Inhaber or Admin; the server checks the rights on the Admin Core itself.
   0.9.64: the middle tab is the account's personal TCI (app.html?area=tci); the team bridge is one of the
   areas. On the TCI's page the middle tab is the current one and Start leads back to Mara's chat. Guests
   have no personal TCI, so its entries go away for them (api/personal_tci.php refuses them anyway). */
(function () {
  'use strict';
  var $ = function (id) { return document.getElementById(id); };
  var shell = document.querySelector('.app-shell');
  var areas = $('appAreas'), start = $('appTabHome'), tciTab = $('appTabTci'), open = $('appTabAreas');
  var tciMode = document.documentElement.classList.contains('coreui-tci-mode');
  // The tab of the page that is shown: Start on Mara's chat, the middle tab on the TCI's page.
  var home = tciMode && tciTab ? tciTab : start;
  var wide = window.matchMedia ? window.matchMedia('(min-width: 900px)') : null;
  if (tciMode && start && tciTab) {
    start.classList.remove('active');
    start.removeAttribute('aria-current');
    tciTab.classList.add('active');
    tciTab.setAttribute('aria-current', 'page');
    // #mara: Mara's chat stays open even when the TCI is the start screen (js/console-app.js).
    start.addEventListener('click', function () { location.href = 'app.html#mara'; });
    var side = $('sidebarPersonalTci');
    if (side) { side.classList.add('current'); side.setAttribute('aria-current', 'page'); }
  }

  function show(on) {
    if (!areas) return;
    areas.hidden = !on;
    shell.classList.toggle('coreui-areas-open', on);
    open.classList.toggle('active', on);
    open.setAttribute('aria-expanded', on ? 'true' : 'false');
    home.classList.toggle('active', !on);
    if (on) { home.removeAttribute('aria-current'); open.setAttribute('aria-current', 'page'); }
    else { open.removeAttribute('aria-current'); home.setAttribute('aria-current', 'page'); }
  }

  if (shell && areas && home && open) {
    home.addEventListener('click', function (e) { if (tciMode) e.preventDefault(); show(false); });
    open.addEventListener('click', function () { show(areas.hidden); });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && !areas.hidden) { show(false); home.focus(); }
    });
    // On a wide window the sidebar does this work: the areas close when the window grows past 900 pixels.
    if (wide) {
      var grown = function () { if (wide.matches && !areas.hidden) show(false); };
      if (wide.addEventListener) wide.addEventListener('change', grown); else if (wide.addListener) wide.addListener(grown);
    }
  }

  // The tiles that act inside the chat page use the existing buttons, so the chat keeps one way to do it.
  function via(tileId, targetId) {
    var tile = $(tileId);
    if (!tile) return;
    tile.addEventListener('click', function () {
      var target = $(targetId);
      show(false);
      if (target) target.click();
    });
  }
  via('appTileNewChat', 'btnNewSession');
  via('appTileProjects', 'sidebarProjectsToggle');

  var admin = document.querySelectorAll('[data-coreui-admin]');
  var tciLinks = document.querySelectorAll('[data-coreui-tci-link]');
  if (admin.length || tciLinks.length) {
    var set = function (on) { Array.prototype.forEach.call(admin, function (n) { n.hidden = !on; }); };
    fetch('./api/auth.php?action=me', {credentials: 'include', cache: 'no-store'})
      .then(function (r) { return r.json(); })
      .then(function (d) {
        var lvl = Number(d && d.permission_level == null ? 4 : d.permission_level);
        set(!!(d && d.ok && !d.is_guest && (lvl === 0 || lvl === 1)));
        if (d && d.ok && d.is_guest) Array.prototype.forEach.call(tciLinks, function (n) { n.hidden = true; });
      })
      .catch(function () { set(false); });
  }
})();
