// Signing in with a bound Google / Microsoft account (mocked APIs; the provider is a stand-in that sends the browser back):
// 登录页 — the buttons appear only for providers the system administrator set up; a click sends a fresh tab secret and
// leaves for the provider; the return's ticket is exchanged with that same secret (fragment cleaned, secret used once),
// then the usual "save sign-in?" question and the page the sign-in started from; a refused ticket and the results that
// come back without one (unbound / denied / expired / failed) are explained.
// 用户设置 → 账号与安全 → 第三方账号登录 — bound and unbound rows, 绑定 asks for the current password in a dialog (focused,
// empty refused, cancel / Escape send nothing, a wrong password keeps it open with the reason), then comes back
// with a status (query removed), unbinding asks first, a removed app is noted, nothing to offer without apps.
// 1280 / 390 / 320 px, light and dark.
const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
const base='http://127.0.0.1:8090',provider='https://accounts.example.test';
const ticket='T'.repeat(40)+'abc';

const checks=async(page,label)=>{
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true,label+': no sideways scrolling');
  const ids=await page.locator('[id]').evaluateAll(els=>els.map(e=>e.id));assert.equal(new Set(ids).size,ids.length,label+': no duplicate ids');
};
const text=(page,id,part)=>page.waitForFunction(([id,part])=>document.getElementById(id)?.textContent.includes(part),[id,part]);

async function loginPage(browser,{width,theme,providers=['google','microsoft'],exchange}){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900},colorScheme:theme});
  const errors=[],calls=[];
  page.on('pageerror',e=>errors.push(e.message));
  await page.addInitScript(theme=>{localStorage.setItem('qsl_theme',theme);localStorage.setItem('qsl_language','zh');},theme);
  await page.route(provider+'/**',route=>route.fulfill({status:302,headers:{location:base+'/login#oauth-ticket='+ticket}}));
  await page.route('**/api/**',async route=>{
    const req=route.request(),url=new URL(req.url()),name=url.pathname.split('/').pop();
    if(req.method()!=='GET')calls.push([name+url.search,req.postDataJSON(),req.headers()['x-admin-token']||'']);
    if(name==='login-oauth.php'&&req.method()==='GET')return route.fulfill({json:{data:{providers}}});
    if(name==='login-oauth.php')return route.fulfill({json:{data:{url:provider+'/auth?state=l.x'}}});
    if(name==='auth.php'&&url.searchParams.get('action')==='oauth')return exchange?exchange(route):route.fulfill({json:{data:{token:'oauth-token',username:'member_a'}}});
    if(name==='auth.php'&&url.searchParams.get('action')==='remember')return route.fulfill({json:{data:{remembered:true}}});
    if(req.method()==='GET')return route.fulfill({json:{data:{site_name:'QSL 卡片寄送管理'}}});
    return route.fulfill({json:{data:{}}});
  });
  return {page,errors,calls};
}

async function accountPage(browser,{width,theme,providers=['google','microsoft'],bindings,bindError}){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:1000},colorScheme:theme});
  const errors=[],calls=[],state={providers,bindings:structuredClone(bindings)};
  page.on('pageerror',e=>errors.push(e.message));
  await page.addInitScript(theme=>{localStorage.setItem('qsl_theme',theme);localStorage.setItem('qsl_language','zh');sessionStorage.setItem('qsl_admin_token','test-token');},theme);
  await page.route(provider+'/**',route=>{
    // the stand-in provider: the account is bound, and the browser goes back to 账号与安全
    state.bindings.push({provider:'microsoft',email:'b@contoso.example',created_at:'2026-12-12T08:00:00Z',last_used_at:null});
    return route.fulfill({status:302,headers:{location:base+'/account?login_oauth=bound&provider=microsoft#tab-account'}});
  });
  await page.route('**/api/**',route=>route.fulfill({json:{data:{}}}));
  await page.route('**/api/site.php',route=>route.fulfill({json:{data:{site_name:'Test',account_login:true}}}));
  await page.route('**/api/account.php',route=>route.fulfill({json:{data:{username:'testadmin',email:'me@example.test',station_grid:'OM89XP',credentials_editable:true}}}));
  await page.route('**/api/account-sessions.php',route=>route.fulfill({json:{data:{sessions:[]}}}));
  await page.route('**/api/login-oauth.php',route=>{
    const req=route.request();assert.equal(req.headers()['x-admin-token'],'test-token');
    if(req.method()==='GET')return route.fulfill({json:{data:{providers:state.providers,bindings:state.bindings}}});
    const body=req.postDataJSON();calls.push(['login-oauth.php',body]);
    state.bindings=state.bindings.filter(item=>item.provider!==body.provider);return route.fulfill({json:{data:{unbound:true}}});
  });
  await page.route('**/api/account-security.php',route=>{
    const body=route.request().postDataJSON();calls.push(['account-security.php',body]);
    if(bindError)return route.fulfill({status:422,json:{error:bindError}});
    return route.fulfill({json:{data:{url:provider+'/authorize?state=l.y'}}});
  });
  return {page,errors,calls,state};
}

