const assert=require('node:assert/strict'),path=require('node:path');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
// Eyeball card request (a physical card exchanged without a QSO): opened from the QRZ widget (?type=eyeball) with the
// call sign filled in, or from the look-up step; the notice says the station mails its card only after the visitor's
// arrives; direct mail only (address required, no route choice); the visitor's mailing method is required: ordinary
// letter (no number), registered letter (number), courier (company + number; "other" needs a name); one POST with
// kind=eyeball; ?type=qso still looks the call sign up. 1280 zh / 390 en. Mock APIs only.
const couriers=[{code:'sf',names:{zh:'顺丰速运',en:'SF Express'}},{code:'dhl',names:{zh:'DHL',en:'DHL'}},{code:'other',names:{zh:'其他',en:'Other'}}];
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const [width,lang] of [[1280,'zh'],[390,'en']]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900}});const errors=[],posts=[],lookups=[];
  page.on('pageerror',e=>errors.push(e.message));
  await page.addInitScript(l=>{try{localStorage.setItem('qsl_language',l)}catch(_){}} ,lang);
  await page.route('**/api/**',async r=>{const u=new URL(r.request().url()),e=u.pathname.split('/').pop(),a=u.searchParams.get('action');
   if(e==='oqrs.php'&&a==='directory')return r.fulfill({json:{data:{stations:[{callsign:'BA1TEST'}]}}});
   if(e==='oqrs.php'&&a==='lookup'){lookups.push(u.searchParams.get('callsign'));return r.fulfill({json:{data:{callsign:u.searchParams.get('callsign').toUpperCase(),qsos:[]}}});}
   if(e==='oqrs.php'&&r.request().method()==='POST'){posts.push(r.request().postDataJSON());return r.fulfill({json:{data:{accepted:true}}});}
   if(e==='oqrs.php')return r.fulfill({json:{data:{stations:[{station_id:7,station_callsign:'BA1TEST'}],bands:['20m'],eqsl_enabled:true,couriers}}});
   return r.fulfill({json:{data:{site_name:'BA1TEST'}}});});
  // from the widget with Eyeball chosen: straight to the form, call sign filled in
  await page.goto('http://127.0.0.1:8090/request?station=BA1TEST&theme=dark&type=eyeball&callsign=bv2xyz');
  await page.waitForSelector('#oqrsEyeballFields');
  assert.equal(await page.inputValue('#oqrsEyeballCall'),'BV2XYZ');assert.equal(lookups.length,0,'No look-up for Eyeball');
  assert.equal(await page.inputValue('#oqrsEyeballStation'),'7');
  const text=await page.textContent('#oqrsEyeballFields');
  assert.match(text,lang==='zh'?/本站收到后才会安排寄出/:/sent only after yours arrives/);
  assert.ok(!/EYEBALL|无 QSO|no QSO/.test(await page.textContent('main')),'Written "Eyeball", never as "no QSO"');
  assert.equal(await page.locator('#oqrsRoute').count(),0,'No route choice: direct mail only');
  assert.equal(await page.getAttribute('#oqrsAddress','required'),'','Address required');
  // the mailing method is required; registered needs a number; courier needs company + number
  await page.fill('#oqrsAddress','No. 1 Test Road');await page.click('#oqrsSubmit');
  assert.equal(posts.length,0,'Not sent without the mailing method');
  await page.check('#oqrsSent_letter');assert.equal(await page.locator('#oqrsTracking').count(),0,'Ordinary letter: no number');
  await page.check('#oqrsSent_registered');assert.equal(await page.locator('#oqrsCourier').count(),0);
  await page.click('#oqrsSubmit');assert.equal(posts.length,0,'Registered letter needs a number');
  await page.check('#oqrsSent_express');
  assert.deepEqual(await page.locator('#oqrsCourier option:not([disabled])').allTextContents(),lang==='zh'?['顺丰速运','DHL','其他']:['SF Express','DHL','Other']);
  await page.fill('#oqrsTracking','sf 1234 5678');await page.click('#oqrsSubmit');assert.equal(posts.length,0,'Courier needs a company');
  await page.selectOption('#oqrsCourier','other');await page.click('#oqrsSubmit');assert.equal(posts.length,0,'"Other" needs a name');
  await page.fill('#oqrsCourierName','Local Post');
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'No sideways scroll at '+width);
  await page.fill('#oqrsMessage','73');await page.click('#oqrsSubmit');
  await page.waitForFunction(()=>document.querySelector('#oqrsLookupCard'));
  assert.equal(posts.length,1);
  assert.deepEqual(posts[0],{kind:'eyeball',language:lang,callsign:'BV2XYZ',station_id:'7',mail_method:'express',tracking_no:'sf 1234 5678',courier:'other',courier_name:'Local Post',address:'No. 1 Test Road',email:'',message:'73'});
  assert.match(await page.textContent('#oqrsStatus'),lang==='zh'?/Eyeball 卡申请已提交/:/Eyeball card request sent/);
  // from the look-up step; ordinary letter sends no number
  await page.click('#oqrsEyeball');await page.waitForSelector('#oqrsEyeballFields');
  assert.equal(await page.inputValue('#oqrsEyeballCall'),'BV2XYZ');
  await page.check('#oqrsSent_letter');await page.fill('#oqrsAddress','Addr');await page.click('#oqrsSubmit');
  await page.waitForFunction(()=>document.querySelector('#oqrsLookupCard'));
  assert.equal(posts[1].mail_method,'letter');assert.equal(posts[1].tracking_no,'');assert.equal(posts[1].courier,'');
  // the widget's QSO card choice still looks the call sign up
  await page.goto('http://127.0.0.1:8090/request?station=BA1TEST&theme=dark&type=qso&callsign=bv2xyz');
  await page.waitForFunction(()=>document.querySelector('#oqrsNoQso'));
  assert.deepEqual(lookups,['BV2XYZ']);
  assert.deepEqual(errors,[]);await page.close();
 }
 // the station may mail first (Settings off): no notice, the method is optional ("not mailed yet" chosen by default)
 {const page=await browser.newPage({locale:'zh-CN',viewport:{width:1280,height:900}});const posts=[];
  await page.addInitScript(()=>{try{localStorage.setItem('qsl_language','zh')}catch(_){}});
  await page.route('**/api/**',async r=>{const u=new URL(r.request().url()),e=u.pathname.split('/').pop(),a=u.searchParams.get('action');
   if(e==='oqrs.php'&&a==='directory')return r.fulfill({json:{data:{stations:[{callsign:'BA1TEST'}]}}});
   if(e==='oqrs.php'&&r.request().method()==='POST'){posts.push(r.request().postDataJSON());return r.fulfill({json:{data:{accepted:true}}});}
   if(e==='oqrs.php')return r.fulfill({json:{data:{stations:[{station_id:7,station_callsign:'BA1TEST'}],bands:[],couriers,eyeball_requires_card:false}}});
   return r.fulfill({json:{data:{site_name:'BA1TEST'}}});});
  await page.goto('http://127.0.0.1:8090/request?station=BA1TEST&type=eyeball&callsign=bv2xyz');await page.waitForSelector('#oqrsEyeballFields');
  assert.equal(await page.locator('#oqrsEyeballNotice').count(),0,'No "after your card arrives" notice when the station mails first');
  assert.equal(await page.isChecked('#oqrsSent_none'),true);assert.match(await page.textContent('#oqrsEyeballFields'),/（选填）/);
  await page.fill('#oqrsAddress','Addr');await page.click('#oqrsSubmit');await page.waitForFunction(()=>document.querySelector('#oqrsLookupCard'));
  assert.equal(posts.length,1);assert.equal(posts[0].mail_method,'');assert.match(await page.textContent('#oqrsStatus'),/申请已提交，等待电台审核/);await page.close();}
 // Settings -> Site: the switch, saved with the eQSL settings
 {const page=await browser.newPage({locale:'zh-CN',viewport:{width:1280,height:900}});await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));const puts=[];
  await page.route('**/api/**',r=>{const e=new URL(r.request().url()).pathname.split('/').pop();
   if(e==='request-options.php'){if(r.request().method()==='PUT')puts.push(r.request().postDataJSON());return r.fulfill({json:{data:{eqsl_enabled:false,eqsl_notice:'x',eqsl_notices:{zh:'x'},eqsl_notices_written:{zh:'x'},eyeball_requires_card:puts.length?puts.at(-1).eyeball_requires_card:true}}});}
   return r.fulfill({json:{data:e==='site.php'?{site_name:'T',requests_available:true,wavelog_available:true}:{}}})});
  await page.goto('http://127.0.0.1:8090/account#tab-site');await page.waitForSelector('#eyeballRequiresCard');
  assert.equal(await page.getAttribute('#eyeballRequiresCard','aria-checked'),'true','On by default');
  await page.click('#eyeballRequiresCard');await page.click('#eqslSettingsForm button[type=submit]');
  await page.waitForFunction(()=>document.querySelector('#eqslSettingsStatus')?.textContent.includes('已保存'));
  assert.equal(puts.length,1);assert.equal(puts[0].eyeball_requires_card,false);await page.close();}
 // Shipments: Eyeball requests sit with the QSO card requests, tagged EB, with how the visitor's card was mailed
 {const page=await browser.newPage({locale:'zh-CN',viewport:{width:1280,height:900}});await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
  const plan=(id,origin,notes)=>({id,revision:1,approval:'pending',replied:false,scheduled:false,origin,recipient_name:'',address:'Addr',email:'',planned_date:null,notes});
  const card=(id,call,p)=>({id:-id,record_no:'',call_sign:call,address:'Addr',created_at:'2026-11-18 10:00:00',sent_date:null,received_date:null,status:'pending',flow_status:'review',incoming_card_received:0,plan:p});
  await page.route('**/api/**',r=>{const e=new URL(r.request().url()).pathname.split('/').pop();
   if(e==='shipments.php')return r.fulfill({json:{data:{cards:[card(5,'BV2XYZ',plan(5,'eyeball','Eyeball：对方已寄出卡片（快递：顺丰速运，单号 SF123456）\n73')),card(6,'JA1AAA',plan(6,'request',''))],requests_allowed:true,sync_error:'',import:{imported:0,has_more:false},mail_enabled:false}}});
   return r.fulfill({json:{data:e==='site.php'?{site_name:'T',requests_available:true,wavelog_available:true}:{}}})});
  await page.goto('http://127.0.0.1:8090/shipments');await page.waitForSelector('[data-card-id="-5"]');
  const eb=page.locator('[data-card-id="-5"]');
  assert.equal((await eb.locator('.eyeball-tag').textContent()).trim(),'EB');assert.match(await eb.textContent(),/Eyeball 申请/);
  assert.match(await eb.locator('.eyeball-mailed').textContent(),/对方已寄出卡片（快递：顺丰速运，单号 SF123456）/);
  assert.equal(await page.locator('[data-card-id="-6"] .eyeball-tag').count(),0,'QSO card requests are not tagged');await page.close();}
 console.log('PASS: Eyeball card request — from the widget (?type=eyeball, call sign filled, no look-up) or the look-up step, notice that the card is mailed after the visitor\'s arrives, direct mail only with the address required, mailing method required (letter: no number; registered: number; courier: company + number, "other" named), one kind=eyeball POST with the chosen language, ?type=qso still looks up; mail-first setting (no notice, method optional); Settings switch saved; shipments list tags EB with the mailing details; 1280 zh / 390 en. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exit(1);});
