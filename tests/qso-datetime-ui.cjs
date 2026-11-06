const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
// UTC date-time boxes (request form, QSO log filters): year / month / day hour : minute parts. Twelve digits typed
// straight through or pasted fill every part (a shortcut, not a requirement); part-by-part typing with separators;
// invalid dates / times blocked; unchanged payload; reset; minute and day-only filters; clearing. Mock API only.
const parts=['Year','Month','Day','Hour','Minute'];
const value=(page,id)=>page.getAttribute('#'+id,'data-value');
const clear=async(page,id)=>{for(const p of parts)await page.locator('#'+id+p).fill('');};
const put=async(page,id,digits)=>{await clear(page,id);if(digits)await page.locator('#'+id+'Year').fill(digits);};
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'chrome'});
 try{
  for(const width of [1440,390,320])for(const theme of ['light','dark']){
   const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:1000},colorScheme:theme}),errors=[],submits=[],queries=[];
   page.on('pageerror',e=>errors.push(e.message));
   await page.route('**/api/**',async route=>{
    const url=new URL(route.request().url());
    if(url.pathname.endsWith('site.php'))return route.fulfill({json:{data:{site_name:'Fixture',account_login:false,wavelog_available:true}}});
    if(url.pathname.endsWith('wavelog.php')){queries.push(Object.fromEntries(url.searchParams));return route.fulfill({json:{data:{rows:[],meta:{total:0,has_more:false}}}});}
    if(route.request().method()==='GET')return route.fulfill({json:{data:{stations:[{station_id:1,station_callsign:'TESTOWNER'}],bands:['40m'],eqsl_enabled:false}}});
    const data=route.request().postDataJSON();submits.push(data);
    return route.fulfill({json:{data:url.searchParams.get('action')==='match'?{matched:true,timezone:'UTC',utc:data.date+' '+data.time+':00',log_utc:data.date+' '+data.time+':00'}:{accepted:true}}});
   });
   await page.goto('http://127.0.0.1:8090/request');await page.locator('#oqrsManual').click();await page.waitForFunction(()=>document.getElementById('oqrsFields')?.disabled===false);
   // the box shows the parts, not one "YYYYMMDDHHmm" field
   assert.equal(await page.locator('#oqrsDateTime input:not([type=date])').count(),5);
   assert.deepEqual(await page.$$eval('#oqrsDateTime input:not([type=date])',l=>l.map(x=>x.placeholder)),['年','月','日','时','分'],'Chinese placeholders on a Chinese page');
   // nothing sticks out: every part shows its digits in full and the box stays inside its field
   const fits=async id=>page.$eval('#'+id,box=>{const parts=[...box.querySelectorAll('input:not([type=date])')];parts.forEach((p,i)=>{p.value=i?'88':'8888';});
    const ok=parts.every(p=>p.scrollWidth<=p.clientWidth+1)&&box.scrollWidth<=box.clientWidth+1&&box.getBoundingClientRect().right<=box.parentElement.getBoundingClientRect().right+1;parts.forEach(p=>{p.value='';});return ok;});
   assert.ok(await fits('oqrsDateTime'),'Request time box fits at '+width);
   // twelve digits typed straight through
   await page.locator('#oqrsDateTimeYear').pressSequentially('202611152246');
   assert.equal(await value(page,'oqrsDateTime'),'2026-11-15 22:46');assert.equal(await page.locator('#oqrsDate').inputValue(),'2026-11-15');assert.equal(await page.locator('#oqrsTime').inputValue(),'22:46');
   assert.deepEqual(await page.$$eval('#oqrsDateTime input:not([type=date])',l=>l.map(x=>x.value)),['2026','11','15','22','46']);
   // part by part, with separators and a one-digit month padded
   await clear(page,'oqrsDateTime');await page.locator('#oqrsDateTimeYear').pressSequentially('2026/3/9 7:05');
   assert.equal(await value(page,'oqrsDateTime'),'2026-03-09 07:05');
   await page.locator('#oqrsCallsign').fill('TEST1');await page.locator('#oqrsFrequency').fill('7.076');await page.locator('#oqrsMode').fill('FT8');await page.locator('#oqrsRoute').selectOption('B');
   for(const bad of ['202602302246','202611152400','20261115']){await put(page,'oqrsDateTime',bad);await page.locator('#oqrsSubmit').click();assert.equal(submits.length,0,bad);assert.equal(await page.locator('#oqrsDate').inputValue(),'',bad);assert.equal(await value(page,'oqrsDateTime'),'',bad);}
   // paste "2026-11-15 22:46" into any part
   await clear(page,'oqrsDateTime');
   await page.locator('#oqrsDateTimeMonth').evaluate(el=>{const d=new DataTransfer();d.setData('text/plain','2026-11-15 22:46');el.dispatchEvent(new ClipboardEvent('paste',{clipboardData:d,bubbles:true,cancelable:true}));});
   assert.equal(await value(page,'oqrsDateTime'),'2026-11-15 22:46');assert.equal(await page.locator('#oqrsTime').inputValue(),'22:46');
   await page.screenshot({path:path.join(os.tmpdir(),`qsl-datetime-request-${width}-${theme}.png`),fullPage:true});assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
   await page.locator('#oqrsSubmit').click();await page.waitForFunction(()=>document.getElementById('oqrsStatus').textContent.includes('申请已提交'));
   assert.equal(submits.length,2);assert.equal(submits[1].date,'2026-11-15');assert.equal(submits[1].time,'22:46');
   assert.equal(await value(page,'oqrsDateTime'),'');assert.equal(await page.locator('#oqrsDateTimeYear').inputValue(),'','Reset after submitting');
   // QSO log filters: minutes, a day alone, invalid blocked, cleared
   await page.goto('http://127.0.0.1:8090/wavelog');await page.waitForFunction(()=>document.getElementById('wlRefresh')?.disabled===false);
   await page.locator('#wlSinceYear').pressSequentially('202611152246');await put(page,'wlUntil','202611152247');await page.locator('#wlFilter [type=submit]').click();await page.waitForFunction(()=>!document.getElementById('wlRefresh').disabled);
   assert.equal(queries.at(-1).qso_since,'2026-11-15 22:46');assert.equal(queries.at(-1).qso_until,'2026-11-15 22:47');
   if(width<540)assert.ok(Math.abs((await page.locator('#wlSince').boundingBox()).width-(await page.locator('#wlUntil').boundingBox()).width)<1,'Mobile datetime fields must align');
   for(const id of ['wlSince','wlUntil'])assert.ok(await page.locator('#'+id).evaluate(box=>{const parts=[...box.querySelectorAll('input:not([type=date])')];return parts.every(p=>p.scrollWidth<=p.clientWidth+1)&&box.scrollWidth<=box.clientWidth+1&&box.getBoundingClientRect().right<=box.parentElement.getBoundingClientRect().right+1;}),'All parts fit the box at '+width);
   await page.screenshot({path:path.join(os.tmpdir(),`qsl-datetime-log-full-${width}-${theme}.png`)});
   const before=queries.length;await put(page,'wlUntil','202611152460');await page.locator('#wlFilter [type=submit]').click();await page.waitForTimeout(200);assert.equal(queries.length,before,'Minute 60 blocked');
   await put(page,'wlSince','20261115');await put(page,'wlUntil','20261115');await page.locator('#wlFilter [type=submit]').click();await page.waitForFunction(()=>!document.getElementById('wlRefresh').disabled);assert.equal(queries.at(-1).qso_since,'2026-11-15');assert.equal(queries.at(-1).qso_until,'2026-11-15');
   await page.screenshot({path:path.join(os.tmpdir(),`qsl-datetime-log-${width}-${theme}.png`)});assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
   await clear(page,'wlSince');await clear(page,'wlUntil');await page.locator('#wlRefresh').click();await page.waitForFunction(()=>!document.getElementById('wlRefresh').disabled);assert.ok(!queries.at(-1).qso_since&&!queries.at(-1).qso_until);
   assert.deepEqual(errors,[]);await page.close();
  }
  console.log('PASS: year / month / day hour : minute parts — 12 digits typed through or pasted, part-by-part with separators and padding, invalid date / time / missing time blocked, unchanged payload, reset after submit, minute and day-only log filters, invalid filter blocked, clearing; 1440/390/320 light/dark. Mock API only.');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
