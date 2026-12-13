const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
// LogBook with this site's log as the primary copy: the page syncs with Wavelog on open (api/sync.php, never a pull
// or push request of its own), "立即同步" forces a sync, an ADIF import is written to Wavelog by the sync right after,
// and a sync that changed something reloads the rows by itself. Tool panels live in the "more tools" menu.
const openTool=async(page,name)=>{await page.locator('#toolsMenu').click();await page.getByRole('menuitem',{name}).click();};

const row={id:1,call:'JA1AAA',qso_date:'2026-01-01 10:00:00',band:'20m',mode:'SSB',station_id:1,receipt_indicators:{available:false,paper_image:false,eqsl_image:false,paper_received:false,eqsl_received:false}};
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const theme of ['light','dark'])for(const width of [1280,390]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900}});const errors=[],posts=[],imports=[],exports=[],syncs=[];let imported=false,changeNext=false,rowsAsked=0;
  await page.addInitScript(t=>{localStorage.setItem('qsl_theme',t);sessionStorage.setItem('qsl_admin_token','fixture');},theme);page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>d.accept());
  await page.route('**/api/**',r=>{const url=new URL(r.request().url());
   if(url.pathname.endsWith('/sync.php')){syncs.push(r.request().postDataJSON()?.force===true?'force':'auto');const changed=changeNext;changeNext=false;
    return r.fulfill({json:{data:{enabled:true,changed,version:syncs.length,error:'',synced_at:'2026-11-17T01:05:00Z'}}});}
   if(url.pathname.endsWith('/qso-log.php')){
    const status={configured:true,stations:[1,2],counts:{synced:907,pending_push:imported?2:0,push_failed:imported?1:0,remote_deleted:2},total:909,receipt_pending:1,receipt_discarded:1,stale:false,last_run:{status:'ok',finished_at:'2026-11-17T01:00:00Z',error:''}};
    if(url.searchParams.get('receipts'))return r.fulfill({json:{data:{pending:[{id:2,qso_id:5,call_sign:'BV2AA',qso_time:'2026-01-02 03:00:00',kind:'eqsl',received:true,received_date:'2026-11-01'}],discarded:[{id:1,qso_id:4,call_sign:'JA9ZZ',qso_time:'2026-01-01 03:00:00',kind:'paper',received:true,received_date:'2026-11-01',reason:'Wavelog 中已找不到这条 QSO（可能已删除或不在授权台站）'}]}}});
    if(url.searchParams.get('pending'))return r.fulfill({json:{data:{items:[{id:1,call_sign:'NEW1',time_on:'2026-01-10 12:00:00',band:'20m',mode:'FT8',sync_state:'push_failed',sync_error:'Wavelog 拒绝写入（需要 qso:write 权限）'}]}}});
    if(url.searchParams.get('export')){exports.push(url.search);return r.fulfill({body:'<EOH>\n<CALL:4>NEW1<EOR>\n',contentType:'text/plain',headers:{'Content-Disposition':'attachment; filename="qsl-log-test.adi"'}});}
    if(r.request().method()==='POST'){
     const ct=r.request().headers()['content-type']||'';
     if(ct.startsWith('multipart/')){const body=r.request().postData()||'';const commit=/"commit":true/.test(body);imports.push({commit,station:/"station_id":2/.test(body)?2:1,file:/<CALL:4>NEW1/.test(body)});if(commit)imported=true;
      return r.fulfill({json:{data:{...status,report:{parsed:4,new:2,duplicates:1,invalid:1,committed:commit,problems:[{record:4,call:'<b>X',reason:'呼号无效'}]}}}});}
     posts.push(r.request().postDataJSON().action);return r.fulfill({json:{data:status}});}
    return r.fulfill({json:{data:status}});}
   if(url.pathname.endsWith('/wavelog.php')){rowsAsked++;assert.equal(url.searchParams.get('cached'),null,'One read of this site\'s log, no cache-then-live pair');return r.fulfill({json:{data:{rows:[row],meta:{total:1,total_pages:1,has_more:false,mirror_synced_at:'2026-11-17T01:00:00Z'}}}});}
   if(url.pathname.endsWith('/site.php'))return r.fulfill({json:{data:{site_name:'T',account_login:true,wavelog_available:true}}});
   return r.fulfill({json:{data:{}}});});
  await page.goto('http://127.0.0.1:8090/logbook');
  await page.waitForFunction(()=>document.getElementById('logSyncBar')?.hidden===false&&/上次同步/.test(document.getElementById('logSyncState')?.textContent||''));
  assert.deepEqual(syncs,['auto'],'The site syncs once when it opens');assert.deepEqual(posts,[],'No pull or push request from the page');
  assert.match(await page.textContent('#logSyncState'),/本地日志 909 条.*2 条已在 Wavelog 删除.*上次同步/);
  assert.match(await page.textContent('#logSyncState'),/1 条收卡修改等待写回 Wavelog/);
  assert.equal((await page.textContent('#logSyncNow')).trim(),'立即同步');
  assert.equal(await page.locator('#wlSyncing, #wlSyncError, .wl-offline').count(),0,'No cache / Wavelog-reading notes');
  await page.click('#logSyncNow');await page.waitForTimeout(200);assert.deepEqual(syncs,['auto','force']);assert.deepEqual(posts,[]);
  assert.match(await page.textContent('#logReceiptToggle'),/离线修改：1 条未能写回/);
  await page.click('#logReceiptToggle');await page.waitForFunction(()=>/JA9ZZ.*Wavelog 中已找不到这条 QSO/.test(document.getElementById('logReceiptList').textContent));
  assert.match(await page.textContent('#logReceiptList'),/BV2AA.*eQSL卡 → 已收妥（2026-11-01） · 等待写回/);
  assert.doesNotMatch(await page.textContent('body'),/以 Wavelog 为准|从 Wavelog 拉取|推送至 Wavelog/);
  // a sync that changed this site's log reloads the rows without a click
  const before=rowsAsked;changeNext=true;await page.click('#logSyncNow');await page.waitForTimeout(400);assert.ok(rowsAsked>before,'Rows reloaded after a sync that changed the log');
  await openTool(page,'ADIF 导入 / 导出');assert.equal(await page.locator('#adifPush, #adifPushState').count(),0,'No push button: new QSOs go to Wavelog by themselves');
  assert.match(await page.textContent('body'),/导入的 QSO 保存在本站，并自动写入 Wavelog/);
  // ADIF import: preview first, commit only after preview; the commit is followed by a sync (which writes it to Wavelog)
  await page.selectOption('#adifStation','2');
  await page.setInputFiles('#adifFile',{name:'log.adi',mimeType:'text/plain',buffer:Buffer.from('<CALL:4>NEW1<QSO_DATE:8>20260110<TIME_ON:4>1200<BAND:3>20m<MODE:3>FT8<EOR>')});
  assert.ok(await page.locator('#adifCommit').isDisabled(),'Commit disabled before preview');
  await page.click('#adifPreview');await page.waitForFunction(()=>/可导入 2，重复 1，无效 1/.test(document.getElementById('adifReport').textContent));
  assert.equal(await page.locator('#adifReport b').count(),0,'Problem text rendered safely');assert.match(await page.textContent('#adifReport'),/第 4 条 <b>X：呼号无效/);
  const syncsBefore=syncs.length;
  await page.click('#adifCommit');await page.waitForFunction(()=>/已导入/.test(document.getElementById('adifReport').textContent));
  assert.deepEqual(imports.map(i=>[i.commit,i.station,i.file]),[[false,2,true],[true,2,true]]);
  await page.waitForTimeout(400);assert.equal(syncs.length,syncsBefore+1,'Import is followed by one sync');assert.equal(syncs.at(-1),'force');assert.deepEqual(posts,[]);
  await page.waitForFunction(()=>!document.getElementById('logPendingToggle').hidden);assert.match(await page.textContent('#logPendingToggle'),/待写入 Wavelog 3 条（1 条失败）/);
  await page.keyboard.press('Escape');await page.click('#logPendingToggle');
  await page.waitForFunction(()=>!document.getElementById('logPendingList').hidden&&/写入失败：.*qso:write/.test(document.getElementById('logPendingList').textContent));
  await openTool(page,'ADIF 导入 / 导出');
  await page.selectOption('#adifExportStation','1');await page.fill('#adifExportSince','2026-01-01');
  const [download]=await Promise.all([page.waitForEvent('download'),page.click('#adifExport')]);
  assert.equal(download.suggestedFilename(),'qsl-log-test.adi');assert.match(exports[0],/export=1.*station_id=1.*since=2026-01-01/);
  await page.keyboard.press('Escape');
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-qso-log-${theme}-${width}.png`),fullPage:true});
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'No page-level horizontal scroll');assert.deepEqual(errors,[]);await page.close();
 }
 {const page=await browser.newPage({locale:'zh-CN'});await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));const posts=[];let syncs=0;
  await page.route('**/api/**',r=>{const url=new URL(r.request().url());if(url.pathname.endsWith('/sync.php')){syncs++;return r.fulfill({json:{data:{enabled:false,changed:false,version:0,error:''}}});}
   if(url.pathname.endsWith('/qso-log.php')){if(r.request().method()==='POST')posts.push(1);return r.fulfill({json:{data:{configured:false}}});}if(url.pathname.endsWith('/wavelog.php'))return r.fulfill({json:{data:{rows:[],meta:{total:0}}}});return r.fulfill({json:{data:{site_name:'T',account_login:true}}});});
  await page.goto('http://127.0.0.1:8090/logbook');await page.waitForTimeout(600);assert.ok(await page.locator('#logSyncBar').isHidden());assert.equal(posts.length,0,'No sync without configuration');assert.ok(syncs<=1,'Sync stops when not enabled');await page.close();}
 console.log('PASS: sync on open (no pull/push requests from the page), 立即同步, receipt notes without Wavelog-wins wording, rows reload after a changing sync, no push button, import followed by a sync, pending list, export, hidden when not configured, light/dark desktop/mobile. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
