// 用户设置 for members (mocked APIs): 地图 — the site map by default with only its type named, never its address,
// a reminder with official links to get your own key, their own map starting from the built-in one, the saved
// choice; the system administrator gets no choice. 邮件 → 发信邮箱 — the site mailbox by default; their own with a
// provider list that fills in server / port / encryption, names what goes in the password box (授权码, app password,
// password) and links to the provider's guide (Outlook.com: account sign-in only, see mail-oauth-ui.cjs); test and save payloads; a saved password kept when left blank; back to
// the site mailbox; the system administrator is pointed to 系统设置 → 发信服务器. 1280 / 390 px, light and dark.
const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
const base='http://127.0.0.1:8090',tenant='c'.repeat(32);
const osm='https://tile.openstreetmap.org/{z}/{x}/{y}.png';
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'chrome'});
 try{
  for(const width of [1280,390])for(const theme of ['light','dark']){
   const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:950},colorScheme:theme}),errors=[],writes=[];let member=true;
   const maps={map_type:'xyz',tile_url:osm,origin_grid:'PM95',attribution:'OpenStreetMap contributors',show_labels:0,overrides:{qso:null,dxcc:null,cards:null},use_site:true,site:{map_type:'tianditu_w',keyed:true}};
   let mailbox={member:true,site_ready:true,mode:'site',settings:null,oauth:{available:[],account:null}};
   page.on('pageerror',e=>errors.push(e.message));
   await page.addInitScript(theme=>{localStorage.setItem('qsl_theme',theme);localStorage.setItem('qsl_language','zh');sessionStorage.setItem('qsl_admin_token','fixture');},theme);
   await page.route('**/api/**',async route=>{
    const req=route.request(),name=new URL(req.url()).pathname.split('/').pop(),json=data=>route.fulfill({json:{data}});
    if(name==='site.php')return json({site_name:'QSL Test',account_login:true,tenant_id:member?tenant:null,log_available:false});
    if(name==='map-settings.php'){
     if(req.method()==='PUT'){const body=req.postDataJSON();writes.push(['map',body]);
      if(body.use_site===true)maps.use_site=true;else Object.assign(maps,{map_type:body.map_type,tile_url:body.tile_url,attribution:body.attribution,show_labels:body.show_labels?1:0,use_site:member?false:undefined});}
     const answer={...maps};if(!member){delete answer.use_site;delete answer.site;}return json(answer);
    }
    if(name==='account-mail.php'){
     if(!member)return json({member:false,site_ready:true});
     if(req.method()==='POST'){writes.push(['mail-test',req.postDataJSON()]);return json({tested:true,message:'SMTP 连接及登录成功，未发送邮件。'});}
     if(req.method()==='PUT'){const body=req.postDataJSON();writes.push(['mail',body]);
      mailbox=body.mode==='site'?{...mailbox,mode:'site',settings:null}:{...mailbox,mode:'own',settings:{provider:body.provider,auth_type:body.auth_type,host:body.host,port:body.port,encryption:body.encryption,username:body.username,from_name:body.from_name,password_set:true}};}
     return json(mailbox);
    }
    if(name==='receipt-alerts.php')return json({enabled:false,include_message:true,recipient:{ready:true,email:'me@example.test'}});
    return route.fulfill({status:403,json:{error:'模拟：此处不需要'}});
   });

   // ---- 地图: a member on the site map
   await page.goto(base+'/account#tab-maps');await page.waitForSelector('#mapSourceChoice');
   await page.waitForFunction(()=>document.getElementById('mapUseSite')?.closest('fieldset')?.disabled===false);
   assert.equal(await page.isChecked('#mapUseSite'),true);
   assert.match(await page.textContent('#mapSiteNote'),/天地图（墨卡托 \/ w）.*地图地址和密钥不会显示/);
   assert.equal(await page.locator('#mapSettings').isVisible(),false,'No tile fields while on the site map');
   assert.equal(await page.locator('#mapOverrides').isVisible(),false);
   const links=await page.locator('#mapKeyAdvice a').evaluateAll(as=>as.map(a=>[a.textContent.trim(),a.getAttribute('href'),a.target,a.rel]));
   assert.deepEqual(links.map(l=>l[1]),['https://console.tianditu.gov.cn/','https://cloud.maptiler.com/account/keys/']);
   assert.ok(links.every(l=>l[2]==='_blank'&&l[3].includes('noopener')),'Key links open in a new tab');
   assert.equal(await page.evaluate(()=>document.body.innerHTML.includes('tianditu.gov.cn/vec')),false,'Site map address nowhere on the page');
   await page.click('#mapSettingsForm button[type=submit]');await page.waitForFunction(()=>document.getElementById('mapSettingsStatus')?.textContent==='地图设置已保存');
   assert.deepEqual(writes.at(-1),['map',{use_site:true}],'Site map choice saved alone');
   if(width>=1024)await page.screenshot({path:path.join(os.tmpdir(),`qsl-member-maps-site-${theme}.png`),fullPage:true});
   // their own map: starts from the built-in map, saved with use_site false
   await page.click('label:has(#mapUseOwn)');await page.waitForSelector('#mapSettings',{state:'visible'});
   assert.equal(await page.inputValue('#mapTileUrl'),osm,'Own map starts from the built-in one');
   assert.equal(await page.locator('#mapSiteNote').count(),0);
   await page.fill('#mapTileUrl','https://tiles.mine.example/{z}/{x}/{y}.png');
   await page.click('#mapSettingsForm button[type=submit]');await page.waitForFunction(()=>document.getElementById('mapSettingsStatus')?.textContent==='地图设置已保存');
   const own=writes.at(-1)[1];assert.equal(own.use_site,false);assert.equal(own.tile_url,'https://tiles.mine.example/{z}/{x}/{y}.png');assert.deepEqual(own.overrides,{qso:null,dxcc:null,cards:null});
   assert.equal(await page.isChecked('#mapUseOwn'),true,'Redrawn from the answer');

   // ---- 邮件 → 发信邮箱
   await page.goto(base+'/account#tab-mail');await page.waitForSelector('#mailboxSection:not([hidden])');
   await page.waitForFunction(()=>document.getElementById('mailboxFields')?.disabled===false);
   assert.equal(await page.isChecked('#mailboxSite'),true);assert.equal(await page.textContent('#mailboxSiteNote').then(s=>s.trim()),'邮件由本站的发信邮箱代发。');
   assert.equal(await page.locator('#mailboxTest').count(),0,'Nothing to test on the site mailbox');
   await page.click('label:has(#mailboxOwn)');await page.waitForSelector('#mailboxProvider');
   const fields=async()=>({host:await page.inputValue('#mailboxHost'),port:await page.inputValue('#mailboxPort'),enc:await page.inputValue('#mailboxEncryption'),
     secret:(await page.locator('label[for=mailboxPassword]').textContent()).trim(),link:await page.locator('#mailboxGuideLink').getAttribute('href',{timeout:500}).catch(()=>null),guide:await page.textContent('#mailboxGuide')});
   let f=await fields();
   assert.deepEqual([f.host,f.port,f.enc,f.secret,f.link],['smtp.qq.com','465','ssl','授权码','https://help.mail.qq.com/detail/106/985'],'QQ preset');
   assert.match(f.guide,/密码框填写：授权码/);assert.match(f.guide,/生成授权码/);
   assert.equal(await page.getAttribute('#mailboxHost','readonly'),'','Preset server is fixed');
   await page.selectOption('#mailboxProvider','outlook');
   assert.deepEqual([await page.inputValue('#mailboxHost'),await page.inputValue('#mailboxPort'),await page.inputValue('#mailboxEncryption')],['smtp-mail.outlook.com','587','tls'],'Outlook preset');
   assert.equal(await page.locator('#mailboxPassword').count(),0,'Outlook.com has no password box');assert.equal(await page.locator('#mailboxAuthPassword').count(),0,'Outlook.com signs in with OAuth only');
   assert.match(await page.textContent('#mailboxGuide'),/不再接受用密码发信/);assert.match(await page.textContent('#mailboxOAuthMissing'),/系统管理员尚未开放 Microsoft 账号授权/);
   await page.selectOption('#mailboxProvider','office365');f=await fields();
   assert.deepEqual([f.host,f.port,f.enc,f.secret],['smtp.office365.com','587','tls','密码'],'Microsoft 365 opens on its password while no app is set up');assert.match(f.guide,/经过身份验证的 SMTP/);assert.match(f.guide,/默认关闭/);
   await page.selectOption('#mailboxProvider','gmail');f=await fields();
   assert.deepEqual([f.host,f.secret,f.link],['smtp.gmail.com','应用专用密码','https://support.google.com/accounts/answer/185833'],'Gmail preset');
   await page.selectOption('#mailboxProvider','exmail');f=await fields();assert.equal(f.host,'smtp.exmail.qq.com');assert.match(f.guide,/客户端专用密码/);
   await page.selectOption('#mailboxProvider','custom');f=await fields();assert.equal(f.link,null);assert.equal(f.secret,'密码或授权码');
   assert.equal(await page.getAttribute('#mailboxHost','readonly'),null,'Other mailbox: server editable');
   await page.selectOption('#mailboxProvider','qq');
   await page.fill('#mailboxUsername','12345@qq.com');await page.fill('#mailboxPassword','abcdabcdabcdabcd');await page.fill('#mailboxFromName','VR2ABC');
   await page.click('#mailboxTest');await page.waitForFunction(()=>document.getElementById('mailboxStatus')?.textContent==='SMTP 连接及登录成功，未发送邮件。');
   assert.deepEqual(writes.at(-1),['mail-test',{action:'test',settings:{provider:'qq',auth_type:'password',host:'smtp.qq.com',port:465,encryption:'ssl',username:'12345@qq.com',password:'abcdabcdabcdabcd',from_name:'VR2ABC'}}]);
   await page.click('#mailboxSave');await page.waitForFunction(()=>document.getElementById('mailboxStatus')?.textContent==='发信邮箱已保存');
   assert.deepEqual(writes.at(-1),['mail',{mode:'own',provider:'qq',auth_type:'password',host:'smtp.qq.com',port:465,encryption:'ssl',username:'12345@qq.com',password:'abcdabcdabcdabcd',from_name:'VR2ABC'}]);
   assert.equal(await page.inputValue('#mailboxPassword'),'','Password cleared after saving');
   assert.equal(await page.getAttribute('#mailboxPassword','placeholder'),'已保存，留空不修改');assert.equal(await page.getAttribute('#mailboxPassword','required'),null);
   await page.click('#mailboxSave');await page.waitForFunction(()=>document.getElementById('mailboxStatus')?.textContent==='发信邮箱已保存');
   assert.equal(writes.at(-1)[1].password,'','Blank password sent to keep the saved one');
   await page.fill('#mailboxUsername','other@qq.com');assert.notEqual(await page.getAttribute('#mailboxPassword','required'),null,'A new account needs its password');
   if(width>=1024)await page.screenshot({path:path.join(os.tmpdir(),`qsl-member-mailbox-${theme}.png`),fullPage:true});
   await page.click('label:has(#mailboxSite)');await page.click('#mailboxSave');await page.waitForFunction(()=>document.getElementById('mailboxStatus')?.textContent==='发信邮箱已保存');
   assert.deepEqual(writes.at(-1),['mail',{mode:'site'}]);assert.equal(await page.isChecked('#mailboxSite'),true);
   assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true,'no sideways scrolling');
   assert.equal(new Set(await page.locator('[id]').evaluateAll(els=>els.map(e=>e.id))).size,await page.locator('[id]').count(),'no duplicate ids');

   // ---- the system administrator: no map choice, mail pointed to 系统设置
   member=false;await page.goto(base+'/account#tab-maps');await page.reload();await page.waitForSelector('#mapSettings',{state:'visible'});
   assert.equal(await page.locator('#mapSourceChoice').count(),0);assert.match(await page.textContent('#mapSettings'),/成员默认使用这里的地图，看不到地址和密钥/);
   await page.goto(base+'/account#tab-mail');await page.reload();await page.waitForSelector('#mailboxRootNote');
   assert.equal(await page.locator('#mailboxRootNote a').getAttribute('href'),'/system#tab-mail');assert.equal(await page.locator('#mailboxForm').count(),0);
   assert.deepEqual(errors,[]);await page.close();
  }
  console.log('PASS: member maps (site map by default with only its type named, no address or key on the page, official key links, own map from the built-in one, saved choice; no choice for the system administrator) and sending mailbox (site by default, provider presets fill server / port / encryption and name 授权码 / app password / password with official guides, test and save payloads, saved password kept when blank, new account needs it, back to the site mailbox; system administrator pointed to 系统设置), 1280 / 390 light and dark. Mock APIs only.');
 }finally{await browser.close()}
})().catch(e=>{console.error(e);process.exit(1)});
