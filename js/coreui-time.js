/* CoreAI 0.8.54: times in the interface.
   Days are counted on the viewer's own clock (the zone of the browser), like the
   times under each message. The texts are fixed German words, so a page shows the
   same labels in every browser. Pure functions; "now" can be passed for tests. */
(function (root) {
  'use strict';

  var WEEKDAYS = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
  var MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August',
    'September', 'Oktober', 'November', 'Dezember'];

  function parse(value) {
    if (value === null || value === undefined || value === '') return null;
    var date = value instanceof Date ? new Date(value.getTime()) : new Date(value);
    return Number.isNaN(date.getTime()) ? null : date;
  }
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function nowOf(now) { return parse(now) || new Date(); }

  // A calendar day as a number, so a change of daylight saving time never counts as a day.
  function dayNumber(date) {
    return Math.round(Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()) / 86400000);
  }
  function daysAgo(date, now) { return dayNumber(nowOf(now)) - dayNumber(date); }

  function dayKey(value) {
    var date = parse(value);
    return date ? date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate()) : '';
  }
  function clock(date) { return pad(date.getHours()) + ':' + pad(date.getMinutes()); }
  function shortDate(date) { return pad(date.getDate()) + '.' + pad(date.getMonth() + 1) + '.' + date.getFullYear(); }

  // The line between two days in a chat: "Heute", "Gestern", "Dienstag, 1. Dezember 2026".
  function dayLabel(value, now) {
    var date = parse(value);
    if (!date) return '';
    var ago = daysAgo(date, now);
    if (ago <= 0) return 'Heute';
    if (ago === 1) return 'Gestern';
    return WEEKDAYS[date.getDay()] + ', ' + date.getDate() + '. ' + MONTHS[date.getMonth()] + ' ' + date.getFullYear();
  }

  // The group of a chat in the list by its last activity. rank orders the groups:
  // Heute 0, Gestern 1, Letzte 7 Tage 2, Letzte 30 Tage 3, then one per month, newest first.
  // A time in the future (a clock ahead of this one) and a missing time count as today.
  function chatGroup(value, now) {
    var date = parse(value);
    var at = nowOf(now);
    var ago = date ? daysAgo(date, at) : 0;
    if (ago <= 0) return {key: 'today', label: 'Heute', rank: 0};
    if (ago === 1) return {key: 'yesterday', label: 'Gestern', rank: 1};
    if (ago < 7) return {key: 'week', label: 'Letzte 7 Tage', rank: 2};
    if (ago < 30) return {key: 'month', label: 'Letzte 30 Tage', rank: 3};
    var months = (at.getFullYear() - date.getFullYear()) * 12 + (at.getMonth() - date.getMonth());
    return {
      key: date.getFullYear() + '-' + pad(date.getMonth() + 1),
      label: MONTHS[date.getMonth()] + ' ' + date.getFullYear(),
      rank: 4 + Math.max(0, months)
    };
  }

  // A short last activity for lists: "heute 14:05", "gestern 21:40", "01.12.2026".
  function when(value, now) {
    var date = parse(value);
    if (!date) return '';
    var ago = daysAgo(date, now);
    if (ago <= 0) return 'heute ' + clock(date);
    if (ago === 1) return 'gestern ' + clock(date);
    return shortDate(date);
  }

  root.CoreAITime = {
    parse: parse,
    dayKey: dayKey,
    dayLabel: dayLabel,
    chatGroup: chatGroup,
    when: when
  };
})(typeof window !== 'undefined' ? window : globalThis);
