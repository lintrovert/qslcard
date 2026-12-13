const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
// Receipt page while Wavelog is offline: notice explains queueing (this site wins); saving reports "saved locally".
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const [width,scheme] of [[1280,'light'],[390,'dark']]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900},colorScheme:scheme});const errors=[],posts=[];
  page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>d.accept());
  await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
  const row={COL_PRIMARY_KEY:7,COL_CALL:'JA1TEST',COL_TIME_ON:'2026-10-01 03:04:05',COL_BAND:'20m',COL_MODE:'SSB',COL_QSL_RCVD:'N',COL_QSLRDATE:null,COL_EQSL_QSL_RCVD:null,COL_EQSL_QSLRDATE:null,source:'a'.repeat(64),gallery_allowed:false,local_receipt:null,reply_allowed:false,offline:true,queued:[]};
  await page.route('**/api/**',r=>{const u=new URL(r.request().url()),endpoint=u.pathname.split('/').pop();
   if(endpoint==='site.php')return r.fulfill({json:{data:{site_name:'T',account_login:false,wavelog_available:true}}});
   if(endpoint==='qso-receipt.php'){
    if(r.request().method()==='POST'){const input=r.request().postDataJSON();posts.push(input);row.COL_EQSL_QSL_RCVD=input.received?'Y':'N';row.COL_EQSL_QSLRDATE=input.received_date+' 00:00:00';row.queued=[{id:1,qso_id:7,call_sign:'JA1TEST',kind:input.kind,received:input.received,received_date:input.received_date}];}
    return r.fulfill({json:{data:row}});}
   if(endpoint==='sync.php')return r.fulfill({json:{data:{enabled:true,changed:false,version:1,error:''}}});   // the background Wavelog sync of signed-in pages
   throw new Error('Unexpected API '+u);});
  await page.goto('http://127.0.0.1:8090/qso-receipt?qso_id=7');
  await page.waitForFunction(()=>document.getElementById('receiptFields')?.disabled===false);
  assert.ok(await page.locator('#receiptOffline').isVisible(),'Offline notice shown');
  assert.match(await page.textContent('#receiptOffline'),/恢复连接后自动写回 Wavelog。/);assert.doesNotMatch(await page.textContent('#receiptOffline'),/以 Wavelog 为准/);
  await page.selectOption('#receiptKind','eqsl');await page.locator('#receiptReceived').check();
  await page.locator('#receiptYear').focus();await page.keyboard.type('20261031');assert.equal(await page.locator('#receiptDate').inputValue(),'2026-10-31');
  await page.click('#receiptSave');await page.waitForFunction(()=>/已保存在本站，等待恢复连接后写回 Wavelog/.test(document.getElementById('receiptStatus').textContent));
  assert.equal(posts.length,1);assert.equal(posts[0].kind,'eqsl');assert.equal(posts[0].received,true);
  assert.match(await page.textContent('#receiptOffline'),/等待写回：eQSL卡已收妥（2026-10-31）/);
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-receipt-offline-queued-${scheme}-${width}.png`),fullPage:true});
  // Back online with a change still queued: the notice says it will be handled on the next pull.
  row.offline=false;await page.reload();await page.waitForFunction(()=>document.getElementById('receiptFields')?.disabled===false);
  assert.match(await page.textContent('#receiptOffline'),/离线期间的修改等待写回 Wavelog/);
  row.queued=[];await page.reload();await page.waitForFunction(()=>document.getElementById('receiptFields')?.disabled===false);
  assert.ok(await page.locator('#receiptOffline').isHidden(),'No notice when online with nothing queued');
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-receipt-offline-${scheme}-${width}.png`),fullPage:true});
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'No horizontal scroll');assert.deepEqual(errors,[]);await page.close();
 }
 console.log('PASS: offline receipt notice (queueing, no Wavelog-wins rule), save reports local queue, queued change shown after reconnect, hidden when nothing queued, light desktop / dark mobile. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
