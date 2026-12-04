'use strict';
const {chromium}=require('playwright');
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const root=path.resolve(__dirname,'..');
(async()=>{
  const browser=await chromium.launch({headless:true,executablePath:process.env.PW_CHROMIUM_PATH||undefined,args:['--no-sandbox']});
  const appearance={login_layout:'stage',welcome_greeting:''};const calls=[];
  async function open(level) {
    const ctx=await browser.newContext({viewport:{width:390,height:844},locale:'de-DE'});
    const errors=[];
    await ctx.route('https://coreui.test/**',async route=>{
      const request=route.request(),u=new URL(request.url()),rel=u.pathname.slice(1),action=u.searchParams.get('action');
      if(rel==='api/auth.php')return route.fulfill({json:{ok:true,user_id:1,permission_level:level,csrf_token:'owner-csrf',username:'owner@example.test'}});
      if(rel==='api/public_shell.php')return route.fulfill({json:{ok:true,server_time:Math.floor(Date.now()/1000),notice:{active:false,text:'',expires_at:null},presentation:{login_layout:appearance.login_layout}}});
      if(rel==='api/admin.php' && action==='appearance') {
        calls.push({action,level});return route.fulfill({status:level===0?200:403,json:level===0?{ok:true,appearance}:{ok:false,error:'owner_only'}});
      }
      if(rel==='api/admin.php' && action==='appearance_save') {
        const body=JSON.parse(request.postData());calls.push({action,level,body,csrf:request.headers()['x-coreui-csrf'],method:request.method()});
        if(level!==0)return route.fulfill({status:403,json:{ok:false,error:'owner_only'}});
        if(request.headers()['x-coreui-csrf']!=='owner-csrf')return route.fulfill({status:403,json:{ok:false,error:'csrf_failed'}});
        Object.assign(appearance,body);return route.fulfill({json:{ok:true,appearance}});
      }
      if(rel.startsWith('api/'))return route.fulfill({json:{ok:true,csrf_token:'owner-csrf',permission_level:level,settings:{},stats:{},items:[],models:[],grants:{},runs:[],run:null}});
      const file=path.join(root,rel);if(!file.startsWith(root+path.sep)||!fs.existsSync(file))return route.fulfill({status:404,body:''});
      const type={'.html':'text/html','.css':'text/css','.js':'text/javascript','.png':'image/png','.webp':'image/webp'}[path.extname(file)]||'application/octet-stream';
      return route.fulfill({contentType:type,body:fs.readFileSync(file)});
    });
    const page=await ctx.newPage();page.on('pageerror',e=>errors.push(e.message));
    await page.goto('https://coreui.test/admin/index.html#admin-betrieb');return {ctx,page,errors};
  }
  try {
    const {ctx,page,errors}=await open(0);
    await page.locator('#ownerAppearance').waitFor({state:'visible'});
    await page.selectOption('#ownerLoginLayout','classic');
    assert.equal(await page.locator('#ownerLoginPreview').getAttribute('data-layout'),'classic');
    const text='<img src=x onerror=alert(1)> Willkommen.';
    await page.fill('#ownerWelcomeGreeting',text);
    assert.equal(await page.textContent('#ownerWelcomePreview'),text);
    assert.equal(await page.locator('#ownerWelcomePreview img, #ownerWelcomePreview script').count(),0);
    await page.click('#saveOwnerAppearance');
    await page.waitForFunction(()=>document.getElementById('adminFlash').textContent==='Vorgaben gespeichert.');
    const saved=calls.filter(x=>x.action==='appearance_save').at(-1);
    assert.deepEqual(saved.body,{login_layout:'classic',welcome_greeting:text});assert.equal(saved.csrf,'owner-csrf');assert.equal(saved.method,'POST');
    await page.reload();await page.locator('#ownerAppearance').waitFor({state:'visible'});
    assert.equal(await page.inputValue('#ownerLoginLayout'),'classic');assert.equal(await page.inputValue('#ownerWelcomeGreeting'),text);
    await page.click('#resetOwnerGreeting');assert.equal(await page.inputValue('#ownerWelcomeGreeting'),'');
    await page.click('#saveOwnerAppearance');await page.waitForFunction(()=>document.getElementById('adminFlash').textContent==='Vorgaben gespeichert.');
    assert.equal(appearance.welcome_greeting,'');assert.deepEqual(errors,[],'owner controls without script errors');await ctx.close();
    const admin=await open(1);await admin.page.locator('#adminShell').waitFor({state:'visible'});
    assert.equal(await admin.page.locator('#ownerAppearance').isVisible(),false,'ordinary admin cannot change owner defaults');
    assert.ok(calls.every(c=>c.level===0),'ordinary admin never loads/writes owner settings');await admin.ctx.close();
  }finally{await browser.close();}
  console.log('CoreAI owner appearance UI: previews, plain text, CSRF save, reload, reset and admin denial verified');
})().catch(e=>{console.error(e);process.exit(1);});
