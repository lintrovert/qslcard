const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'chrome'});
 try{
  for(const width of [1440,390,320])for(const theme of ['light','dark']){
   const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:1050},locale:'zh-CN',colorScheme:theme}),errors=[],actions=[];
   let plan={id:7,revision:1,approval:'pending',replied:false,scheduled:false,origin:'request',recipient_name:'Fixture',address:'Tokyo fixture address',email:'visitor@example.test',planned_date:null,notice_status:'none',sync_status:'ok'},reserved=false,mail='draft',sent=0;
   const row=()=>({id:reserved?1:-7,record_no:reserved?'QSL-20261115-12345678':'',public_token:'1'.repeat(32),created_at:'2026-11-15 10:00:00',call_sign:'JA1TEST',address:plan.address,status:plan.replied?'sent':'pending',sent_date:plan.replied?'2026-11-15':null,flow_status:plan.replied?'sent':plan.approval==='pending'?'review':plan.approval==='declined'?'declined':'pending',plan:{...plan},notification_email:plan.email,notification_status:mail});
   page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>d.accept());
   await page.addInitScript(()=>{sessionStorage.setItem('qsl_admin_token','fixture');window.print=()=>{window.printCalls=(window.printCalls||0)+1;};});
   await page.route('**/api/**',async route=>{
    const req=route.request(),url=new URL(req.url()),input=req.method()==='GET'?null:req.postDataJSON();let data;
    if(req.url().includes('/sync.php'))return route.fulfill({json:{data:{enabled:true,changed:false,version:1,error:''}}});   // the background Wavelog sync of signed-in pages
    if(url.pathname.endsWith('site.php'))data={site_name:'QSL Fixture',account_login:true,wavelog_available:true};
    else if(url.pathname.endsWith('settings.php'))data={return_address:'Owner'};
    else if(url.pathname.endsWith('tracking.php'))data={carriers:[{code:'cn_letter',name:'中国邮政平信'},{code:'chinapost',name:'中国邮政（挂号/小包）'}],default:'cn_letter',auto:false};
    else if(url.pathname.endsWith('shipments.php')){
     if(!input)data={cards:[row()],requests_allowed:true,mail_enabled:true,import:{has_more:false}};
     else{actions.push(input.action);if(input.action==='prepare'){reserved=true;data=[row()];}else if(input.action==='print'){assert.equal(input.plans[0].revision,plan.revision);plan={...plan,approval:'approved',scheduled:true,revision:plan.approval==='pending'?plan.revision+1:plan.revision};if(input.qr&&mail==='draft')mail='pending';data=[row()];}else if(input.action==='edit'){plan={...plan,...input,revision:plan.revision+1};data={saved:true};}}
    }else if(url.pathname.endsWith('notifications.php')){if(!input)data={enabled:true,rows:[{id:1,status:mail,last_error:'',stale:false}]};else{actions.push('mail:'+input.action);if(input.action==='print')data=[{id:1,status:mail}];else{if(mail==='pending'){sent++;mail='sent';}data={status:mail,last_error:''};}}}
    else if(url.pathname.endsWith('reply-plans.php')){actions.push(input.action);if(input.action==='approve')plan={...plan,approval:'approved',scheduled:true,revision:plan.revision+1};if(input.action==='ship')plan={...plan,replied:true,scheduled:false,revision:plan.revision+1};data=plan;}
    else throw Error(url.pathname);
    await route.fulfill({json:{data}});
   });
   await page.goto('http://127.0.0.1:8090/shipments');await page.waitForFunction(()=>document.getElementById('countAll')?.textContent==='1');
   assert.equal(await page.locator('a[href="reply-plans"]').count(),0);assert.match(await page.locator('#shipmentRows').textContent(),/待审核/);
   await page.locator('#shipmentRows button').filter({hasText:'编辑'}).click();await page.locator('#shipmentPlanAddress').fill('Updated postal address');await page.locator('#shipmentPlanForm button[type=submit]').click();await page.waitForFunction(()=>!document.getElementById('shipmentPlanDialog').open);
   await page.locator('#selectAll').check();await page.locator('#printSelected').click();await page.waitForFunction(()=>document.getElementById('labelDialog').open&&!document.getElementById('labelPrint').disabled);
   assert.deepEqual(actions,['edit','prepare']);assert.equal(plan.approval,'pending');assert.equal(sent,0);assert.equal(await page.evaluate(()=>window.printCalls||0),0);
   await page.locator('#labelPrint').click();await page.waitForFunction(()=>window.printCalls===1);await page.waitForFunction(()=>document.getElementById('labelNotificationStatus').textContent.includes('已提交发信服务'));
   assert.equal(plan.approval,'approved');assert.equal(plan.replied,false);assert.equal(sent,1);assert.equal(actions.filter(a=>a==='print').length,1);
   await page.locator('#labelPrint').click();await page.waitForFunction(()=>window.printCalls===2);assert.equal(sent,1);
   await page.locator('#labelClose').click();await page.locator('#shipmentRefresh').click();await page.waitForFunction(()=>document.getElementById('countPending').textContent==='1');
   await page.locator('[data-status="pending"]').click();assert.equal(await page.locator('#shipmentRows tr').count(),1);assert.match(await page.locator('#shipmentRows').textContent(),/已提交/);
   await page.screenshot({path:path.join(os.tmpdir(),`qsl-unified-${width}-${theme}.png`)});assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
   await page.locator('#shipmentRows button').filter({hasText:'确认寄出'}).click();await page.locator('#shipmentShipForm button[type=submit]').click();await page.waitForFunction(()=>!document.getElementById('shipmentShipDialog').open);await page.locator('[data-status="sent"]').click();assert.match(await page.locator('#shipmentRows').textContent(),/旅途中/);
   assert.deepEqual(errors,[]);await page.close();
  }
  console.log('PASS: single shipment page; edit, preview without approval/mail, formal batch print auto-approval, one mail, reprint dedupe, pending/sent filters, explicit dispatch; 1440/390/320 light/dark. No real mail/printing.');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
