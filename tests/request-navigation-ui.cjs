const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
// Request page (Vue visitor shell): guests get an administrator sign-in that returns to this station's form; a
// verified member gets a way back home instead. The public station data never receives the member's token, and the
// sign-in page only returns to known addresses. Mock APIs only.
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'chrome'});
 const owner='a'.repeat(32),viewer='b'.repeat(32),base='http://127.0.0.1:8090/';
 try{
  for(const width of [1280,390,320]){
   const context=await browser.newContext({locale:'zh-CN',viewport:{width,height:950}}),page=await context.newPage(),errors=[];
   let sessionStatus=200,sessionCalls=0;const posts=[];
   page.on('pageerror',e=>errors.push(e.message));
   await page.route('**/api/**',async route=>{
    const req=route.request(),url=new URL(req.url()),token=req.headers()['x-admin-token'];
    if(url.pathname.endsWith('/login-oauth.php'))return route.fulfill({json:{data:{providers:[]}}}); // the sign-in page's Google / Microsoft buttons (none set up)
    if(req.method()!=='GET'){posts.push(url.pathname);assert.ok(url.pathname.endsWith('/auth.php'),'No mail or application POST');return route.fulfill({json:{data:{token:'viewer-fixture'}}});}
    if(url.pathname.endsWith('/site.php')){
     if(url.searchParams.get('session')==='1'){
      sessionCalls++;assert.equal(token,'viewer-fixture');assert.equal(url.searchParams.has('tenant'),false);
      return route.fulfill({status:sessionStatus,json:sessionStatus===200?{data:{authenticated:true,tenant_id:viewer,account_login:true}}:{error:'x'}});
     }
     if(new URL(req.frame().url()).pathname!=='/')assert.ok(!token,'Public site must not receive viewer credentials'); // '/' is the member's own records page
     return route.fulfill({json:{data:{authenticated:false,site_name:'Owner A',tenant_id:owner,account_login:true}}});
    }
    assert.ok(url.pathname.endsWith('/oqrs.php'));assert.ok(!token,'Public application must not receive viewer credentials');
    // the station picker's list is for the whole site (no station), everything else for this station
    if(url.searchParams.get('action')==='directory'){assert.equal(url.searchParams.get('tenant'),null);return route.fulfill({json:{data:{stations:[{callsign:'OWNER'}]}}});}
    assert.equal(url.searchParams.get('tenant'),owner);
    return route.fulfill({json:{data:{stations:[{station_id:1,station_callsign:'OWNER'}],bands:['20m']}}});
   });
   const url=base+'request?tenant='+owner;
   await page.goto(url);await page.locator('#requestAdminLogin').waitFor();
   assert.equal(sessionCalls,0,'Guests are not checked');assert.equal(await page.locator('#siteNavigation').count(),0);
   assert.equal(new URL(await page.locator('#requestAdminLogin').getAttribute('href'),base).searchParams.get('return'),'request?tenant='+owner);
   assert.equal(await page.locator('#requestAdminBack').count(),0);
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
   await page.screenshot({path:path.join(os.tmpdir(),`qsl-request-guest-${width}.png`),fullPage:true});
   await page.locator('#requestAdminLogin').click();await page.locator('#username').fill('fixture');await page.locator('#password').fill('FixturePassword!');await page.locator('#loginForm button[type=submit]').click();
   await page.locator('#rememberNo').click(); // sign-in asks whether to save it
   await page.waitForURL(url);await page.locator('#requestAdminBack').waitFor();
   assert.equal(await page.locator('#requestAdminLogin').count(),0);assert.equal(await page.locator('#requestAdminBack').getAttribute('href'),'/');
   assert.equal(await page.locator('.app-header [data-site-name]').textContent(),'Owner A','Station name stays the owner\'s');
   await page.locator('#oqrsManual').click(); // the full form (QSO not in the log)
   await page.waitForFunction(()=>document.getElementById('oqrsFields')?.disabled===false);
   await page.locator('#oqrsCallsign').fill('TEST1');
   await page.locator('#oqrsLanguage').selectOption('en'); // the request page picks its language inside the form
   assert.equal(await page.locator('#oqrsCallsign').inputValue(),'TEST1');
   await page.screenshot({path:path.join(os.tmpdir(),`qsl-request-member-${width}.png`),fullPage:true});
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
   for(const status of [401,403,503]){
    sessionStatus=status;await page.reload();await page.locator('#requestAdminLogin').waitFor();
    assert.equal(await page.locator('#requestAdminBack').count(),0,`session ${status} counts as a guest`);
   }
   sessionStatus=200;
   for(const target of ['https://example.test','//example.test','request?tenant=bad','request?tenant='+owner+'&next=https://example.test']){
    await page.goto(base+'login?return='+encodeURIComponent(target));await page.locator('#username').fill('fixture');await page.locator('#password').fill('FixturePassword!');await page.locator('#loginForm button[type=submit]').click();await page.locator('#rememberNo').click();await page.waitForURL(base);
   }
   assert.deepEqual(errors,[]);assert.equal(posts.length,5);await context.close();
  }
  console.log('PASS: request page guest sign-in entry with tenant return, verified member home link, expired/banned/error sessions as guests, no token to public endpoints, language/form preservation, safe redirects, 1280/390/320. Mock APIs only.');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
