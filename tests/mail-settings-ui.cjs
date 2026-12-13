const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
const oauth={available:[],account:null,apps:{google:{client_id:'',secret_set:false},microsoft:{client_id:'',secret_set:false}},redirect_uri:'https://qsl.example.test/api/mail-oauth.php'};
const stored={provider:'custom',auth_type:'password',oauth,enabled:true,transport:'smtp',host:'smtp.office365.com',port:587,encryption:'tls',auth:true,username:'station@example.test',from_address:'station@example.test',from_name:'Station',reply_to:'',timeout:15,password_set:true};
const template={settings:{enabled:true,bilingual:false,subject_zh:'s',body_zh:'b',subject_en:'s',body_en:'b',subject_ja:'s',body_ja:'b',subject_fr:'s',body_fr:'b',subject_ru:'s',body_ru:'b'},defaults:{},footers:{},mail_ready:true,from_address:'station@example.test'};
async function open(browser,{width,theme,role,address='/account#tab-mail'}){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:1100}});const errors=[],calls=[];
  await page.addInitScript(t=>{localStorage.setItem('qsl_theme',t);sessionStorage.setItem('qsl_admin_token','fixture');},theme);page.on('pageerror',e=>errors.push(e.message));
  await page.route('**/api/**',async r=>{
    const url=r.request().url(),method=r.request().method();
    if(url.includes('mail-settings.php')){
      const body=method==='GET'?null:JSON.parse(r.request().postData()||'{}');calls.push({method,body});
      if(role==='member')return r.fulfill({status:403,json:{error:'仅系统管理员可操作。'}});
      if(method==='POST')return r.fulfill({json:{data:{tested:true,message:'SMTP 连接及登录成功，未发送邮件。'}}});
      if(method==='PUT'){if(body.host!==stored.host&&body.password==='')return r.fulfill({status:422,json:{error:'修改了主机、用户名或首次启用身份验证时，须重新填写密码或授权码。'}});return r.fulfill({json:{data:{...stored,...body,password:undefined,password_set:true}}});}
      return r.fulfill({json:{data:stored}});
    }
    if(url.includes('receipt-alerts.php')){
      const body=method==='GET'?null:JSON.parse(r.request().postData()||'{}');calls.push({method,body,alert:true});
      if(role==='member'&&url.includes('feature-off'))return r.fulfill({status:403,json:{error:'off'}});
      const recipient=role==='member'?{ready:false,email:'',reason:'管理员邮箱尚未验证，请先在账号设置中完成验证。'}:{ready:true,email:'owner@example.test',reason:''};
      return r.fulfill({json:{data:{enabled:body?body.enabled:false,include_message:body?body.include_message:true,recipient}}});
    }
    if(url.includes('notification-settings.php'))return r.fulfill({json:{data:template}});
    if(url.includes('site.php'))return r.fulfill({json:{data:{site_name:'Test',account_login:true,tenant_id:role==='member'?'a'.repeat(32):null}}});
    return r.fulfill({json:{data:{}}});
  });
  await page.goto('http://127.0.0.1:8090'+address);
  return {page,errors,calls};
}
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
  {const {page,errors,calls}=await open(browser,{width:1280,theme:'light',role:'member'});
   // 用户设置 → 邮件 holds only the receipt alerts; the mail server is a 系统设置 tab members never see
   await page.waitForTimeout(800);assert.equal(await page.locator('#mailServerSection').count(),0,'No mail server in 用户设置');assert.equal(calls.filter(c=>!c.alert).length,0);
   await page.waitForFunction(()=>document.getElementById('receiptAlertSection')?.hidden===false);assert.match(await page.textContent('#receiptAlertRecipient'),/尚未验证/,'Member sees why alerts cannot be sent');
   await page.goto('http://127.0.0.1:8090/system#tab-mail');await page.waitForSelector('#systemAdminOnly');assert.equal(await page.locator('#mailServerSection').count(),0,'Members get the notice only');
   assert.deepEqual(errors,[]);await page.close();}
  for(const theme of ['light','dark'])for(const width of [1280,390,320]){
   const {page,errors,calls}=await open(browser,{width,theme,role:'root',address:'/system#tab-mail'});
   await page.waitForFunction(()=>document.getElementById('mailServerSection')?.hidden===false);
   await page.waitForFunction(()=>document.getElementById('mailServerDetails')?.open); // the 系统设置 tab opens it
   assert.equal(await page.inputValue('#mailProvider'),'custom');assert.equal(await page.inputValue('#mailHost'),'smtp.office365.com');assert.equal(await page.inputValue('#mailPassword'),'','Password never prefilled');
   assert.match(await page.textContent('#mailPasswordState'),/已设置/);
   await page.fill('#mailHost','smtp.new.example.test');assert.match(await page.textContent('#mailPasswordState'),/须重新填写密码/);
   await page.click('#mailServerSave');await page.waitForFunction(()=>/须重新填写密码或授权码/.test(document.getElementById('mailServerStatus').textContent));
   await page.fill('#mailHost','smtp.office365.com');await page.fill('#mailFromName','New Name');await page.click('#mailServerSave');
   await page.waitForFunction(()=>document.getElementById('mailServerStatus')?.textContent.includes('已保存'));
   const put=calls.filter(c=>c.method==='PUT').at(-1).body;assert.equal(put.password,'');assert.equal(put.from_name,'New Name');assert.equal(put.port,587);assert.equal(put.auth,true);assert.equal(put.provider,'custom');assert.equal(put.auth_type,'password');
   await page.click('#mailServerTest');await page.waitForFunction(()=>document.getElementById('mailServerStatus')?.textContent.includes('未发送邮件'));
   assert.equal(calls.filter(c=>c.method==='POST').at(-1).body.action,'test');
   await page.uncheck('#mailAuth');assert.ok(await page.locator('#mailAuthFields').isHidden());await page.selectOption('#mailTransport','mail');assert.ok(await page.locator('#mailSmtpFields').isHidden());
   await page.locator('#mailServerDetails').scrollIntoViewIfNeeded();await page.screenshot({path:path.join(os.tmpdir(),`qsl-mail-settings-${theme}-${width}.png`),fullPage:true});
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'No horizontal scroll');
   // receipt alerts stay in 用户设置 → 邮件
   await page.goto('http://127.0.0.1:8090/account#tab-mail');
   await page.waitForFunction(()=>document.getElementById('receiptAlertSection')?.hidden===false);
   assert.match(await page.textContent('#receiptAlertRecipient'),/owner@example\.test/);assert.ok(await page.locator('#receiptAlertMessage').isDisabled(),'Message option disabled while alerts off');
   await page.check('#receiptAlertEnabled');assert.ok(await page.locator('#receiptAlertMessage').isEnabled());await page.uncheck('#receiptAlertMessage');await page.click('#receiptAlertSave');
   await page.waitForFunction(()=>document.getElementById('receiptAlertStatus')?.textContent.includes('已保存'));
   assert.deepEqual(calls.filter(c=>c.alert&&c.method==='PUT').at(-1).body,{enabled:true,include_message:false});
   assert.deepEqual(errors,[]);await page.close();
  }
  console.log('PASS: root-only SMTP section (系统设置 → 发信服务器; 用户设置 → 邮件 keeps the receipt alerts), write-only password, destination-change prompt, save/test payloads, conditional fields, light/dark desktop/mobile. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
