// 系统设置 → 站点功能 (mocked APIs): ten switches in four groups, each with its default and "恢复默认" (only when
// changed), "全部恢复默认" behind a confirmation, the payloads sent, the answer redrawn (also after a refusal); the
// older switches gone from 注册与邀请 (state and a link instead; the invite policy saves days alone) and 系统功能; notes
// where account settings meet a switched-off feature (a link for the system administrator, a plain note for members).
// 1280 / 390 / 320 px, light and dark; no sideways scrolling, no duplicate ids.
const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
const base='http://127.0.0.1:8090',tenant='c'.repeat(32);
const defaults={requests:true,eqsl:true,public_log:false,gallery:false,widgets:true,notifications:true,receipt_alerts:true,wavelog_sync:true,registration:false,invites:true};
const order=Object.keys(defaults);
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'chrome'});
 try{
  for(const width of [1280,390,320])for(const theme of ['light','dark']){
   const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900},colorScheme:theme}),errors=[],posts=[];
   let member=false,refuse=false;const state={...defaults};
   page.on('pageerror',e=>errors.push(e.message));
   await page.addInitScript(theme=>{localStorage.setItem('qsl_theme',theme);localStorage.setItem('qsl_language','zh');sessionStorage.setItem('qsl_admin_token','fixture');},theme);
   const list=()=>order.map(key=>({key,enabled:state[key],default:defaults[key]}));
   await page.route('**/api/**',async route=>{
    const req=route.request(),name=new URL(req.url()).pathname.split('/').pop(),json=data=>route.fulfill({json:{data}});
    if(name==='site.php')return json({site_name:'QSL Test',account_login:true,tenant_id:member?tenant:null,wavelog_available:false,site_features:{...state}});
    if(name==='site-features.php'){
     if(req.method()==='GET')return json({features:list()});
     const body=req.postDataJSON();posts.push(body);
     if(refuse)return route.fulfill({status:422,json:{error:'模拟：不能修改。'}});
     const changed=[];
     const put=(key,value)=>{if(state[key]!==value){state[key]=value;changed.push(key);}};
     if(body.action==='set')put(body.key,body.enabled);
     else if(body.key==='all')order.forEach(key=>put(key,defaults[key]));else put(body.key,defaults[body.key]);
     return json({features:list(),changed});
    }
    if(name==='platform.php'){
     if(req.method()==='POST'){posts.push(req.postDataJSON());return json({ok:true});}
     return json({is_admin:true,can_invite:true,registration_open:state.registration?1:0,invites_enabled:state.invites?1:0,public_log_allowed:state.public_log?1:0,invite_days:7,default_quota_mb:200,features:{},users:[],invites:[]});
    }
    return route.fulfill({status:403,json:{error:'模拟：此处不需要'}});
   });
   const status=()=>page.textContent('#siteFeaturesStatus').then(s=>s.trim());
   const row=key=>`#siteFeature_${key}`;

   // ---- the tab: four groups, ten rows in order, defaults shown, nothing to reset
   await page.goto(base+'/system#tab-site-features');await page.waitForSelector('#siteFeature_invites[data-enabled]');
   assert.equal(await page.getAttribute('#tab-site-features-button','aria-selected'),'true');
   assert.deepEqual(await page.locator('#siteFeatures section > h3').allTextContents(),['访客与公开页面','邮件','同步','注册']);
   assert.deepEqual(await page.locator('#siteFeatures li').evaluateAll(ls=>ls.map(l=>l.id.replace('siteFeature_',''))),order);
   for(const key of order){
    assert.equal(await page.getAttribute(`#siteFeatureSwitch_${key}`,'aria-checked'),String(defaults[key]),'Switch shows '+key);
    assert.match(await page.textContent(row(key)),defaults[key]?/默认开启/:/默认关闭/);
    assert.equal(await page.isDisabled(`#siteFeatureReset_${key}`),true,'Nothing to reset: '+key);
   }
   assert.equal(await page.isDisabled('#siteFeaturesResetAll'),true);
   assert.match(await page.textContent('#siteFeature_gallery'),/收到的 QSL.*开放公开图库/);
   assert.equal(await page.getAttribute('#siteFeatureSwitch_requests','aria-describedby'),'siteFeatureText_requests');

   // ---- switch one off: saved at once, marked changed, reset offered
   await page.click('#siteFeatureSwitch_requests');
   await page.waitForFunction(()=>document.getElementById('siteFeatureSwitch_requests')?.getAttribute('aria-checked')==='false'&&!document.getElementById('siteFeatures')?.getAttribute('aria-busy'));
   assert.deepEqual(posts.at(-1),{action:'set',key:'requests',enabled:false});
   assert.equal(await status(),'已关闭“访客来卡申请”。');
   assert.match(await page.textContent(row('requests')),/已改动/);
   assert.equal(await page.isDisabled('#siteFeatureReset_requests'),false);
   assert.equal(await page.isDisabled('#siteFeaturesResetAll'),false);
   // that row back to its default
   await page.click('#siteFeatureReset_requests');await page.waitForFunction(()=>document.getElementById('siteFeatureSwitch_requests')?.getAttribute('aria-checked')==='true');
   assert.deepEqual(posts.at(-1),{action:'reset',key:'requests'});
   assert.equal(await status(),'“访客来卡申请”已恢复默认。');
   assert.doesNotMatch(await page.textContent(row('requests')),/已改动/);
   // a default-off feature switched on
   await page.click('#siteFeatureSwitch_registration');await page.waitForFunction(()=>document.getElementById('siteFeatureSwitch_registration')?.getAttribute('aria-checked')==='true');
   assert.deepEqual(posts.at(-1),{action:'set',key:'registration',enabled:true});assert.equal(await status(),'已开启“开放注册”。');
   await page.click('#siteFeatureSwitch_widgets');await page.waitForFunction(()=>document.getElementById('siteFeatureSwitch_widgets')?.getAttribute('aria-checked')==='false');

   // ---- a refusal: the message, and the switch redrawn from what the server holds
   refuse=true;
   await page.click('#siteFeatureSwitch_eqsl');
   await page.waitForFunction(()=>document.getElementById('siteFeaturesStatus')?.dataset.error==='true');
   assert.equal(await status(),'模拟：不能修改。');
   assert.equal(await page.getAttribute('#siteFeatureSwitch_eqsl','aria-checked'),'true','Unchanged after a refusal');
   refuse=false;

   // ---- all back to default: asks first
   const before=posts.length;
   page.once('dialog',dialog=>{assert.equal(dialog.message(),'把所有站点功能恢复为默认设置？');void dialog.dismiss();});
   await page.click('#siteFeaturesResetAll');await page.waitForTimeout(150);
   assert.equal(posts.length,before,'Dismissed: nothing sent');
   if(width===1280)await page.screenshot({path:path.join(os.tmpdir(),`qsl-site-features-${theme}.png`),fullPage:true});
   page.once('dialog',dialog=>void dialog.accept());
   await page.click('#siteFeaturesResetAll');await page.waitForFunction(()=>document.getElementById('siteFeaturesStatus')?.textContent.trim()==='所有站点功能已恢复默认。');
   assert.deepEqual(posts.at(-1),{action:'reset',key:'all'});
   assert.deepEqual(state,defaults);assert.equal(await page.isDisabled('#siteFeaturesResetAll'),true);
   for(const key of order)assert.equal(await page.getAttribute(`#siteFeatureSwitch_${key}`,'aria-checked'),String(defaults[key]));

   // ---- layout
   const layout=await page.evaluate(()=>{const ids=[...document.querySelectorAll('[id]')].map(e=>e.id);return {wide:document.documentElement.scrollWidth-innerWidth,dup:ids.filter((id,i)=>ids.indexOf(id)!==i)};});
   assert.ok(layout.wide<=1,'No sideways scrolling: '+layout.wide);assert.deepEqual(layout.dup,[]);

   // ---- 注册与邀请: state and a link; the policy saves days alone. 系统功能: no public-log switch
   await page.click('#tab-registration-button');await page.waitForSelector('#registrationSwitches');
   assert.equal(await page.locator('#registrationOpen, #invitesEnabled').count(),0,'Old switches gone');
   assert.match(await page.textContent('#registrationSwitches'),/开放注册：已关闭 · 邀请码注册：已开启/);
   await page.fill('#inviteDays','9');await page.click('#platformRegistration button[type=submit]');
   for(let i=0;i<60&&posts.at(-1)?.action!=='invite_policy';i++)await page.waitForTimeout(50);
   assert.deepEqual(posts.at(-1),{action:'invite_policy',days:9},'Invite policy without the switch');
   await page.click('#registrationSwitchesLink');await page.waitForSelector('#siteFeature_invites[data-enabled]');
   assert.equal(await page.getAttribute('#tab-site-features-button','aria-selected'),'true','Link opens 站点功能');
   await page.click('#tab-features-button');await page.waitForSelector('#platformFeatures');
   assert.equal(await page.locator('#publicLogAllowed').count(),0,'Public-log switch moved');

   // ---- notes in 用户设置: the system administrator gets a link
   await page.goto(base+'/system#tab-site-features');await page.waitForSelector('#siteFeature_invites[data-enabled]');
   await page.click('#siteFeatureSwitch_widgets');await page.waitForFunction(()=>document.getElementById('siteFeatureSwitch_widgets')?.getAttribute('aria-checked')==='false');
   await page.goto(base+'/account#tab-widgets');await page.waitForSelector('#siteFeatureOff_widgets');
   assert.equal((await page.textContent('#siteFeatureOff_widgets')).trim().replace(/\s+/g,' '),'“外站控件”已在站点功能中关闭，这里的设置暂不生效。 前往站点功能');
   assert.equal(await page.getAttribute('#siteFeatureOff_widgets a','href'),'/system#tab-site-features');
   // …a member a plain note
   member=true;await page.reload();await page.waitForSelector('#siteFeatureOff_widgets');
   assert.equal((await page.textContent('#siteFeatureOff_widgets')).trim(),'系统管理员已关闭“外站控件”，这里的设置暂不生效。');
   assert.equal(await page.locator('#siteFeatureOff_widgets a').count(),0);
   if(width===390&&theme==='dark')await page.screenshot({path:path.join(os.tmpdir(),'qsl-site-features-note-member.png'),fullPage:true});
   // members never see 站点功能
   await page.goto(base+'/system#tab-site-features');await page.waitForSelector('#systemAdminOnly');
   assert.equal(await page.locator('#siteFeatures').count(),0);
   assert.deepEqual(errors,[],'Page errors: '+errors.join('; '));
   await page.close();
  }
  console.log('PASS: site features UI (1280/390/320, light/dark)');
 }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exit(1);});
