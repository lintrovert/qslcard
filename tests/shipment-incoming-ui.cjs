// Card shipping page: confirming the other station's Eyeball card (date, undo) and reading the message a recipient left
// when confirming receipt (chip, dialog, "有留言" filter). Mock APIs only.
const assert=require('node:assert/strict'),path=require('node:path');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});
try{for(const width of [1280,390]){
 const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900}}),errors=[],writes=[];
 await page.addInitScript((()=>{if(location.pathname!=='/login'&&!sessionStorage.getItem('qsl_admin_token'))sessionStorage.setItem('qsl_admin_token','fixture')})); // a signed-in administrator (admin pages need one)
 const eye={id:-7,record_no:'',call_sign:'BV2EYE',created_at:'2026-11-24 09:00:00',status:'pending',flow_status:'pending',incoming_card_received:0,address:'Addr',
  plan:{id:7,revision:3,approval:'approved',replied:false,scheduled:true,origin:'eyeball',recipient_name:'',address:'Addr',email:'',planned_date:null,notes:'Eyeball：对方已寄出卡片（快递：顺丰速运，单号 SF1）',received:false}};
 const msg={id:2,record_no:'QSL-20261124-00000002',call_sign:'JA1MSG',created_at:'2026-11-20 09:00:00',sent_date:'2026-11-20',received_date:'2026-11-23',status:'received',incoming_card_received:1,
  visitor_message:'Thanks for the card!\nVery nice <b>design</b>. 73',public_token:'2'.padStart(32,'0')};
 const plain={id:3,record_no:'QSL-20261124-00000003',call_sign:'K1NONE',created_at:'2026-11-20 09:00:00',sent_date:'2026-11-20',status:'sent',incoming_card_received:0,visitor_message:'',public_token:'3'.padStart(32,'0')};
 page.on('pageerror',e=>errors.push(e.message));
 await page.route('**/api/**',async route=>{
  const req=route.request(),url=new URL(req.url());let data;
  if(url.pathname.endsWith('site.php'))data={site_name:'Fixture'};
  else if(url.pathname.endsWith('shipments.php'))data={cards:[eye,msg,plain],mail_enabled:true,requests_allowed:true};
  else if(url.pathname.endsWith('reply-plans.php')){const input=req.postDataJSON();writes.push(input);assert.equal(input.action,'incoming');
   eye.incoming_card_received=input.received?1:0;eye.plan.received=input.received;eye.plan.revision++;data=eye.plan;}
  else throw Error(url.pathname);
  await route.fulfill({json:{data}});
 });
 await page.goto('http://127.0.0.1:8090/shipments');
 const row=call=>page.locator('#shipmentRows tr').filter({hasText:call});
 await row('BV2EYE').locator('.eyeball-incoming').waitFor();
 assert.equal(await row('JA1MSG').locator('.eyeball-incoming').count(),0,'Only Eyeball requests get the button');
 // confirm with a date
 await row('BV2EYE').locator('.eyeball-incoming').click();
 assert.match(await page.locator('#shipmentIncomingMailed').textContent(),/顺丰速运/);
 assert.equal(await page.locator('#shipmentIncomingUndo').count(),0);
 await page.locator('#shipmentIncomingSave').click();
 await page.waitForFunction(()=>[...document.querySelectorAll('#shipmentRows tr')].some(r=>r.textContent.includes('BV2EYE')&&r.textContent.includes('已收到')));
 assert.deepEqual({id:writes[0].id,revision:writes[0].revision,action:writes[0].action,received:writes[0].received},{id:7,revision:3,action:'incoming',received:true});
 assert.match(writes[0].received_date,/^\d{4}-\d{2}-\d{2}$/);
 // undo
 assert.equal((await row('BV2EYE').locator('.eyeball-incoming').textContent()).trim(),'修改来卡');
 await row('BV2EYE').locator('.eyeball-incoming').click();await page.locator('#shipmentIncomingUndo').click();
 await page.waitForFunction(()=>[...document.querySelectorAll('#shipmentRows tr')].some(r=>r.textContent.includes('BV2EYE')&&r.textContent.includes('未收到')));
 assert.deepEqual({action:writes[1].action,received:writes[1].received,date:writes[1].received_date},{action:'incoming',received:false,date:undefined});
 // visitor message: chip on the row, full text (plain, no HTML) in a dialog, filter
 assert.equal(await row('K1NONE').locator('.visitor-message').count(),0);
 await row('JA1MSG').locator('.visitor-message').click();
 assert.equal(await page.locator('#shipmentMessageText').textContent(),'Thanks for the card!\nVery nice <b>design</b>. 73');
 assert.equal(await page.locator('#shipmentMessageText b').count(),0,'Message shown as text');
 assert.match(await page.locator('#shipmentMessageDialog').textContent(),/签收日期：2026-11-23/);
 await page.locator('#shipmentMessageClose').click();
 if(await page.locator('#shipmentFilterPanel summary').isVisible())await page.locator('#shipmentFilterPanel summary').click();
 await page.locator('#shipmentMessages').selectOption('1');
 await page.waitForFunction(()=>document.querySelectorAll('#shipmentRows tr').length===1);
 assert.match(await page.locator('#shipmentRows').textContent(),/JA1MSG/);
 assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
 assert.deepEqual(errors,[]);await page.close();
}console.log('PASS: Eyeball card confirmed on the shipping page (date, undo, only Eyeball requests), visitor message chip, plain-text dialog with receipt date, "有留言" filter; 1280 / 390 px. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
