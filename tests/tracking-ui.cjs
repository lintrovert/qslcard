const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
// Tracking UI: record form (default ordinary letter, number-based detection, events, save payload), settings panel
// (write-only keys), visitor confirm page (zh/en), ship dialog on the shipments page. Mock APIs only.
const carriers=[['cn_letter','中国邮政平信','China Post ordinary letter'],['chinapost','中国邮政（挂号/小包）','China Post (registered / small packet)'],['sf','顺丰速运','SF Express'],['hkpost','香港邮政','Hongkong Post'],['jd','京东物流','JD Logistics'],['other','其他','Other']].map(([code,name,name_en])=>({code,name,name_en,has_link:code!=='cn_letter'}));
const meta={carriers,default:'cn_letter',statuses:['in_transit','delivered','returned','exception'],auto:false};
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const [width,scheme] of [[1280,'light'],[390,'dark']]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900},colorScheme:scheme});const errors=[],saves=[],settings=[];
  page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>d.accept());
  await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
  const card={id:5,record_no:'QSL-1',call_sign:'JA1AAA',sent_date:'2026-11-01',address:'x',status:'sent',incoming_card_received:0,public_token:'a'.repeat(32),tracking_carrier:'sf',tracking_no:'SF1234567890123',tracking_status:'in_transit'};
  await page.route('**/api/**',async r=>{const u=new URL(r.request().url()),endpoint=u.pathname.split('/').pop(),m=r.request().method();
   if(endpoint==='tracking.php'){
    if(u.searchParams.has('settings')){if(m==='PUT'){settings.push(r.request().postDataJSON());}return r.fulfill({json:{data:{provider:settings.at(-1)?.provider||'none',interval_hours:12,key_17track:settings.length>0,key_kuaidi100:false}}});}
    if(u.searchParams.has('card_id'))return r.fulfill({json:{data:{auto:false,tracking:{carrier:'sf',tracking_no:'SF1234567890123',custom_url:'',status:'in_transit',url:'https://t.17track.net/#nums=SF1234567890123',last_checked_at:null,check_error:'',events:[{occurred_at:'2026-11-02 03:00:00',description:'<b>快件已揽收</b>',location:'深圳',source:'manual'}]}}}});
    return r.fulfill({json:{data:meta}});}
   if(endpoint==='cards.php'){if(m==='POST'||m==='PUT'){const b=r.request().postDataJSON();saves.push(b);return r.fulfill({status:m==='POST'?201:200,json:{data:{...card,id:m==='POST'?6:5,...b}}});}return r.fulfill({json:{data:u.searchParams.get('id')?{...card,id:Number(u.searchParams.get('id'))}:[card]}});}
   if(endpoint==='shipments.php')return r.fulfill({json:{data:{cards:[card],mail_enabled:true}}});
   if(endpoint==='site.php')return r.fulfill({json:{data:{site_name:'T',account_login:false}}});
   if(endpoint==='settings.php')return r.fulfill({json:{data:{return_address:''}}});
   return r.fulfill({json:{data:[]}});});
  await page.goto('http://127.0.0.1:8090/shipments');   // records are part of card shipping
  await page.waitForFunction(()=>document.getElementById('shipmentRows')?.textContent.includes('JA1AAA'));
  // the record form is a side panel: open it for a new record
  await page.click('#newBtn');
  await page.waitForFunction(()=>document.querySelectorAll('#trackingCarrier option').length>3);
  assert.equal(await page.inputValue('#trackingCarrier'),'cn_letter','Ordinary letter is the default');
  assert.match(await page.textContent('label[for="trackingNo"]'),/平信条码（选填）/);
  // detection while typing (owner rules)
  for(const [number,code] of [['RR123456789CN','chinapost'],['RR123456789HK','hkpost'],['SF00112233','sf'],['JDV001122334','jd'],['70001234','cn_letter']]){
   await page.fill('#trackingNo',number);assert.equal(await page.inputValue('#trackingCarrier'),code,`${number} -> ${code}`);}
  await page.selectOption('#trackingCarrier','other');await page.fill('#trackingNo','XYZ123');assert.equal(await page.inputValue('#trackingCarrier'),'other','Unknown format keeps the chosen carrier');
  assert.ok(await page.locator('#trackingCustomUrl').isVisible(),'Custom link field for Other');
  // new record saves default letter without barcode
  await page.selectOption('#trackingCarrier','cn_letter');await page.fill('#trackingNo','');
  await page.fill('#callSign','JA2BBB');await page.locator('#recordState input').nth(1).check();await page.locator('#sentYear').focus();await page.keyboard.type('20261101');await page.fill('#address','Bureau');
  await page.click('button[form="cardForm"]');await page.waitForSelector('#qrImage');
  assert.deepEqual(saves[0].tracking,{carrier:'cn_letter',tracking_no:'',custom_url:'',status:'in_transit',note:''});
  // existing record: events rendered safely, link shown
  await page.keyboard.press('Escape');await page.locator('#shipmentRows tr').filter({hasText:'JA1AAA'}).locator('.record-edit').click();await page.waitForFunction(()=>document.querySelectorAll('#trackingEvents li').length===1);
  assert.equal(await page.inputValue('#trackingCarrier'),'sf');assert.equal(await page.locator('#trackingEvents b').count(),0,'Event text rendered as text');
  assert.equal(await page.getAttribute('#trackingLink','href'),'https://t.17track.net/#nums=SF1234567890123');
  assert.equal(await page.locator('#trackingRefresh').count(),0,'No lookup button while automatic lookup is off');
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-tracking-record-${scheme}-${width}.png`)});
  // settings panel (Settings page, Shipping tab): keys write-only
  await page.goto('http://127.0.0.1:8090/account#tab-services');await page.waitForFunction(()=>document.getElementById('trackingSettingsFields')?.disabled===false);
  assert.match(await page.textContent('#trackingSettingsStatus'),/未启用查询服务/);assert.equal(await page.isDisabled('#trackingMode'),true,'No service: mode not selectable');
  assert.equal(await page.locator('#tracking17Key, #trackingK100Key, #tracking51Key').count(),0,'No service: no key fields');
  await page.selectOption('#trackingProvider','51tracking');assert.equal(await page.locator('#tracking51Key').count(),1);assert.equal(await page.locator('#tracking17Key, #trackingK100Key').count(),0,'Only the chosen service\'s key');
  await page.selectOption('#trackingProvider','17track');assert.equal(await page.locator('#tracking51Key').count(),0);await page.fill('#tracking17Key','KEY-123');await page.click('#trackingSettingsForm button[type=submit]');
  await page.waitForFunction(()=>/手动查询：/.test(document.getElementById('trackingSettingsStatus').textContent));assert.equal(await page.isDisabled('#trackingInterval'),true,'Manual mode: no interval');
  assert.deepEqual(settings[0],{provider:'17track',interval_hours:12,public_tracking:false,auto_query:false,'17track_key':'KEY-123'});
  assert.equal(await page.inputValue('#tracking17Key'),'','Key not shown again');assert.equal(await page.getAttribute('#tracking17Key','placeholder'),'已设置，留空不修改');
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-tracking-form-${scheme}-${width}.png`),fullPage:true});
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'No horizontal scroll');assert.deepEqual(errors,[]);await page.close();
 }
 // visitor confirm page, Chinese and English
 for(const locale of ['zh-CN','en-US']){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width:390,height:800},locale});const errors=[];page.on('pageerror',e=>errors.push(e.message));
  await page.route('**/api/**',r=>{const endpoint=new URL(r.request().url()).pathname.split('/').pop();
   if(endpoint==='public.php')return r.fulfill({json:{data:{record_no:'QSL-1',call_sign:'JA1AAA',sent_date:'2026-11-01',received_date:null,status:'sent',incoming_card_received:false,tracking:{carrier:'chinapost',carrier_name:'中国邮政（挂号/小包）',carrier_name_en:'China Post (registered / small packet)',tracking_no:'RR123456789CN',url:'https://t.17track.net/#nums=RR123456789CN',status:'in_transit'}}}});
   return r.fulfill({json:{data:{site_name:'T'}}});});
  await page.addInitScript(l=>{try{localStorage.setItem('qsl_language',l.startsWith('zh')?'zh':'en');}catch(_){}},locale);
  await page.goto('http://127.0.0.1:8090/confirm?token='+'a'.repeat(32));
  await page.waitForFunction(()=>document.getElementById('trackingSection')?.hidden===false);
  const text=await page.textContent('#trackingSection');
  if(locale==='zh-CN')assert.match(text,/物流信息.*中国邮政（挂号\/小包）.*RR123456789CN.*运输中/s);else assert.match(text,/China Post \(registered \/ small packet\).*RR123456789CN.*In transit/s);
  assert.equal(await page.getAttribute('#trackingPublicLink','href'),'https://t.17track.net/#nums=RR123456789CN');assert.equal(await page.getAttribute('#trackingPublicLink','rel'),'noopener noreferrer');
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-tracking-confirm-${locale}.png`),fullPage:true});
  // ordinary letter with a barcode: labelled as a barcode, never a tracking link
  await page.unroute('**/api/**');
  await page.route('**/api/**',r=>{const endpoint=new URL(r.request().url()).pathname.split('/').pop();
   if(endpoint==='public.php')return r.fulfill({json:{data:{record_no:'QSL-2',call_sign:'JA1AAA',sent_date:'2026-11-01',received_date:null,status:'sent',incoming_card_received:false,tracking:{carrier:'cn_letter',carrier_name:'中国邮政平信',carrier_name_en:'China Post ordinary letter',tracking_no:'7000123456789',url:'',status:'in_transit'}}}});
   return r.fulfill({json:{data:{site_name:'T'}}});});
  await page.reload();await page.waitForFunction(()=>document.getElementById('trackingInfo')?.textContent.includes('7000123456789'));
  assert.match(await page.textContent('#trackingInfo'),locale==='zh-CN'?/条码：7000123456789/:/Barcode: 7000123456789/);
  assert.equal(await page.isHidden('#trackingPublicLink'),true,'No link for an ordinary letter');
  assert.deepEqual(errors,[]);await page.close();
 }
 console.log('PASS: record form defaults to ordinary letter with optional barcode, number-based carrier detection (owner rules), unknown formats keep the choice, save payload, safe event list, link, lookup hidden when off, write-only settings, visitor page tracking in Chinese and English. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
