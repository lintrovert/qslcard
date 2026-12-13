// Mailbox presets and account sign-in (OAuth) on both settings pages (mocked APIs):
// 系统设置 → 发信服务器 — the provider picker locks a preset's server and sends as the account; OAuth needs an app, set in
// 系统设置 → 账户管理 → OAuth 应用 (not on the mail tab; its link goes there): the card (return address to copy, guides,
// write-only secrets, saved payload) makes it available, and back on the mail tab the unsaved choice can sign in; signing
// in leaves for the provider and comes back (status line, query removed, mailbox turned on), saved as OAuth; an
// expired sign-in asks to sign in again; disconnecting warns and switches the mailbox off; a failed return says so.
// 用户设置 → 邮件 — members see only the providers the system administrator opened, no apps card, sign in to Outlook.com
// and save it as their own mailbox. 1280 / 390 / 320 px, light and dark.
const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
const base='http://127.0.0.1:8090',tenant='d'.repeat(32),redirect='https://qsl.example.test/api/mail-oauth.php';
const blankApps=()=>({google:{client_id:'',secret_set:false},microsoft:{client_id:'',secret_set:false}});

async function open(browser,{width,theme,member}){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:1000},colorScheme:theme,permissions:['clipboard-read','clipboard-write']});
  const errors=[],calls=[];
  const site={provider:'custom',auth_type:'password',enabled:false,transport:'smtp',host:'smtp.site.example',port:465,encryption:'ssl',auth:true,username:'site@site.example',from_address:'site@site.example',from_name:'Station',reply_to:'',timeout:15,password_set:true};
  const oauth={available:[],account:null,apps:blankApps(),redirect_uri:redirect};
  const own={member:true,site_ready:true,mode:'site',settings:null,oauth:{available:['microsoft'],account:null}};
  page.on('pageerror',e=>errors.push(e.message));
  await page.addInitScript(theme=>{localStorage.setItem('qsl_theme',theme);localStorage.setItem('qsl_language','zh');sessionStorage.setItem('qsl_admin_token','fixture');},theme);
  await page.route('**/api/**',async route=>{
    const req=route.request(),name=new URL(req.url()).pathname.split('/').pop(),method=req.method(),json=data=>route.fulfill({json:{data}});
    const body=method==='GET'?null:req.postDataJSON();if(body)calls.push([name,body]);
    if(name==='site.php')return json({site_name:'QSL Test',account_login:true,tenant_id:member?tenant:null,wavelog_available:false});
    if(name==='mail-settings.php'){
      if(member)return route.fulfill({status:403,json:{error:'仅系统管理员可操作。'}});
      if(method==='PUT')Object.assign(site,body,{password:undefined,password_set:body.auth_type==='password'},body.auth_type==='oauth'?{username:oauth.account.email,from_address:oauth.account.email}:{});
      return json({...site,oauth:{...oauth,apps:structuredClone(oauth.apps)}});
    }
    if(name==='account-mail.php'){
      if(!member)return json({member:false,site_ready:true});
      if(method==='PUT'){
        if(body.mode==='site')Object.assign(own,{mode:'site',settings:null});
        else Object.assign(own,{mode:'own',settings:{provider:body.provider,auth_type:body.auth_type,host:body.host,port:body.port,encryption:body.encryption,username:body.auth_type==='oauth'?own.oauth.account.email:body.username,from_name:body.from_name,password_set:body.auth_type==='password'}});
      }
      return json(own);
    }
    if(name==='mail-oauth.php'){
      const box=member?own.oauth:oauth;
      if(body.action==='apps'){
        for(const key of ['google','microsoft']){const app=body[key];oauth.apps[key]=app.client_id?{client_id:app.client_id,secret_set:!!app.client_secret||oauth.apps[key].secret_set}:{client_id:'',secret_set:false};}
        oauth.available=['google','microsoft'].filter(k=>oauth.apps[k].client_id);return json({...oauth,apps:structuredClone(oauth.apps)});
      }
      if(body.action==='start'){
        // the provider would sign in and send the browser back here
        box.account={provider:body.mailbox==='gmail'?'google':'microsoft',email:member?'member@outlook.com':'site.owner@gmail.com',status:'ok'};
        return json({url:`${base}/${member?'account':'system'}?mail_oauth=connected&mailbox=${body.mailbox}#tab-mail`});
      }
      if(body.action==='disconnect'){
        box.account=null;if(member)Object.assign(own,{mode:'site',settings:null});else Object.assign(site,{enabled:false,auth_type:'password',username:'',password_set:false});
        return json({disconnected:true});
      }
    }
    if(name==='receipt-alerts.php')return json({enabled:false,include_message:true,recipient:{ready:true,email:'me@example.test'}});
    return json({});
  });
  return {page,errors,calls,site,oauth,own};
}
const checks=async(page,label)=>{
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true,label+': no sideways scrolling');
  const ids=await page.locator('[id]').evaluateAll(els=>els.map(e=>e.id));assert.equal(new Set(ids).size,ids.length,label+': no duplicate ids');
};
const status=(page,id,text)=>page.waitForFunction(([id,text])=>document.getElementById(id)?.textContent.includes(text),[id,text]);

