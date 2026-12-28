const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'chrome'});
 try{for(const width of [1440,390])for(const theme of ['light','dark']){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:1000},locale:'zh-CN',colorScheme:theme});const errors=[],writes=[],asked=[];
  page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>{asked.push(d.message());return d.dismiss();});
  await page.addInitScript(theme=>{localStorage.setItem('qsl_theme',theme);sessionStorage.setItem('qsl_admin_token','fixture');},theme);
  const source='a'.repeat(64),row={id:1,revision:1,qso_id:7,source,call_sign:'JA1TEST',received:true,replied:false,scheduled:true,planned_date:'',recipient_name:'',address:'',email:'',notes:'',origin:'receipt',approval:'approved',notice_status:'none',sync_status:'ok'};
  const request={...row,id:2,qso_id:8,call_sign:'BG1TEST',received:false,scheduled:false,origin:'request',approval:'pending',address:'<img src=x onerror=alert(1)>',email:'visitor@example.test'};
  const receipt={COL_PRIMARY_KEY:7,COL_CALL:row.call_sign,COL_TIME_ON:'2026-10-31 12:00:00',COL_BAND:'20m',COL_MODE:'FT8',COL_QSL_RCVD:'N',COL_EQSL_QSL_RCVD:'N',source,gallery_allowed:false,reply_allowed:true,reply_mail_allowed:true,reply_plan:null};
  await page.route('**/api/**',async route=>{
   const u=new URL(route.request().url()),name=u.pathname.split('/').pop(),method=route.request().method();
   if(name==='site.php')return route.fulfill({json:{data:{site_name:'QSL Test',account_login:true,log_available:true}}});
   if(name==='qso-receipt.php'){
    if(method==='POST'){const body=route.request().postDataJSON();writes.push(body);receipt.COL_QSL_RCVD=body.received?'Y':'N';receipt.reply_plan={...row,...body.reply_plan,revision:2,notice_status:body.reply_plan?.send_notice?'pending':'none'};}
    return route.fulfill({json:{data:receipt}});
   }
   if(name==='reply-plans.php'){
    if(method!=='GET'){
     const body=route.request().postDataJSON();writes.push(body);const target=body.id===2?request:row;
     if(body.action==='approve')Object.assign(target,{approval:'approved',scheduled:true,revision:target.revision+1});
     if(body.action==='ship')Object.assign(target,{replied:true,scheduled:false,dispatched_date:body.sent_date,revision:target.revision+1});
     if(body.reply_plan)Object.assign(target,body.reply_plan,{revision:target.revision+1});
     return route.fulfill({json:{data:target}});
    }
    const filter=u.searchParams.get('filter');const rows=[row,request].filter(r=>filter==='all'||filter==='review'&&r.approval==='pending'||filter==='pending'&&r.approval==='approved'&&r.scheduled&&!r.replied||filter==='replied'&&r.replied);
    return route.fulfill({json:{data:{rows,total:rows.length,page:1,has_more:false,mail_allowed:true,requests_allowed:true,import:{imported:1,has_more:false},sync_error:''}}});
   }
   if(name==='tracking.php'&&method==='GET')return route.fulfill({json:{data:{carriers:[{code:'cn_letter',name:'中国邮政平信'}],default:'cn_letter',auto:false}}});
   if(new URL(page.url()).pathname==='/shipments')return route.fulfill({json:{data:{}}}); // shipments page after the redirect
   throw Error('Unexpected API '+name);
  });
  await page.goto('http://127.0.0.1:8090/qso-receipt?qso_id=7');await page.waitForFunction(()=>document.getElementById('receiptFields')?.disabled===false);
  assert.equal(await page.locator('#receiptReply').isVisible(),false);
  await page.locator('#receiptReceived').check();await page.locator('#receiptReplyReplied').selectOption('no');await page.locator('#receiptReplyScheduled').selectOption('yes');
  assert.equal(await page.locator('#receiptReplyMail').isDisabled(),true);
  await page.locator('#receiptReplyPlanYear').focus();await page.keyboard.type('20261031');assert.equal(await page.locator('#receiptReplyDate').inputValue(),'2026-10-31');
  await page.locator('#receiptReplyEmail').fill('visitor@example.test');assert.equal(await page.locator('#receiptReplyMail').isChecked(),false);await page.locator('#receiptReplyMail').check();
  // leaving for the mail templates asks when something typed is not saved
  await page.locator('#receiptReplyNotes').fill('x');await page.locator('#receiptReplyMailTemplate').click();assert.equal(asked.length,1);assert.match(asked[0],/尚未保存/);assert.equal(new URL(page.url()).pathname,'/qso-receipt');
  await page.locator('#receiptSave').click();await page.waitForFunction(()=>document.getElementById('receiptStatus').textContent.includes('待寄出排期'));assert.equal(writes[0].reply_plan.send_notice,true);assert.equal(asked.length,1,'Saving asks nothing');
  await page.locator('#receiptKind').selectOption('eqsl');assert.equal(await page.locator('#receiptReply').isVisible(),false);
   // reply plans were merged into card shipping (Vue): old links land there with the query kept
   await page.goto('http://127.0.0.1:8090/reply-plans.html?edit=3');await page.waitForURL('**/shipments?edit=3');
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-reply-plans-${width}-${theme}.png`),fullPage:true});assert.deepEqual(errors,[]);await page.close();
 }console.log('PASS: receipt questions, optional fields, opt-in mail, eQSL separation, old reply-plans address forwards to card shipping, desktop/mobile light/dark. Mock APIs only.');}
 finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
