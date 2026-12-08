'use strict';
// CoreAI 0.6.75: real composer effort. Run: node scripts/reasoning-effort-ui-selftest.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const base = path.resolve(__dirname, '..');
const read = f => fs.readFileSync(path.join(base, f), 'utf8');
const source = read('js/coreui-reasoning-effort.js');
new vm.Script(source);
const winHandlers = {};
const win = {addEventListener: (name, fn) => { winHandlers[name] = fn; }};
vm.runInNewContext(source, {window: win});
const html = read('app.html');
const settings = read('settings.html');
assert.match(html, /id="reasonEffortChip"/);
const footerStart = html.indexOf('<div class="composer-footer-line"');
const footerEnd = html.indexOf('</div>', footerStart);
const footer = html.slice(footerStart, footerEnd);
assert.ok(footerStart > 0 && footerEnd > footerStart, 'composer footer exists');
assert.ok(footer.indexOf('id="reasonEffortChip"') < footer.indexOf('id="coreModeChip"'),
  'Denkaufwand stands immediately left of the Core chip');
assert.match(footer, /id="reasonEffortChip"[\s\S]*id="coreModeChip"/,
  'Core remains the far-right selector');
assert.match(footer, /id="reasonEffortChip"[\s\S]*<span>DENKEN<\/span>/,
  'thinking chip uses short DENKEN label');
assert.doesNotMatch(footer, /DENKAUFWAND/,
  'composer no longer uses the long thinking label');
const css = read('css/console.css');
function rule(selector) {
  const marker = selector + ' {';
  const at = css.indexOf(marker);
  assert.ok(at >= 0, marker + ' is defined');
  const end = css.indexOf('\n}', at);
  assert.ok(end > at, marker + ' closes');
  return css.slice(at, end + 2);
}
const core = rule('.core-mode-chip'), effort = rule('.reason-effort-chip');
for (const prop of ['min-height', 'gap', 'padding', 'border', 'background',
  'color', 'font-family', 'font-size', 'letter-spacing', 'clip-path']) {
  const extract = r => r.match(new RegExp('(?:^|\\n)\\s*' + prop + ':\\s*([^;]+);'));
  const c = extract(core), e = extract(effort);
  assert.ok(c && e && c[1].trim() === e[1].trim(),
    'Denkaufwand matches the native Core chip ' + prop + ' (' +
    (e && e[1]) + ' vs ' + (c && c[1]) + ')');
}
assert.match(effort, /border-radius:\s*0;/,
  'Denkaufwand has angular TCI corners, not generic rounded pills');