(async()=>{
 const browser=await chromium.launch({headless:true,channel:'chrome'});
 try{
  for(const theme of ['light','dark'])for(const width of [1280,390,320]){
   const shot=name=>path.join(os.tmpdir(),`qsl-mail-oauth-${name}-${theme}-${width}.png`);
   // ---- 系统设置 → 发信服务器
   {const {page,errors,calls,oauth}=await open(browser,{width,theme,member:false});
    await page.goto(base+'/system#tab-mail');await page.waitForFunction(()=>document.getElementById('mailServerFields')?.disabled===false);
    assert.equal(await page.inputValue('#mailProvider'),'custom');assert.equal(await page.getAttribute('#mailHost','readonly'),null,'Custom server editable');
    assert.equal(await page.locator('#mailOAuthAppsSection').count(),0,'The apps are not on the mail tab');
    assert.match(await page.textContent('#mailOAuthAppsNote'),/OAuth 应用在“账户管理”中设置，和账号登录共用/);
    assert.match(await page.textContent('#tab-users-button'),/账户管理/);
    // a preset locks the server and sends as the account
    await page.selectOption('#mailProvider','gmail');
    assert.equal(await page.inputValue('#mailHost'),'smtp.gmail.com');assert.equal(await page.getAttribute('#mailHost','readonly'),'');assert.equal(await page.inputValue('#mailPort'),'465');
    assert.equal(await page.isChecked('#mailAuthPassword'),true,'Password while no Google app');
    await page.fill('#mailUsername','me@gmail.com');assert.equal(await page.inputValue('#mailFromAddress'),'me@gmail.com');assert.equal(await page.getAttribute('#mailFromAddress','readonly'),'');
    await page.click('label:has(#mailAuthOauth)');
    assert.match(await page.textContent('#mailOAuthMissing'),/请先在“系统设置 → 账户管理 → OAuth 应用”中填写 Google 的客户端 ID/);assert.equal(await page.locator('#mailPassword').count(),0,'No password box with OAuth');
    // the OAuth app: 账户管理, reached from the missing-app line
    await page.click('#mailOAuthAppsLink');await page.waitForFunction(()=>location.hash==='#tab-users');
    await page.locator('#mailOAuthAppsSection').waitFor();assert.equal(await page.isVisible('#mailServerSection'),false,'Mail tab hidden');
    assert.equal(await page.inputValue('#mailOAuthRedirect'),redirect);
    assert.match(await page.textContent('#mailOAuthGoogleApp'),/未设置/);assert.match(await page.textContent('#mailOAuthMicrosoftApp'),/未设置/);
    assert.match(await page.textContent('#mailOAuthGoogleGuide'),/Gmail API/);assert.match(await page.textContent('#mailOAuthMicrosoftGuide'),/SMTP\.Send/);
    assert.match(await page.textContent('#mailOAuthGoogleGuide'),/openid 和 email（登录）/);
    await page.fill('#mailOAuthGoogleId','google-client.apps');await page.fill('#mailOAuthGoogleSecret','g-secret');await page.click('#mailOAuthAppsSave');
    await status(page,'mailOAuthAppsStatus','OAuth 应用已保存。');
    assert.deepEqual(calls.at(-1),['mail-oauth.php',{action:'apps',google:{client_id:'google-client.apps',client_secret:'g-secret'},microsoft:{client_id:'',client_secret:''}}]);
    assert.match(await page.textContent('#mailOAuthGoogleApp'),/已设置/);assert.equal(await page.inputValue('#mailOAuthGoogleSecret'),'','Secret not kept on the page');
    await page.click('#mailOAuthCopy');await status(page,'mailOAuthCopy','已复制');
    assert.equal(await page.evaluate(()=>navigator.clipboard.readText()),redirect);
    if(width===1280)await page.screenshot({path:shot('apps'),fullPage:true});
    await checks(page,'apps');
    // back on the mail tab, the unsaved Gmail choice can now sign in
    await page.click('#tab-mail-button');await page.locator('#mailOAuthAccount').waitFor();
    assert.equal(await page.inputValue('#mailProvider'),'gmail');assert.equal(await page.isChecked('#mailAuthOauth'),true,'Unsaved choice kept');
    assert.equal((await page.textContent('#mailOAuthAccount')).trim(),'尚未授权。');assert.match(await page.textContent('#mailOAuthStart'),/使用 Google 账号授权/);
    // signing in: off to Google and back
    await Promise.all([page.waitForURL(/mail_oauth=connected/),page.click('#mailOAuthStart')]);
    assert.deepEqual(calls.at(-1),['mail-oauth.php',{action:'start',mailbox:'gmail',target:'site'}]);
    await status(page,'mailServerStatus','已授权 site.owner@gmail.com，保存后生效。');
    await page.waitForFunction(()=>location.search==='');assert.equal(await page.evaluate(()=>location.hash),'#tab-mail');
    assert.equal(await page.inputValue('#mailProvider'),'gmail');assert.equal(await page.isChecked('#mailAuthOauth'),true);assert.equal(await page.isChecked('#mailEnabled'),true,'Mailbox turned on');
    assert.match(await page.textContent('#mailOAuthAccount'),/已授权：\s*site\.owner@gmail\.com/);assert.equal(await page.inputValue('#mailFromAddress'),'site.owner@gmail.com');
    assert.match(await page.textContent('#mailOAuthStart'),/重新授权/);
    await page.click('#mailServerSave');await status(page,'mailServerStatus','发信设置已保存并生效。');
    const put=calls.filter(c=>c[0]==='mail-settings.php').at(-1)[1];
    assert.deepEqual([put.enabled,put.provider,put.auth_type,put.host,put.port,put.encryption,put.from_address,put.password],[true,'gmail','oauth','smtp.gmail.com',465,'ssl','site.owner@gmail.com','']);
    await page.locator('#mailServerSection').scrollIntoViewIfNeeded();await page.screenshot({path:shot('site'),fullPage:true});
    await checks(page,'site connected');
    // expired: sign in again
    oauth.account.status='expired';await page.reload();await page.waitForFunction(()=>document.getElementById('mailServerFields')?.disabled===false);
    assert.match(await page.textContent('#mailOAuthAccount'),/site\.owner@gmail\.com 的授权已失效，请重新授权。/);assert.match(await page.textContent('#mailOAuthStart'),/重新授权/);
    // disconnecting warns, then the mailbox is off
    let warning='';page.once('dialog',d=>{warning=d.message();d.accept();});
    await page.click('#mailOAuthDisconnect');await status(page,'mailServerStatus','已解除授权。');
    assert.match(warning,/全站邮件将停止发送/);assert.deepEqual(calls.at(-1),['mail-oauth.php',{action:'disconnect',target:'site'}]);
    await page.waitForFunction(()=>document.getElementById('mailEnabled')?.checked===false);assert.equal(await page.isChecked('#mailAuthPassword'),true);
    // a failed return, Outlook.com: OAuth only, its app missing
    await page.goto(base+'/system?mail_oauth=failed&mailbox=outlook#tab-mail');await status(page,'mailServerStatus','授权没有完成');
    assert.equal(await page.inputValue('#mailProvider'),'outlook');assert.equal(await page.locator('#mailAuthPassword').count(),0,'Outlook.com: no password choice');
    assert.match(await page.textContent('#mailOAuthMissing'),/Microsoft 的客户端 ID/);assert.equal(await page.isChecked('#mailEnabled'),false,'A failed sign-in turns nothing on');
    assert.equal(await page.evaluate(()=>getComputedStyle(document.getElementById('mailServerStatus')).color)!==await page.evaluate(()=>getComputedStyle(document.body).color),true,'Failure shown as an error');
    assert.deepEqual(errors,[]);await page.close();}

   // ---- 用户设置 → 邮件 (member)
   {const {page,errors,calls}=await open(browser,{width,theme,member:true});
    await page.goto(base+'/account#tab-mail');await page.waitForFunction(()=>document.getElementById('mailboxFields')?.disabled===false);
    await page.click('label:has(#mailboxOwn)');await page.selectOption('#mailboxProvider','outlook');
    assert.equal((await page.textContent('#mailboxOAuthAccount')).trim(),'尚未授权。');assert.match(await page.textContent('#mailboxOAuthStart'),/使用 Microsoft 账号授权/);
    assert.equal(await page.locator('#mailOAuthAppsSection').count(),0,'No apps card for members');
    await page.selectOption('#mailboxProvider','gmail');assert.equal(await page.isChecked('#mailboxAuthPassword'),true,'Google not opened: password');
    await page.click('label:has(#mailboxAuthOauth)');assert.match(await page.textContent('#mailboxOAuthMissing'),/系统管理员尚未开放 Google 账号授权/);
    await page.selectOption('#mailboxProvider','office365');assert.equal(await page.isChecked('#mailboxAuthOauth'),true,'Microsoft opened: sign-in first');
    await page.selectOption('#mailboxProvider','outlook');
    await Promise.all([page.waitForURL(/mail_oauth=connected/),page.click('#mailboxOAuthStart')]);
    assert.deepEqual(calls.at(-1),['mail-oauth.php',{action:'start',mailbox:'outlook',target:'own'}]);
    await status(page,'mailboxStatus','已授权 member@outlook.com，保存后生效。');await page.waitForFunction(()=>location.search==='');
    assert.equal(await page.isChecked('#mailboxOwn'),true);assert.equal(await page.inputValue('#mailboxProvider'),'outlook');
    await page.fill('#mailboxFromName','VR2ABC');await page.click('#mailboxSave');await status(page,'mailboxStatus','发信邮箱已保存');
    assert.deepEqual(calls.at(-1),['account-mail.php',{mode:'own',provider:'outlook',auth_type:'oauth',host:'smtp-mail.outlook.com',port:587,encryption:'tls',username:'',password:'',from_name:'VR2ABC'}]);
    assert.match(await page.textContent('#mailboxOAuthAccount'),/member@outlook\.com/);
    await page.screenshot({path:shot('member'),fullPage:true});await checks(page,'member connected');
    let warning='';page.once('dialog',d=>{warning=d.message();d.accept();});
    await page.click('#mailboxOAuthDisconnect');await status(page,'mailboxStatus','已解除授权。');
    assert.match(warning,/改由全站邮箱发出/);await page.waitForFunction(()=>document.getElementById('mailboxSite')?.checked===true);
    assert.deepEqual(errors,[]);await page.close();}
  }
  console.log('PASS: 系统设置 → 发信服务器 (preset locks the server and sends as the account, OAuth needs an app, no apps card on the mail tab, link to 账户管理 whose OAuth 应用 card has return address copy / guides / write-only secret and makes the unsaved choice usable back on the mail tab, sign-in round trip with status and cleaned address, saved as OAuth, expired, disconnect warning, failed return) and 用户设置 → 邮件 (only opened providers, no apps card, Outlook.com sign-in saved as own mailbox, disconnect), 1280 / 390 / 320 light and dark. Mock APIs only.');
 }finally{await browser.close()}
})().catch(e=>{console.error(e);process.exit(1)});
