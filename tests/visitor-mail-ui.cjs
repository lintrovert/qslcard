// Mails to the other station: the "邮件" dialog on the card shipping page (status per mail, send, send again only after
// a confirmation) and the timing section on the Mail templates page (trigger point, delay saved). Mock APIs only.
const assert=require('node:assert/strict'),path=require('node:path');
const {chromium}=require('./playwright.cjs');
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});
try{
 const page=await browser.newPage({locale:'zh-CN',viewport:{width:1280,height:900}}),errors=[],posts=[],dialogs=[];let answer=true;
 await page.addInitScript((()=>{if(location.pathname!=='/login'&&!sessionStorage.getItem('qsl_admin_token'))sessionStorage.setItem('qsl_admin_token','fixture')})); // a signed-in administrator (admin pages need one)
 page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>{dialogs.push(d.message());answer?d.accept():d.dismiss();});
 const card={id:3,record_no:'QSL-1',call_sign:'JA1AAA',created_at:'2026-11-20 09:00:00',sent_date:'2026-11-20',status:'sent',incoming_card_received:0,notification_email:'ja1@example.test',notification_status:'sent',public_token:'3'.padStart(32,'0'),address:'Tokyo'};
 const mails=[{kind:'shipping',name:'寄卡通知（预计寄出）',node:'打印二维码标签时',enabled:false,sent_at:'2026-11-19 10:00:00',last_status:null,queued_at:null},
  {kind:'card_mailed',name:'卡片已寄出',node:'确认实际寄出时',enabled:true,sent_at:null,last_status:null,queued_at:'2026-11-25 00:00:00'},
  {kind:'receipt_reminder',name:'确认收卡提醒',node:'寄出后对方仍未扫码签收时（从寄出日期算起）',enabled:false,sent_at:null,last_status:null,queued_at:null}];
 let templ={delay_days:30};const puts=[];
 await page.route('**/api/**',async route=>{
  const req=route.request(),url=new URL(req.url());let data;
  if(url.pathname.endsWith('site.php'))data={site_name:'Fixture'};
  else if(url.pathname.endsWith('shipments.php'))data={cards:[card],mail_enabled:true};
  else if(url.pathname.endsWith('visitor-mails.php')){
   if(req.method()==='GET'){assert.equal(url.searchParams.get('card_id'),'3');data={email:'ja1@example.test',mail_ready:true,mails};}
   else{const input=req.postDataJSON();posts.push(input);const m=mails.find(x=>x.kind===input.kind);
    if(input.action==='cancel'){m.queued_at=null;return route.fulfill({json:{data:{email:'ja1@example.test',mail_ready:true,mails}}});}
    if(m.sent_at&&!input.confirm_resend)return route.fulfill({status:409,json:{error:'此邮件已发送，请确认后再次发送。'}});
    m.sent_at='2026-11-24 08:00:00';m.queued_at=null;data={email:'ja1@example.test',mail_ready:true,mails};}
  }else if(url.pathname.endsWith('notification-settings.php')){
   if(req.method()==='PUT'){const b=req.postDataJSON();puts.push(b);templ.delay_days=b.delay_days;}
   data={settings:{enabled:false,bilingual:false,subject_zh:'s',body_zh:'b',subject_en:'s',body_en:'b',subject_ja:'s',body_ja:'b',subject_fr:'s',body_fr:'b',subject_ru:'s',body_ru:'b'},defaults:{},mail_ready:true,from_address:'x@example.test',switchable:true,variables:[['callsign','对方呼号']],
    visitor_mail:{node:'寄出后对方仍未扫码签收时（从寄出日期算起）',delay_days:templ.delay_days,default_delay:30}};
  }else if(['account-mail.php','mail-settings.php','receipt-alerts.php'].some(name=>url.pathname.endsWith(name)))return route.fulfill({status:404,json:{error:'x'}});
  else throw Error(url.pathname);
  await route.fulfill({json:{data}});
 });
 await page.goto('http://127.0.0.1:8090/shipments');
 const row=page.locator('#shipmentRows tr').filter({hasText:'JA1AAA'});
 await row.locator('.visitor-mail').click();
 await page.locator('#visitorMailList li').first().waitFor();
 const item=kind=>page.locator(`#visitorMailList li[data-kind="${kind}"]`);
 assert.match(await item('shipping').textContent(),/已发送：2026-11-19 10:00 UTC/);
 assert.match(await item('card_mailed').textContent(),/已排定：2026-11-25 00:00 UTC/);
 assert.match(await item('receipt_reminder').textContent(),/未发送.*|自动发送已关闭/);
 assert.equal((await item('shipping').locator('button').textContent()).trim(),'补发');
 // a scheduled one can be taken off the list; it can still be sent by hand, so nothing is asked
 assert.equal(await page.locator('.visitor-mail-cancel').count(),1,'Only what is scheduled');await item('card_mailed').locator('.visitor-mail-cancel').click();await page.waitForFunction(()=>document.getElementById('visitorMailNotice').textContent.includes('已取消排定'));
 assert.deepEqual(posts.at(-1),{card_id:3,kind:'card_mailed',action:'cancel'});assert.equal(dialogs.length,0);assert.match(await item('card_mailed').textContent(),/未发送/);
 // send (first time): the window shows the address, so it is sent at once
 await item('receipt_reminder').locator('button').click();
 await page.waitForFunction(()=>document.getElementById('visitorMailNotice').textContent.includes('已提交发信服务'));
 assert.deepEqual(posts.at(-1),{card_id:3,kind:'receipt_reminder',confirm_resend:false});
 assert.equal(dialogs.length,0);
 // send again: cancelled → nothing; confirmed → sent with confirm_resend
 answer=false;const n=posts.length;await item('shipping').locator('button').click();
 assert.equal(posts.length,n,'Cancelled resend sends nothing');assert.match(dialogs.at(-1),/已发送过（2026-11-19 10:00 UTC）/);
 answer=true;await item('shipping').locator('button').click();
 await page.waitForFunction(n=>document.querySelectorAll('#visitorMailList li')[0].textContent.includes('2026-11-24 08:00'),n);
 assert.deepEqual(posts.at(-1),{card_id:3,kind:'shipping',confirm_resend:true});
 await page.locator('#visitorMailClose').click();
 // templates page: timing section and delay saved
 await page.goto('http://127.0.0.1:8090/notifications?kind=receipt_reminder');
 await page.locator('#notificationTiming').waitFor();
 assert.match(await page.locator('#notificationTiming').textContent(),/发送时机：寄出后对方仍未扫码签收时/);
 assert.equal(await page.locator('#notificationDelay').inputValue(),'30');
 await page.locator('#notificationDelay').fill('45');await page.locator('#notificationSave').click();
 await page.waitForFunction(()=>document.getElementById('notificationSettingsStatus').textContent.includes('模板已保存'));
 assert.equal(puts.at(-1).delay_days,45);
 assert.ok(await page.locator('#cardMailedTemplateTab, [id="card_mailedTemplateTab"]').count()>=1,'Card mailed listed');
 assert.deepEqual(errors,[]);
 console.log('PASS: per-row mail dialog (sent / queued / not sent, sent at once, send again only after a confirmation, cancel sends nothing) and template timing (trigger point, delay saved, new types listed). Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
