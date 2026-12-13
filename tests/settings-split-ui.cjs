// 用户设置 / 系统设置 (mocked APIs): the sidebar section 设置 lists 用户设置 for everyone and 系统设置 only for the system
// administrator; /system shows a notice to members; old addresses (/notifications?kind=…, /platform, #tab-platform)
// land on the right tab; the mail templates load only when their tab is first opened and widen the page; the mail
// server and backups are 系统设置 tabs, not 用户设置 cards; a draft in 用户管理 survives switching tabs; arrow keys move
// between tabs; Wavelog 配置 is a 用户设置 tab (the old /integration address lands on it) and 站点 is called 个性化; the
// footer is a 系统设置 → 系统功能 card; 1280 / 390 px without sideways scrolling, light and dark.
const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
const base='http://127.0.0.1:8090';
const platform={is_admin:true,can_invite:true,registration_open:0,invites_enabled:1,invite_days:7,public_log_allowed:0,default_quota_mb:200,features:{cards:'寄送记录'},users:[{id:'a'.repeat(32),username:'member_a',callsign:'VR2ZZZ',status:'active',permissions:{cards:true},can_invite:0}],invites:[]};
const template={enabled:true};for(const l of ['zh','en','ja','fr','ru'])Object.assign(template,{['subject_'+l]:'S '+l,['body_'+l]:'B '+l});
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'chrome'});
 try{
  for(const width of [1280,390])for(const theme of ['light','dark']){
   const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:950},colorScheme:theme}),errors=[],reads=[];let member=false;
   page.on('pageerror',e=>errors.push(e.message));
   await page.addInitScript(theme=>{localStorage.setItem('qsl_theme',theme);localStorage.setItem('qsl_language','zh');sessionStorage.setItem('qsl_admin_token','fixture');},theme);
   await page.route('**/api/**',async route=>{
    const url=new URL(route.request().url()),name=url.pathname.split('/').pop();reads.push(name);
    if(route.request().method()!=='GET')return route.fulfill({json:{data:{}}});
    if(name==='site.php')return route.fulfill({json:{data:{site_name:'QSL Test',account_login:true,tenant_id:member?'b'.repeat(32):null,wavelog_available:true,requests_available:true}}});
    if(name==='platform.php')return route.fulfill({json:{data:{...platform,is_admin:!member,users:member?[]:platform.users}}});
    if(name==='notification-settings.php')return route.fulfill({json:{data:{settings:template,defaults:template,mail_ready:true,from_address:'test@example.test',footers:{}}}});
    if(['mail-settings.php','backups.php'].includes(name)&&member)return route.fulfill({status:403,json:{error:'仅系统管理员可操作。'}});
    if(name==='mail-settings.php')return route.fulfill({json:{data:{enabled:true,transport:'smtp',host:'smtp.example.test',port:587,encryption:'tls',auth:true,username:'u',password_set:true,from_address:'a@example.test',from_name:'QSL',reply_to:'',timeout:10}}});
    if(name==='appearance.php')return route.fulfill({json:{data:{copyright_text:'Site footer',icp_number:'ICP 1',police_number:'',police_url:''}}});
    if(name==='integration.php')return route.fulfill({json:{data:{mode:'own',configured:true,is_admin:true}}});
    if(name==='backups.php')return route.fulfill({json:{data:{directory_ready:true,key_ready:true,free_bytes:1e9,items:[]}}});
    return route.fulfill({status:403,json:{error:'模拟：此处不需要'}});
   });

   // the system administrator: both entries; 用户设置 has no mail server, backups or platform
   await page.goto(base+'/account');await page.waitForSelector('#tab-account-button');
   if(width<1024)await page.locator('#navigationToggle').click();
   assert.equal(await page.locator('#siteNavigation [data-nav-section="system"] p').textContent(),'设置');
   assert.deepEqual(await page.locator('#siteNavigation [data-nav-section="system"] a').allTextContents(),['用户设置','系统设置']);
   if(width<1024)await page.keyboard.press('Escape');
   assert.deepEqual(await page.locator('[role=tablist] [role=tab]').evaluateAll(tabs=>tabs.map(t=>t.id)),['tab-account-button','tab-wavelog-button','tab-site-button','tab-widgets-button','tab-shipping-button','tab-maps-button','tab-mail-button','tab-templates-button','tab-data-button']);
   assert.equal(await page.locator('#tab-site-button').textContent().then(s=>s.trim()),'个性化');
   assert.equal(await page.locator('#mailServerSection, #backupDetails, #platformAdmin, #tab-platform, #appearanceForm').count(),0);
   assert.equal(reads.includes('notification-settings.php'),false,'templates not loaded before their tab opens');
   assert.equal(await page.title(),'QSL Test · 用户设置');

   // Wavelog 配置: a tab; the old address lands on it
   await page.goto(base+'/integration');await page.waitForURL(base+'/account#tab-wavelog');await page.waitForFunction(()=>document.getElementById('integrationFields')?.disabled===false);
   assert.equal(await page.locator('#tab-wavelog-button').getAttribute('aria-selected'),'true');
   assert.equal(await page.title(),'QSL Test · 用户设置');

   // old template link: the templates tab with that kind, page widened
   await page.goto(base+'/notifications?kind=receipt');await page.waitForURL(base+'/account?kind=receipt#tab-templates');
   await page.waitForFunction(()=>document.getElementById('notificationSettingsFields')?.disabled===false);
   assert.equal(await page.locator('#receiptTemplateTab').getAttribute('aria-selected'),'true');
   assert.equal(await page.locator('#tab-templates-button').getAttribute('aria-selected'),'true');
   assert.match(await page.locator('main > div').getAttribute('class'),/max-w-6xl/);
   // switching the kind keeps the tab (the address keeps #tab-templates)
   await page.click('#shippingTemplateTab');await page.waitForURL(base+'/account?kind=shipping#tab-templates');
   assert.equal(await page.locator('#tab-templates-button').getAttribute('aria-selected'),'true');
   assert.equal(await page.locator('#notificationMailServer').getAttribute('href'),'/system#tab-mail');
   if(width>=1024)await page.screenshot({path:path.join(os.tmpdir(),`qsl-settings-templates-${theme}.png`),fullPage:true});

   // 系统设置: old /platform → 用户管理; a draft there survives other tabs; mail server and backups are tabs
   await page.goto(base+'/platform');await page.waitForURL(base+'/system#tab-users');await page.getByText('VR2ZZZ',{exact:true}).waitFor();
   assert.equal(await page.title(),'QSL Test · 系统设置');
   await page.fill('#createCallsign','BA1NEW');
   await page.click('#tab-features-button');await page.waitForSelector('#platformFeatures',{state:'visible'});
   assert.equal(await page.locator('#publicLogAllowed').count(),0,'the public-log switch is in 站点功能');
   await page.waitForFunction(()=>document.getElementById('appearanceFields')?.disabled===false);assert.equal(await page.inputValue('#copyrightText'),'Site footer','footer is a 系统功能 card');
   assert.equal(await page.locator('#createCallsign').isVisible(),false);
   await page.click('#tab-mail-button');await page.waitForSelector('#mailServerSection:not([hidden])');assert.equal(await page.locator('#footerSettings').isVisible(),false,'footer only on 系统功能');assert.equal(await page.inputValue('#mailHost'),'smtp.example.test');
   await page.click('#tab-backup-button');await page.waitForSelector('#backupDetails[open]');
   await page.keyboard.press('ArrowRight');await page.waitForURL(base+'/system#tab-audit');await page.waitForSelector('#platformAudit',{state:'visible'});
   await page.keyboard.press('ArrowRight');await page.waitForURL(base+'/system#tab-users');
   assert.equal(await page.inputValue('#createCallsign'),'BA1NEW','draft kept');
   assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true,'no sideways scrolling');
   await page.waitForTimeout(300);await page.screenshot({path:path.join(os.tmpdir(),`qsl-system-${width}-${theme}.png`),fullPage:true});
   assert.equal(new Set(await page.locator('[id]').evaluateAll(els=>els.map(e=>e.id))).size,await page.locator('[id]').count(),'no duplicate ids');

   // a member: no 系统设置 entry, /system says so, invite codes are a 用户设置 tab
   member=true;await page.goto(base+'/system');await page.waitForSelector('#systemAdminOnly');
   assert.equal(await page.locator('#systemAdminOnly').textContent().then(s=>s.trim()),'仅系统管理员可以查看系统设置。');
   if(width<1024)await page.locator('#navigationToggle').click();
   assert.deepEqual(await page.locator('#siteNavigation [data-nav-section="system"] a').allTextContents(),['用户设置']);
   if(width<1024)await page.keyboard.press('Escape');
   await page.goto(base+'/account#tab-platform');await page.waitForURL(base+'/account#tab-invites');await page.waitForSelector('#registerEntry',{state:'visible'});
   assert.equal(await page.locator('#tab-invites-button').getAttribute('aria-selected'),'true');
   assert.equal(await page.locator('#platformAdmin').isVisible(),false);
   assert.deepEqual(errors,[]);
   await page.close();
  }
  console.log('PASS: 设置 section with 用户设置 for everyone and 系统设置 for the system administrator only; Wavelog 配置 as a 用户设置 tab (old /integration lands on it), 站点 renamed 个性化, the footer under 系统设置 → 系统功能; member notice on /system; old /notifications?kind=, /platform and #tab-platform addresses; templates load on first open and widen the page, the kind switch keeps the tab; mail server, backups and the platform parts as 系统设置 tabs with drafts kept; arrow keys; 1280 / 390 px light and dark, no sideways scrolling, unique ids.');
 }finally{await browser.close()}
})().catch(e=>{console.error(e);process.exit(1)});
