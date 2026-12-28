const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
// Card shipping: records of three kinds (QSO card, Eyeball card EB, item ITEM) added without a request, still to be
// mailed or mailed already, a QSO picked from the log; changing EB to ITEM; confirming a record mailed; deleting one,
// several, a message and tracking, always asked a second time. Received QSLs: editing in a window on the same page and
// deleting. Mock APIs only.
const base=process.env.QSL_TEST_URL||'http://127.0.0.1:8090';
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const [width,scheme] of [[1280,'light'],[390,'dark'],[320,'light']]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900},colorScheme:scheme}),errors=[],posts=[];let dialogs=0;
  page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>{dialogs++;d.accept();});
  await page.addInitScript(()=>{if(location.pathname!=='/login')sessionStorage.setItem('qsl_admin_token','fixture');});
  const card=(id,call,more)=>({id,record_no:'QSL-'+id,call_sign:call,created_at:'2026-11-2'+id+' 09:00:00',status:'pending',incoming_card_received:0,address:'Addr '+id,public_token:String(id).padStart(32,'0'),visitor_message:'',kind:'qso',card_kind:'',kind_fixed:false,sent_date:null,...more});
  const plan=(id,more)=>({id,revision:3,approval:'approved',replied:false,scheduled:true,origin:'request',recipient_name:'',address:'Addr',email:'',planned_date:null,notes:'',received:false,qso_id:700+id,...more});
  let cards=[card(1,'JA1QSO',{kind_fixed:true,plan:plan(11),incoming_card_received:1}),
   card(2,'BG5EYE',{kind:'eyeball',status:'sent',sent_date:'2026-11-21',flow_status:'sent',incoming_card_received:1,incoming_received_at:'2026-12-02 00:00:00',plan:plan(12,{origin:'eyeball',replied:true,scheduled:false,qso_id:null,received:true,notes:'Eyeball：对方已寄出卡片（平信，无单号）'})}),
   card(3,'K1OWN',{kind:'qso'}),card(4,'K2MSG',{status:'received',sent_date:'2026-11-20',received_date:'2026-11-25',visitor_message:'Private words'})];
  let received=[{id:1,call_sign:'JA1QSO',qso_id:711,plan_id:11,revision:3,eyeball:false,eyeball_request:false,incoming_grid:'PM95',incoming_received_at:'2026-12-03 00:00:00',images:[{id:21,width:10,height:10,hidden:false}]},
   {id:2,call_sign:'BG5EYE',qso_id:null,plan_id:12,revision:3,eyeball:true,eyeball_request:true,incoming_grid:null,incoming_received_at:'2026-12-02 00:00:00',images:[]},
   {id:3,call_sign:'K1OWN',qso_id:null,plan_id:null,revision:null,eyeball:true,eyeball_request:false,incoming_grid:null,incoming_received_at:'2026-12-01 00:00:00',images:[]},
   {id:'eqsl:7',kind:'eqsl',qso_id:7,call_sign:'JA9EQ',incoming_grid:'PM86',incoming_received_at:'2026-11-30 00:00:00',images:[{id:'eqsl:31',width:10,height:10,hidden:true}]}];
  const listed=received;const png=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==','base64');let failDelete='';
  await page.route('**/api/**',r=>{const req=r.request(),u=new URL(req.url()),name=u.pathname.split('/').pop(),m=req.method(),json=(data,status=200)=>r.fulfill({status,json:status<400?{data}:{error:data}}),body=m==='POST'||m==='PUT'?(()=>{try{return req.postDataJSON();}catch{return null;}})():null;
   if(name==='site.php')return json({site_name:'T',account_login:false,log_available:true,requests_available:true});
   if(name==='shipments.php'){if(m==='GET')return u.searchParams.has('details')?json({plan:{...cards[1].plan,call_sign:'BG5EYE',station_id:1},qso:null,station_callsign:'BA1TEST',message:'',mailed:'',card:null,related:[],bundle_cards:'each',can_review:false,can_delete:true,kind:'eyeball'}):json({cards,mail_enabled:true,requests_allowed:true});
    posts.push([name,body]);
    if(body.action==='kind'){const row=cards.find(c=>body.plan?c.plan?.id===body.plan:c.id===body.card);row.kind=body.kind;if(row.plan)row.plan.revision++;received=received.filter(c=>!(body.kind==='item'&&c.id===row.id));return json({revision:row.plan?row.plan.revision:null});}
    if(body.action==='ship'){const row=cards.find(c=>c.id===body.card);row.status='sent';row.sent_date=body.sent_date;return json({saved:true});}
    if(body.action==='delete'){if(failDelete)return json(failDelete,409);cards=cards.filter(c=>!body.items.some(i=>i.plan?c.plan?.id===i.plan:c.id===i.card));return json({deleted:body.items.length});}
    if(body.action==='delete_message'){cards.find(c=>c.id===body.card).visitor_message='';return json({deleted:true});}
    return json({saved:true});}
   if(name==='cards.php'){if(m==='GET'){const c=cards.find(c=>c.id===Number(u.searchParams.get('id')));return json({...c,plan:undefined,kind:undefined,card_kind:c.kind,reply_plan_id:c.plan?.id});}posts.push([m+' '+name+u.search,body]);const c=card(5+posts.length%4,(body?.call_sign||'X').toUpperCase(),{kind:body?.kind,status:body?.status||'sent',sent_date:body?.sent_date||null});if(m==='POST'){cards.unshift(c);return json({...c,card_kind:c.kind},201);}return json({deleted:true});}
   if(name==='logbook.php')return json({rows:[{id:900,call:'JA3NEW',qso_date:'2026-10-01 03:04:05',band:'20m',mode:'FT8',card_id:null,plan_id:null},{id:901,call:'JA3NEW',qso_date:'2026-09-01 03:04:05',band:'40m',mode:'CW',card_id:77,plan_id:null},{id:902,call:'JA3NEWX',qso_date:'2026-09-02 03:04:05',band:'40m',mode:'CW'}]});
   if(name==='received.php'){if(m==='DELETE'){posts.push(['DELETE '+name+u.search,null]);received=received.filter(c=>String(c.id)!==u.searchParams.get('id'));return json({deleted:true});}return json({cards:received.filter(c=>c.kind!=='eqsl'||u.searchParams.get('eqsl')==='1'),origin_grid:'OM89',map:{},public_gallery:{enabled:true}});}
   if(name==='qso-receipt.php'){if(m==='POST')posts.push([name,body]);return json({qso_id:711,call_sign:'JA1QSO',time_on:'2026-10-01 03:04:05',freq_hz:14250000,band:'20m',mode:'SSB',qsl_rcvd:'Y',qsl_rcvd_date:'2026-12-03',eqsl_rcvd:'N',gallery_allowed:true,reply_allowed:false,local_receipt:{type:'card',id:1,received:true,incoming_grid:body?.incoming_grid||'PM95',images:[{id:21,width:10,height:10}]},eqsl_images:[]});}
   if(name==='card-images.php')return m==='GET'&&u.searchParams.has('id')?r.fulfill({contentType:'image/png',body:png}):json([]);
   if(name==='tracking.php'){if(m==='POST'){posts.push([name,body]);return json({tracking:null,auto:false});}return json(u.searchParams.has('card_id')?{tracking:{carrier:'cn_letter',tracking_no:'AB1',custom_url:'',status:'in_transit',events:[]},auto:false}:{carriers:[{code:'cn_letter',name:'中国邮政平信'}],default:'cn_letter',auto:false});}
   if(name==='settings.php')return json({return_address:''});
   if(name==='reply-plans.php'){posts.push([name,body]);return json({card_id:2});}
   return json({});});
  const row=call=>page.locator('#shipmentRows tr').filter({hasText:call}),fits=async name=>{assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1&&[...document.querySelectorAll('dialog[open]')].every(d=>d.scrollWidth<=d.clientWidth+1)),name+': no horizontal scroll');await page.screenshot({path:path.join(os.tmpdir(),`qsl-records-${name}-${width}-${scheme}.png`)});};
  const asked=async(several=false)=>{await page.waitForFunction(()=>document.getElementById('deleteDialog')?.open);assert.equal(await page.locator('#deleteDialogSure').count(),several?1:0,'A tick only for several records');assert.equal(await page.locator('#deleteDialogRun').isDisabled(),several);return page.$$eval('#deleteDialogGoes li',l=>l.map(x=>x.textContent));},confirmed=async()=>{if(await page.locator('#deleteDialogSure').count())await page.check('#deleteDialogSure');await page.click('#deleteDialogRun');await page.waitForFunction(()=>!document.getElementById('deleteDialog').open);};
  await page.goto(base+'/shipments');await row('BG5EYE').waitFor();
  // ---- tags and filter
  assert.equal(await row('BG5EYE').locator('.eyeball-tag').textContent(),'EB');assert.equal(await row('JA1QSO').locator('.eyeball-tag,.item-tag').count(),0);await fits('list');
  // ---- a new record: the kind, waiting by default, a QSO of the log
  await page.click('#newBtn');await page.waitForSelector('#recordKind_qso');assert.ok(await page.isChecked('#recordKind_qso'));assert.equal(await page.locator('#sentYear').count(),0,'Still to be mailed: no date');assert.match(await page.textContent('#recordWaiting'),/待寄出/);
  await page.fill('#callSign','ja3new');await page.fill('#address','Somewhere 1');await page.click('#recordQsoLoad');await page.waitForSelector('#recordQsoPicker li');assert.equal(await page.locator('#recordQsoPicker li').count(),3,'Only this call sign, and "do not link"');
  const qsos=page.locator('#recordQsoPicker input[type=radio]');assert.ok(await qsos.nth(2).isDisabled(),'A QSO with a record cannot be taken again');await qsos.nth(1).check();await fits('new');
  await page.click('button[form="cardForm"]');await page.waitForFunction(()=>[...document.querySelectorAll('#shipmentRows tr')].some(r=>r.textContent.includes('JA3NEW')));
  assert.deepEqual((({kind,status,sent_date,qso_id,call_sign})=>({kind,status,sent_date,qso_id,call_sign:call_sign.toUpperCase()}))(posts.at(-1)[1]),{kind:'qso',status:'pending',sent_date:undefined,qso_id:'900',call_sign:'JA3NEW'});
  await page.keyboard.press('Escape');await page.waitForFunction(()=>!document.getElementById('cardForm'));
  // an item, mailed already: no received card, no QSO
  await page.click('#newBtn');await page.waitForSelector('#recordKind_item');await page.check('#recordKind_item');assert.equal(await page.locator('#incomingCardReceived').count(),0);assert.equal(await page.locator('#recordQsoPicker').count(),0);
  await page.locator('#recordState input').nth(1).check();await page.waitForSelector('#sentYear');await page.fill('#callSign','K7ITEM');await page.fill('#address','Item lane 2');await page.click('button[form="cardForm"]');await row('K7ITEM').waitFor();
  assert.equal(posts.at(-1)[1].kind,'item');assert.match(posts.at(-1)[1].sent_date,/^\d{4}-\d\d-\d\d$/);assert.equal(posts.at(-1)[1].incoming_card_received,false);assert.equal(await row('K7ITEM').locator('.item-tag').textContent(),'ITEM');
  await page.keyboard.press('Escape');await page.waitForFunction(()=>!document.getElementById('cardForm'));
  if(!(await page.locator('#shipmentKind').isVisible()))await page.locator('#shipmentFilterPanel summary').click();await page.selectOption('#shipmentKind','item');await page.waitForFunction(()=>document.querySelectorAll('#shipmentRows tr').length===1);await page.selectOption('#shipmentKind','');
  // ---- the owner's own record is confirmed mailed without a request
  await row('K1OWN').locator('.record-ship').click();await page.waitForFunction(()=>document.getElementById('shipmentShipDialog').open);await page.click('#shipmentShipForm button[type=submit]');await page.waitForFunction(()=>!document.getElementById('shipmentShipDialog').open);
  const shipped=posts.find(p=>p[1]?.action==='ship');assert.deepEqual([shipped[0],shipped[1].card],['shipments.php',3]);assert.match(shipped[1].sent_date,/^\d{4}-\d\d-\d\d$/);await page.waitForFunction(()=>[...document.querySelectorAll('#shipmentRows tr')].some(r=>r.textContent.includes('K1OWN')&&r.textContent.includes('旅途中')));
  // ---- a mailed Eyeball record becomes an item; its details stay locked
  await row('BG5EYE').getByRole('button',{name:'编辑',exact:true}).click();await page.waitForSelector('#shipmentPlanKind_item');assert.ok(await page.locator('#shipmentPlanAddress').isDisabled());await page.check('#shipmentPlanKind_item');await fits('kind');await page.click('#shipmentPlanForm button[type=submit]');await page.waitForFunction(()=>!document.getElementById('shipmentPlanDialog').open);
  assert.deepEqual(posts.at(-1),['shipments.php',{action:'kind',plan:12,revision:3,kind:'item'}]);await row('BG5EYE').locator('.item-tag').waitFor();assert.equal(await row('BG5EYE').locator('.eyeball-incoming').count(),0);
  await row('JA1QSO').getByRole('button',{name:'编辑',exact:true}).click();await page.waitForFunction(()=>document.getElementById('shipmentPlanDialog').open);assert.equal(await page.locator('#shipmentPlanKind_item').count(),0,'A record of a QSO keeps its kind');await page.keyboard.press('Escape');
  // ---- deleting: a message, tracking, one record, several
  await row('K2MSG').locator('.visitor-message').click();await page.click('#shipmentMessageDelete');assert.match((await asked())[0],/留言/);await confirmed();assert.deepEqual(posts.at(-1)[1],{action:'delete_message',card:4});await page.waitForFunction(()=>!document.querySelector('.visitor-message'));
  await row('K2MSG').locator('.tracking-edit').click();await page.click('#shipmentTrackingClear');await page.waitForFunction(()=>!document.getElementById('shipmentTrackingDialog').open);assert.deepEqual(posts.at(-1),['tracking.php',{action:'clear',card_id:4}]);assert.equal(dialogs,1,'Tracking is asked once');
  await row('JA1QSO').locator('.record-delete').click();let goes=await asked();assert.ok(goes.some(l=>/申请/.test(l))&&!goes.some(l=>/来卡/.test(l)),'The QSO keeps its received card: '+goes);assert.match(await page.textContent('#deleteDialogStays'),/来卡及图片保留/);await fits('delete');
  failDelete='记录已在其他页面更新，请刷新后重试。';await page.click('#deleteDialogRun');await page.waitForFunction(()=>/其他页面更新/.test(document.getElementById('deleteDialogError').textContent));assert.ok(await page.evaluate(()=>document.getElementById('deleteDialog').open));failDelete='';
  await page.click('#deleteDialogRun');await page.waitForFunction(()=>!document.getElementById('deleteDialog').open);assert.deepEqual(posts.at(-1)[1],{action:'delete',items:[{plan:11,revision:3}]});await page.waitForFunction(()=>/已删除 1 条/.test(document.getElementById('shipmentStatus').textContent));assert.equal(await row('JA1QSO').count(),0);
  assert.ok(await page.locator('#deleteSelected').isDisabled());for(const call of ['K1OWN','BG5EYE'])await row(call).locator('input[type=checkbox]').check();await page.click('#deleteSelected');goes=await asked(true);assert.ok(goes.some(l=>/对方来卡/.test(l)),'Without a QSO the received card goes too: '+goes);await confirmed();
  assert.deepEqual(new Set(posts.at(-1)[1].items.map(i=>JSON.stringify(i))),new Set(['{"card":3}','{"plan":12,"revision":4}']));
  // ---- received QSLs: everything on this page
  cards=[card(2,'BG5EYE',{kind:'eyeball',plan:plan(12,{origin:'eyeball',qso_id:null})}),card(3,'K1OWN',{kind:'eyeball',incoming_card_received:1})];posts.length=0;received=listed;
  await page.goto(base+'/received');const item=call=>page.locator('.received-row').filter({hasText:call});await item('JA1QSO').waitFor();
  await item('JA1QSO').locator('.received-edit').click();await page.waitForFunction(()=>document.getElementById('receivedReceipt').open&&document.getElementById('receiptFields')?.disabled===false);assert.equal(new URL(page.url()).pathname,'/received','No other page');await page.fill('#receiptGrid','PM96');await fits('receipt');
  await page.click('#receiptSave');await page.waitForFunction(()=>/收卡已保存/.test(document.getElementById('receiptStatus').textContent));assert.equal(posts.at(-1)[1].incoming_grid,'PM96');await page.click('#receivedReceiptClose');await page.waitForFunction(()=>!document.getElementById('receivedReceipt').open);
  await item('K1OWN').locator('.received-edit').click();await page.waitForSelector('#cardForm');assert.ok(await page.isChecked('#recordKind_eyeball'));assert.equal(await page.locator('#incomingGrid').count(),0,'An Eyeball card has no grid');assert.equal(new URL(page.url()).pathname,'/received');await page.keyboard.press('Escape');await page.waitForFunction(()=>!document.getElementById('cardForm'));
  await item('BG5EYE').locator('.received-edit').click();await page.waitForFunction(()=>document.getElementById('shipmentIncomingDialog').open);await page.check('#shipmentIncomingKind_item');await page.click('#shipmentIncomingSave');await page.waitForFunction(()=>![...document.querySelectorAll('.received-row')].some(r=>r.textContent.includes('BG5EYE')));
  assert.deepEqual(posts.at(-1),['shipments.php',{action:'kind',plan:12,revision:3,kind:'item'}],'EB → ITEM: gone from the list');
  await item('K1OWN').locator('.received-delete').click();await asked();assert.match(await page.textContent('#deleteDialogStays'),/寄送记录保留/);await confirmed();assert.equal(posts.at(-1)[0],'DELETE received.php?id=3');await page.waitForFunction(()=>document.querySelectorAll('.received-row').length===1);
  await page.check('#receivedEqsl');await item('JA9EQ').waitFor();await item('JA9EQ').locator('.received-delete').click();assert.deepEqual(await asked(),['1 张图片']);await confirmed();assert.equal(posts.at(-1)[0],'DELETE received.php?id=eqsl%3A7');
  await fits('received');assert.deepEqual(errors,[]);await page.close();
 }
 console.log('PASS: three kinds of records added without a request (waiting or mailed, QSO picked from the log), EB ↔ ITEM, confirmed mailed, deleting one / several / message / tracking asked a second time, received cards edited and deleted on their page; 1280 / 390 / 320 px, light and dark. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
