const assert=require('node:assert/strict'),path=require('node:path');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
// Sign-in lifetime: after every successful sign-in the page asks whether to save it.
// Save -> server asked to keep the session 30 days, a 30-day cookie holds the token (new tabs and restarts stay signed
// in), sign-out clears it. Don't save -> no cookie, signed out after an hour without activity, with a notice.
// The cookie is never what the server checks: requests still carry the X-Admin-Token header. Mock APIs only.
const TOKEN='a'.repeat(64);
const site={site_name:'T',account_login:true,wavelog_available:true,requests_available:true};
async function signIn(context,choice){
 const page=await context.newPage();const calls=[];
 await page.route('**/api/**',r=>{const u=new URL(r.request().url()),e=u.pathname.split('/').pop();
  if(e==='auth.php'){calls.push({action:u.searchParams.get('action'),token:r.request().headers()['x-admin-token']||'',body:r.request().postData()});
   if(!u.searchParams.get('action'))return r.fulfill({json:{data:{token:TOKEN,username:'admin',idle_minutes:60,remember_days:30}}});
   return r.fulfill({json:{data:{remembered:true,days:30}}});}
  return r.fulfill({json:{data:e==='site.php'?site:e==='cards.php'?[]:{}}});});
 await page.goto('http://127.0.0.1:8090/login');
 await page.fill('#username','admin');await page.fill('#password','Secret!2026');await page.click('.login-submit');
 await page.waitForSelector('#rememberPrompt');
 assert.equal(await page.locator('#loginForm').count(),0,'Form replaced by the question');
 assert.match(await page.textContent('#rememberPrompt'),/保存登录信息？.*30 天.*一小时/s);
 assert.equal(await page.evaluate(()=>sessionStorage.getItem('qsl_admin_token')),null,'Nothing stored before the answer');
 await page.click(choice?'#rememberYes':'#rememberNo');
 await page.waitForURL(u=>new URL(u).pathname==='/shipments');
 return {page,calls};
}
const cookie=async context=>(await context.cookies('http://127.0.0.1:8090')).find(c=>c.name==='qsl_session');
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 // ---- save
 {const context=await browser.newContext({locale:'zh-CN'});const {page,calls}=await signIn(context,true);
  assert.deepEqual(calls.map(c=>c.action),[null,'remember']);assert.equal(calls[1].token,TOKEN,'Saving uses the new session');
  const c=await cookie(context);assert.ok(c&&c.value===TOKEN&&c.sameSite==='Strict'&&c.expires*1000-Date.now()>29*86400000,'30-day SameSite=Strict cookie: '+JSON.stringify(c));
  assert.equal(await page.evaluate(()=>sessionStorage.getItem('qsl_session_mode')),'remember');
  // a new tab (no sessionStorage) is still signed in, and sends the token as the header
  const tab=await context.newPage();const headers=[];
  await tab.route('**/api/**',r=>{headers.push(r.request().headers()['x-admin-token']||'');const e=new URL(r.request().url()).pathname.split('/').pop();return r.fulfill({json:{data:e==='site.php'?site:e==='cards.php'?[]:{}}})});
  await tab.goto('http://127.0.0.1:8090/');await tab.waitForTimeout(800);
  assert.ok(headers.includes(TOKEN),'New tab uses the saved sign-in');assert.equal(new URL(tab.url()).pathname,'/shipments','Home (/) opens card shipping');
  // a saved sign-in is not signed out for being idle
  await tab.evaluate(()=>sessionStorage.setItem('qsl_last_activity',String(Date.now()-3*3600000)));await tab.reload();await tab.waitForTimeout(800);
  assert.equal(new URL(tab.url()).pathname,'/shipments','Saved sign-in survives idle time');
  // sign out: server told, cookie and tab copy gone
  let out=false;await tab.route('**/api/auth.php*',r=>{out=true;return r.fulfill({json:{data:{logged_out:true}}})});
  if(await tab.locator('#navigationToggle').isVisible())await tab.click('#navigationToggle');
  await tab.getByRole('button',{name:/退出/}).first().click();await tab.waitForURL(u=>new URL(u).pathname==='/login');
  assert.ok(out);assert.equal(await cookie(context),undefined,'Cookie removed');assert.equal(await tab.evaluate(()=>sessionStorage.getItem('qsl_admin_token')),null);
  await context.close();}
 // ---- don't save
 {const context=await browser.newContext({locale:'zh-CN'});const {page,calls}=await signIn(context,false);
  assert.deepEqual(calls.map(c=>c.action),[null],'Not saved: no remember request');assert.equal(await cookie(context),undefined,'No cookie');
  assert.equal(await page.evaluate(()=>sessionStorage.getItem('qsl_admin_token')),TOKEN);assert.equal(await page.evaluate(()=>sessionStorage.getItem('qsl_session_mode')),'idle');
  // a new tab is not signed in (this tab only)
  const tab=await context.newPage();await tab.route('**/api/**',r=>{const e=new URL(r.request().url()).pathname.split('/').pop();return r.fulfill(e==='site.php'?{json:{data:site}}:{status:401,json:{error:'请先登录管理员账号。'}})});
  await tab.goto('http://127.0.0.1:8090/');await tab.waitForURL(u=>new URL(u).pathname==='/login');await tab.close();
  // an hour without activity: signed out, with a notice
  let out=false;await page.route('**/api/auth.php*',r=>{out=true;return r.fulfill({json:{data:{logged_out:true}}})});
  await page.evaluate(()=>sessionStorage.setItem('qsl_last_activity',String(Date.now()-61*60000)));await page.reload();
  await page.waitForURL(u=>new URL(u).pathname==='/login');await page.waitForSelector('#idleNotice');
  assert.ok(out,'Server session ended too');assert.match(await page.textContent('#idleNotice'),/一小时内没有操作，已自动退出/);
  assert.equal(await page.evaluate(()=>sessionStorage.getItem('qsl_admin_token')),null);
  // recent activity keeps it
  await page.evaluate(t=>{sessionStorage.setItem('qsl_admin_token',t);sessionStorage.setItem('qsl_session_mode','idle');sessionStorage.setItem('qsl_last_activity',String(Date.now()-50*60000));},TOKEN);
  await page.goto('http://127.0.0.1:8090/');await page.waitForTimeout(800);await page.mouse.click(5,5);await page.waitForTimeout(300);
  assert.equal(new URL(page.url()).pathname,'/shipments','50 minutes idle: still signed in');
  assert.ok(Date.now()-Number(await page.evaluate(()=>sessionStorage.getItem('qsl_last_activity')))<60000,'Activity recorded');
  await context.close();}
 // ---- saving fails: stays on the question with a message
 {const context=await browser.newContext({locale:'en-US'});const page=await context.newPage();
  await page.addInitScript(()=>{try{localStorage.setItem('qsl_language','en')}catch(_){}});
  await page.route('**/api/**',r=>{const u=new URL(r.request().url()),e=u.pathname.split('/').pop();
   if(e==='auth.php')return u.searchParams.get('action')?r.fulfill({status:503,json:{error:'x'}}):r.fulfill({json:{data:{token:TOKEN}}});
   return r.fulfill({json:{data:e==='site.php'?site:{}}})});
  await page.goto('http://127.0.0.1:8090/login');await page.fill('#username','admin');await page.fill('#password','Secret!2026');await page.click('.login-submit');
  await page.waitForSelector('#rememberPrompt');assert.match(await page.textContent('#rememberTitle'),/Save your sign-in\?/,'Translated');
  await page.click('#rememberYes');await page.waitForFunction(()=>document.getElementById('rememberError').textContent.length>0);
  assert.equal(new URL(page.url()).pathname,'/login');assert.equal(await cookie(context),undefined);
  await page.click('#rememberNo');await page.waitForURL(u=>new URL(u).pathname==='/shipments');await context.close();}
 console.log('PASS: sign-in asks every time whether to save it; saved = server asked for 30 days + 30-day SameSite=Strict cookie (new tabs signed in, idle time ignored, token still sent as the header, sign-out clears it); not saved = this tab only, signed out after an hour without activity with a notice (server session ended too), activity keeps it; failed save keeps the question; translated. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exit(1);});