(async()=>{
 const browser=await chromium.launch({headless:true,channel:'chrome'});
 try{
  for(const theme of ['light','dark'])for(const width of [1280,390,320]){
   const shot=name=>path.join(os.tmpdir(),`qsl-login-oauth-${name}-${theme}-${width}.png`),label=`${theme} ${width}`;
   // ---- 登录页: sign in with Google, back with a ticket, save the sign-in, land where the sign-in started
   {const {page,errors,calls}=await loginPage(browser,{width,theme});
    await page.goto(base+'/login?return=logbook');await page.locator('#loginWithGoogle').waitFor();
    assert.equal(await page.locator('#loginWithMicrosoft').textContent().then(s=>s.trim()),'使用 Microsoft 账号登录');
    assert.match(await page.locator('#loginOAuth').textContent(),/或/);
    await checks(page,label+' login');await page.screenshot({path:shot('login'),fullPage:true});
    await page.locator('#loginWithGoogle').click();
    await page.waitForURL(url=>url.pathname==='/login'&&!url.hash);
    await page.locator('#rememberPrompt').waitFor();
    const [start,swap]=calls;
    assert.equal(start[0],'login-oauth.php');assert.equal(start[1].action,'signin');assert.equal(start[1].provider,'google');
    assert.match(start[1].browser,/^[A-Za-z0-9_-]{43}$/);assert.equal(start[2],'','Signing in sends no token');
    assert.equal(swap[0],'auth.php?action=oauth');assert.deepEqual(swap[1],{ticket,browser:start[1].browser},'The ticket goes with the same tab secret');
    assert.equal(await page.evaluate(()=>sessionStorage.getItem('qsl_login_oauth_browser')),null,'Secret used once');
    assert.equal(await page.evaluate(()=>location.hash),'','Ticket removed from the address');
    await checks(page,label+' remember');
    await page.locator('#rememberNo').click();await page.waitForURL(base+'/logbook');
    assert.equal(await page.evaluate(()=>sessionStorage.getItem('qsl_admin_token')),'oauth-token');
    assert.equal(await page.evaluate(()=>sessionStorage.getItem('qsl_login_return')),null);
    assert.deepEqual(errors,[]);await page.close();}
   // a ticket the server refuses, and a ticket without this tab's secret
   {const {page,errors,calls}=await loginPage(browser,{width,theme,exchange:route=>route.fulfill({status:401,json:{error:'第三方账号登录已失效，请重新登录。'}})});
    await page.goto(base+'/login#oauth-ticket='+ticket);
    await text(page,'loginError','第三方账号登录已失效，请重新登录。');
    assert.deepEqual(calls[0][1],{ticket,browser:''});assert.equal(await page.locator('#rememberPrompt').count(),0);
    assert.equal(await page.locator('.login-submit').isDisabled(),false,'Password sign-in still possible');
    await checks(page,label+' refused');assert.deepEqual(errors,[]);await page.close();}
   // results that come back without a ticket
   {const {page,errors,calls}=await loginPage(browser,{width,theme,providers:['microsoft']});
    for(const [query,line] of [['oauth=unbound&provider=microsoft','这个 Microsoft 账号还没有绑定本站账号'],['oauth=denied&provider=google','已取消登录。'],['oauth=expired','登录超时或已使用过'],['oauth=failed&provider=google','登录没有完成']]){
     await page.goto(base+'/login?'+query);await text(page,'loginError',line);
     assert.equal(await page.evaluate(()=>location.search),'','Result removed from the address');
    }
    assert.equal(await page.locator('#loginWithGoogle').count(),0,'Only providers with an app');await page.locator('#loginWithMicrosoft').waitFor();
    await page.locator('#username').fill('BG5TEST');assert.equal(await page.locator('#loginError').textContent(),'登录没有完成，请稍后再试或使用账号和密码登录。');
    await checks(page,label+' result');await page.screenshot({path:shot('result'),fullPage:true});
    assert.deepEqual(calls,[]);assert.deepEqual(errors,[]);await page.close();}
   {const {page,errors}=await loginPage(browser,{width,theme,providers:[]});
    await page.goto(base+'/login');await page.waitForFunction(()=>!!window.QSL_FEATURES);await page.waitForTimeout(150);
    assert.equal(await page.locator('#loginOAuth').count(),0,'No buttons without apps');assert.deepEqual(errors,[]);await page.close();}

   // ---- 账号与安全: bind Microsoft, unbind Google
   {const {page,errors,calls,state}=await accountPage(browser,{width,theme,bindings:[{provider:'google',email:'a.person@gmail.com',created_at:'2026-12-01T02:03:04Z',last_used_at:null}]});
    await page.goto(base+'/account');await page.locator('#loginOAuthGoogle [data-unbind="google"]').waitFor();
    const google=await page.locator('#loginOAuthGoogle').textContent();
    assert.match(google,/已绑定/);assert.match(google,/a\.person@gmail\.com/);assert.match(google,/最近使用：尚未使用/);assert.doesNotMatch(google,/OAuth 应用已移除/);
    assert.match(await page.locator('#loginOAuthMicrosoft').textContent(),/未绑定/);
    await checks(page,label+' account');await page.locator('#loginOAuthSection').screenshot({path:shot('card')});
    // 绑定 asks for the password in a dialog, not in a box on the card
    assert.equal(await page.isVisible('#loginOAuthPassword'),false,'No password box on the card');
    await page.locator('[data-bind="microsoft"]').click();await page.locator('#loginOAuthBindDialog[open]').waitFor();
    assert.match(await page.textContent('#loginOAuthBindDialogTitle'),/绑定 Microsoft 账号/);assert.match(await page.textContent('#loginOAuthBindDialog'),/跳转到 Microsoft 登录页/);
    await page.waitForFunction(()=>document.activeElement?.id==='loginOAuthPassword');
    await checks(page,label+' bind dialog');if(width===390)await page.screenshot({path:shot('dialog')});
    await page.click('#loginOAuthBindConfirm');await text(page,'loginOAuthBindStatus','请填写当前密码。');assert.deepEqual(calls,[]);
    await page.click('#loginOAuthBindCancel');await page.locator('#loginOAuthBindDialog:not([open])').waitFor({state:'attached'});assert.deepEqual(calls,[],'Cancel sends nothing');
    await page.locator('[data-bind="microsoft"]').click();await page.locator('#loginOAuthBindDialog[open]').waitFor();
    assert.equal(await page.inputValue('#loginOAuthPassword'),'','Reopened empty');assert.equal((await page.textContent('#loginOAuthBindStatus')).trim(),'','No old status');
    await page.keyboard.press('Escape');await page.locator('#loginOAuthBindDialog:not([open])').waitFor({state:'attached'});
    await page.locator('[data-bind="microsoft"]').click();await page.locator('#loginOAuthBindDialog[open]').waitFor();
    await page.locator('#loginOAuthPassword').fill('CurrentPassword!123');await page.locator('#loginOAuthPassword').press('Enter');
    await page.waitForURL(url=>url.pathname==='/account'&&!url.search);
    await text(page,'loginOAuthStatus','已绑定 Microsoft 账号，之后可以在登录页用它登录。');
    assert.deepEqual(calls[0],['account-security.php',{action:'oauth_bind',provider:'microsoft',current_password:'CurrentPassword!123'}]);
    assert.equal(await page.evaluate(()=>location.hash),'#tab-account');
    await page.locator('#loginOAuthMicrosoft [data-unbind="microsoft"]').waitFor();assert.match(await page.locator('#loginOAuthMicrosoft').textContent(),/b@contoso\.example/);
    assert.equal(await page.locator('#loginOAuthPassword').count(),0,'Nothing left to bind, no password field');
    page.once('dialog',dialog=>dialog.dismiss());await page.locator('[data-unbind="google"]').click();
    await page.waitForTimeout(100);assert.equal(calls.length,1,'Unbinding asks first');
    page.once('dialog',dialog=>{assert.match(dialog.message(),/Google 账号/);dialog.accept();});await page.locator('[data-unbind="google"]').click();
    await text(page,'loginOAuthStatus','已解除绑定 Google 账号。');
    assert.deepEqual(calls[1],['login-oauth.php',{action:'unbind',provider:'google'}]);
    await page.locator('#loginOAuthGoogle [data-bind="google"]').waitFor();assert.equal(state.bindings.length,1);
    await checks(page,label+' bound');await page.locator('#loginOAuthSection').screenshot({path:shot('bound')});
    assert.deepEqual(errors,[]);await page.close();}
   // a wrong password, the other results, a removed app, no apps at all
   {const {page,errors}=await accountPage(browser,{width,theme,providers:['microsoft'],bindings:[{provider:'google',email:'',created_at:'2026-12-01T02:03:04Z',last_used_at:'2026-12-02T02:03:04Z'}],bindError:'当前密码不正确。'});
    await page.goto(base+'/account?login_oauth=taken&provider=google#tab-account');
    await text(page,'loginOAuthStatus','这个 Google 账号已绑定本站的其他账号。');
    assert.match(await page.locator('#loginOAuthGoogle').textContent(),/OAuth 应用已移除，暂时不能用它登录/);
    assert.doesNotMatch(await page.locator('#loginOAuthGoogle').textContent(),/尚未使用/);
    await page.locator('[data-bind="microsoft"]').click();await page.locator('#loginOAuthBindDialog[open]').waitFor();
    await page.locator('#loginOAuthPassword').fill('Wrong!Password1');await page.click('#loginOAuthBindConfirm');
    await text(page,'loginOAuthBindStatus','当前密码不正确。');
    assert.equal(await page.isVisible('#loginOAuthBindDialog'),true,'Stays open to try again');assert.equal(await page.isEnabled('#loginOAuthBindConfirm'),true);
    await page.waitForFunction(()=>document.activeElement?.id==='loginOAuthPassword');
    await page.click('#loginOAuthBindClose');await page.locator('#loginOAuthBindDialog:not([open])').waitFor({state:'attached'});
    assert.equal(await page.locator('[data-bind="microsoft"]').isEnabled(),true);
    await checks(page,label+' removed app');await page.locator('#loginOAuthSection').screenshot({path:shot('removed')});
    await page.goto(base+'/account?login_oauth=expired&provider=microsoft#tab-account');await text(page,'loginOAuthStatus','绑定超时或已使用过');
    assert.deepEqual(errors,[]);await page.close();}
   {const {page,errors}=await accountPage(browser,{width,theme,providers:[],bindings:[]});
    await page.goto(base+'/account');await page.locator('#loginOAuthUnavailable').waitFor();
    assert.match(await page.textContent('#loginOAuthUnavailable'),/“系统设置 → 账户管理 → OAuth 应用”/,'Points to where the apps are set');
    assert.equal(await page.locator('#loginOAuthPassword').count(),0);assert.equal(await page.locator('[data-bind]').count(),0);
    await checks(page,label+' no apps');assert.deepEqual(errors,[]);await page.close();}
  }
  console.log('PASS: login buttons per provider, tab secret + ticket exchange, remember prompt and return page, refused ticket, unbound/denied/expired/failed results; 账号与安全 bind (password dialog: focus, empty, cancel, Escape, wrong password stays open; password, return status, query cleaned), unbind with confirmation, removed app, no apps; 1280/390/320 light/dark. Mock API only.');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
