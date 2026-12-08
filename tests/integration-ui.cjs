const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const width of [1280,390]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900},locale:'zh-CN'}),errors=[],posts=[];page.on('pageerror',e=>errors.push(e.message));
  await page.addInitScript((()=>{if(location.pathname!=='/login'&&!sessionStorage.getItem('qsl_admin_token'))sessionStorage.setItem('qsl_admin_token','fixture')})); // a signed-in administrator (admin pages need one)
  await page.route('**/api/**',async route=>{
   const req=route.request(),name=new URL(req.url()).pathname.split('/').pop();
   if(name==='site.php')return route.fulfill({json:{data:{site_name:'Test',wavelog_available:false,requests_available:false}}});
   if(name==='register.php'){
    if(req.method()==='POST'){posts.push(req.postDataJSON());return route.fulfill({status:201,json:{data:{status:'pending'}}});}
    return route.fulfill({json:{data:{registration_open:true}}});
   }
   if(name==='integration.php'){
    if(req.method()==='POST'){posts.push(req.postDataJSON());return route.fulfill({json:{data:{mode:req.postDataJSON().mode,configured:true}}});}
    return route.fulfill({json:{data:{mode:'own',configured:true,is_admin:true}}});
   }
   if(name==='wavelog.php')return route.fulfill({status:404,json:{error:'未配置'}});
   return route.fulfill({json:{data:[]}});
  });
  await page.goto('http://127.0.0.1:8090/register');
  await page.locator('[name=username]').fill('fixture_member');await page.locator('[name=callsign]').fill('TEST1');await page.locator('[name=password]').fill('FixturePassword!123');await page.locator('[name=confirmation]').fill('FixturePassword!123');
  assert.equal(await page.locator('[name=wl_host]').isVisible(),false);
  await page.locator('[name=wl_mode]').selectOption('requested');assert.ok(await page.getByText('请联系主管理员授权可用台站；授权前不开放相关功能。').isVisible());
  await page.locator('[name=wl_mode]').selectOption('own');await page.locator('[name=wl_site_url]').fill('https://wavelog.example.test');await page.locator('[name=wl_token]').fill('wl2_fixture_secret');await page.locator('[name=wl_host]').fill('db.example.test');await page.locator('[name=wl_database]').fill('wavelog');await page.locator('[name=wl_username]').fill('fixture');await page.locator('[name=wl_password]').fill('PrivateFixture!');await page.locator('[name=wl_station_ids]').fill('1,2');
  await page.locator('#registerForm button[type=submit]').click();await page.waitForFunction(()=>document.getElementById('registerStatus').textContent.includes('等待管理员审核'));
  assert.equal(posts.at(-1).wavelog.mode,'own');assert.equal(posts.at(-1).wavelog.password,'PrivateFixture!');assert.equal(posts.at(-1).wl_password,undefined);assert.equal(await page.locator('[name=wl_password]').inputValue(),'');
  await page.goto('http://127.0.0.1:8090/integration?owner=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');await page.waitForFunction(()=>document.getElementById('integrationFields')?.disabled===false);
  assert.equal(await page.locator('[name=wl_token]').inputValue(),'');assert.equal(await page.locator('[name=wl_password]').inputValue(),'');assert.ok((await page.locator('#integrationState').textContent()).includes('原凭据不回显'));
  await page.locator('[name=wl_mode]').selectOption('requested');await page.locator('#integrationConfirm').check();await page.locator('#integrationForm button[type=submit]').click();await page.waitForFunction(()=>document.getElementById('integrationStatus').textContent==='配置已保存');assert.equal(posts.at(-1).owner,'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');assert.equal(posts.at(-1).confirm_replace,true);
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-integration-${width}.png`),fullPage:true});assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
  // the log page (Vue) shows a notice instead of the log, and the navigation drops the unconfigured features
  await page.goto('http://127.0.0.1:8090/wavelog');await page.waitForFunction(()=>window.QSL_FEATURES?.wavelog_available===false);
  await page.locator('#featureUnavailable').waitFor();assert.equal(await page.locator('#wlFilter').count(),0);
  assert.equal(await page.locator('#siteNavigation a[href^="/request"]').count(),0);assert.equal(await page.locator('#siteNavigation a[href="/wavelog"]').count(),0);
  assert.deepEqual(errors,[]);await page.close();
 }
 console.log('PASS: registration own/shared/deferred configuration, credential fields cleared, root write-only settings, replacement confirmation, unconfigured features hidden, desktop/mobile. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1});
