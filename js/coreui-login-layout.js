/* Select presentation before revealing the shared current authentication form. */
(function (root) {
  'use strict';
  var done = false;
  function apply(layout) {
    if (done) return;
    done = true;
    var classic = layout === 'classic';
    var page = document.querySelector('.login-page');
    if (page) { page.classList.toggle('login-classic', classic); page.classList.toggle('login-stage', !classic); }
    document.body.classList.toggle('login-stage-body', !classic);
    document.documentElement.setAttribute('data-login-layout', classic ? 'classic' : 'stage');
  }
  var fallback = setTimeout(function () { apply('stage'); }, 4000);
  var url = new URL('api/public_shell.php', root.EMBER_COREUI.projectUrl).href;
  fetch(url, {credentials:'include',cache:'no-store'})
    .then(function (r) { if (!r.ok) throw new Error('presentation_unavailable'); return r.json(); })
    .then(function (d) { apply(d.ok && d.presentation ? d.presentation.login_layout : 'stage'); })
    .catch(function () { apply('stage'); }).finally(function () { clearTimeout(fallback); });
})(window);
