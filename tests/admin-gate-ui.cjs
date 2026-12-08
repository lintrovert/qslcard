// Admin pages without a valid sign-in: nothing of the admin interface is ever visible (the page stays hidden while
// <html data-signin="checking">), the sign-in page opens at once and the page is remembered for after sign-in. A valid sign-in shows the page; a token-only install still
// shows it (to ask for the token); an unreachable site API also sends a visitor without sign-in to the sign-in page.
// Mock APIs only.
const assert=require('node:assert/strict'),path=require('node:path');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
const base='http://127.0.0.1:8090';
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});
try{
 // records in sessionStorage (kept across the redirect) whether the admin navigation was ever visible in this tab
 const watch=()=>{new MutationObserver(()=>{const nav=document.getElementById('siteNavigation');if(nav&&document.documentElement.dataset.signin!=='checking'&&getComputedStyle(document.getElementById('app')).visibility!=='hidden')sessionStorage.setItem('qsl_test_nav_seen','1')}).observe(document,{childList:true,subtree:true,attributes:true});};
 const open=async({token,site,session,path:p='/shipments?filter=pending'})=>{
  const page=await browser.newPage({locale:'zh-CN'}),errors=[];page.on('pageerror',e=>errors.push(e.message));
  await page.addInitScript(watch);
  if(token)await page.addInitScript(t=>{if(location.pathname!=='/login')sessionStorage.setItem('qsl_admin_token',t)},token);
  await page.route('**/api/**',route=>{
   const url=new URL(route.request().url());
   if(url.pathname.endsWith('site.php')){
    if(url.searchParams.get('session')==='1')return session==='ok'?route.fulfill({json:{data:{site_name:'T',authenticated:true,account_login:true}}}):route.fulfill({status:401,json:{error:'请先登录管理员账号。'}});
    return site==='down'?route.fulfill({status:503,json:{error:'平台账号服务暂不可用。'}}):route.fulfill({json:{data:{site_name:'T',account_login:site!=='token'}}});
   }
   return route.fulfill({json:{data:{cards:[],total:0}}});
  });
  await page.goto(base+p);
  return {page,errors};
 };
 const toLogin=async c=>{
  await c.page.waitForURL(u=>new URL(u).pathname==='/login');
  assert.equal(await c.page.evaluate(()=>sessionStorage.getItem('qsl_test_nav_seen')),null,'Admin navigation never visible');
  assert.equal(await c.page.evaluate(()=>sessionStorage.getItem('qsl_login_return')),'shipments?filter=pending','Page remembered for after sign-in');
  assert.equal(await c.page.evaluate(()=>sessionStorage.getItem('qsl_admin_token')),null,'Rejected sign-in cleared');
  assert.deepEqual(c.errors,[]);await c.page.close();
 };
 await toLogin(await open({site:'account'}));                                  // no sign-in
 await toLogin(await open({site:'account',token:'a'.repeat(64),session:'401'})); // expired / revoked sign-in
 await toLogin(await open({site:'down'}));                                      // site API unreachable, no sign-in
 const ok=await open({site:'account',token:'b'.repeat(64),session:'ok'});       // valid sign-in
 await ok.page.locator('#siteNavigation').waitFor({state:'visible'});assert.equal(new URL(ok.page.url()).pathname,'/shipments');assert.equal(await ok.page.evaluate(()=>document.documentElement.dataset.signin),undefined,'Shown once confirmed');assert.deepEqual(ok.errors,[]);await ok.page.close();
 const tok=await open({site:'token'});                                          // token-only install: shown, asks on use
 tok.page.on('dialog',d=>d.dismiss());await tok.page.locator('#siteNavigation').waitFor({state:'visible'});assert.equal(new URL(tok.page.url()).pathname,'/shipments');await tok.page.close();
 console.log('PASS: admin pages without a valid sign-in (none, rejected, site API down) open the sign-in page with nothing of the admin interface rendered and the page remembered; a valid sign-in and a token-only install show the page. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
