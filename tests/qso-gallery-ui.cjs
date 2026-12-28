const assert = require('node:assert/strict');
const path = require('node:path'), os = require('node:os');
const {chromium} = require('./playwright.cjs');
(async () => {
  const browser = await chromium.launch({headless:true,channel:'chrome'});
  try {
    for (const [width, scheme] of [[1280,'light'],[390,'light'],[390,'dark']]) {
      const page = await browser.newPage({locale:'zh-CN',viewport:{width,height:900},locale:'zh-CN',colorScheme:scheme});
      const errors=[];page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>d.accept());
      await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','test-token'));
      const png = await page.evaluate(()=>{
        const c=document.createElement('canvas');c.width=600;c.height=400;const g=c.getContext('2d');
        g.fillStyle='#eff7ff';g.fillRect(0,0,600,400);g.fillStyle='#168ccd';g.fillRect(0,0,600,110);
        g.fillStyle='white';g.font='bold 50px sans-serif';g.fillText('JA1TEST',30,75);
        g.fillStyle='#25323e';g.font='26px sans-serif';g.fillText('QSL - Confirming our QSO',30,180);g.fillText('PM95',30,245);g.fillText('73',500,350);
        return c.toDataURL('image/png').split(',')[1];
      });
      const source='a'.repeat(64),images=[];let uploadCount=0,fail=true,saves=0;
      const local={type:'qso',id:null,received:false,incoming_received_at:null,incoming_grid:'PM95',images};
      const row={qso_id:7,call_sign:'JA1TEST',time_on:'2026-10-01 03:04:05',freq_hz:14250000,band:'20m',mode:'SSB',submode:'',qsl_rcvd:'N',qsl_rcvd_date:null,eqsl_rcvd:'Y',eqsl_rcvd_date:'2026-01-01',gallery_allowed:true,local_receipt:local};
      await page.route('https://tiles.example.test/**',route=>route.fulfill({contentType:'image/png',body:Buffer.from(png,'base64')}));
      await page.route('**/api/**',async route=>{
        const u=new URL(route.request().url()), endpoint=u.pathname.split('/').pop(),method=route.request().method();
        if(endpoint==='site.php')return route.fulfill({json:{data:{site_name:'QSL Test',account_login:false,log_available:true}}});
        if(endpoint==='qso-receipt.php'){
          if(method==='POST'){
            saves++;const input=route.request().postDataJSON();assert.equal(input.source,undefined);assert.equal(input.confirm_callsign,'JA1TEST');
            assert.equal(input.received_date,'2026-10-31');
            if(input.kind==='paper'){row.qsl_rcvd=input.received?'Y':'N';row.qsl_rcvd_date=input.received_date;Object.assign(local,{id:12,received:input.received,incoming_received_at:input.received_date,incoming_grid:input.incoming_grid});}
          }
          return route.fulfill({json:{data:row}});
        }
        if(endpoint==='card-images.php'){
          if(method==='POST'){
            assert.equal(u.searchParams.get('receipt_id'),'12');assert.match(route.request().headers()['content-type'],/multipart/);
            uploadCount++;
            if(uploadCount===2&&fail){fail=false;return route.fulfill({status:500,json:{error:'模拟上传失败'}});}
            const image={id:'qso:'+uploadCount,width:600,height:400};images.push(image);return route.fulfill({status:201,json:{data:image}});
          }
          if(method==='DELETE'){const index=images.findIndex(i=>i.id===u.searchParams.get('id'));images.splice(index,1);return route.fulfill({json:{data:{deleted:true}}});}
          assert.match(u.searchParams.get('id'),/^qso:/);return route.fulfill({contentType:'image/jpeg',body:Buffer.from(png,'base64')});
        }
        if(endpoint==='received.php')return route.fulfill({json:{data:{cards:local.received?[{id:'qso:12',kind:'qso',qso_id:7,source,call_sign:row.call_sign,incoming_grid:local.incoming_grid,incoming_received_at:local.incoming_received_at,images}]:[],origin_grid:'OM89XP',map:{map_type:'xyz',tile_url:'https://tiles.example.test/{z}/{x}/{y}.png',origin_grid:'OM89XP',show_labels:0,attribution:'Test tiles'}}}});
        throw new Error('Unexpected API '+u);
      });
      await page.goto('http://127.0.0.1:8090/qso-receipt?qso_id=7');
      await page.waitForFunction(()=>document.getElementById('receiptFields')?.disabled===false);
      assert.equal(await page.locator('#receiptGrid').inputValue(),'PM95');assert.ok(await page.locator('#receiptImages').isDisabled());
      await page.locator('#receiptReceived').check();await page.locator('#receiptYear').focus();await page.keyboard.type('20261031');
      assert.equal(await page.locator('#receiptDate').inputValue(),'2026-10-31');
      const file={name:'qsl.png',mimeType:'image/png',buffer:Buffer.from(png,'base64')};
      await page.locator('#receiptImages').setInputFiles([file,file]);
      await page.waitForFunction(()=>document.getElementById('receiptImageCount').textContent==='2 / 6');
      await page.locator('#receiptSave').click();
      await page.waitForFunction(()=>document.getElementById('receiptStatus').textContent.includes('上传未完成'));
      assert.equal(images.length,1);assert.equal(await page.getByText('待上传',{exact:true}).count(),1);
      await page.locator('#receiptSave').click();await page.waitForFunction(()=>document.getElementById('receiptStatus').textContent.includes('QSL 地图'));
      assert.equal(images.length,2);assert.equal(saves,2);assert.equal(uploadCount,3);
      await page.waitForFunction(()=>[...document.querySelectorAll('.receipt-photo > button img')].every(i=>i.complete&&i.naturalWidth>0));
      await page.waitForFunction(()=>[...document.querySelectorAll('.receipt-photo footer img')].every(i=>i.complete&&i.naturalWidth>0));
      assert.equal(await page.locator('.receipt-photo > button img').first().evaluate(img=>getComputedStyle(img).filter),'none','Theme must not invert QSL artwork');
      assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
      await page.screenshot({path:path.join(os.tmpdir(),`qsl-qso-gallery-${width}-${scheme}.png`),fullPage:true});
      await page.locator('.receipt-photo > button').first().click();await page.locator('.photo-dialog').waitFor({state:'visible'});await page.keyboard.press('Escape');
      await page.locator('#receiptKind').selectOption('eqsl');assert.equal(await page.locator('#receiptImageCount').textContent(),'0 / 6','eQSL pictures are kept apart from the paper card');assert.ok(await page.locator('#receiptGrid').isHidden());assert.equal(images.length,2);
      await page.locator('#receiptKind').selectOption('paper');assert.equal(await page.locator('#receiptDate').inputValue(),'2026-10-31');
      await page.locator('#receiptMap').click();await page.waitForFunction(()=>document.querySelectorAll('.received-row').length===1);
      await page.locator('.received-row .received-edit').click();await page.waitForFunction(()=>document.getElementById('receivedReceipt').open&&document.getElementById('receiptFields')?.disabled===false);assert.equal(new URL(page.url()).pathname,'/received','Edited on this page');await page.click('#receivedReceiptClose');await page.waitForFunction(()=>!document.getElementById('receivedReceipt').open);
      await page.getByRole('link',{name:'地图定位',exact:true}).click();await page.waitForURL(url=>url.pathname==='/card-map'&&url.searchParams.get('card')==='qso:12');   // the card map, focused on this card
      await page.waitForFunction(()=>document.querySelector('.leaflet-popup-content img')?.naturalWidth>0);
      assert.equal(await page.evaluate(()=>markers.length),1);
      assert.ok(await page.evaluate(()=>markers[0].marker.getLatLng().equals(L.latLng(QslGrid.center('PM95')))));
      await page.screenshot({path:path.join(os.tmpdir(),`qsl-qso-map-${width}-${scheme}.png`),fullPage:true});
      assert.deepEqual(errors,[]);await page.close();
    }
    console.log('PASS: desktop/mobile/light/dark QSO receipt, eight-digit date, image previews, partial-upload retry without duplicates, eQSL separation, gallery map and photo viewer. Mock APIs only.');
  } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
