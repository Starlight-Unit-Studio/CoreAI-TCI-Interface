/* Installation-owned public text. No generated legal claims, providers or Studio contacts. */
(function (root) {
  'use strict';
  var bridge = null;
  var fields = {privacy:{de:'legalPrivacyDe',en:'legalPrivacyEn'},imprint:{de:'legalImprintDe',en:'legalImprintEn'}};
  var loaded = false;
  var revision = null;
  function texts() {
    var result = {privacy:{de:'',en:''},imprint:{de:'',en:''}};
    Object.keys(fields).forEach(function(kind) { Object.keys(fields[kind]).forEach(function(lang) {
      result[kind][lang] = document.getElementById(fields[kind][lang]).value;
    }); });
    return result;
  }
  function fill(data) {
    revision = data.revision;
    Object.keys(fields).forEach(function(kind) { Object.keys(fields[kind]).forEach(function(lang) {
      document.getElementById(fields[kind][lang]).value = data.texts[kind][lang];
    }); });
    loaded = true;
    document.getElementById('publishLegalNotices').disabled = false;
    document.getElementById('legalEditorFields').hidden = false;
    document.getElementById('legalNoticeState').textContent = data.source === 'published'
      ? 'Die veröffentlichten Texte sind geladen.' : 'Die lokale Konfiguration ist geladen. Noch keine Texte über Admin Core veröffentlicht.';
    preview();
  }
  function preview() {
    var selection = document.getElementById('legalPreviewChoice').value.split(':');
    document.getElementById('legalTextPreview').textContent = loaded ? texts()[selection[0]][selection[1]] : '';
  }
  function load() {
    if (!bridge || bridge.role !== 0) return Promise.resolve();
    document.getElementById('legalEditorFields').hidden = true;
    document.getElementById('publishLegalNotices').disabled = true;
    loaded = false;
    return bridge.api('legal_notices').then(function(data) { fill(data.notices); }).catch(function() {
      bridge.show('Die rechtlichen Angaben konnten nicht geladen werden.', true);
    });
  }
  function publish() {
    if (!bridge || bridge.role !== 0 || !loaded) return;
    var content = texts();
    if (!root.confirm('Impressum und Datenschutz werden in beiden Sprachen öffentlich. Leere Felder zeigen einen fehlenden Betreibertext an. Diese Texte jetzt veröffentlichen?')) return;
    var button = document.getElementById('publishLegalNotices');button.disabled = true;
    bridge.post('legal_notices_publish',{texts:content,confirm:'publish',revision:revision}).then(function(data) {
      fill(data.notices);
      bridge.show('Rechtliche Angaben veröffentlicht.');
    }).catch(function(error) {
      bridge.show(error && error.message === 'legal_notice_changed' ? 'Die veröffentlichten Texte haben sich geändert. Vergleiche deine Eingaben mit der aktuellen Fassung, bevor du neu lädst.' : 'Die rechtlichen Angaben konnten nicht veröffentlicht werden. Deine Eingaben bleiben erhalten.', true);
    }).finally(function() { button.disabled = !loaded; });
  }
  function init(options) {
    bridge = options;
    document.getElementById('tab-admin-rechtliches').dataset.authorized = bridge.role === 0 ? '1' : '0';
    document.getElementById('tab-admin-rechtliches').hidden = bridge.role !== 0;
    if (bridge.role !== 0) return;
    document.getElementById('publishLegalNotices').addEventListener('click',publish);
    document.getElementById('reloadLegalNotices').addEventListener('click',load);
    document.getElementById('legalPreviewChoice').addEventListener('change',preview);
    Object.keys(fields).forEach(function(kind) { Object.keys(fields[kind]).forEach(function(lang) {
      document.getElementById(fields[kind][lang]).addEventListener('input',preview);
    }); });
  }
  root.CoreUIAdminLegal = {init:init,load:load};
})(window);
