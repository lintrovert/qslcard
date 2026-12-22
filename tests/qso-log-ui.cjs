const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
// LogBook tools in the "more tools" menu, on this site's own log: ADIF import into a station (the default one is
// chosen, inactive ones are not offered; preview first, commit only after it, changing the station or file asks for a
// new preview, problems shown as text) and ADIF export (station and dates, file name, a refusal shown); one read of the
// rows on opening; an account without log access sees a notice and no tools. Mock APIs only.
const openTool=async(page,name)=>{await page.locator('#toolsMenu').click();await page.getByRole('menuitem',{name}).click();};
const station=(id,callsign,more={})=>({id,callsign,name:'',gridsquare:'',dxcc:318,cq_zone:24,itu_zone:44,requests:true,active:true,is_default:false,...more});
const row={id:1,call:'JA1AAA',qso_date:'2026-01-01 10:00:00',band:'20m',mode:'SSB',station_id:1,receipt_indicators:{available:true,paper_image:false,eqsl_image:false,paper_received:false,eqsl_received:false}};
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const theme of ['light','dark'])for(const width of [1280,390]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900}});const errors=[],imports=[],exports=[];let rowsAsked=0,refuse=false;
  await page.addInitScript(t=>{localStorage.setItem('qsl_theme',t);sessionStorage.setItem('qsl_admin_token','fixture');},theme);page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>d.accept());
  await page.route('**/api/**',r=>{const url=new URL(r.request().url()),name=url.pathname.split('/').pop();
   if(name==='site.php')return r.fulfill({json:{data:{site_name:'T',account_login:true,log_available:true}}});
   if(name==='logbook.php'){rowsAsked++;return r.fulfill({json:{data:{rows:[row],meta:{total:1,total_pages:1,has_more:false}}}});}
   if(name==='qso-log.php'){
    const status={stations:[station(1,'BA1TEST'),station(2,'BA1TEST/P',{name:'Portable',is_default:true}),station(3,'BG5OLD',{active:false})],bands:['20m'],total:909,stations_used:2,latest:'2026-01-01 10:00:00'};
    if(url.searchParams.get('export')){exports.push(url.search);return refuse?r.fulfill({status:422,json:{error:'日期格式应为 YYYY-MM-DD。'}}):r.fulfill({body:'<EOH>\n<CALL:4>NEW1<EOR>\n',contentType:'text/plain',headers:{'Content-Disposition':'attachment; filename="qsl-log-test.adi"'}});}
    if(r.request().method()==='POST'){const body=r.request().postData()||'',commit=/"commit":true/.test(body);imports.push([commit,Number((body.match(/"station_id":(\d+)/)||[])[1]),/<CALL:4>NEW1/.test(body)]);
     return r.fulfill({json:{data:{...status,report:{parsed:4,new:2,duplicates:1,invalid:1,committed:commit,problems:[{record:4,call:'<b>X',reason:'呼号无效'}]}}}});}
    return r.fulfill({json:{data:status}});}
   return r.fulfill({json:{data:{}}});});
  await page.goto('http://127.0.0.1:8090/logbook');await page.waitForFunction(()=>/JA1AAA/.test(document.querySelector('#wlRows')?.textContent||''));await page.locator('#toolsMenu').waitFor();
  assert.equal(rowsAsked,1,'One read of the log');
  await openTool(page,'ADIF 导入 / 导出');
  assert.equal(await page.inputValue('#adifStation'),'2','The default station is chosen');assert.deepEqual(await page.locator('#adifStation option').allTextContents(),['BA1TEST','BA1TEST/P · Portable'],'Inactive stations take no import');
  assert.equal(await page.locator('#adifExportStation option').count(),4,'All stations can be exported');
  await page.setInputFiles('#adifFile',{name:'log.adi',mimeType:'text/plain',buffer:Buffer.from('<CALL:4>NEW1<QSO_DATE:8>20260110<TIME_ON:4>1200<BAND:3>20m<MODE:3>FT8<EOR>')});
  assert.ok(await page.locator('#adifCommit').isDisabled(),'Commit disabled before preview');
  await page.click('#adifPreview');await page.waitForFunction(()=>/可导入 2，重复 1，无效 1/.test(document.getElementById('adifReport').textContent));
  assert.equal(await page.locator('#adifReport b').count(),0,'Problem text rendered safely');assert.match(await page.textContent('#adifReport'),/第 4 条 <b>X：呼号无效/);
  await page.selectOption('#adifStation','1');assert.ok(await page.locator('#adifCommit').isDisabled(),'Another station needs a new preview');
  await page.selectOption('#adifStation','2');await page.click('#adifPreview');await page.waitForFunction(()=>!document.getElementById('adifCommit').disabled);
  await page.click('#adifCommit');await page.waitForFunction(()=>/已导入/.test(document.getElementById('adifReport').textContent));
  assert.deepEqual(imports,[[false,2,true],[false,2,true],[true,2,true]]);
  await page.selectOption('#adifExportStation','1');await page.fill('#adifExportSince','2026-01-01');
  const [download]=await Promise.all([page.waitForEvent('download'),page.click('#adifExport')]);
  assert.equal(download.suggestedFilename(),'qsl-log-test.adi');assert.match(exports[0],/export=1.*station_id=1.*since=2026-01-01/);
  refuse=true;await page.click('#adifExport');await page.getByText('日期格式应为 YYYY-MM-DD。').waitFor();
  await page.keyboard.press('Escape');await page.screenshot({path:path.join(os.tmpdir(),`qsl-qso-log-${theme}-${width}.png`),fullPage:true});
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'No page-level horizontal scroll');assert.deepEqual(errors,[]);await page.close();
 }
 {const page=await browser.newPage({locale:'zh-CN'});await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
  await page.route('**/api/**',r=>{const name=new URL(r.request().url()).pathname.split('/').pop();
   if(name==='site.php')return r.fulfill({json:{data:{site_name:'T',account_login:true,log_available:false,requests_available:false}}});
   return ['logbook.php','qso-log.php'].includes(name)?r.fulfill({status:403,json:{error:'当前账号没有通联日志权限。'}}):r.fulfill({json:{data:{}}});});
  await page.goto('http://127.0.0.1:8090/logbook');await page.locator('#featureUnavailable').waitFor();assert.match(await page.textContent('#featureUnavailable'),/没有通联日志权限/);
  assert.equal(await page.locator('#wlFilter, #toolsMenu').count(),0);assert.equal(await page.locator('#siteNavigation a[href="/logbook"], #siteNavigation a[href^="/request"]').count(),0);await page.close();}
 console.log('PASS: LogBook tools — ADIF import (stations, preview, commit, problems) and export, no log access, light/dark, desktop/phone. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
