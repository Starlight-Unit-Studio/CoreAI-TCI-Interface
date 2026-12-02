/* CoreAI 0.8.41: Mara's greeting on the sign-in page.
   Everything here runs in the browser and shows nothing about the server before sign-in: the
   greeting follows the visitor's local time and interface language, the console says whether this
   page came over an encrypted connection (HTTPS). */
(function (root) {
  'use strict';

  var GREETINGS = {
    de: {
      morning: 'Guten Morgen. Ich bin bereit, wenn du es bist. Melde dich an, dann legen wir los.',
      day: 'Schön, dass du da bist. Melde dich an, dann legen wir los.',
      evening: 'Guten Abend. Melde dich an, dann machen wir gemeinsam weiter.',
      night: 'Noch wach? Ich auch. Melde dich an, dann legen wir los.'
    },
    en: {
      morning: 'Good morning. I’m ready when you are. Sign in and let’s get started.',
      day: 'Good to see you. Sign in and let’s get started.',
      evening: 'Good evening. Sign in and we’ll carry on together.',
      night: 'Still up? So am I. Sign in and let’s get started.'
    }
  };

  /** The part of the day for a local hour (pure). */
  function partOfDay(hour) {
    var h = Number(hour);
    if (h >= 5 && h < 11) return 'morning';
    if (h >= 11 && h < 17) return 'day';
    if (h >= 17 && h < 22) return 'evening';
    return 'night';
  }

  /** Mara's greeting for a local hour and an interface language (pure). */
  function greeting(hour, lang) {
    var texts = GREETINGS[lang === 'en' ? 'en' : 'de'];
    return texts[partOfDay(hour)];
  }

  /** "MARA // 07:42" for a date (pure). */
  function timeLabel(date) {
    var pad = function (n) { return (n < 10 ? '0' : '') + n; };
    return 'MARA // ' + pad(date.getHours()) + ':' + pad(date.getMinutes());
  }

  function language() {
    var ui = root.CoreUIUiLanguage;
    return ui && typeof ui.current === 'function' ? ui.current() : 'de';
  }

  function render() {
    var doc = root.document;
    if (!doc) return;
    var now = new Date();
    var lang = language();
    var text = doc.getElementById('loginMaraGreeting');
    var time = doc.getElementById('loginMaraTime');
    if (text) text.textContent = greeting(now.getHours(), lang);
    if (time) time.textContent = timeLabel(now);
    var secure = root.location && root.location.protocol === 'https:';
    var state = doc.getElementById('loginTermSecureState');
    if (state && !secure) {
      state.textContent = lang === 'en' ? 'NO HTTPS' : 'OHNE HTTPS';
      state.classList.add('is-warn');
      state.removeAttribute('data-ui-text');
    }
  }

  root.CoreAILoginStage = Object.freeze({ partOfDay: partOfDay, greeting: greeting, timeLabel: timeLabel, render: render });
  if (root.document) {
    if (root.document.readyState === 'loading') root.document.addEventListener('DOMContentLoaded', render);
    else render();
    root.addEventListener('coreui:preferences', render);
  }
})(typeof window !== 'undefined' ? window : this);