assert.match(html, /id="reasonEffortMenu"[^>]*role="dialog"|role="dialog"[^>]*id="reasonEffortMenu"/);
assert.match(html, /id="reasonEffortOptions"/);
assert.match(html, /id="reasonEffortIntro"/);
assert.match(html, /id="reasonEffortMenu"[^>]*aria-describedby="reasonEffortIntro"/);
const intro = 'Deine CoreAI denkt vor der Antwort nach: gründlicher, aber langsamer. Gilt ab der nächsten Nachricht, für alle deine Chats.';
assert.equal(html.split(intro).length - 1, 1, 'original Thinking explanation exists exactly once in Denkaufwand');
const coreMenu = html.slice(html.indexOf('id="coreModeMenu"'), html.indexOf('id="reasonEffortMenu"'));
assert(!coreMenu.includes('id="coreThinkToggle"'), 'Core menu has no duplicate Thinking switch');
assert(!coreMenu.includes(intro), 'Thinking help no longer belongs to Core selection');
assert(!html.includes('id="coreModeThink"'), 'Core chip no longer duplicates Thinking status');
assert.match(html, /src="\.\/js\/coreui-reasoning-effort\.js\?v=\d{25}"/);
assert.match(settings, /<div class="cfg-general-row">\s*<div class="cfg-general-copy">\s*<label for="generalReasoningLevels">Denkaufwand<\/label>/);
assert.doesNotMatch(settings, /<div class="cfg-general-row" data-expert hidden>\s*<div class="cfg-general-copy">\s*<label for="generalReasoningLevels">/);
assert.match(read('api/general_core_controls.php'), /function coreui_general_think_value\(/);
assert.match(read('api/user_settings.php'), /action'\] \?\? ''\) === 'general'/);
assert.match(read('js/coreui-core-mode.js'), /CustomEvent\('coreui:thinking'/);

class El {
  constructor(name) {
    this.name=name;this.textContent='';this.hidden=name==='menu';this.disabled=false;
    this.children=[];this.handlers={};this.attributes={};
  }
  get firstChild() {return this.children[0]||null;}
  addEventListener(name,fn){this.handlers[name]=fn;}
  setAttribute(name,value){this.attributes[name]=value;}
  getAttribute(name){return this.attributes[name];}
  appendChild(el){this.children.push(el);return el;}
  removeChild(el){this.children.splice(this.children.indexOf(el),1);return el;}
  contains(el){return this===el||this.children.includes(el);}
  focus(){}
}
function node(id,doc){return doc.getElementById(id);}
const ids={reasonEffortChip:new El('chip'),reasonEffortMenu:new El('menu'),
  reasonEffortOptions:new El('list'),reasonEffortLabel:new El('label'),
  reasonEffortNote:new El('note'),reasonEffortStatus:new El('status'),
  reasonEffortSlider:new El('slider'),reasonEffortValue:new El('value'),
  reasonEffortFactory:new El('factory'),reasonEffortDefault:new El('default'),
  reasonEffortTicks:new El('ticks'),reasonEffortScale:new El('scale')};
const docHandlers={};
const doc={getElementById:id=>ids[id]||null,createElement:tag=>new El(tag),
  addEventListener:(name,fn)=>{docHandlers[name]=fn}};
const calls=[],switches=[];let selected='high',capabilities=['high','low','high','unexpected'],think=false,seq=0;
let available=true,failSwitch=false,failLoad=false;
const mode={ready:Promise.resolve(),state:()=>({loaded:true,thinking:think}),
  setThinking:on=>{switches.push(on);if(failSwitch)failSwitch=false;else think=on;return Promise.resolve(think);},close:()=>{}};
const fetchFn=async (url,init)=>{
  ++seq;
  if(init.method==='POST'){
    const body=JSON.parse(init.body);calls.push(body);
    if(body.action==='general')selected=body.settings.thinking_level;
    return {ok:true,json:async()=>({ok:true})};
  }
  if(failLoad)throw new Error('fixture_unreachable');
  return {ok:true,json:async()=>({ok:true,available,model:'ember-core:e4b',
    csrf_token:'abc',general:{thinking_level:selected},
    reasoning:{levels:capabilities}})};
};
async function run(){
  const control=win.CoreUIReasoningEffort.create(doc,fetchFn,mode);
  await control.reload();
  assert.equal(ids.reasonEffortLabel.textContent,'Aus');
  assert.match(ids.reasonEffortChip.getAttribute('aria-label') || '', /^Denken:/,
    'accessibility label follows the short Denken wording');
  assert.deepEqual(Array.from(control.state().levels),['low','high'],'capabilities are sorted and deduplicated');
  assert.deepEqual(ids.reasonEffortScale.children.map(x=>x.textContent),['Aus','Gering','Hoch']);
  assert.equal(ids.reasonEffortSlider.disabled,false);
  assert.equal(ids.reasonEffortSlider.max,'2');
  assert.equal(await control.choose('medium'),false,'unsupported level is not selectable');
  await control.choose('low');
  assert.equal(think,true);
  assert.equal(selected,'low');
  assert.equal(ids.reasonEffortLabel.textContent,'Gering');
  assert.ok(calls.some(x=>x.action==='general'&&x.settings.thinking_level==='low'));
  await control.choose('');
  assert.equal(ids.reasonEffortLabel.textContent,'Normal',
    'choosing Core default keeps its empty backend key but renders Normal');
  assert.equal(selected,'');
  assert.equal(think,true);
  await control.choose('low');
  await control.choose('off');
  assert.equal(ids.reasonEffortLabel.textContent,'Aus');
  assert.equal(selected,'low','turning thinking off must not erase effort');
  const savedBeforePreview=calls.length;
  ids.reasonEffortSlider.value='2';
  ids.reasonEffortSlider.handlers.input();
  assert.equal(ids.reasonEffortValue.textContent,'Hoch','drag previews its supported level');
  assert.equal(calls.length,savedBeforePreview,'drag preview does not save every movement');
  capabilities=[];
  await control.reload();
  assert.equal(ids.reasonEffortSlider.disabled,false);
  assert.equal(ids.reasonEffortLabel.textContent,'Aus','binary Core preserves the real stored switch');
  assert.equal(ids.reasonEffortValue.textContent,'Aus');
  assert.equal(ids.reasonEffortSlider.value,'0');
  assert.equal(ids.reasonEffortSlider.max,'1');
  assert.equal(ids.reasonEffortSlider.getAttribute('data-binary'),'true');
  assert.deepEqual(ids.reasonEffortScale.children.map(x=>x.textContent),['Aus','Normal']);
  assert.equal(ids.reasonEffortDefault.hidden,true);
  const before=calls.length;
  assert.equal(await control.choose('on'),false);
  assert.equal(await control.choose('high'),false);
  assert.equal(await control.choose(''),true);
  assert.equal(think,true);
  assert.equal(ids.reasonEffortLabel.textContent,'Normal');
  assert.equal(ids.reasonEffortSlider.value,'1');
  assert.equal(ids.reasonEffortFactory.hidden,false);
  ids.reasonEffortSlider.value='0';ids.reasonEffortSlider.handlers.input();
  assert.equal(ids.reasonEffortValue.textContent,'Aus','binary drag previews Off');
  assert.equal(think,true,'preview does not save');
  ids.reasonEffortSlider.handlers.change();
  await new Promise(resolve=>setImmediate(resolve));
  assert.equal(think,false,'binary slider commits Off');
  await control.reload();
  assert.equal(ids.reasonEffortLabel.textContent,'Aus','reload retains Off on a binary Core');
  failSwitch=true;
  assert.equal(await control.choose(''),false,'failed switch save is reported');
  assert.equal(think,false);
  assert.equal(ids.reasonEffortLabel.textContent,'Aus','failed Normal save restores the stored switch');
  assert.equal(ids.reasonEffortSlider.disabled,false);
  assert.match(ids.reasonEffortStatus.textContent,/erneut/);
  assert.equal(await control.choose(''),true);
  assert.equal(await control.choose('off'),true);
  assert.equal(calls.length,before,'binary Cores change only the existing switch, never the saved effort');
  assert.equal(selected,'low','binary Normal never erases a prior named effort');
  assert.ok(switches.includes(false)&&switches.includes(true));
  // The account switch is independent of the optional General schema and metadata.
  capabilities=['high','low'];available=false;
  await control.reload();
  assert.equal(await control.choose('high'),false,'unavailable named controls stay rejected');
  assert.equal(await control.choose(''),true);
  assert.equal(ids.reasonEffortSlider.value,'1','binary Normal uses its own endpoint, not a stale named factory position');
  failLoad=true;await control.reload();
  assert.equal(ids.reasonEffortSlider.disabled,false,'loaded account still permits binary switching during a capability outage');
  assert.equal(await control.choose('off'),true);
  assert.equal(calls.length,before);
  failLoad=false;available=true;
  capabilities=['max','low','medium','high'];
  await control.reload();
  assert.equal(ids.reasonEffortLabel.textContent,'Aus','returning to named levels keeps Off');
  assert.equal(await control.choose('low'),true);
  assert.equal(ids.reasonEffortLabel.textContent,'Gering','previous named effort remains available');
  assert.deepEqual(ids.reasonEffortScale.children.map(x=>x.textContent),['Aus','Gering','Mittel','Hoch','Max']);
  await control.choose('');
  assert.equal(ids.reasonEffortValue.textContent,'Normal');
  assert.equal(ids.reasonEffortDefault.getAttribute('aria-pressed'),'true');
  ids.reasonEffortSlider.handlers.keydown({key:'Home',preventDefault(){}});
  await new Promise(resolve=>setImmediate(resolve));
  assert.equal(think,false,'Home can select the first stop from factory default');
  control.open();
  assert.equal(ids.reasonEffortMenu.hidden,false);
  docHandlers.keydown({key:'Escape',preventDefault:()=>{}});
  assert.equal(ids.reasonEffortMenu.hidden,true);
  assert.ok(seq>=5);
  console.log('CoreAI thinking slider: ordered levels, binary Off/Normal, account switch, preview/commit, rollback, preserved effort, metadata outage, factory reset and Escape OK');
}
run().catch(error=>{console.error(error);process.exitCode=1;});
