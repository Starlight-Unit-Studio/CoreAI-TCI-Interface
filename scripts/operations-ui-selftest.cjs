'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '..');
const read = p => fs.readFileSync(path.join(root,p),'utf8');
const source = read('js/coreui-shell.js'), css = read('css/coreui-shell.css');
new vm.Script(source); new vm.Script(read('js/admin.js'));
const pages = ['index.html','login.html','app.html','settings.html','protocols.html','team.html','connect.html','admin/index.html'];
for (const page of pages) {
  assert.equal((read(page).match(/js\/coreui-shell\.js/g)||[]).length,1,page+' shared shell');
  assert.equal((read(page).match(/css\/coreui-shell\.css/g)||[]).length,1,page+' shared style');
}
assert.match(css,/background:\s*rgba\(5, 15, 32, \.7\)/);
assert.ok(!css.includes('opacity: .7'),'text must not inherit background opacity');
assert.match(css,/linear infinite/); assert.match(css,/prefers-reduced-motion: reduce/);
assert.match(css,/env\(safe-area-inset-top/); assert.match(css,/pointer-events: none/);
assert.ok(!source.includes('innerHTML'),'published text is never interpreted as HTML');
assert.ok(!source.includes('action=guest'),'logout never starts a guest session');
assert.ok(!source.includes('console_actions'),'notice expiry cannot cancel server work');
function node(tag) {
  return {tag,children:[],textContent:'',hidden:false,attrs:{},style:{setProperty(){}},
    setAttribute(k,v){this.attrs[k]=v;}, appendChild(n){this.children.push(n);},insertBefore(n){this.children.unshift(n);}};
}
async function logic() {
  let now = 1000000, replies = [], requests = [], timers = [], redirects = [];
  const body=node('body'); const doc={body,readyState:'complete',createElement:node,addEventListener(){}};
  const context={window:null,document:doc,URL,Number,Date:{now:()=>now},performance:{now:()=>now},CustomEvent:function(n,p){this.detail=p.detail;},
    setInterval(fn,ms){timers.push({fn,ms});},fetch(u){requests.push(u);return Promise.resolve({ok:true,json:()=>Promise.resolve(replies.shift())});}};
  context.window={document:doc,EMBER_COREUI:{projectUrl:'https://coreui.test/'},location:{href:'https://coreui.test/app.html',replace:u=>redirects.push(u)},
    CoreUIUiLanguage:{current:()=> 'de'},addEventListener(){},dispatchEvent(){}};
  const drain=async()=>{for(let i=0;i<12;i++)await Promise.resolve();};
  replies.push({ok:true,server_time:1000,notice:{active:true,text:'<script>bad()</script>',expires_at:1002}});
  vm.runInNewContext(source,context);await drain();
  const ticker=body.children[0],moving=ticker.children[0].children[0];
  assert.equal(moving.textContent,'<script>bad()</script>'); assert.equal(ticker.hidden,false);
  assert.equal(ticker.children[1].attrs['aria-live'],'polite');
  now+=2000; timers.find(t=>t.ms===250).fn(); assert.equal(ticker.hidden,true,'server expiry, no admin online');
  assert.equal(redirects.length,0,'expiry does not sign out anyone');
  replies.push({ok:true,server_time:1002,notice:{active:true,text:'updated',expires_at:null}});
  context.window.CoreUIShell.refresh();await drain();assert.equal(moving.textContent,'updated');assert.equal(ticker.hidden,false);
  replies.push({ok:true,server_time:1002,notice:{active:false,text:'',expires_at:null}});
  context.window.CoreUIShell.refresh();await drain();assert.equal(ticker.hidden,true);
  replies.push({ok:false,error:'not_authenticated'});
  timers.filter(t=>t.ms===5000)[1].fn();await drain();
  assert.equal(redirects[0],'https://coreui.test/login.html?session=ended','revoked protected page returns to login');
  assert.ok(requests.every(u=>!/model|ollama|queue/.test(u)));
}
async function browser() {
  const {chromium}=require('playwright');
  const browser=await chromium.launch({headless:true,executablePath:process.env.PW_CHROMIUM_PATH||undefined,args:['--no-sandbox']});
  let current={active:true,text:'<img src=x onerror=alert(1)> Maintenance soon',expires_at:null}, authenticated=true;
  try {
    const ctx=await browser.newContext({viewport:{width:390,height:844},reducedMotion:'reduce'});
    await ctx.route('https://coreui.test/**',async route=>{
      const u=new URL(route.request().url()),rel=u.pathname.slice(1);
      if(rel==='api/public_shell.php') return route.fulfill({json:{ok:true,notice:current,server_time:Math.floor(Date.now()/1000)}});
      if(rel==='api/auth.php') return route.fulfill({json:authenticated?{ok:true,user_id:1,permission_level:0,csrf_token:'test'}:{ok:false,error:'not_authenticated'}});
      if(rel.startsWith('api/')) return route.fulfill({json:{ok:true,items:[],settings:{},stats:{},csrf_token:'test'}});
      const file=path.join(root,rel);if(!file.startsWith(root+path.sep)||!fs.existsSync(file))return route.fulfill({status:404,body:''});
      const type={'.html':'text/html','.js':'text/javascript','.css':'text/css','.webp':'image/webp','.png':'image/png'}[path.extname(file)]||'application/octet-stream';
      return route.fulfill({contentType:type,body:fs.readFileSync(file)});
    });
    const page=await ctx.newPage();
    for (const file of pages) {
      await page.goto('https://coreui.test/'+file);
      const ticker=page.locator('.coreui-system-ticker');await ticker.waitFor({state:'visible'});
      assert.equal(await ticker.locator('img,script').count(),0,'XSS stays plain text');
      const style=await ticker.evaluate(n=>({position:getComputedStyle(n).position,bg:getComputedStyle(n).backgroundColor,
        opacity:getComputedStyle(n).opacity,motion:getComputedStyle(n.querySelector('.coreui-system-ticker-text')).animationName}));
      assert.equal(style.position,'fixed');assert.equal(style.bg,'rgba(5, 15, 32, 0.7)');assert.equal(style.opacity,'1');assert.equal(style.motion,'none');
      current={active:true,text:'edited on another device',expires_at:null};
      await page.evaluate(()=>window.CoreUIShell.refresh());await page.waitForFunction(()=>document.querySelector('.coreui-system-ticker-text').textContent==='edited on another device');
    }
    await page.emulateMedia({reducedMotion:'no-preference'});
    await page.waitForFunction(()=>getComputedStyle(document.querySelector('.coreui-system-ticker-text')).animationIterationCount==='infinite');
    assert.equal(await page.locator('.coreui-system-ticker-text').evaluate(n=>getComputedStyle(n).animationIterationCount),'infinite');
    await page.evaluate(()=>window.CoreUIPreferences.save(Object.assign({}, window.CoreUIPreferences.load(), {motionMode:'on'})));
    await page.waitForFunction(()=>getComputedStyle(document.querySelector('.coreui-system-ticker-text')).paddingLeft==='12px');
    assert.equal(await page.locator('.coreui-system-ticker-text').evaluate(n=>getComputedStyle(n).animationName),'none','explicit app reduced-motion preference remains readable');
    assert.equal(await page.locator('.coreui-system-ticker-text').evaluate(n=>getComputedStyle(n).paddingLeft),'12px');
    authenticated=false;
    await page.waitForURL(/login\.html\?session=ended/,{timeout:12000});
    await page.locator('.coreui-session-ended').waitFor({state:'visible'});
    await page.locator('.coreui-system-ticker').waitFor({state:'visible'});
    current={active:true,text:'expires',expires_at:Math.floor(Date.now()/1000)+1};
    await page.evaluate(()=>window.CoreUIShell.refresh());
    await page.locator('.coreui-system-ticker').waitFor({state:'hidden',timeout:4000});
    await ctx.close();
  } finally {await browser.close();}
}
(async()=>{await logic();if(process.argv.includes('--browser'))await browser();console.log('CoreAI operational UI: shared pages, safe text, timer, motion, public state and session polling verified');})()
  .catch(e=>{console.error(e);process.exit(1);});
