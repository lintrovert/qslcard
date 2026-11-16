const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
// Tool panels live in dialogs opened from the page's "Tools" menu (ui.js).
const openTool=async(page,name)=>{await page.locator('#toolsMenu').click();await page.getByRole('menuitem',{name}).click();}; // Wavelog page (Vue): tools sit in the "more tools" menu

const row={id:1,call:'JA1AAA',qso_date:'2026-01-01 10:00:00',band:'20m',mode:'SSB',station_id:1,receipt_indicators:{available:false,paper_image:false,eqsl_image:false,paper_received:false,eqsl_received:false}};
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const theme of ['light','dark'])for(const width of [1280,390]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900}});const errors=[],posts=[],imports=[],exports=[];let stale=true,offline=false,imported=false,pushed=false;
  await page.addInitScript(t=>{localStorage.setItem('qsl_theme',t);sessionStorage.setItem('qsl_admin_token','fixture');},theme);page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>d.accept());
  await page.route('**/api/**',r=>{const url=new URL(r.request().url());
   if(url.pathname.endsWith('/qso-log.php')){
    const current=()=>({configured:true,stations:[1,2],counts:{synced:907,pending_push:imported&&!pushed?2:0,push_failed:imported?1:0,remote_deleted:2},total:909,receipt_pending:1,receipt_discarded:1,stale,last_run:{status:'ok',finished_at:'2026-11-17T01:00:00Z',error:''}});
    let status=current();
    if(url.searchParams.get('receipts'))return r.fulfill({json:{data:{pending:[{id:2,qso_id:5,call_sign:'BV2AA',qso_time:'2026-01-02 03:00:00',kind:'eqsl',received:true,received_date:'2026-11-01'}],discarded:[{id:1,qso_id:4,call_sign:'JA9ZZ',qso_time:'2026-01-01 03:00:00',kind:'paper',received:true,received_date:'2026-11-01',reason:'Wavelog 中的收卡状态在离线期间已被修改，以 Wavelog 为准'}]}}});
    if(url.searchParams.get('pending'))return r.fulfill({json:{data:{items:[{id:1,call_sign:'NEW1',time_on:'2026-01-10 12:00:00',band:'20m',mode:'FT8',sync_state:'push_failed',sync_error:'Wavelog 拒绝写入（需要 qso:write 权限）'}]}}});
    if(url.searchParams.get('export')){exports.push(url.search);return r.fulfill({body:'<EOH>\n<CALL:4>NEW1<EOR>\n',contentType:'text/plain',headers:{'Content-Disposition':'attachment; filename="qsl-log-test.adi"'}});}
    if(r.request().method()==='POST'){
     const ct=r.request().headers()['content-type']||'';
     if(ct.startsWith('multipart/')){const body=r.request().postData()||'';const commit=/"commit":true/.test(body);imports.push({commit,station:/"station_id":2/.test(body)?2:1,file:/<CALL:4>NEW1/.test(body)});if(commit){imported=true;status=current();}
      return r.fulfill({json:{data:{...status,report:{parsed:4,new:2,duplicates:1,invalid:1,committed:commit,problems:[{record:4,call:'<b>X',reason:'呼号无效'}]}}}});}
     const action=r.request().postDataJSON().action;posts.push(action);stale=false;
     if(action==='push'){pushed=true;status=current();return r.fulfill({json:{data:{...status,stale:false,result:{push:{created:1,linked:1,failed:1},total:909,inserted:0,updated:2,remote_deleted:0}}}});}
     return r.fulfill({json:{data:{...status,stale:false,result:{receipts:{applied:2,discarded:1},total:907,inserted:3,updated:1,remote_deleted:0}}}});}
    return r.fulfill({json:{data:status}});}
   if(url.pathname.endsWith('/wavelog.php'))return r.fulfill({json:{data:{rows:[row],meta:offline?{total:1,total_pages:1,has_more:false,offline:true,mirror_synced_at:'2026-11-17T01:00:00Z'}:{total:1,total_pages:1,has_more:false,cache:{hit:false}}}}});
   if(url.pathname.endsWith('/site.php'))return r.fulfill({json:{data:{site_name:'T',account_login:true,wavelog_available:true}}});
   return r.fulfill({json:{data:{}}});});
  await page.goto('http://127.0.0.1:8090/wavelog');
  await page.waitForFunction(()=>!document.getElementById('logSyncBar').hidden&&/上次拉取/.test(document.getElementById('logSyncState').textContent));
  assert.deepEqual(posts,['pull'],'Stale mirror triggers one automatic pull (never a push)');
  assert.match(await page.textContent('#logSyncState'),/本地日志 909 条.*2 条已在 Wavelog 删除/);
  assert.equal((await page.textContent('#logSyncNow')).trim(),'从 Wavelog 拉取');
  await page.click('#logSyncNow');await page.waitForFunction(()=>/拉取新增 3、更新 1 · 离线收卡修改写回 2、以 Wavelog 为准放弃 1/.test(document.getElementById('logSyncState').textContent));assert.deepEqual(posts,['pull','pull']);
  assert.match(await page.textContent('#logSyncState'),/1 条收卡修改等待写回 Wavelog/);
  assert.match(await page.textContent('#logReceiptToggle'),/离线修改：1 条以 Wavelog 为准被放弃/);
  await page.click('#logReceiptToggle');await page.waitForFunction(()=>/JA9ZZ.*已放弃：Wavelog 中的收卡状态在离线期间已被修改/.test(document.getElementById('logReceiptList').textContent));
  assert.match(await page.textContent('#logReceiptList'),/BV2AA.*eQSL卡 → 已收妥（2026-11-01） · 等待写回/);
  await openTool(page,'ADIF 导入 / 导出');assert.ok(await page.locator('#adifPush').isDisabled(),'Push disabled with nothing pending');
  // ADIF import: preview first, commit only after preview, then sync; failed pushes listed with reason
  await page.selectOption('#adifStation','2');
  await page.setInputFiles('#adifFile',{name:'log.adi',mimeType:'text/plain',buffer:Buffer.from('<CALL:4>NEW1<QSO_DATE:8>20260110<TIME_ON:4>1200<BAND:3>20m<MODE:3>FT8<EOR>')});
  assert.ok(await page.locator('#adifCommit').isDisabled(),'Commit disabled before preview');
  await page.click('#adifPreview');await page.waitForFunction(()=>/可导入 2，重复 1，无效 1/.test(document.getElementById('adifReport').textContent));
  assert.equal(await page.locator('#adifReport b').count(),0,'Problem text rendered safely');assert.match(await page.textContent('#adifReport'),/第 4 条 <b>X：呼号无效/);
  await page.click('#adifCommit');await page.waitForFunction(()=>/已导入/.test(document.getElementById('adifReport').textContent));
  assert.deepEqual(imports.map(i=>[i.commit,i.station,i.file]),[[false,2,true],[true,2,true]]);
  await page.waitForTimeout(300);assert.deepEqual(posts,['pull','pull'],'Import does not push or sync by itself');
  await page.waitForFunction(()=>!document.getElementById('logPendingToggle').hidden);assert.match(await page.textContent('#logPendingToggle'),/待推送 3 条（1 条失败）/);
  assert.match(await page.textContent('#adifPushState'),/3 条 QSO 尚未写入 Wavelog/);
  await page.click('#adifPush');await page.waitForFunction(()=>/推送完成：新增 1、关联已有 1、失败 1/.test(document.getElementById('adifPushState').textContent));
  assert.deepEqual(posts,['pull','pull','push'],'Push only on explicit click');
  await page.waitForFunction(()=>!document.getElementById('logPendingList').hidden&&/qso:write/.test(document.getElementById('logPendingList').textContent));
  await page.selectOption('#adifExportStation','1');await page.fill('#adifExportSince','2026-01-01');
  const [download]=await Promise.all([page.waitForEvent('download'),page.click('#adifExport')]);
  assert.equal(download.suggestedFilename(),'qsl-log-test.adi');assert.match(exports[0],/export=1.*station_id=1.*since=2026-01-01/);
  await page.keyboard.press('Escape');offline=true;await page.click('#wlRefresh');await page.waitForFunction(()=>/本地保存的日志；收卡状态仍可修改/.test(document.getElementById('wlStatus').textContent));
  assert.ok(await page.locator('#wlStatus.wl-offline').count()===1);assert.equal(await page.locator('#wlRows tr').count(),1);
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-qso-log-${theme}-${width}.png`),fullPage:true});
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'No page-level horizontal scroll');assert.deepEqual(errors,[]);await page.close();
 }
 {const page=await browser.newPage({locale:'zh-CN'});await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));const posts=[];
  await page.route('**/api/**',r=>{const url=new URL(r.request().url());if(url.pathname.endsWith('/qso-log.php')){if(r.request().method()==='POST')posts.push(1);return r.fulfill({json:{data:{configured:false}}});}if(url.pathname.endsWith('/wavelog.php'))return r.fulfill({json:{data:{rows:[],meta:{total:0}}}});return r.fulfill({json:{data:{site_name:'T',account_login:true}}});});
  await page.goto('http://127.0.0.1:8090/wavelog');await page.waitForTimeout(600);assert.ok(await page.locator('#logSyncBar').isHidden());assert.equal(posts.length,0,'No sync without configuration');await page.close();}
 console.log('PASS: mirror status bar, automatic catch-up pull when stale (never push), manual pull counts, import without auto-push, explicit push button with confirm and failure list, offline banner on local data, hidden when not configured, light/dark desktop/mobile. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
