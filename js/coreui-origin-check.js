/* Private-server provenance inspection. No external verification service is contacted. */
(function () {
  'use strict';
  var input = document.getElementById('originCheckFile');
  var output = document.getElementById('originCheckResult');
  var save = document.getElementById('originCheckSave');
  if (!input || !output || !save) return;
  var receipt = null;
  function readResponse(r) {
    if (!r.ok) { var error = new Error('check'); error.status = r.status; throw error; }
    return r.json();
  }
  input.addEventListener('change', function () {
    var file = input.files && input.files[0];
    if (!file) return;
    receipt = null; save.hidden = true;
    if (file.size > 25 * 1024 * 1024) { output.textContent = 'Die Datei darf höchstens 25 MiB groß sein.'; return; }
    output.textContent = 'Herkunft wird geprüft …'; input.disabled = true;
    fetch('api/content_origin_check.php', {credentials:'same-origin',cache:'no-store'})
      .then(readResponse)
      .then(function (d) {
        var body = new FormData(); body.append('file',file);
        return fetch('api/content_origin_check.php', {method:'POST',credentials:'same-origin',
          headers:{'X-CoreUI-CSRF':d.csrf_token},body:body});
      }).then(readResponse)
      .then(function (d) {
        if (!d.ok || !d.result) throw new Error('result');
        receipt = d.result;
        if (receipt.status === 'matched_prior_reply') output.textContent = 'Der Text stimmt mit einer gespeicherten KI-Antwort deines Kontos überein. Das ist ein Verlaufsabgleich, keine Signatur dieser Datei und kein Beweis, wer den Text ursprünglich verfasst hat.';
        else if (receipt.status === 'matched_prior_output') output.textContent = 'Die Bildpixel stimmen mit einer signierten Ausgabe deines Kontos überein. Die geprüfte Datei selbst enthält keine gültige Signatur.';
        else if (!receipt.marked) output.textContent = 'Keine prüfbare Kennzeichnung gefunden. Das beweist nicht, dass die Datei ohne KI entstand.';
        else if (!receipt.valid) output.textContent = 'Die Kennzeichnung ist ungültig oder die Datei wurde nach der Signierung verändert.';
        else output.textContent = 'Signatur und Dateibindung sind gültig. ' +
          (receipt.publisher_trust === 'unverified' ? 'Die Herausgeberidentität ist nicht extern bestätigt. ' : '') +
          'Eine Signatur bestätigt keine Wahrheit des Inhalts.';
        save.hidden = false;
      }).catch(function (error) {
        output.textContent = error.status === 401 || error.status === 403 ? 'Bitte melde dich erneut an und starte die Prüfung noch einmal.'
          : error.status === 415 ? 'Für diesen Dateityp ist die Herkunftsprüfung noch nicht verfügbar.'
          : error.status === 429 ? 'Zu viele Prüfungen. Versuche es in einigen Minuten erneut.'
          : 'Die Prüfung ist derzeit nicht verfügbar. Versuche es später erneut.';
      })
      .finally(function () { input.disabled = false; });
  });
  save.addEventListener('click',function () {
    if (!receipt) return;
    var url = URL.createObjectURL(new Blob([JSON.stringify(receipt,null,2)],{type:'application/json'}));
    var link = document.createElement('a'); link.href=url; link.download='coreai-herkunftspruefung.json';
    document.body.appendChild(link); link.click(); link.remove();
    setTimeout(function () { URL.revokeObjectURL(url); },1000);
  });
}());
