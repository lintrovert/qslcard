const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
// Password reset by e-mail link: (1) the request form (account or verified e-mail only, busy state, generic message,
// resend wording); (2) the link (?token=…) opens the new-password form: the token leaves the address bar at once and is
// never stored, only {action, token, passwords} are sent, password checks before sending, safe errors, cleared secrets,
// rate limit cooldown, success, no admin token, back to sign-in; (3) a malformed link falls back to the request form.
// Light/dark, 1280/390/320 px. Mock API only.
const token='0123456789abcdef'.repeat(4);
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'chrome'});
 try{
  for(const theme of ['light','dark'])for(const width of [1280,390,320]){
   const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:950}}),errors=[];
   let calls=0,mode='request',release;
   const identifier=width===390?'verified@example.test':'Fixture';
   page.on('pageerror',e=>errors.push(e.message));
   await page.addInitScript(theme=>{localStorage.setItem('qsl_theme',theme);sessionStorage.setItem('qsl_admin_token','unrelated-session');},theme);
   await page.route('**/api/**',async route=>{
    const req=route.request();
    if(req.method()==='GET')return route.fulfill({json:{data:{site_name:'QSL 卡片寄送管理',account_login:true}}});
    calls++;assert.ok(req.url().endsWith('/password-reset.php'));assert.equal(req.headers()['x-admin-token'],undefined);
    const input=req.postDataJSON();
    if(mode==='request'){
     assert.deepEqual(input,{action:'request',identifier});
     await new Promise(resolve=>{release=resolve;});
     return route.fulfill({json:{data:{message:'如所填账号或邮箱符合找回条件，重置链接将发送至已验证邮箱，请稍后查收。'}}});
    }
    assert.deepEqual(Object.keys(input).sort(),['action','new_password','new_password_confirm','token']);
    assert.equal(input.action,'confirm');assert.equal(input.token,token);
    assert.equal(input.new_password,'ABCDEFG1');assert.equal(input.new_password_confirm,input.new_password);
    if(mode==='invalid')return route.fulfill({status:422,json:{error:'重置链接无效、已过期或已使用 <img src=x onerror=alert(1)>'}});
    if(mode==='limited')return route.fulfill({status:429,headers:{'Retry-After':'1'},json:{error:'找回请求过于频繁，请稍后再试。'}});
    return route.fulfill({json:{data:{reauthenticate:true}}});
   });
   // (1) request a link
   await page.goto('http://127.0.0.1:8090/login');await page.locator('a[href="/password-reset"]').click();
   await page.waitForFunction(()=>!!window.QSL_FEATURES);
   assert.equal(await page.locator('#siteNavigation').count(),0);
   assert.equal(await page.locator('#recoveryPassword').count(),0,'No password fields before the link');
   assert.equal(await page.locator('#recoveryCode').count(),0,'No code to type any more');
   await page.locator('#recoveryIdentifier').fill(identifier);
   await page.locator('#recoverySubmit').click();
   await page.waitForFunction(()=>document.getElementById('recoveryForm').getAttribute('aria-busy')==='true');
   assert.equal(await page.locator('#recoverySubmit').isDisabled(),true);
   for(let i=0;i<100&&!release;i++)await new Promise(r=>setTimeout(r,10));assert.ok(release);release();
   await page.waitForFunction(()=>document.getElementById('recoveryStatus').textContent.includes('重置链接将发送'));
   assert.equal(calls,1);assert.match(await page.locator('#recoverySubmit').textContent(),/请等待|重新发送重置链接/);
   // (2) the link from the e-mail
   calls=0;mode='invalid';
   await page.goto('http://127.0.0.1:8090/password-reset?token='+token);
   await page.waitForSelector('#recoveryPassword');
   assert.equal(new URL(page.url()).searchParams.get('token'),null,'Token removed from the address bar');
   assert.equal(await page.locator('#recoveryIdentifier').count(),0,'No account to type on the link page');
   const fill=async(password='ABCDEFG1',confirm=password)=>{await page.locator('#recoveryPassword').fill(password);await page.locator('#recoveryPasswordConfirm').fill(confirm);};
   await fill('short');await page.locator('#recoverySubmit').click();assert.equal(calls,0);
   await fill('abcdefghijkl');await page.locator('#recoverySubmit').click();assert.equal(calls,0);
   await fill('密'.repeat(25));await page.locator('#recoverySubmit').click();assert.equal(calls,0);
   await fill('ChangedPassword!2026','DifferentPassword!2026');await page.locator('#recoverySubmit').click();assert.equal(calls,0);
   await fill();await page.locator('#recoverySubmit').click();await page.waitForFunction(()=>document.getElementById('recoveryStatus').textContent.includes('重置链接无效'));
   assert.equal(await page.locator('#recoveryStatus img').count(),0);
   for(const id of ['recoveryPassword','recoveryPasswordConfirm'])assert.equal(await page.locator('#'+id).inputValue(),'');
   assert.equal(await page.evaluate(t=>JSON.stringify({...localStorage,...sessionStorage}).includes('ChangedPassword')||JSON.stringify({...localStorage,...sessionStorage}).includes(t),token),false,'No secrets stored');
   mode='limited';await fill();await page.locator('#recoverySubmit').click();
   await page.waitForFunction(()=>document.getElementById('recoveryStatus').textContent.includes('过于频繁'));
   assert.equal(await page.locator('#recoverySubmit').isDisabled(),true);
   await page.waitForFunction(()=>!document.getElementById('recoverySubmit').disabled);
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
   await page.screenshot({path:path.join(os.tmpdir(),`qsl-password-recovery-${theme}-${width}.png`),fullPage:true});
   mode='success';await fill();await page.locator('#recoverySubmit').click();await page.waitForFunction(()=>document.getElementById('recoveryForm').hidden);
   assert.match(await page.locator('#recoveryStatus').textContent(),/密码已重置/);
   assert.equal(await page.evaluate(()=>sessionStorage.getItem('qsl_admin_token')),'unrelated-session');
   await page.locator('#recoveryLogin').click();await page.waitForURL('**/login');
   // (3) a malformed link: back to asking for a new one
   await page.goto('http://127.0.0.1:8090/password-reset?token=not-a-token');
   await page.waitForSelector('#recoveryIdentifier');
   assert.match(await page.locator('#recoveryStatus').textContent(),/重置链接无效/);assert.equal(new URL(page.url()).searchParams.get('token'),null);
   assert.deepEqual(errors,[]);await page.close();
  }
  console.log('PASS: password reset by link light/dark 1280/390/320px — request form (account / verified e-mail only, busy, generic message, resend), link page (token removed from the address and never stored, only token + passwords sent, password checks, safe errors, cleared secrets, cooldown, success), malformed link back to the request form, no admin token, back to sign-in. Mock API only.');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
