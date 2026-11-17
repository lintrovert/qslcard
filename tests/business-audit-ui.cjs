const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
const actions={card_update:'编辑寄送记录',card_receipt:'访客扫码签收',plan_ship:'确认实际寄出',shipment_print:'正式打印'};
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const theme of ['light','dark'])for(const width of [1280,390,320]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:1000}});let fail=false,reads=0;const errors=[],writes=[],queries=[];
  await page.addInitScript(t=>localStorage.setItem('qsl_theme',t),theme);page.on('pageerror',e=>errors.push(e.message));
  await page.route('**/api/**',r=>{
   const url=r.request().url();if(r.request().method()!=='GET')writes.push(url);
   if(url.includes('site.php'))return r.fulfill({json:{data:{site_name:'Test',account_login:false}}});
   if(url.includes('account.php'))return r.fulfill({json:{data:{username:'Test',station_grid:'OM89XP',credentials_editable:true}}});
   if(url.includes('business-audit.php')){reads++;queries.push(new URL(url).search);if(fail)return r.fulfill({status:503,json:{error:'测试读取失败'}});
    const earlier=url.includes('before=51');
    const items=earlier?[{id:'50',actor:'BA1TEST',entity:'plan',entity_id:'7',action:'plan_ship',details:{call_sign:'JA1TEST',fields:['replied','dispatched_date'],sent_date:'2026-11-10'},created_at:'2026-11-11T01:00:00Z'}]
     :[{id:'52',actor:'BA1TEST',entity:'card',entity_id:'3',action:'card_update',details:{call_sign:'K1ABC',record_no:'QSL-1',fields:['address','sent_date']},created_at:'2026-11-12T01:00:00Z'},
       {id:'51',actor:'visitor',entity:'card',entity_id:'3',action:'card_receipt',details:{call_sign:'<img src=x onerror=alert(1)>',fields:['status']},created_at:'2026-11-12T00:00:00Z'}];
    return r.fulfill({json:{data:{items,next_before:earlier?null:'51',actions}}});}
   return r.fulfill({json:{data:{}}});
  });
  await page.goto('http://127.0.0.1:8090/account#tab-data');assert.equal(reads,0,'Audit must load lazily');
  await page.locator('#businessAuditDetails summary').click();await page.waitForFunction(()=>document.querySelectorAll('#businessAuditList > div').length===2);
  const text=await page.locator('#businessAuditList').textContent();
  assert.match(text,/编辑寄送记录/);assert.match(text,/QSL-1 K1ABC/);assert.match(text,/修改：地址、寄出日期/);assert.match(text,/访客/);
  assert.equal(await page.locator('#businessAuditList img').count(),0,'Audit text must not render HTML');
  fail=true;await page.locator('#businessAuditMore').click();await page.waitForFunction(()=>document.getElementById('businessAuditStatus').textContent==='测试读取失败');assert.equal(await page.locator('#businessAuditList > div').count(),2);
  fail=false;await page.locator('#businessAuditMore').click();await page.waitForFunction(()=>document.querySelectorAll('#businessAuditList > div').length===3);
  assert.match(await page.locator('#businessAuditList').textContent(),/确认实际寄出.*寄出 2026-11-10/);assert.ok(await page.locator('#businessAuditMore').isHidden());
  await page.locator('#businessAuditEntity').selectOption('plan');await page.waitForFunction(()=>document.querySelectorAll('#businessAuditList > div').length===2);
  assert.ok(queries.at(-1).includes('entity=plan')&&!queries.at(-1).includes('before='),'Filter resets paging and sends entity');
  await page.locator('#businessAuditDetails').scrollIntoViewIfNeeded();await page.screenshot({path:path.join(os.tmpdir(),`qsl-business-audit-${theme}-${width}.png`),fullPage:true});
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'No horizontal scroll');assert.deepEqual(errors,[]);assert.deepEqual(writes,[]);await page.close();
 }
 console.log('PASS: lazy business audit, labels/fields/actor, cursor pagination, failed-page retry, entity filter, XSS text safety, light/dark desktop/mobile, no writes.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
