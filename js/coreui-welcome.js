/* Local starter selection only: never creates a chat or requests a model response. */
(function (root) {
  'use strict';
  // id, category, required tool (empty = text only), icon, German label/prompt, English label/prompt.
  var pool = [
    ['research','research','web','⌕','Ein Thema mit Quellen recherchieren','Recherchiere ein Thema mit aktuellen Quellen. Frage mich zuerst nach Thema und Ziel.','Research a topic with sources','Research a topic with current sources. First ask me for the topic and goal.'],
    ['compare','research','web','⌕','Quellen zu einer Frage vergleichen','Hilf mir, mehrere aktuelle Quellen zu einer Frage zu vergleichen. Frage zuerst nach meiner Frage.','Compare sources on a question','Help me compare current sources on a question. First ask for my question.'],
    ['deep','research','deep','⌕','Eine gründliche Recherche planen','Hilf mir, eine gründliche Recherche zu planen. Frage zuerst nach dem Thema.','Plan an in-depth research task','Help me plan an in-depth research task. First ask for the topic.'],
    ['edit','writing','','≋','Einen Text überarbeiten','Hilf mir, einen Text sprachlich zu überarbeiten. Ich gebe dir gleich den Text.','Improve a piece of writing','Help me improve a piece of writing. I will provide the text.'],
    ['letter','writing','','≋','Ein Anschreiben entwerfen','Hilf mir, ein Anschreiben zu formulieren. Frage nach Empfänger, Anlass und gewünschtem Ton.','Draft a letter','Help me draft a letter. Ask about the recipient, purpose and tone.'],
    ['outline','writing','','≋','Eine verständliche Gliederung entwickeln','Hilf mir, eine Gliederung für einen Text zu entwickeln. Frage nach Thema und Zielgruppe.','Build a clear outline','Help me outline a piece of writing. Ask about its topic and audience.'],
    ['debug','programming','','⌘','Einen Fehler systematisch finden','Hilf mir, einen Fehler in meinem Code systematisch einzugrenzen. Frage nach Code und Fehlermeldung.','Track down a code bug','Help me systematically diagnose a code bug. Ask for the code and error message.'],
    ['review','programming','','⌘','Code auf klare Verantwortlichkeiten prüfen','Hilf mir, meinen Code auf klare Verantwortlichkeiten und Fehler zu prüfen. Ich gebe dir den Ausschnitt.','Review code responsibilities','Help me review code responsibilities and potential bugs. I will provide the code.'],
    ['explain','programming','','⌘','Ein technisches Konzept verstehen','Erkläre mir ein technisches Konzept mit einem konkreten Beispiel. Frage zuerst nach dem Thema.','Understand a technical concept','Explain a technical concept using a concrete example. First ask for the topic.'],
    ['document','documents','','▤','Ein Dokument gemeinsam analysieren','Hilf mir, ein Dokument zusammenzufassen und offene Fragen herauszuarbeiten. Ich stelle dir den Text oder die Datei bereit.','Analyze a document together','Help me summarize a document and identify open questions. I will provide the text or file.'],
    ['argument','documents','','▤','Aussagen und Belege auseinanderhalten','Hilf mir, in einem Text Aussagen, Belege und offene Fragen zu unterscheiden. Ich gebe dir den Text.','Separate claims and evidence','Help me distinguish claims, evidence and open questions in a text. I will provide it.'],
    ['story','creative','','✧','Eine Geschichte weiterentwickeln','Hilf mir, eine Geschichte weiterzuentwickeln. Frage nach Figuren, Welt und der aktuellen Szene.','Develop a story','Help me develop a story. Ask about the characters, setting and current scene.'],
    ['world','creative','','✧','Eine eigene Welt ausarbeiten','Hilf mir, eine fiktive Welt stimmig auszuarbeiten. Frage zuerst nach Grundidee und Genre.','Develop a fictional world','Help me develop a consistent fictional world. First ask about its premise and genre.'],
    ['image','creative','image','✧','Eine Bildidee gestalten','Hilf mir, eine Bildidee und einen passenden Bildauftrag auszuarbeiten. Frage nach Motiv und Stil.','Develop an image concept','Help me develop an image concept and prompt. Ask about the subject and style.'],
    ['legal','legal','','§','Einen rechtlichen Sachverhalt ordnen','Hilf mir, einen rechtlichen Sachverhalt und die dazugehörigen Unterlagen zu ordnen. Frage zuerst nach Land, Thema und Ziel.','Organize a legal question','Help me organize a legal situation and its documents. First ask about the country, topic and goal.'],
    ['legalresearch','legal','web','§','Rechtsquellen zu einer Frage recherchieren','Hilf mir, aktuelle Rechtsquellen zu einer Frage zu recherchieren. Frage zuerst nach Land, Sachverhalt und relevantem Datum.','Research sources for a legal question','Help me research current legal sources. First ask about the country, facts and relevant date.']
  ];
  function choose(lang, tools, previous, random) {
    random = random || Math.random; tools = tools || {}; previous = previous || [];
    var eligible = pool.filter(function (p) { return !p[2] || (tools[p[2]] && tools[p[2]].on === true); });
    var shuffled = eligible.slice();
    for (var i = shuffled.length - 1; i > 0; i--) {
      var j = Math.floor(random() * (i + 1)); var tmp = shuffled[i]; shuffled[i] = shuffled[j]; shuffled[j] = tmp;
    }
    var selected = shuffled.slice(0,4);
    if (selected.every(function (p) { return previous.indexOf(p[0]) !== -1; })) {
      var next = eligible.find(function (p) { return previous.indexOf(p[0]) === -1; });
      if (next) selected[3] = next;
    }
    return selected.map(function (p) { return {id:p[0], category:p[1], icon:p[3], label:p[lang === 'en' ? 6 : 4], prompt:p[lang === 'en' ? 7 : 5]}; });
  }
  function greeting(custom, name, hour, lang) {
    if (String(custom || '').trim()) return String(custom).trim();
    var first = String(name || '').trim().split(/\s+/)[0];
    var text = lang === 'en' ? (hour < 11 ? 'Good morning' : (hour < 18 ? 'Good afternoon' : 'Good evening'))
      : (hour < 11 ? 'Guten Morgen' : (hour < 18 ? 'Guten Tag' : 'Guten Abend'));
    return text + (first ? ', ' + first : '') + '.';
  }
  root.CoreUIWelcome = Object.freeze({choose:choose, greeting:greeting});
})(window);
