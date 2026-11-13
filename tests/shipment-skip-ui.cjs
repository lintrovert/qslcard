// Per-card "不发送" for the shipping notice: set in the shipments list or the print window, printing then mails only
// the other cards, "恢复发送" brings it back, and a skipped card can still be sent by hand. Mock APIs only.
const assert=require('node:assert/strict'),path=require('node:path');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});
try{
 const page=await browser.newPage({locale:'zh-CN',viewport:{width:1280,height:1000}}),errors=[],writes=[];
 const cards=[1,2,3].map(i=>({id:i,call_sign:'TEST'+i,record_no:'QSL-20261120-'+String(i).padStart(8,'0'),public_token:i.toString(16).padStart(32,'0'),created_at:'2026-11-20 10:00:00',sent_date:null,status:'pending',address:'Fixture address',notification_email:'r'+i+'@example.test',notification_status:'draft',notification_error:'',notification_stale:false}));
 page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>d.accept());
 await page.addInitScript(()=>window.print=()=>window.printCalls=(window.printCalls||0)+1);
 await page.route('**/api/**',async route=>{
  const req=route.request(),url=new URL(req.url());let data;
  if(url.pathname.endsWith('site.php'))data={site_name:'Fixture',account_login:false};
  else if(url.pathname.endsWith('shipments.php'))data={cards,mail_enabled:true};
  else if(url.pathname.endsWith('settings.php'))data={return_address:'Owner'};
  else if(url.pathname.endsWith('notifications.php')){
   if(req.method()==='GET')data={enabled:true,rows:url.searchParams.get('card_ids').split(',').map(Number).map(id=>{const c=cards.find(c=>c.id===id);return {id,status:c.notification_status,last_error:'',stale:false,attempts:0,sent_at:c.notification_sent_at||null};})};
   else{
    const input=req.postDataJSON();writes.push(input);const c=cards.find(c=>c.id===input.card_id);
    if(input.action==='skip'){assert.ok(['draft','pending'].includes(c.notification_status));c.notification_status='skipped';}
    else if(input.action==='unskip'){assert.equal(c.notification_status,'skipped');c.notification_status='draft';}
    else if(input.action==='print'){data=input.card_ids.map(id=>{const k=cards.find(c=>c.id===id);if(k.notification_status==='draft')k.notification_status='pending';return {id,status:k.notification_status};});}
    else if(['send','dispatch'].includes(input.action)){c.notification_status='sent';c.notification_sent_at='2026-11-20 02:00:00';}
    else throw Error('unexpected '+input.action);
    if(!data)data={status:c.notification_status,last_error:'',sent_at:c.notification_sent_at||null};
   }
  }else throw Error(url.pathname);
  await route.fulfill({json:{data}});
 });
 await page.goto('http://127.0.0.1:8090/shipments');
 const listRow=id=>page.locator('#shipmentRows tr').filter({hasText:'TEST'+id});
 await listRow(3).locator('.notice-skip').waitFor();
 // list: card 3 set to don't send
 assert.equal(await listRow(3).locator('.notice-skip').textContent(),'不发送');
 await listRow(3).locator('.notice-skip').click();
 await page.waitForFunction(()=>[...document.querySelectorAll('#shipmentRows tr')].some(r=>r.textContent.includes('TEST3')&&r.querySelector('.notice-skipped')?.textContent.includes('不发送寄卡邮件')));
 assert.deepEqual(writes.at(-1),{card_id:3,action:'skip'});
 assert.equal(await listRow(3).locator('.notice-skip').textContent(),'恢复发送');
 // print window: card 2 set to don't send as well, then print → only card 1 is mailed
 await page.locator('#selectFiltered').click();await page.locator('#printSelected').click();await page.waitForFunction(()=>!document.getElementById('labelPrint').disabled);
 const mailRow=id=>page.locator('#labelMailRows [data-card-id="'+id+'"]');
 await mailRow(2).locator('.notice-skip').click();await page.waitForFunction(()=>document.querySelector('#labelMailRows [data-card-id="2"] .notice-skip')?.dataset.skip==='unskip');
 assert.equal(await mailRow(2).locator('.notice-skipped').textContent(),'不发送寄卡邮件');
 await page.locator('#labelPrint').click();await page.waitForFunction(()=>window.printCalls===1);
 await page.waitForFunction(()=>document.querySelector('#labelMailRows [data-card-id="1"]').textContent.includes('已提交发信服务'));
 const printed=writes.find(w=>w.action==='print');assert.deepEqual(printed.card_ids,[1],'Skipped cards are not mailed when printing');
 assert.equal(cards[1].notification_status,'skipped');assert.equal(cards[2].notification_status,'skipped');
 // a skipped card can still be sent by hand, and "恢复发送" brings it back
 assert.match(await mailRow(2).locator('button').last().textContent(),/发送邮件/);
 await mailRow(2).locator('button').last().click();await page.waitForFunction(()=>document.querySelector('#labelMailRows [data-card-id="2"]').textContent.includes('已提交发信服务'));
 assert.deepEqual({card_id:writes.at(-1).card_id,action:writes.at(-1).action},{card_id:2,action:'send'});
 await mailRow(3).locator('.notice-skip').click();await page.waitForFunction(()=>document.querySelector('#labelMailRows [data-card-id="3"] .notice-skip')?.dataset.skip==='skip');
 assert.deepEqual(writes.at(-1),{card_id:3,action:'unskip'});assert.equal(cards[2].notification_status,'draft');
 assert.deepEqual(errors,[]);
 console.log('PASS: per-card "不发送" from the list and the print window, printing mails only the other cards, manual send of a skipped card, "恢复发送". Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
