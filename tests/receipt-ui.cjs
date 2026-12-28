const assert = require('node:assert/strict');
const path = require('node:path'), os = require('node:os');
const {chromium} = require('./playwright.cjs');
(async () => {
 const browser = await chromium.launch({headless:true,channel:'chrome'});
 try {
  for(const width of [1280,390]) {
   const page = await browser.newPage({locale:'zh-CN',viewport:{width,height:900},locale:'zh-CN'}),errors=[];
   page.on('pageerror',e=>errors.push(e.message));
   let enabled=false, submissions=0, allow=true, dialogText='';
   const problem={code:'TABLE_NOT_FOUND',message:'eQSL_images.qso_id 所需数据表不存在。',debug:'Debug：检查数据库和表名大小写。'};
   await page.route('**/api/**',async route=>{
    const u=new URL(route.request().url()), endpoint=u.pathname.split('/').pop();
    if(endpoint==='site.php')return route.fulfill({json:{data:{site_name:'QSL Test',account_login:false}}});
    if(endpoint==='logbook.php')return route.fulfill({json:{data:{rows:[
     {id:1,call:'TEST1',qso_date:'2026-01-01',frequency_hz:14074391,frequency_rx_hz:7076000,band:'20m',mode:'SSB',receipt_indicators:{paper_image:false,eqsl_image:true,paper_received:false,eqsl_received:true}},
     {id:2,call:'TEST2',qso_date:'2026-01-02',band:'40m',mode:'FT8',receipt_indicators:{paper_image:true,eqsl_image:false,paper_received:true,eqsl_received:false}},
     {id:3,call:'TEST3',qso_date:'2026-01-03',band:'2m',mode:'FM',receipt_indicators:{paper_image:true,eqsl_image:null,paper_received:true,eqsl_received:false,errors:{eqsl_image:problem}}},
    ],meta:{total:3,total_pages:1,has_more:false}}}});
    if(endpoint==='oqrs.php'){
     if(route.request().method()==='GET')return route.fulfill({json:{data:{stations:[{station_id:1,station_callsign:'OWNER'}],eqsl_enabled:enabled,eqsl_notice:'不接受 eQSL <img src=x onerror=alert(1)>'}}});
     if(u.searchParams.get('action')==='match')return route.fulfill({json:{data:{matched:true,timezone:'UTC+8',utc:'2025-12-31 16:10:00',log_utc:'2025-12-31 16:10:00',band:'20m'}}});
     submissions++;
     assert.match(route.request().headers()['content-type'],/multipart\/form-data/);
     assert.match(route.request().postData(),/confirmed_utc/);assert.match(route.request().postData(),/"reply_route":"D"/);assert.match(route.request().postData(),/1-2-3 Test Street/);
     return route.fulfill({json:{data:{accepted:true}}});
    }
    if(String(u.pathname??u).endsWith('/qso-log.php')){if(route.request().method()!=='GET')throw new Error('Unexpected mirror sync');return route.fulfill({json:{data:{configured:false}}});}
    throw new Error('Unexpected API '+u);
   });
   await page.goto('http://127.0.0.1:8090/logbook');
   await page.waitForFunction(()=>document.querySelectorAll('#wlRows tr').length===3).catch(async e=>{console.error(await page.locator('#wlStatus').textContent(),errors);throw e;});
   assert.equal(await page.locator('thead th').count(),9);
   assert.match(await page.locator('#wlRows tr').first().locator('td').nth(2).textContent(),/14\.074391 MHz \/ 20 m.*RX 7\.076 MHz.*SSB/);
   assert.equal(await page.locator('.receipt-mark').count(),12);
   const expected=[['尚无该 QSO 的QSL卡图片','可在“收卡与图片”中上传'],['已保存该 QSO 的 eQSL 图片','不代表已收妥'],['尚未标记QSL卡收妥','上传图片不会自动标记收妥'],['已标记eQSL卡收妥','不代表QSL卡'],['已保存该 QSO 的图片','不代表已收妥'],['尚无该 QSO 的 eQSL 图片','可在“收卡与图片”中上传'],['已标记QSL卡收妥','不代表eQSL卡'],['尚未标记eQSL卡收妥','上传 eQSL 图片后自动标记']];
   for(let i=0;i<expected.length;i++){
    const mark=page.locator('.receipt-mark').nth(i);await mark.scrollIntoViewIfNeeded();await mark.focus();
    await page.waitForFunction(()=>!document.getElementById('receiptTooltip').hidden);
    const text=await page.locator('#receiptTooltip').textContent();for(const phrase of expected[i])assert.ok(text.includes(phrase),text);
    assert.equal(await mark.getAttribute('aria-describedby'),'receiptTooltip');
    const box=await page.locator('#receiptTooltip').boundingBox();assert.ok(box.x>=0&&box.x+box.width<=width&&box.y>=0&&box.y+box.height<=900,'Tooltip stays in viewport');
    await page.keyboard.press('Escape');assert.equal(await page.locator('#receiptTooltip').isVisible(),false);
   }
   const unknown=page.locator('.receipt-mark').nth(9);await unknown.scrollIntoViewIfNeeded();await unknown.hover();
   assert.match(await page.locator('#receiptTooltip').textContent(),/TABLE_NOT_FOUND/);assert.match(await page.locator('#receiptTooltip').textContent(),/Debug/);
   await unknown.focus();
   await page.locator('#receiptTooltip').hover();await page.waitForTimeout(200);assert.ok(await page.locator('#receiptTooltip').isVisible(),'Hoverable tooltip');
   await page.screenshot({path:path.join(os.tmpdir(),`qsl-receipt-${width}.png`)});
   await page.keyboard.press('Escape');
   await page.goto('http://127.0.0.1:8090/request');await page.locator('#oqrsManual').click();await page.waitForFunction(()=>document.getElementById('oqrsFields')?.disabled===false);
   assert.ok(await page.locator('#eqslNotice').isVisible());assert.equal(await page.locator('#eqslNotice img').count(),0);assert.equal(await page.locator('#oqrsRoute option[value="E"]').count(),0);
   enabled=true;await page.reload();await page.locator('#oqrsManual').click();await page.waitForFunction(()=>document.getElementById('oqrsFields')?.disabled===false);
   assert.equal(await page.locator('#eqslNotice').isVisible(),false);
   await page.locator('#oqrsRoute').selectOption('E');assert.ok(await page.locator('#eqslProofSection').isVisible());
   // paper card back: bureau by default (address optional), direct makes the address required
   assert.equal(await page.locator('#oqrsReplyRoute').inputValue(),'B');assert.equal(await page.locator('#oqrsAddress').evaluate(e=>e.required),false);
   await page.locator('#oqrsReplyRoute').selectOption('D');assert.equal(await page.locator('#oqrsAddress').evaluate(e=>e.required),true);assert.equal(await page.locator('#oqrsAddressLabel').textContent(),'收件地址');
   await page.locator('#oqrsAddress').fill('1-2-3 Test Street');
   await page.locator('#oqrsCallsign').fill('TEST1');await page.locator('#oqrsDateTimeYear').pressSequentially('202601010010');await page.locator('#oqrsFrequency').fill('14.074');await page.locator('#oqrsMode').fill('SSB');
   await page.locator('#oqrsSubmit').click();assert.equal(submissions,0);
   await page.locator('#oqrsEmail').fill('test@example.test');
   await page.locator('#oqrsProof').setInputFiles({name:'proof.png',mimeType:'image/png',buffer:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a3ioAAAAASUVORK5CYII=','base64')});
   page.on('dialog',async d=>{dialogText=d.message();allow?await d.accept():await d.dismiss();});
   allow=false;await page.locator('#oqrsSubmit').click();await page.waitForFunction(()=>document.getElementById('oqrsStatus').textContent.includes('已取消'));assert.equal(submissions,0);assert.match(dialogText,/2025-12-31 16:10:00 UTC/);
   allow=true;await page.locator('#oqrsSubmit').click();await page.waitForFunction(()=>document.getElementById('oqrsStatus').textContent.includes('申请已提交'));assert.equal(submissions,1);
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));assert.deepEqual(errors,[]);await page.close();
  }
  console.log('PASS: desktop/mobile four independent columns, eight hover/focus messages, error code and Debug guidance, viewport fit, hoverable/Escape dismissal, safe custom notice, eQSL proof requirements, UTC+8 cancel/confirm. Mock APIs only.');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
