const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
const base='http://127.0.0.1:8090/';
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'chrome'});
 try{
  for(const width of [1440,390,320])for(const theme of ['light','dark']){
   const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:950},locale:'zh-CN',colorScheme:theme}),errors=[],saves=[];let accept=false,fail=false;
   page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>accept?d.accept():d.dismiss());
   const defaults={},stored={};for(const kind of ['shipping','receipt','card_mailed','receipt_reminder']){defaults[kind]={enabled:true};for(const lang of ['zh','en','ja','fr','ru'])Object.assign(defaults[kind],{['subject_'+lang]:kind==='receipt'?'QSL 妥收及回卡安排':'寄卡通知',['body_'+lang]:kind==='receipt'?'QSL 已妥收，将安排回卡。{schedule}':'我们预计将在三天内寄出。'});stored[kind]={...defaults[kind]};}
   await page.addInitScript(theme=>{localStorage.setItem('qsl_theme',theme);sessionStorage.setItem('qsl_admin_token','fixture');},theme);
   await page.route('**/api/**',async route=>{
    const url=new URL(route.request().url());
    if(url.pathname.endsWith('/site.php'))return route.fulfill({json:{data:{site_name:'QSL Test',account_login:true}}});
    if(['/mail-settings.php','/account-mail.php'].some(name=>url.pathname.endsWith(name))||url.pathname.endsWith('/receipt-alerts.php')){assert.equal(route.request().method(),'GET','SMTP settings only read');return route.fulfill({status:403,json:{error:'仅系统管理员可操作。'}});}
    assert.ok(url.pathname.endsWith('/notification-settings.php'),'No email requests');const kind=url.searchParams.get('kind');assert.ok(stored[kind]);
    if(fail)return route.fulfill({status:503,json:{error:'模拟模板读取失败'}});
    if(route.request().method()==='PUT'){saves.push(kind);stored[kind]=route.request().postDataJSON();}
    return route.fulfill({json:{data:{settings:stored[kind],defaults:defaults[kind],mail_ready:true,from_address:'test@example.test',footers:{zh:'这是系统自动发送邮件，如有查询请直接回复邮件。'}}}});
   });
   await page.goto(base+'notifications?kind=receipt');await page.waitForFunction(()=>document.getElementById('notificationSettingsFields')?.disabled===false);
   assert.equal(await page.locator('#receiptTemplateTab').getAttribute('aria-selected'),'true');assert.equal(await page.locator('#notificationTemplateTitle').textContent(),'QSL 妥收与回卡邮件模板');
   assert.ok((await page.locator('#notificationTemplateTitle').boundingBox()).y<400);assert.equal(await page.locator('#notificationEnabled').isVisible(),true,'The receipt / reply notice has its own switch');
   assert.match(await page.locator('#body_zh').inputValue(),/已妥收.*回卡/);assert.equal(await page.locator('[id^=mailFooter_]').count(),0);
   assert.equal(await page.locator('#notificationBilingual').isChecked(),false);
   await page.locator('#notificationBilingual').check();
   await page.locator('#body_zh').fill('谢谢 {callsign}，QSL 卡已收到，将安排回卡。{schedule}');
   await page.locator('#shippingTemplateTab').click();assert.equal(await page.locator('#receiptTemplateTab').getAttribute('aria-selected'),'true','Cancel preserves draft');
   await page.locator('#notificationSave').click();await page.waitForFunction(()=>document.getElementById('notificationSettingsStatus').textContent==='模板已保存');assert.deepEqual(saves,['receipt']);
   await page.reload();await page.waitForFunction(()=>document.getElementById('notificationSettingsFields')?.disabled===false);assert.match(await page.locator('#body_zh').inputValue(),/^谢谢/);assert.equal(await page.locator('#notificationBilingual').isChecked(),true);
   await page.locator('#shippingTemplateTab').click();await page.waitForFunction(()=>!document.getElementById('notificationSettingsFields').disabled);assert.equal(await page.locator('#body_zh').inputValue(),defaults.shipping.body_zh);assert.equal(await page.locator('#notificationBilingual').isChecked(),false);
   await page.locator('#shippingTemplateTab').focus();
   // → walks the tabs in order: 寄卡通知 → 卡片已寄出 → 确认收卡提醒 → 妥收与回卡
   for(const next of ['card_mailed','receipt_reminder','receipt']){await page.keyboard.press('ArrowRight');await page.waitForFunction(k=>new URL(location.href).searchParams.get('kind')===k&&!document.getElementById('notificationSettingsFields').disabled,next);}
   assert.equal(new URL(page.url()).searchParams.get('kind'),'receipt');
   assert.equal(await page.locator('#notificationSettingsForm').getAttribute('aria-labelledby'),'receiptTemplateTab');assert.equal(await page.locator('#notificationBilingual').isChecked(),true);
   await page.locator('#notificationBilingual').uncheck();await page.locator('#notificationSave').click();await page.waitForFunction(()=>document.getElementById('notificationSettingsStatus').textContent==='模板已保存');
   await page.reload();await page.waitForFunction(()=>document.getElementById('notificationSettingsFields')?.disabled===false);assert.equal(await page.locator('#notificationBilingual').isChecked(),false);
   await page.screenshot({path:path.join(os.tmpdir(),`qsl-mail-editor-${width}-${theme}.png`)});assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
   fail=true;await page.reload();await page.waitForFunction(()=>document.getElementById('notificationSettingsStatus')?.textContent==='模拟模板读取失败');assert.ok(await page.locator('#notificationSave').isDisabled());
   fail=false;await page.locator('#notificationSettingsReload').click();await page.waitForFunction(()=>!document.getElementById('notificationSettingsFields').disabled);assert.match(await page.locator('#body_zh').inputValue(),/^谢谢/);assert.deepEqual(errors,[]);await page.close();
  }
  for(const [next,expected] of [['notifications?kind=receipt','notifications?kind=receipt'],['notifications?kind=shipping','notifications?kind=shipping'],['notifications?kind=receipt&url=https://example.test',''],['https://example.test','']]){
   const page=await browser.newPage({locale:'zh-CN'});await page.addInitScript(next=>sessionStorage.setItem('qsl_login_return',next),next);
   await page.route('**/api/**',route=>route.fulfill({json:{data:route.request().method()==='POST'?{token:'fixture'}:{site_name:'Fixture'}}}));
   await page.route('**/notifications?*',route=>route.fulfill({contentType:'text/html',body:'<title>Return</title>'}));await page.route('**/',route=>route.fulfill({contentType:'text/html',body:'<title>Home</title>'}));
   await page.goto(base+'login');await page.locator('#username').fill('fixture');await page.locator('#password').fill('Fixture123');await page.locator('.login-submit').click();await page.locator('#rememberNo').click();await page.waitForURL(base+expected);await page.close();
  }
  console.log('PASS: direct receipt template, visible heading, save/reload persistence, shipping isolation, dirty guard, keyboard tabs, load recovery, safe login return; 1440/390/320px light/dark. Mock APIs; no mail.');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
