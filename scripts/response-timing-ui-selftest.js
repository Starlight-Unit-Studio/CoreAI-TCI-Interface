#!/usr/bin/env node
'use strict';
// Isolated, DOM-free tests for the exact production response timing helpers.
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');

const source = fs.readFileSync(path.join(__dirname, '..', 'js', 'console-app.js'), 'utf8');
const begin = source.indexOf('  function validDurationMs(value) {');
const end = source.indexOf('  function buildMessageDetails(record) {', begin);
assert(begin >= 0 && end > begin, 'timing helpers must exist before message info');
const helpers = vm.runInNewContext(
  source.slice(begin, end) + '\n({validDurationMs, formatResponseDuration, responseTimings});',
  {}
);
const {validDurationMs, formatResponseDuration, responseTimings} = helpers;
const event = (kind, state, title, meta) => ({kind, state, title, meta});

const oldReply = responseTimings({work_events:[
  event('run','success','Antwort gespeichert',{elapsed_ms:'6000'})
]});
assert.equal(oldReply.total_ms,6000,'existing 0.5.11 messages keep their duration');
assert.equal(oldReply.total_label,'GESAMTDAUER');
assert.equal(oldReply.model_ms,null,'old runs must not invent model time');

const newReply = responseTimings({
  elapsed_ms:999,
  agent_run:{duration_ms:14900},
  work_events:[
    event('run','success','Antwort gespeichert',{elapsed_ms:'15432'}),
    event('model','success','Modellstream empfangen',{duration_ms:'5890'})
  ]
});
assert.equal(newReply.total_ms,15432,'persisted server event overrides transient SSE time');
assert.equal(newReply.model_ms,5890,'measured provider request is separate');
assert.equal(formatResponseDuration(newReply.total_ms),'15,4 s');
assert.equal(formatResponseDuration(newReply.model_ms),'5,9 s');
assert.equal(formatResponseDuration(63456),'1 min 3,5 s');

const multiple = responseTimings({work_events:[
  event('model','success','Modellstream empfangen',{duration_ms:1800}),
  event('model','success','Modellstream empfangen',{duration_ms:2100})
]});
assert.equal(multiple.model_ms,3900,'multiple model calls are summed');

const fallback = responseTimings({agent_run:{duration_ms:5321},work_events:[]});
assert.equal(fallback.total_ms,5321,'completed agent run supplies history fallback');
assert.equal(fallback.total_label,'AGENTENLAUFZEIT');
assert.equal(fallback.model_ms,null);

const invalid = responseTimings({elapsed_ms:0,agent_run:{duration_ms:null},work_events:[
  event('run','error','Antwort gespeichert',{elapsed_ms:'9000'}),
  event('model','error','Modellstream empfangen',{duration_ms:999}),
  event('model','success','Modellstream empfangen',{duration_ms:'NaN'})
]});
assert.equal(invalid.total_ms,null,'invalid/untrusted values must not become durations');
assert.equal(invalid.model_ms,null,'failed/unknown calls are not success timings');
assert.equal(validDurationMs('Infinity'),null);
assert.equal(validDurationMs(-4),null);
// Task checkpoints are visible on mobile/desktop in existing message
// details, without replacing the normal assistant transcript.
const detailsBegin=source.indexOf('  function buildMessageDetails(record) {');
const detailsEnd=source.indexOf('  function buildMessageActions(',detailsBegin);
assert(detailsBegin>=0 && detailsEnd>detailsBegin,'message detail renderer is present');
const node=(tag)=>({
  tag,children:[],hidden:false,_text:'',
  appendChild(x){this.children.push(x);},
  set textContent(v){this._text=String(v);this.children=[];},
  get textContent(){return this._text+this.children.map(x=>x.textContent).join('');}
});
const detailsFactory=vm.runInNewContext(
  source.slice(detailsBegin,detailsEnd)+'\n buildMessageDetails;',
  {document:{createElement:node,createTextNode:(s)=>({textContent:String(s)})},
    responseTimings:()=>({total_ms:null,model_ms:null}),
    formatResponseDuration:()=>''}
);
const details=detailsFactory({id:12,reply_to_id:11,
  agent_run:{task:{status:'interrupted',checkpoint_version:3,last_verified_step:9}}});
const detailsText=details.textContent;
assert(detailsText.includes('Unterbrochen')
  && detailsText.includes('CHECKPOINT: #3')
  && detailsText.includes('BESTAETIGTER SCHRITT: #9'),
  'only persisted task state and verified checkpoint numbers are shown');
const noTask=detailsFactory({id:13,reply_to_id:12});
assert(!noTask.textContent.includes('CHECKPOINT') && !noTask.textContent.includes('AUFTRAG'),
  'legacy messages without task journal stay unchanged');
// #374 (0.9.26): an answer of an ordinary chat (no task journal) shows how its run ended, and why when it
// did not finish; the task's own code counts when the run has none; an unknown code shows no reason.
const runOnly=detailsFactory({id:14,reply_to_id:13,agent_run:{status:'interrupted',error_code:'provider_rate_limited'}}).textContent;
assert(runOnly.includes('AUFTRAG: Unterbrochen') && runOnly.includes('GRUND: Anfragelimit des Anbieters erreicht (HTTP 429)')
  && !runOnly.includes('CHECKPOINT'), 'the run status and reason without a task: ' + runOnly);
const done=detailsFactory({id:15,reply_to_id:14,agent_run:{status:'completed',error_code:null}}).textContent;
assert(done.includes('AUFTRAG: Abgeschlossen') && !done.includes('GRUND'), 'a finished run has no reason: ' + done);
const doneWithCode=detailsFactory({id:18,reply_to_id:17,agent_run:{status:'completed',error_code:'worker_lost'}}).textContent;
assert(doneWithCode.includes('AUFTRAG: Abgeschlossen') && !doneWithCode.includes('GRUND'), 'a finished run shows no reason even with a code');
const fromTask=detailsFactory({id:16,reply_to_id:15,agent_run:{status:'completed',error_code:null,
  task:{status:'blocked',error_code:'task_incomplete',checkpoint_version:2}}}).textContent;
assert(fromTask.includes('AUFTRAG: Blockiert') && fromTask.includes('GRUND: Die Aufgabe ist nicht vollständig erledigt')
  && fromTask.includes('CHECKPOINT: #2'), 'the task status decides and brings its reason: ' + fromTask);
const unknown=detailsFactory({id:17,reply_to_id:16,agent_run:{status:'failed',error_code:'some_future_code'}}).textContent;
assert(unknown.includes('AUFTRAG: Fehlgeschlagen') && !unknown.includes('GRUND') && !unknown.includes('some_future_code'),
  'an unknown code shows no reason and no raw code: ' + unknown);
assert(!detailsText.includes('GRUND'), 'a task without a code has no reason line');

console.log('CoreUI persisted response timing UI selftest: OK');
