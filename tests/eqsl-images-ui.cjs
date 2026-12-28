const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
// Pictures of received eQSLs: uploading marks the eQSL received; the received cards page and the card map list them only
// while "显示 eQSL" is ticked (off again on the next visit); each one is made public by itself. Mock APIs only.
const base=process.env.QSL_TEST_URL||'http://127.0.0.1:8090';
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const [width,scheme] of [[1280,'light'],[390,'dark'],[320,'light']]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900},colorScheme:scheme});const errors=[],posts=[],uploads=[],reads=[],choices=[],asked=[];
  page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>{asked.push(d.message());return d.accept();});
  await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
  const png=Buffer.from(await page.evaluate(()=>{const c=document.createElement('canvas');c.width=600;c.height=400;const g=c.getContext('2d');g.fillStyle='#168ccd';g.fillRect(0,0,600,400);return c.toDataURL('image/png').split(',')[1];}),'base64');
  const row={qso_id:7,call_sign:'JA1TEST',time_on:'2026-10-01 03:04:05',freq_hz:14250000,band:'20m',mode:'SSB',submode:'',qsl_rcvd:'N',qsl_rcvd_date:null,eqsl_rcvd:'N',eqsl_rcvd_date:null,gallery_allowed:true,local_receipt:{type:'qso',id:null,received:false,incoming_grid:'PM95',images:[]},eqsl_images:[]};
  const paper={id:5,call_sign:'BV2ABC',incoming_grid:'PL05',incoming_received_at:'2026-11-03 00:00:00',images:[{id:9,width:600,height:400,hidden:false}]};
  let open=false;
  await page.route('https://tiles.example.test/**',r=>r.fulfill({contentType:'image/png',body:png}));
  await page.route('**/api/**',r=>{const u=new URL(r.request().url()),endpoint=u.pathname.split('/').pop(),method=r.request().method();
   if(endpoint==='site.php')return r.fulfill({json:{data:{site_name:'T',account_login:false,log_available:true}}});
   if(endpoint==='qso-receipt.php'){if(method==='POST'){const input=r.request().postDataJSON();posts.push(input);row.eqsl_rcvd=input.received?'Y':'N';row.eqsl_rcvd_date=input.received?input.received_date:null;}return r.fulfill({json:{data:row}});}
   if(endpoint==='card-images.php'){
    if(method==='POST'){uploads.push(u.search);const image={id:'eqsl:'+(20+uploads.length),width:600,height:400,hidden:true};row.eqsl_images.push(image);return r.fulfill({status:201,json:{data:{...image,received:false}}});}
    if(method==='DELETE'){row.eqsl_images=row.eqsl_images.filter(i=>i.id!==u.searchParams.get('id'));return r.fulfill({json:{data:{deleted:true}}});}
    return r.fulfill({contentType:'image/png',body:png});}
   if(endpoint==='received.php'){reads.push(u.search);const cards=[paper];if(u.searchParams.get('eqsl')==='1')cards.unshift({id:'eqsl:7',kind:'eqsl',qso_id:7,call_sign:'JA1TEST',incoming_grid:'PM95',incoming_received_at:'2026-12-01 00:00:00',images:row.eqsl_images});
    return r.fulfill({json:{data:{cards,origin_grid:'OM89XP',map:{map_type:'xyz',tile_url:'https://tiles.example.test/{z}/{x}/{y}.png',attribution:'',show_labels:false},public_gallery:{enabled:open}}}});}
   if(endpoint==='gallery-settings.php'){const body=r.request().postDataJSON();choices.push(body);row.eqsl_images.find(i=>i.id===body.image).hidden=body.action==='hide';return r.fulfill({json:{data:{image:body.image,hidden:body.action==='hide'}}});}
   return r.fulfill({json:{data:{}}});});
  const fits=async name=>{assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),name+': no horizontal scroll');await page.screenshot({path:path.join(os.tmpdir(),`qsl-eqsl-${name}-${width}-${scheme}.png`),fullPage:true});};
  const status=text=>page.waitForFunction(text=>document.getElementById('receiptStatus')?.textContent.includes(text),text);
  // ---- receipt page
  await page.goto(base+'/qso-receipt?qso_id=7&kind=eqsl');await page.waitForFunction(()=>document.getElementById('receiptFields')?.disabled===false);
  assert.equal(await page.inputValue('#receiptKind'),'eqsl');assert.equal(await page.isChecked('#receiptReceived'),false);assert.ok(await page.locator('#receiptGallery').isVisible());assert.ok(await page.locator('#receiptGrid').isHidden());
  assert.match(await page.textContent('#receiptEqslHint'),/自动标记 eQSL 收妥/);assert.ok(await page.locator('#receiptImages').isEnabled(),'No tick needed before choosing an eQSL picture');
  const file={name:'eqsl.png',mimeType:'image/png',buffer:png},count=text=>page.waitForFunction(text=>document.getElementById('receiptImageCount').textContent===text,text);
  await page.locator('#receiptImages').setInputFiles([file]);await count('1 / 6');
  assert.equal(await page.isChecked('#receiptReceived'),true,'The upload marks the eQSL received');assert.ok(await page.locator('#receiptReceived').isDisabled());
  await page.getByTitle('移除待上传图片').click();await count('0 / 6');assert.equal(await page.isChecked('#receiptReceived'),false,'Back to the log’s state');
  await page.locator('#receiptImages').setInputFiles([file,file]);await count('2 / 6');
  await page.selectOption('#receiptKind','paper');await count('0 / 6');assert.equal(await page.isChecked('#receiptReceived'),false,'The paper card is not touched');await page.selectOption('#receiptKind','eqsl');await count('2 / 6');assert.equal(await page.isChecked('#receiptReceived'),true);
  await page.locator('#receiptYear').focus();await page.keyboard.type('20261201');
  await page.click('#receiptSave');await status('收卡状态和 eQSL 图片已保存。');
  assert.deepEqual(uploads,['?eqsl_qso_id=7','?eqsl_qso_id=7']);assert.equal(posts.length,1);assert.equal(posts[0].kind,'eqsl');assert.equal(posts[0].received,true);assert.equal(posts[0].received_date,'2026-12-01');
  assert.equal(await page.inputValue('#receiptDate'),'2026-12-01');assert.ok(await page.locator('#receiptReceived').isEnabled());
  await page.locator('#receiptImages').setInputFiles([file]);await count('3 / 6');assert.equal(await page.inputValue('#receiptDate'),'2026-12-01','An eQSL already received keeps its date');
  await page.click('#receiptSave');await page.waitForFunction(()=>document.querySelectorAll('.receipt-photo').length===3&&!document.getElementById('receiptFields').disabled);assert.equal(posts[1].received_date,'2026-12-01');assert.deepEqual(asked,[],'Uploading asks nothing');
  await page.getByTitle('删除图片',{exact:true}).last().click();await count('2 / 6');await fits('receipt');
  // ---- received cards: off, on, one picture made public
  await page.goto(base+'/received');await page.waitForSelector('.received-row');
  assert.equal(await page.isChecked('#receivedEqsl'),false);assert.equal(await page.locator('.received-row').count(),1);assert.deepEqual(reads,['']);await fits('list-off');
  await page.check('#receivedEqsl');await page.waitForFunction(()=>document.querySelectorAll('.received-row').length===2);assert.equal(reads.at(-1),'?eqsl=1');
  const eqsl=page.locator('.received-row',{hasText:'JA1TEST'});assert.equal(await eqsl.locator('.eqsl-tag').textContent(),'eQSL');assert.equal(await page.locator('.received-row',{hasText:'BV2ABC'}).locator('.eqsl-tag').count(),0);
  await eqsl.getByRole('button',{name:'编辑记录'}).click();await page.waitForFunction(()=>document.getElementById('receivedReceipt').open&&document.getElementById('receiptKind')?.value==='eqsl');assert.equal(new URL(page.url()).pathname,'/received','Edited on this page');await page.click('#receivedReceiptClose');await page.waitForFunction(()=>!document.getElementById('receivedReceipt').open);
  const first=eqsl.locator('.gallery-visibility').first();assert.equal(await first.textContent(),'未公开 · 设为公开');assert.equal(await eqsl.locator('.is-public-hidden').count(),0,'A private eQSL is not greyed out');
  await first.click();await page.waitForFunction(()=>document.getElementById('publicGalleryStatus').textContent.includes('公开图库未开放'));
  assert.equal(await first.textContent(),'公开中 · 取消公开');assert.deepEqual(choices,[{action:'show',image:'eqsl:21'}]);assert.equal(await eqsl.locator('.gallery-visibility').nth(1).textContent(),'未公开 · 设为公开','Only the chosen picture');
  await fits('list-on');await first.click();await page.waitForFunction(()=>document.getElementById('publicGalleryStatus').textContent==='');assert.equal(choices[1].action,'hide');
  // ---- carried to the map, off on the next visit
  await page.locator('#receivedMapLink').click();await page.waitForFunction(()=>window.markers?.length===2);assert.equal(await page.isChecked('#mapEqsl'),true);
  await fits('map');await page.uncheck('#mapEqsl');await page.waitForFunction(()=>window.markers?.length===1);assert.equal(reads.at(-1),'');
  await page.check('#mapEqsl');await page.waitForFunction(()=>window.markers?.length===2);
  await page.getByRole('link',{name:'收到的 QSL',exact:true}).last().click();await page.waitForFunction(()=>document.querySelectorAll('.received-row').length===2);
  await eqsl.getByRole('link',{name:'地图定位'}).click();await page.waitForURL(u=>u.searchParams.get('card')==='eqsl:7');await page.waitForFunction(()=>document.querySelector('.leaflet-popup-content')?.textContent.includes('JA1TEST · eQSL'));
  await page.reload();await page.waitForFunction(()=>window.markers?.length===1);assert.equal(await page.isChecked('#mapEqsl'),false,'Off after opening the page again');
  await page.goto(base+'/received');await page.waitForSelector('.received-row');await page.check('#receivedEqsl');await page.waitForFunction(()=>document.querySelectorAll('.received-row').length===2);
  await page.evaluate(()=>{const link=[...document.querySelectorAll('a')].find(a=>new URL(a.href).pathname==='/dxcc');link.click();});await page.waitForURL(u=>u.pathname==='/dxcc');
  await page.goBack();await page.waitForSelector('.received-row');assert.equal(await page.isChecked('#receivedEqsl'),false,'Off after another page');assert.equal(await page.locator('.received-row').count(),1);
  assert.deepEqual(errors,[]);await page.close();
 }
 // ---- public gallery: the chosen picture carries a tag
 {const page=await browser.newPage({locale:'zh-CN'});const png=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==','base64');
  await page.route('**/api/**',r=>{const u=new URL(r.request().url());if(u.pathname.endsWith('/gallery.php'))return u.searchParams.get('image')?r.fulfill({contentType:'image/png',body:png}):r.fulfill({json:{data:{site_name:'T',items:[{call_sign:'JA1TEST',month:'2026-12',grid:'PM95',eyeball:false,eqsl:true,images:[{id:'e21',width:600,height:400}]},{call_sign:'BV2ABC',month:'2026-11',grid:'PL05',eyeball:false,eqsl:false,images:[{id:'c9',width:600,height:400}]}],origin_grid:'OM89XP',map:{map_type:'xyz',tile_url:'https://tiles.example.test/{z}/{x}/{y}.png',attribution:'',show_labels:false}}}});return r.fulfill({json:{data:{site_name:'T'}}});});
  await page.goto(base+'/gallery');await page.waitForFunction(()=>document.querySelectorAll('#galleryWall figure').length===2);
  assert.deepEqual(await page.locator('#galleryWall figure').evaluateAll(list=>list.map(f=>f.querySelector('.eqsl-tag')?.textContent||'')),['eQSL','']);await page.close();}
 console.log('PASS: eQSL pictures — upload marks received, kept apart from the paper card, listed and on the map only while ticked, off on the next visit, public one by one, tag on the public page; 1280/390/320, light/dark. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
