const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'chrome'});
 try{
  for(const width of [1440,390,320])for(const theme of ['light','dark']){
   const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:1000},locale:'zh-CN',colorScheme:theme}),errors=[],posted=[];let accepted=false;
   page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>accepted?d.accept():d.dismiss());
   await page.route('**/api/**',async route=>{
    const url=new URL(route.request().url());
    if(url.pathname.endsWith('site.php'))return route.fulfill({json:{data:{site_name:'Fixture',account_login:false}}});
    if(route.request().method()==='GET')return route.fulfill({json:{data:{stations:[{station_id:1,station_callsign:'TESTOWNER'}],bands:['2190m','160m','80m','40m','20m','2m','70cm','SAT'],eqsl_enabled:true}}});
    const body=route.request().postDataJSON();posted.push({action:url.searchParams.get('action'),body});
    if(url.searchParams.get('action')==='match')return route.fulfill({json:{data:{matched:true,timezone:'UTC+8',utc:'2026-10-30 16:10:00',log_utc:'2026-10-30 16:10:00'}}});
    return route.fulfill({json:{data:{accepted:true}}});
   });
   await page.goto('http://127.0.0.1:8090/request');await page.locator('#oqrsManual').click();await page.waitForFunction(()=>document.getElementById('oqrsFields')?.disabled===false);
   await page.locator('#oqrsDateTimeYear').pressSequentially('202610310010');assert.equal(await page.locator('#oqrsDate').inputValue(),'2026-10-31');assert.equal(await page.locator('#oqrsTime').inputValue(),'00:10');
   await page.locator('#oqrsDateTimeYear').fill('202602302246');assert.equal(await page.locator('#oqrsDate').inputValue(),'');
   await page.locator('#oqrsDateTimeYear').fill('202610310010');
   await page.locator('#oqrsFrequency').fill('7.076');await page.locator('#oqrsUseBand').check();assert.ok(await page.locator('#oqrsFrequency').isDisabled());assert.ok(!(await page.locator('#oqrsFrequency').isVisible()));await page.locator('#oqrsBand').selectOption('40m');
   await page.locator('#oqrsUseFrequency').check();assert.equal(await page.locator('#oqrsFrequency').inputValue(),'7.076');assert.ok(await page.locator('#oqrsBand').isDisabled());
   await page.locator('#oqrsUseBand').check();assert.equal(await page.locator('#oqrsBand').inputValue(),'40m');
   await page.locator('#oqrsCallsign').fill('TEST1');await page.locator('#oqrsMode').fill('FT8');await page.locator('#oqrsRoute').selectOption('B');
   await page.locator('#oqrsSubmit').click();await page.waitForFunction(()=>document.getElementById('oqrsStatus').textContent.includes('已取消'));assert.equal(posted.length,1);assert.equal(posted[0].body.band,'40m');assert.ok(!Object.hasOwn(posted[0].body,'frequency'));
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));await page.screenshot({path:path.join(os.tmpdir(),`qsl-request-input-${width}-${theme}.png`),fullPage:true});
   accepted=true;await page.locator('#oqrsSubmit').click();await page.waitForFunction(()=>document.getElementById('oqrsStatus').textContent.includes('申请已提交'));assert.equal(posted[2].body.confirmed_utc,'2026-10-30 16:10:00');assert.equal(posted[2].body.band,'40m');assert.ok(await page.locator('#oqrsUseFrequency').isChecked());assert.equal(await page.locator('#oqrsDate').inputValue(),'');assert.equal(await page.locator('#oqrsDateTimeYear').inputValue(),'');
   assert.deepEqual(errors,[]);await page.close();
  }
  console.log('PASS: combined contact datetime, invalid date blocking, frequency/band switch preserves input and excludes inactive field, UTC+8 cancel/confirm, reset, 1440/390/320 light/dark. No real submissions.');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
