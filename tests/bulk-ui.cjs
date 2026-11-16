const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
// Tool panels live in dialogs opened from the page's "Tools" menu (ui.js).
const openTool=async(page,name)=>{await page.locator('#toolsMenu').click();await page.getByRole('menuitem',{name}).click();}; // Wavelog page (Vue): tools sit in the "more tools" menu

// Bulk tools: QSO selection across pages -> bulk shipping records; received-cards CSV; shipping-record CSV. Mock APIs only.
const flags={available:false,paper_image:false,eqsl_image:false,paper_received:false,eqsl_received:false};
const page1=[{id:11,call:'JA1AAA',qso_date:'2026-01-01 10:00:00',band:'20m',mode:'SSB',receipt_indicators:flags},{id:12,call:'JA1BBB',qso_date:'2026-01-01 11:00:00',band:'20m',mode:'SSB',card_id:7,receipt_indicators:flags}];
const page2=[{id:21,call:'BV2CCC',qso_date:'2026-01-02 10:00:00',band:'40m',mode:'FT8',receipt_indicators:flags}];
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const [width,scheme] of [[1280,'light'],[390,'dark']]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900},colorScheme:scheme,acceptDownloads:true});const errors=[],bulk=[],csv=[];let created=false;
  page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>d.accept());
  await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
  await page.route('**/api/**',r=>{const u=new URL(r.request().url()),endpoint=u.pathname.split('/').pop();
   if(endpoint==='site.php')return r.fulfill({json:{data:{site_name:'T',account_login:false,wavelog_available:true}}});
   if(endpoint==='wavelog.php'){const p=+u.searchParams.get('page');const rows=(p===2?page2:page1).map(x=>created&&x.id!==12?{...x,card_id:x.id+100}:x);return r.fulfill({json:{data:{rows,meta:{total:3,total_pages:2,has_more:p!==2,cache:{hit:false}}}}});}
   if(endpoint==='cards-bulk.php'){const b=r.request().postDataJSON();bulk.push(b);if(b.commit)created=true;
    return r.fulfill({json:{data:{parsed:b.qso_ids.length,new:2,duplicates:0,invalid:0,problems:[],committed:b.commit,created:b.commit?[{id:111,record_no:'QSL-1',call_sign:'JA1AAA'},{id:121,record_no:'QSL-2',call_sign:'BV2CCC'}]:[]}}});}
   if(endpoint==='qso-log.php'){
    if(r.request().method()==='POST'){const body=r.request().postData()||'';const commit=/"commit":true/.test(body);csv.push({commit,action:(body.match(/"action":"([a-z_]+)"/)||[])[1],file:/TEST1,2026-02-01/.test(body)});
     return r.fulfill({json:{data:{configured:true,stations:[1],counts:{synced:3},total:3,stale:false,last_run:{status:'ok',finished_at:'2026-11-17T01:00:00Z'},report:{parsed:3,new:1,duplicates:1,invalid:1,committed:commit,offline:false,replay:commit?{applied:1,discarded:0}:null,matches:[{record:2,call:'TEST1',qso_time:'2026-02-01 12:00:00',kind:'eqsl'}],problems:[{record:3,call:'<i>X',reason:'匹配到 2 条 QSO，请补充通联时间、波段或模式'}]}}}});}
    return r.fulfill({json:{data:{configured:true,stations:[1],counts:{synced:3},total:3,stale:false,last_run:{status:'ok',finished_at:'2026-11-17T01:00:00Z'}}}});}
   return r.fulfill({json:{data:{}}});});
  await page.goto('http://127.0.0.1:8090/wavelog');
  await page.waitForFunction(()=>document.querySelectorAll('#wlRows tr').length===2);
  assert.equal(await page.locator('.wl-select input').count(),1,'Only QSOs without a record are selectable');
  assert.ok(await page.locator('#bulkBar').isHidden());
  await page.locator('.wl-select input').check();assert.match(await page.textContent('#bulkCount'),/已选 1 条 QSO/);
  await page.click('#wlNext');await page.waitForFunction(()=>document.querySelector('#wlRows tr td')?.textContent==='BV2CCC');
  await page.locator('.wl-select input').check();assert.match(await page.textContent('#bulkCount'),/已选 2 条 QSO/,'Selection kept across pages');
  assert.ok(await page.locator('#bulkCommit').isDisabled(),'Commit needs a preview');
  await page.fill('#bulkAddress','经卡片局（QSL Bureau）');await page.click('#bulkPreview');
  await page.waitForFunction(()=>/可建立 2/.test(document.getElementById('bulkReport').textContent));
  assert.deepEqual(bulk[0].qso_ids.sort(),[11,21]);assert.equal(bulk[0].commit,false);assert.equal(bulk[0].address,'经卡片局（QSL Bureau）');assert.match(bulk[0].sent_date,/^\d{4}-\d{2}-\d{2}$/);
  await page.fill('#bulkAddress','经卡片局（QSL Bureau） ');assert.ok(await page.locator('#bulkCommit').isDisabled(),'Editing invalidates the preview');
  await page.click('#bulkPreview');await page.waitForFunction(()=>!document.getElementById('bulkCommit').disabled);
  await page.click('#bulkCommit');await page.waitForFunction(()=>/已建立/.test(document.getElementById('bulkReport').textContent));
  assert.equal(bulk.at(-1).commit,true);assert.match(await page.textContent('#bulkReport'),/BV2CCC · QSL-2/);
  await page.waitForFunction(()=>/修改寄送记录 #121/.test(document.getElementById('wlRows').textContent),null,{timeout:5000});
  assert.equal(await page.locator('.wl-select input').count(),0,'Rows reloaded with their new records');
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-bulk-log-${scheme}-${width}.png`),fullPage:true});
  await page.click('#bulkClear');assert.ok(await page.locator('#bulkBar').isHidden());
  // Received-cards CSV
  await openTool(page,'CSV 批量登记收卡');
  const [tpl]=await Promise.all([page.waitForEvent('download'),page.click('#receiptCsvTemplate')]);assert.equal(tpl.suggestedFilename(),'qsl-received-template.csv');
  await page.setInputFiles('#receiptCsvFile',{name:'r.csv',mimeType:'text/csv',buffer:Buffer.from('呼号,通联日期\nTEST1,2026-02-01\n')});
  await page.click('#receiptCsvPreview');await page.waitForFunction(()=>/可登记 1/.test(document.getElementById('receiptCsvReport').textContent));
  assert.equal(await page.locator('#receiptCsvReport i').count(),0,'Problem text rendered safely');
  assert.match(await page.textContent('#receiptCsvReport'),/第 2 行 TEST1 → 2026-02-01 12:00:00 UTC 的 QSO（eQSL卡）/);
  await page.click('#receiptCsvCommit');await page.waitForFunction(()=>/已写回 Wavelog 1 条/.test(document.getElementById('receiptCsvReport').textContent));
  assert.deepEqual(csv.map(c=>[c.action,c.commit,c.file]),[['receipts_csv',false,true],['receipts_csv',true,true]]);
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-bulk-receipts-${scheme}-${width}.png`),fullPage:true});
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'No horizontal scroll (log page)');assert.deepEqual(errors,[]);await page.close();
 }
 // Shipping records page: CSV import
 {const page=await browser.newPage({locale:'zh-CN',viewport:{width:1280,height:900}});const errors=[],posts=[];let refreshes=0;page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>d.accept());
  await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
  await page.route('**/api/**',r=>{const u=new URL(r.request().url()),endpoint=u.pathname.split('/').pop();
   if(endpoint==='cards-bulk.php'){const body=r.request().postData()||'';const commit=/"commit":true/.test(body);posts.push({commit,csv:/name="csv"/.test(body)});
    return r.fulfill({json:{data:{parsed:3,new:2,duplicates:1,invalid:0,problems:[{record:3,call:'JA2AAA',reason:'已有相同呼号、寄出日期和地址的记录'}],committed:commit,created:[]}}});}
   if(endpoint==='shipments.php'&&r.request().method()==='GET'){refreshes++;return r.fulfill({json:{data:{cards:[],mail_enabled:true}}});}
   if(endpoint==='site.php')return r.fulfill({json:{data:{site_name:'T',account_login:false}}});
   return r.fulfill({json:{data:{}}});});
  // card shipping (records merged in): CSV import sits in the "more tools" menu
  await page.goto('http://127.0.0.1:8090/shipments');await page.click('#toolsMenu');await page.getByRole('menuitem',{name:'CSV 批量导入寄送记录'}).click();
  const [tpl]=await Promise.all([page.waitForEvent('download'),page.click('#cardCsvTemplate')]);assert.equal(tpl.suggestedFilename(),'qsl-shipping-template.csv');
  await page.setInputFiles('#cardCsvFile',{name:'c.csv',mimeType:'text/csv',buffer:Buffer.from('呼号,寄出日期,寄送地址\nJA2AAA,2026-03-02,x\n')});
  assert.ok(await page.locator('#cardCsvCommit').isDisabled());
  await page.click('#cardCsvPreview');await page.waitForFunction(()=>/可导入 2，重复 1/.test(document.getElementById('cardCsvReport').textContent));
  assert.match(await page.textContent('#cardCsvReport'),/第 3 行 JA2AAA：已有相同呼号/);
  const before=refreshes;await page.click('#cardCsvCommit');await page.waitForFunction(()=>/已导入/.test(document.getElementById('cardCsvReport').textContent));
  await page.waitForTimeout(300);assert.ok(refreshes>before,'List refreshed after import');
  assert.deepEqual(posts,[{commit:false,csv:true},{commit:true,csv:true}]);
  await page.screenshot({path:path.join(os.tmpdir(),'qsl-bulk-cards-csv.png'),fullPage:true});
  assert.deepEqual(errors,[]);await page.close();}
 console.log('PASS: QSO selection kept across pages, only unlinked QSOs selectable, preview required and invalidated by edits, bulk commit reloads rows; received-cards CSV preview/commit with safe problem text and template; shipping CSV preview/commit refreshes list. Light desktop / dark mobile. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
