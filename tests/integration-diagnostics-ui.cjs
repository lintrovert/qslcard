const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const width of [1280,390]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:950},locale:'zh-CN'}),errors=[],posts=[];
  await page.addInitScript((()=>{if(location.pathname!=='/login'&&!sessionStorage.getItem('qsl_admin_token'))sessionStorage.setItem('qsl_admin_token','fixture')})); // a signed-in administrator (admin pages need one)
  let configured=true,failure=false,release;
  page.on('pageerror',e=>errors.push(e.message));
  await page.route('**/api/**',async route=>{
   const req=route.request(),endpoint=new URL(req.url()).pathname.split('/').pop();
   if(endpoint==='site.php')return route.fulfill({json:{data:{site_name:'QSL Test',wavelog_available:configured,requests_available:configured}}});
   if(endpoint==='sync.php')return route.fulfill({json:{data:{enabled:true,changed:false,version:1,error:null,synced_at:null}}});   // background Wavelog sync (lib/sync.ts)
   if(endpoint!=='integration.php')throw new Error('Unexpected API request: '+endpoint);
   if(req.method()==='GET')return route.fulfill({json:{data:{mode:configured?'own':'none',configured,is_admin:true}}});
   const input=req.postDataJSON();posts.push(input);assert.equal(input.action,'test','Connection test must not save or export');
   await new Promise(resolve=>{release=resolve;});
   if(failure)return route.fulfill({status:429,json:{error:'请求过于频繁，请稍后重试。'}});
   return route.fulfill({json:{data:{ok:false,source:input.source,checks:[
    {id:'database',label:'数据库连接',status:'pass',code:'DB_CONNECTED',message:'已成功连接数据库。'},
    {id:'api_qso',label:'API QSO 读取',status:'fail',code:'API_HTTP_403',message:'API 权限不足，请检查 qso:read 权限。 <img src=x onerror=alert(1)>'},
    {id:'database_tls',label:'数据库传输加密',status:'warn',code:'DB_TLS_INACTIVE',message:'当前数据库连接未启用 TLS。'},
    {id:'write_permissions',label:'写入权限',status:'skip',code:'READ_ONLY_TEST',message:'未执行 INSERT / UPDATE，不代表已验证写入权限。'}
   ]}}});
  });
  await page.goto('http://127.0.0.1:8090/account#tab-wavelog');   // Wavelog 配置 is a 用户设置 tab
  await page.waitForFunction(()=>document.getElementById('integrationFields')?.disabled===false);
  await page.locator('#integrationTestSaved').click();await page.waitForFunction(()=>document.getElementById('integrationStatus').textContent==='正在测试连接');
  assert.ok(await page.locator('#integrationTestSaved').isDisabled());assert.ok(await page.locator('#integrationTestDraft').isDisabled());assert.ok(await page.locator('#integrationForm button[type=submit]').isDisabled());
  while(!release)await new Promise(r=>setTimeout(r,10));release();release=null;
  await page.waitForFunction(()=>!document.getElementById('integrationTestResults').hidden);
  assert.equal(posts.length,1);assert.deepEqual(posts[0],{action:'test',source:'saved'});
  assert.equal(await page.locator('#integrationTestChecks li').count(),4);assert.equal(await page.locator('#integrationTestChecks img').count(),0);
  for(const state of ['pass','fail','warn','skip'])assert.equal(await page.locator('.connection-check-state.'+state).count(),1);
  assert.match(await page.locator('#integrationTestChecks').textContent(),/API_HTTP_403/);
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-diagnostics-${width}.png`),fullPage:true});
  await page.locator('[name=wl_mode]').selectOption('own');
  await page.locator('#integrationTestDraft').click();assert.equal(posts.length,1,'Incomplete draft should not request');
  for(const [name,value] of Object.entries({site_url:'https://wavelog.example.test',token:'wl2_fixture_secret',host:'db.example.test',database:'wavelog',username:'fixture',password:'FixtureSecret!',station_ids:'1,2'}))await page.locator(`[name=wl_${name}]`).fill(value);
  assert.equal(await page.locator('#integrationConfirm').isChecked(),false);
  assert.equal(await page.locator('#integrationTestResults').isVisible(),false,'Editing clears stale test result');
  await page.locator('#integrationTestDraft').click();while(!release)await new Promise(r=>setTimeout(r,10));release();release=null;
  await page.waitForFunction(()=>!document.getElementById('integrationTestResults').hidden);
  assert.equal(posts.at(-1).source,'draft');assert.equal(posts.at(-1).password,'FixtureSecret!');assert.equal(posts.at(-1).confirm_replace,undefined);
  assert.equal(await page.locator('[name=wl_password]').inputValue(),'FixtureSecret!','Testing preserves draft');
  assert.equal(await page.locator('#integrationTestHeading').textContent(),'当前填写的测试结果');
  failure=true;await page.locator('#integrationTestSaved').click();while(!release)await new Promise(r=>setTimeout(r,10));release();release=null;
  await page.waitForFunction(()=>document.getElementById('integrationStatus').textContent.includes('请求过于频繁'));
  assert.equal(await page.locator('#integrationTestResults').isVisible(),false);assert.equal(await page.locator('#integrationTestSaved').isDisabled(),false);
  configured=false;await page.reload();await page.waitForFunction(()=>document.getElementById('integrationFields')?.disabled===false);assert.ok(await page.locator('#integrationTestSaved').isDisabled());
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));assert.deepEqual(errors,[]);await page.close();
 }
 console.log('PASS: desktop/mobile saved and draft tests, no saves, no confirmation requirement, loading lock, detailed safe rendering, stale-result clearing, rate-limit recovery, disabled unconfigured state. Mock APIs only.');
 if(process.env.QSL_TEST_LIVE_DIAGNOSTICS==='1'){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width:1280,height:1000},locale:'zh-CN'});
  if(process.env.QSL_TEST_ADMIN_TOKEN)await page.addInitScript(token=>sessionStorage.setItem('qsl_admin_token',token),process.env.QSL_TEST_ADMIN_TOKEN);
  await page.route('**/api/**',route=>{const req=route.request();if(req.method()==='GET')return route.continue();assert.ok(req.url().includes('/integration.php'));assert.deepEqual(req.postDataJSON(),{action:'test',source:'saved'});return route.continue();});
  await page.goto('http://127.0.0.1:8090/account#tab-wavelog');await page.waitForFunction(()=>document.getElementById('integrationTestSaved')?.disabled===false);
  await page.locator('#integrationTestSaved').click();await page.waitForFunction(()=>!document.getElementById('integrationTestResults').hidden,{},{timeout:60000});
  assert.equal(await page.locator('#integrationTestChecks li').count(),11);assert.equal(await page.locator('.connection-check-state.fail').count(),0);
  assert.match(await page.locator('#integrationTestChecks').textContent(),/READ_ONLY_TEST/);
  await page.screenshot({path:path.join(os.tmpdir(),'qsl-diagnostics-live.png'),fullPage:true});
  console.log('PASS: live saved encrypted credentials, 11 checks, no failed checks, no remote writes or config saves.');await page.close();
 }
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1});
