// 最终用户协议 (mocked APIs): asked on the first signed-in page and not closable without an answer; the terms box is required, the
// third-party one is separate and starts unticked; what is sent; declining signs out; a service asks for the missing
// authorization before it is used; withdrawing and authorizing in 用户设置 → 第三方接口; reading the text again; five languages;
// nothing is asked when the server does not say, and visitors' pages never ask. Light/dark, 1280/390/320.
const assert=require('node:assert/strict'),path=require('node:path');
const {chromium}=require('./playwright.cjs');
const base='http://127.0.0.1:8090',version='2026-12-23',at='2026-12-22T01:02:03Z';
const one=(a,b,c)=>({fast:a,careful:b,pro:c}),shown=page=>page.waitForFunction(()=>document.getElementById('agreementDialog')?.open===true),hidden=page=>page.waitForFunction(()=>!document.getElementById('agreementDialog')?.open);
async function site(browser,{width=1280,scheme='light',language='zh',agreement={version,terms:false,terms_at:null,third_party:'none',third_party_at:null},signedIn=true}={}){
 const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900},colorScheme:scheme}),log={errors:[],agreement:[],scan:[],tracking:[],auth:[]};page.on('pageerror',e=>log.errors.push(e.message));page.on('dialog',d=>d.accept());
 await page.addInitScript(([l,s])=>{if(s)sessionStorage.setItem('qsl_admin_token','fixture');if(!localStorage.getItem('qsl_language'))localStorage.setItem('qsl_language',l);},[language,signedIn]);
 const state={agreement,status:200},scan={enabled:false,provider:'qwen',mode:'careful',workspace:'',monthly_limit:300,providers:{qwen:{key:true,models:one('a','b','c')},mimo:{key:false,models:one('d','e','f')}},usage:{month:'2026-12',scans:0,prompt_tokens:0,completion_tokens:0},updated_at:null};
 await page.route('**/api/**',route=>{const r=route.request(),name=new URL(r.url()).pathname.split('/').pop(),json=data=>route.fulfill({json:{data}});
  if(name==='site.php')return json({site_name:'QSL Test',account_login:true,authenticated:signedIn,log_available:true,requests_available:true,gallery_available:true,site_features:{card_scan:true},...(state.agreement?{agreement:state.agreement}:{})});
  if(name==='agreement.php'){const b=r.postDataJSON();log.agreement.push(b);if(state.status!==200)return route.fulfill({status:state.status,json:{error:'协议内容已更新，请刷新页面后重新确认。'}});
   const agreed=b.action==='accept'?b.third_party:b.agreed;state.agreement={version,terms:true,terms_at:at,third_party:agreed?'agreed':'declined',third_party_at:at};return json(state.agreement);}
  if(name==='card-scan.php'){if(r.method()!=='GET')log.scan.push([r.method(),r.postDataJSON()]);if(r.method()==='PUT')Object.assign(scan,{enabled:r.postDataJSON().enabled});return json(r.method()==='POST'?{ok:true,ms:5}:{configured:true,settings:scan});}
  if(name==='tracking.php'){if(r.method()!=='GET')log.tracking.push(r.postDataJSON());return json({provider:'none',interval_hours:12,has_17track:true,has_kuaidi100:false,has_51tracking:false,visitor_live:false});}
  if(name==='auth.php'){log.auth.push(r.method());return json({ok:true});}
  return json({});});
 return {page,log,state,fits:()=>page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1&&[...document.querySelectorAll('#agreementDialog,#agreementDialog *')].every(e=>e.getBoundingClientRect().right<=innerWidth+1))};
}
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 await Promise.all([[1280,'light','zh'],[390,'dark','fr'],[320,'light','ru']].map(async([width,scheme,language])=>{
  const {page,log,state,fits}=await site(browser,{width,scheme,language});await page.goto(base+'/account#tab-account');await shown(page);
  assert.equal(await page.locator('#agreementClose').count(),0,'It has no close button');await page.keyboard.press('Escape');await page.keyboard.press('Escape');await page.waitForTimeout(150);await shown(page);
  assert.equal(await page.isChecked('#agreementTerms'),false);assert.equal(await page.isChecked('#agreementThirdParty'),false,'Nothing is ticked beforehand');assert.ok(await fits(),'Fits '+width);
  if(process.env.SHOT){await page.screenshot({path:`${process.env.SHOT}-${width}.png`});}
  await page.selectOption('#agreementLanguage','en');await page.waitForFunction(()=>/End User/i.test(document.getElementById('agreementDialog').textContent));assert.ok(!/[\u4e00-\u9fff]/.test(await page.locator('#agreementDialog').evaluate(d=>{const c=d.cloneNode(true);c.querySelectorAll('select').forEach(s=>s.remove());return c.textContent;})),'Fully translated');
  await page.selectOption('#agreementLanguage','zh');await page.waitForFunction(()=>/最终用户协议/.test(document.getElementById('agreementDialog').textContent));
  await page.click('#agreementAccept');assert.match(await page.textContent('#agreementStatus'),/请先勾选/);assert.equal(await page.evaluate(()=>document.activeElement.id),'agreementTerms');assert.equal(log.agreement.length,0);
  await page.check('#agreementTerms');state.status=409;await page.click('#agreementAccept');await page.waitForFunction(()=>/已更新/.test(document.getElementById('agreementStatus').textContent));await shown(page);
  state.status=200;await page.click('#agreementAccept');await hidden(page);assert.deepEqual(log.agreement.at(-1),{version,language:'zh',action:'accept',third_party:false},'The untouched box is a no');
  await page.reload();await page.waitForSelector('#agreementCard');await page.waitForTimeout(200);assert.equal(await page.evaluate(()=>!!document.getElementById('agreementDialog')?.open),false,'Asked once');
  // reading it again
  await page.click('#agreementView');await shown(page);assert.equal(await page.locator('#agreementAccept').count(),0);await page.click('#agreementClose');await hidden(page);
  // a service asks before it is used
  await page.evaluate(()=>{location.hash='#tab-services';});await page.waitForFunction(()=>document.getElementById('cardScanFields')?.disabled===false);assert.match(await page.textContent('#thirdPartyState'),/未授权/);
  await page.click('#cardScanTest');await shown(page);assert.ok(await fits());await page.click('#thirdPartyLater');await page.waitForFunction(()=>/未授权第三方服务/.test(document.getElementById('cardScanStatus').textContent));assert.equal(log.scan.length,0,'Nothing sent without it');
  await page.click('#cardScanTest');await shown(page);await page.click('#thirdPartyAllow');await page.waitForFunction(()=>/连接成功/.test(document.getElementById('cardScanStatus').textContent));
  assert.deepEqual(log.agreement.at(-1),{version,language:'zh',action:'third_party',agreed:true});assert.equal(log.scan.length,1);
  // withdrawn and given again on the card
  await page.click('#thirdPartyWithdraw');await page.waitForFunction(()=>/未授权/.test(document.getElementById('thirdPartyState').textContent));assert.equal(log.agreement.at(-1).agreed,false);
  await page.click('#thirdPartyAuthorize');if(await page.evaluate(()=>!!document.getElementById('agreementDialog')?.open))await page.click('#thirdPartyAllow');await page.waitForFunction(()=>/已于 2026-12-22 授权/.test(document.getElementById('thirdPartyState').textContent));
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'No horizontal scroll');
  const ids=await page.evaluate(()=>[...document.querySelectorAll('[id]')].map(e=>e.id));assert.equal(new Set(ids).size,ids.length,'No duplicate ids');assert.deepEqual(log.errors,[]);await page.close();
 }).concat([(async()=>{ // declining signs out
  const {page,log}=await site(browser);await page.goto(base+'/account');await shown(page);await page.click('#agreementLeave');await page.waitForFunction(()=>/\/login|^\/$/.test(location.pathname));assert.equal(await page.evaluate(()=>sessionStorage.getItem('qsl_admin_token')===null||location.pathname!=='/account'),true);assert.equal(log.agreement.length,0);assert.ok(log.auth.length,'Signed out');await page.close();
 })(),(async()=>{ // both boxes ticked
  const {page,log}=await site(browser);await page.goto(base+'/account');await shown(page);await page.check('#agreementTerms');await page.check('#agreementThirdParty');await page.click('#agreementAccept');await hidden(page);assert.equal(log.agreement[0].third_party,true);await page.close();
 })(),...[{agreement:null},{agreement:null,signedIn:false},{agreement:{version,terms:true,terms_at:at,third_party:'agreed',third_party_at:at}}].map(async options=>{
  const {page,log}=await site(browser,options);await page.goto(base+(options.signedIn===false?'/request':'/account'));await page.waitForLoadState('networkidle');assert.equal(await page.evaluate(()=>!!document.getElementById('agreementDialog')?.open),false,'Not asked: '+JSON.stringify(options));assert.deepEqual(log.errors,[]);await page.close();
 })]));
 console.log('PASS: agreement - first question locked, required box, separate optional authorization, old version, five languages, sign out, services ask first, withdraw/authorize, read again, not asked needlessly, light/dark, 1280/390/320.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
