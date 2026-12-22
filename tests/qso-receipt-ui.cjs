const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
// Receipt page of one QSO without the photo gallery (paper photos: qso-gallery-ui.cjs): paper and eQSL kept apart, an
// eQSL marked received with its date after a yes, a refusal shown with the form still filled in, taking it back, and a
// QSO that is not in the log. Mock APIs only.
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const [width,scheme] of [[1280,'light'],[390,'dark']]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900},colorScheme:scheme});const errors=[],posts=[],asked=[];let refuse=false,agree=true;
  page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>{asked.push(d.message());return agree?d.accept():d.dismiss();});
  await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
  const row={qso_id:7,call_sign:'JA1TEST',time_on:'2026-10-01 03:04:05',freq_hz:14250000,band:'20m',mode:'SSB',submode:'',qsl_rcvd:'Y',qsl_rcvd_date:'2026-10-20',eqsl_rcvd:null,eqsl_rcvd_date:null,gallery_allowed:false,reply_allowed:false,local_receipt:null,reply_plan:null};
  await page.route('**/api/**',r=>{const u=new URL(r.request().url()),endpoint=u.pathname.split('/').pop();
   if(endpoint==='site.php')return r.fulfill({json:{data:{site_name:'T',account_login:false,log_available:true}}});
   if(endpoint==='qso-receipt.php'){
    if(u.searchParams.get('qso_id')==='99')return r.fulfill({status:404,json:{error:'日志中没有这条 QSO。'}});
    if(r.request().method()==='POST'){const input=r.request().postDataJSON();posts.push(input);if(refuse)return r.fulfill({status:422,json:{error:'收卡日期无效。'}});row.eqsl_rcvd=input.received?'Y':'N';row.eqsl_rcvd_date=input.received?input.received_date:null;}
    return r.fulfill({json:{data:row}});}
   return r.fulfill({json:{data:{}}});});
  const status=text=>page.waitForFunction(text=>document.getElementById('receiptStatus')?.textContent.includes(text),text);
  await page.goto('http://127.0.0.1:8090/qso-receipt?qso_id=7');await page.waitForFunction(()=>document.getElementById('receiptFields')?.disabled===false);
  assert.equal(await page.textContent('#receiptCall'),'JA1TEST');assert.match(await page.textContent('#receiptQso'),/2026-10-01 03:04:05 UTC · 14\.25 MHz \/ 20 m · SSB/);
  assert.equal(await page.isChecked('#receiptReceived'),true);assert.equal(await page.inputValue('#receiptDate'),'2026-10-20');assert.ok(await page.locator('#receiptGallery').isHidden(),'No photos without the gallery');
  await page.selectOption('#receiptKind','eqsl');assert.equal(await page.isChecked('#receiptReceived'),false,'eQSL has a state of its own');
  await page.check('#receiptReceived');await page.locator('#receiptYear').focus();await page.keyboard.type('20261031');assert.equal(await page.inputValue('#receiptDate'),'2026-10-31');
  agree=false;await page.click('#receiptSave');assert.equal(posts.length,0,'Asks first');assert.match(asked[0],/JA1TEST/);agree=true;
  refuse=true;await page.click('#receiptSave');await status('收卡日期无效。');assert.equal(await page.inputValue('#receiptDate'),'2026-10-31');assert.equal(await page.isChecked('#receiptReceived'),true);refuse=false;
  await page.click('#receiptSave');await status('收卡状态已更新。');
  const {incoming_grid,...sent}=posts.at(-1);assert.equal(incoming_grid,'');assert.deepEqual(sent,{qso_id:7,kind:'eqsl',received:true,received_date:'2026-10-31',confirm_callsign:'JA1TEST'});
  await page.uncheck('#receiptReceived');await page.click('#receiptSave');await page.waitForFunction(()=>!document.getElementById('receiptFields').disabled);assert.equal(posts.at(-1).received,false);
  await page.selectOption('#receiptKind','paper');assert.equal(await page.isChecked('#receiptReceived'),true,'The paper card stays as it was');
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-receipt-form-${scheme}-${width}.png`),fullPage:true});assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'No horizontal scroll');
  await page.goto('http://127.0.0.1:8090/qso-receipt?qso_id=99');await status('日志中没有这条 QSO。');assert.equal(await page.evaluate(()=>document.getElementById('receiptFields').disabled),true);
  assert.deepEqual(errors,[]);await page.close();
 }
 console.log('PASS: receipt page without photos — paper and eQSL apart, save, refusal, take back, unknown QSO. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
