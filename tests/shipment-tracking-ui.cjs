// Tracking from the card-shipping list (change the number, look it up — a changed number is saved first), and what the
// visitor sees: a dated snapshot with a "not live" note when visitor tracking is off, live wording when it is on.
// Mock APIs only.
const assert=require('node:assert/strict'),path=require('node:path');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});
try{
 const page=await browser.newPage({locale:'zh-CN',viewport:{width:1280,height:1000}}),errors=[],writes=[];
 const cards=[{id:1,call_sign:'TEST1',record_no:'QSL-20261120-00000001',public_token:'1'.padStart(32,'0'),created_at:'2026-11-20 10:00:00',sent_date:'2026-11-20',status:'sent',address:'Fixture'}];
 let stored={carrier:'sf',tracking_no:'SF1111111111111',custom_url:'',status:'in_transit',url:'https://t.17track.net/#nums=SF1111111111111',last_checked_at:null,check_error:'',events:[]};
 page.on('pageerror',e=>errors.push(e.message));
 await page.route('**/api/**',async route=>{
  const req=route.request(),url=new URL(req.url());let data;
  if(url.pathname.endsWith('site.php'))data={site_name:'Fixture',account_login:false};
  else if(url.pathname.endsWith('shipments.php'))data={cards,mail_enabled:true};
  else if(url.pathname.endsWith('tracking.php')){
   if(req.method()==='GET')data=url.searchParams.get('card_id')?{tracking:stored,auto:true}:{carriers:[{code:'cn_letter',name:'中国邮政平信'},{code:'sf',name:'顺丰速运'}],default:'cn_letter',auto:true};
   else{const input=req.postDataJSON();writes.push(input);
    if(input.action==='save'){stored={...stored,carrier:input.carrier,tracking_no:input.tracking_no,status:input.status,last_checked_at:null,events:[]};data={tracking:stored,auto:true};}
    else{assert.equal(input.action,'refresh');stored={...stored,last_checked_at:'2026-11-20 03:00:00',events:[{occurred_at:'2026-11-20 02:00:00',description:'快件已揽收',location:'深圳'}]};data={tracking:stored,auto:true};}}
  }else throw Error(url.pathname);
  await route.fulfill({json:{data}});
 });
 await page.goto('http://127.0.0.1:8090/shipments');
 await page.locator('#shipmentRows .tracking-edit').click();
 await page.waitForFunction(()=>document.getElementById('trackingNo')?.value==='SF1111111111111');
 assert.match(await page.locator('#shipmentTrackingDialog').textContent(),/TEST1 · QSL-20261120-00000001/);
 // change the number, then look it up: saved first, then queried
 await page.locator('#trackingNo').fill('sf2222222222222');
 await page.locator('#trackingRefresh').click();
 await page.waitForFunction(()=>document.getElementById('trackingEvents')?.textContent.includes('快件已揽收'));
 assert.deepEqual(writes.map(w=>w.action),['save','refresh']);assert.equal(writes[0].tracking_no,'SF2222222222222');assert.equal(writes[1].card_id,1);
 assert.match(await page.locator('#trackingCheck').textContent(),/上次查询 2026-11-20 03:00:00 UTC/);
 // unchanged number: the lookup does not save again
 await page.locator('#trackingRefresh').click();
 await page.waitForTimeout(300);assert.deepEqual(writes.map(w=>w.action),['save','refresh','refresh']);
 await page.locator('#shipmentTrackingSave').click();await page.waitForFunction(()=>document.getElementById('shipmentTrackingStatus').textContent.includes('物流信息已保存'));
 await page.locator('#shipmentTrackingClose').click();

 // visitor: snapshot (off) and live (on)
 const visitor=await browser.newPage({locale:'zh-CN',viewport:{width:390,height:900}});
 let live=false;
 await visitor.route('**/api/**',async route=>{
  const url=new URL(route.request().url());
  if(url.pathname.endsWith('site.php'))return route.fulfill({json:{data:{site_name:'Fixture'}}});
  await route.fulfill({json:{data:{call_sign:'TEST1',record_no:'QSL-20261120-00000001',sent_date:'2026-11-20',status:'sent',received_date:null,
   tracking:{carrier:'sf',carrier_names:{zh:'顺丰速运',en:'SF Express'},tracking_no:'SF2222222222222',url:'https://t.17track.net/#nums=SF2222222222222',status:'in_transit',live,updated_at:'2026-11-20 03:00:00',events:[{occurred_at:'2026-11-20 02:00:00',description:'快件已揽收',location:'深圳'}]}}}});
 });
 await visitor.goto('http://127.0.0.1:8090/confirm?token='+'1'.padStart(32,'0'));
 await visitor.waitForFunction(()=>!document.getElementById('trackingSection').hidden);
 assert.match(await visitor.locator('#trackingNote').textContent(),/2026-11-20 03:00 UTC.*不会实时更新.*自行查询/);
 assert.match(await visitor.locator('#trackingEvents').textContent(),/快件已揽收 · 深圳/);
 assert.equal(await visitor.locator('#trackingPublicLink').getAttribute('href'),'https://t.17track.net/#nums=SF2222222222222');
 live=true;await visitor.reload();await visitor.waitForFunction(()=>!document.getElementById('trackingSection').hidden);
 const note=await visitor.locator('#trackingNote').textContent();assert.match(note,/物流信息更新于 2026-11-20 03:00 UTC/);assert.doesNotMatch(note,/不会实时更新/);
 assert.equal(await visitor.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
 assert.deepEqual(errors,[]);
 console.log('PASS: tracking dialog from the shipping list (changed number saved before the lookup, plain lookup, save), visitor snapshot note with time and "not live" wording, live wording, carrier events, link, 390 px. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
