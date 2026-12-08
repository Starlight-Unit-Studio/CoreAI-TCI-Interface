'use strict';
// Real mobile/desktop range input, persistence, rollback, capabilities and translations.
const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const root = path.resolve(__dirname, '..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const app = read('app.html');
const chip = app.match(/<button class="reason-effort-chip"[\s\S]*?<\/button>/)[0];
const start = app.indexOf('<div class="core-mode-menu reason-effort-menu"');
const end = app.indexOf('\n      <div class="core-mode-menu compact-menu"', start);
assert.ok(start > 0 && end > start);
const markup = app.slice(start, end);
const PAGE = `<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="/css/console.css"><link rel="stylesheet" href="/css/coreui-theme.css"></head><body>
${chip}${markup}
<script>
window.CoreUIPreferences={load:()=>({uiLanguage:window.fixtureLanguage||'de'})};
let thinking=true;
window.CoreUICoreMode={instance:{ready:Promise.resolve(),close(){},state:()=>({loaded:true,thinking}),
setThinking:async on=>{thinking=on;window.dispatchEvent(new CustomEvent('coreui:thinking'));return on;}}};
</script>
<script src="/js/coreui-ui-lang-en.js"></script><script src="/js/coreui-ui-language.js"></script>
<script src="/js/coreui-reasoning-effort.js"></script></body></html>`;
let level = '', levels = ['max', 'high', 'low', 'medium'], fail = false, writes = [];
const server = http.createServer(async (req, res) => {
  const url = new URL(req.url, 'http://127.0.0.1');
  if (url.pathname === '/api/user_settings.php') {
    res.setHeader('Content-Type', 'application/json');
    if (req.method === 'POST') {
      let raw = ''; for await (const part of req) raw += part;
      const body = JSON.parse(raw);
      assert.equal(req.headers['x-coreui-csrf'], 'fixture-csrf');
      assert.equal(body.action, 'general');
      assert.deepEqual(Object.keys(body.settings), ['thinking_level']);
      writes.push(body.settings.thinking_level);
      if (fail) {fail = false; res.statusCode = 503; res.end(JSON.stringify({ok:false,error:'fixture_failure'})); return;}
      level = body.settings.thinking_level;
      res.end(JSON.stringify({ok:true})); return;
    }
    res.end(JSON.stringify({ok:true,available:true,model:'fixture-core',csrf_token:'fixture-csrf',
      general:{thinking_level:level},reasoning:{levels}})); return;
  }
  if (url.pathname === '/') {res.setHeader('Content-Type', 'text/html'); res.end(PAGE); return;}
  const file = path.resolve(root, '.' + url.pathname);
  if (!file.startsWith(root + path.sep) || !/\.(?:css|js|woff2?|ttf)$/.test(file) || !fs.existsSync(file)) {res.statusCode=404;res.end();return;}
  res.setHeader('Content-Type', file.endsWith('.js') ? 'text/javascript' : file.endsWith('.css') ? 'text/css' : 'application/octet-stream');
  res.end(fs.readFileSync(file));
});

(async () => {
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const browser = await chromium.launch({headless:true,
    ...(process.env.COREAI_BROWSER_EXECUTABLE ? {executablePath:process.env.COREAI_BROWSER_EXECUTABLE} : {})});
  try {
    for (const width of [393, 1280]) {
      level='';levels=['max','high','low','medium'];writes=[];
      const page = await browser.newPage({viewport:{width,height:900},locale:'de-DE',hasTouch:width===393,isMobile:width===393});
      const errors=[];page.on('pageerror', error => errors.push(error.message));
      await page.goto('http://127.0.0.1:'+server.address().port);
      await page.waitForFunction(()=>window.CoreUIReasoningEffort.instance.state().ready);
      await page.locator('#reasonEffortChip').click();
      const slider=page.locator('#reasonEffortSlider');
      assert.equal(await slider.isEnabled(),true);
      assert.deepEqual(await page.locator('#reasonEffortScale span').allTextContents(),['Aus','Gering','Mittel','Hoch','Max']);
      assert.equal(await page.locator('#reasonEffortValue').textContent(),'Normal');
      const track=await slider.boundingBox();
      if(width===393) await page.touchscreen.tap(track.x+track.width/2,track.y+track.height/2);
      else await page.mouse.click(track.x+track.width/2,track.y+track.height/2);
      await page.waitForFunction(()=>document.getElementById('reasonEffortLabel').textContent==='Mittel'&&!document.getElementById('reasonEffortSlider').disabled);
      assert.equal(level,'medium','touch or pointer selects a real supported stop');
      await slider.press('End');
      await page.waitForFunction(()=>document.getElementById('reasonEffortLabel').textContent==='Max'&&!document.getElementById('reasonEffortSlider').disabled);
      assert.equal(level,'max');assert.deepEqual(writes,['medium','max']);
      assert.equal(await page.locator('#reasonEffortMenu').isVisible(),true,'slider remains open after saving');
      await slider.press('ArrowLeft');
      await page.waitForFunction(()=>document.getElementById('reasonEffortLabel').textContent==='Hoch'&&!document.getElementById('reasonEffortSlider').disabled);
      assert.equal(level,'high');
      if (process.env.COREAI_REASONING_ACTIVE_SCREENSHOT && width===393) await page.screenshot({path:process.env.COREAI_REASONING_ACTIVE_SCREENSHOT,fullPage:true});
      fail=true;
      await slider.press('ArrowLeft');
      await page.waitForFunction(()=>document.getElementById('reasonEffortStatus').textContent.includes('erneut'));
      assert.equal(level,'high');assert.equal(await page.locator('#reasonEffortValue').textContent(),'Hoch','failed save restores actual saved level');
      await page.locator('#reasonEffortDefault').click();
      await page.waitForFunction(()=>document.getElementById('reasonEffortLabel').textContent==='Normal'&&!document.getElementById('reasonEffortSlider').disabled);
      assert.equal(level,'');
      await slider.press('Home');
      await page.waitForFunction(()=>document.getElementById('reasonEffortLabel').textContent==='Aus'&&!document.getElementById('reasonEffortSlider').disabled);
      assert.equal(await page.evaluate(()=>window.CoreUICoreMode.instance.state().thinking),false);
      // Changing to a Core with no effort levels must not mutate account settings.
      const before=writes.length;levels=[];
      await page.evaluate(()=>window.CoreUIReasoningEffort.instance.reload());
      assert.equal(await slider.isDisabled(),true);
      assert.equal(await page.locator('#reasonEffortLabel').textContent(),'Normal');
      assert.equal(await page.locator('#reasonEffortFactory').isVisible(),true);
      const style=await slider.evaluate(el=>({filter:getComputedStyle(el).filter,shadow:getComputedStyle(el).boxShadow,opacity:Number(getComputedStyle(el).opacity)}));
      assert.equal(style.filter,'grayscale(1)');assert.equal(style.shadow,'none');assert.ok(style.opacity<0.6);
      await slider.dispatchEvent('change');assert.equal(writes.length,before);
      const menu=await page.locator('#reasonEffortMenu').boundingBox();assert.ok(menu.x>=0&&menu.x+menu.width<=width+1,'menu fits the viewport');
      if (process.env.COREAI_REASONING_SCREENSHOT && width===393) await page.screenshot({path:process.env.COREAI_REASONING_SCREENSHOT,fullPage:true});
      await page.evaluate(()=>{window.fixtureLanguage='en';window.CoreUIUiLanguage.apply();});
      await page.waitForFunction(()=>document.getElementById('reasonEffortFactory').textContent==='Core default');
      assert.equal(await page.locator('#reasonEffortValue').textContent(),'Normal');
      assert.equal(await slider.getAttribute('aria-valuetext'),'Normal · Core default');
      await page.evaluate(()=>{window.fixtureLanguage='de';window.CoreUIUiLanguage.apply();});
      assert.equal(await slider.getAttribute('aria-valuetext'),'Normal · Core-Werkseinstellung');
      assert.deepEqual(errors,[]);
      await page.keyboard.press('Escape');assert.equal(await page.locator('#reasonEffortMenu').isHidden(),true);
      await page.close();
    }
    console.log('Thinking slider browser: mobile touch/desktop pointer, keyboard steps, persistence, rollback, factory reset, fixed Core, muted style, translation and viewport verified.');
  } finally {await browser.close();await new Promise(resolve=>server.close(resolve));}
})().catch(error=>{console.error(error);server.close();process.exitCode=1;});
