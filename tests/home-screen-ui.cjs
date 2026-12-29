const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
// The site on a phone's Home Screen: head tags and icons of the built pages, the steps on the sign-in page and in
// 用户设置 (iPhone, Android, inside WeChat, computer; five languages), and what changes when it is opened from the icon:
// no option any more, a reload button, room for the status bar and the home bar, 16px fields, files through the share sheet.
const base='http://127.0.0.1:8090',pub=path.join(__dirname,'..','public');
const agents={
  iphone:'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1',
  android:'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/138.0.0.0 Mobile Safari/537.36',
  wechat:'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MicroMessenger/8.0.60',
};
const insets={top:59,topMax:59,bottom:34,bottomMax:34,left:0,leftMax:0,right:0,rightMax:0};
async function open(browser,address,{agent='iphone',width=390,height=844,theme='light',app=false,signedIn=false,name='QSL 卡片寄送管理',locale='zh-CN',extra={}}={}){
  const phone=agent!=='desktop',context=await browser.newContext({locale,viewport:{width,height},...(phone?{userAgent:agents[agent],hasTouch:true,isMobile:true,deviceScaleFactor:2}:{})});
  const page=await context.newPage(),errors=[];page.on('pageerror',e=>errors.push(e.message));
  await page.addInitScript(({t,app,signedIn,locale})=>{localStorage.setItem('qsl_theme',t);if(signedIn)sessionStorage.setItem('qsl_admin_token','fixture');
    if(app)Object.defineProperty(navigator,'standalone',{value:true});},{t:theme,app,signedIn,locale});
  await page.route(url=>url.pathname.includes('/api/'),r=>{
    const api=new URL(r.request().url()).pathname.split('/').pop();
    if(api==='site.php')return r.fulfill({json:{data:{site_name:name,account_login:true,log_available:true,requests_available:true}}});
    if(extra[api])return r.fulfill({json:{data:extra[api]}});
    if(api==='shipments.php'||api==='cards.php')return r.fulfill({json:{data:[]}});
    if(api==='login-oauth.php')return r.fulfill({json:{data:{providers:[]}}});
    if(api==='request-options.php')return r.fulfill({json:{data:{eqsl_enabled:true,eqsl_notices:{},eyeball_requires_card:true}}});
    return r.fulfill({status:403,json:{error:'模拟：此处不需要'}});
  });
  if(app){const cdp=await context.newCDPSession(page);await cdp.send('Emulation.setSafeAreaInsetsOverride',{insets});}
  await page.goto(base+address);
  const done=async()=>{assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'No sideways scrolling at '+width);assert.deepEqual(errors,[]);await context.close();};
  return {page,done};
}
const shot=(page,name)=>page.screenshot({path:path.join(os.tmpdir(),`qsl-home-screen-${name}.png`)});
const box=(page,selector)=>page.locator(selector).first().boundingBox();
const title=page=>page.locator('meta[name="apple-mobile-web-app-title"]').getAttribute('content');

const checks={
  // ---- the built pages
  async heads(){
    const visitor=['register','password-reset','request','confirm','gallery','log'];
    for(const file of fs.readdirSync(pub).filter(f=>f.endsWith('.html'))){
      const html=fs.readFileSync(path.join(pub,file),'utf8'),own=visitor.includes(file.slice(0,-5));if(!html.includes('/theme-boot.js'))continue;
      assert.match(html,/<link rel="apple-touch-icon" sizes="180x180" href="\/assets\/app-icon-180\.png">/,file);
      assert.match(html,/viewport-fit=cover/,file);
      assert.equal(html.includes('rel="manifest" href="/api/manifest.php"'),!own,file+': manifest');
      assert.equal(/<meta name="apple-mobile-web-app-capable" content="yes">/.test(html),!own,file+': opens as an app');
      assert.ok(!/<meta name="apple-mobile-web-app-status-bar-style"/.test(html),file+': no status bar style');
    }
    for(const size of [180,192,512]){const png=fs.readFileSync(path.join(pub,'assets',`app-icon-${size}.png`));
      assert.equal(png.toString('latin1',1,4),'PNG');assert.equal(png.readUInt32BE(16),size);assert.equal(png.readUInt32BE(20),size);assert.equal(png[25],2,'No transparency: iOS would show it black');}
  },
  // ---- the sign-in page in the phone's browser
  async iphone(browser){
    for(const theme of ['light','dark']){
      const {page,done}=await open(browser,'/login',{theme,width:theme==='dark'?320:390});
      await page.locator('#homeScreenLink').click();const dialog=page.locator('#homeScreenDialog');await dialog.waitFor();
      assert.deepEqual(await dialog.locator('[data-steps]').evaluateAll(all=>all.map(e=>[e.dataset.steps,e.tagName])),[['ios','SECTION'],['android','DETAILS']]);
      assert.equal(await dialog.locator('[data-steps=ios] li').count(),4);
      for(const text of ['轻点“共享”。','轻点“添加到主屏幕”。','保持“作为网页 App 打开”开启，轻点“添加”。',base])assert.ok((await dialog.innerText()).includes(text),text);
      assert.equal(await page.locator('#homeScreenOtherApp').count(),0);
      await page.waitForFunction(()=>document.querySelectorAll('link[rel=apple-touch-startup-image]').length===2);
      const size=await page.evaluate(async()=>{const i=new Image();i.src=document.querySelector('link[rel=apple-touch-startup-image]').href;await i.decode();return [i.width,i.height,screen.width*devicePixelRatio,screen.height*devicePixelRatio];});
      assert.deepEqual(size.slice(0,2),size.slice(2),'The launch picture has exactly the size of the screen');
      await dialog.locator('summary').click();assert.ok(await dialog.locator('[data-steps=android] li').first().isVisible());
      await shot(page,'steps-'+theme);
      await page.keyboard.press('Escape');await dialog.waitFor({state:'hidden'});
      const bar=()=>page.locator('meta[name=theme-color]').getAttribute('content'),before=await bar();
      assert.equal(before,theme==='dark'?'#0b0d11':'#ffffff');await page.locator('#themeToggle').click();await page.waitForTimeout(50);assert.notEqual(await bar(),before,'The status bar colour follows the theme');
      await done();
    }
  },
  async names(browser){
    let {page,done}=await open(browser,'/login');await page.waitForFunction(()=>window.QSL_FEATURES);assert.equal(await title(page),'QSL','The installer\'s default name is shortened');await done();
    ({page,done}=await open(browser,'/login',{name:'BA1TEST QSL'}));await page.waitForFunction(()=>document.querySelector('meta[name="apple-mobile-web-app-title"]').content==='BA1TEST QSL');await done();
    ({page,done}=await open(browser,'/register',{name:'BA1TEST QSL'}));await page.waitForFunction(()=>window.QSL_FEATURES);assert.equal(await page.locator('meta[name="apple-mobile-web-app-title"]').count(),0);await done();
  },
  async others(browser){
    let {page,done}=await open(browser,'/login',{agent:'android'});await page.locator('#homeScreenLink').click();
    assert.deepEqual(await page.locator('#homeScreenDialog [data-steps]').evaluateAll(all=>all.map(e=>e.dataset.steps)),['android','ios']);
    assert.equal(await page.locator('link[rel=apple-touch-startup-image]').count(),0);await done();
    ({page,done}=await open(browser,'/login',{agent:'wechat'}));
    await page.evaluate(()=>{window.copied=[];Object.defineProperty(navigator,'clipboard',{value:{writeText:async t=>{window.copied.push(t);}}});});
    await page.locator('#homeScreenLink').click();await page.locator('#homeScreenOtherApp button').click();await page.getByText('已复制').waitFor();
    assert.deepEqual(await page.evaluate(()=>window.copied),[base]);await shot(page,'wechat');await done();
    ({page,done}=await open(browser,'/login',{agent:'desktop',width:1280}));await page.locator('#loginForm').waitFor();assert.equal(await page.locator('#homeScreenLink').count(),0,'Not offered on a computer');await done();
  },
  async languages(browser){
    for(const locale of ['en-US','ja-JP','fr-FR','ru-RU']){
      const {page,done}=await open(browser,'/login',{locale});await page.locator('#homeScreenLink').click();
      const dialog=page.locator('#homeScreenDialog');await dialog.locator('summary').click();const text=await dialog.innerText();
      if(locale!=='ja-JP')assert.ok(!/[\u4e00-\u9fff]/.test(text),locale+': '+text.match(/.*[\u4e00-\u9fff].*/)?.[0]);
      assert.ok(text.includes({'en-US':'Open as Web App','ja-JP':'ウェブアプリとして開く','fr-FR':'Ouvrir comme app web','ru-RU':'Открыть как веб‑приложение'}[locale]),locale);
      await done();
    }
  },
  // ---- 用户设置 → 个性化
  async settings(browser){
    let {page,done}=await open(browser,'/account#tab-site',{agent:'desktop',width:1280,height:900,signedIn:true});
    const card=page.locator('#homeScreenCard');await card.waitFor();assert.ok((await card.innerText()).includes('请在手机或平板上操作。'));
    await page.locator('#homeScreenOpen').click();await page.locator('#homeScreenDialog [data-steps=ios]').waitFor();await shot(page,'settings-desktop');await done();
    ({page,done}=await open(browser,'/account#tab-site',{signedIn:true}));await page.locator('#homeScreenOpen').waitFor();assert.ok(!(await page.locator('#homeScreenCard').innerText()).includes('请在手机或平板上操作。'));await done();
    ({page,done}=await open(browser,'/account#tab-site',{signedIn:true,app:true}));await page.locator('#homeScreenActive').waitFor();assert.equal(await page.locator('#homeScreenOpen').count(),0);await done();
  },
  // ---- opened from the icon
  async app(browser){
    let {page,done}=await open(browser,'/login',{app:true});await page.locator('#loginForm').waitFor();
    assert.equal(await page.locator('#homeScreenLink').count(),0,'Already on the Home Screen');
    assert.ok((await box(page,'#themeToggle')).y>=insets.top,'Header below the status bar');
    assert.equal(await page.locator('#username').evaluate(e=>getComputedStyle(e).fontSize),'16px','The phone does not zoom in on the field');
    await shot(page,'app-login');await done();
    ({page,done}=await open(browser,'/login'));await page.locator('#loginForm').waitFor();assert.equal(await page.locator('#username').evaluate(e=>getComputedStyle(e).fontSize),'14px','Unchanged in the browser');await done();
    for(const [width,theme] of [[390,'light'],[320,'dark']]){
      ({page,done}=await open(browser,'/shipments',{app:true,signedIn:true,width,theme}));await page.locator('#appReload').waitFor();
      const header=await page.locator('header').first().evaluate(e=>({height:e.getBoundingClientRect().height,position:getComputedStyle(e).position}));assert.deepEqual(header,{height:64+insets.top,position:'sticky'});
      for(const id of ['#navigationToggle','#appReload','#languageToggle','#themeToggle'])assert.ok((await box(page,id)).y>=insets.top,id);
      assert.ok((await box(page,'header h1')).width>=(width===390?90:40),'The page title keeps some room');
      const footer=await page.locator('#siteFooter').evaluate(e=>parseFloat(getComputedStyle(e).paddingBottom));assert.equal(footer,16+insets.bottom);
      await page.waitForTimeout(400);await shot(page,'app-shipments-'+theme);
      await page.locator('#navigationToggle').click();await page.waitForTimeout(300);assert.ok((await box(page,'#siteNavigation [data-site-name]')).y>=insets.top,'Menu below the status bar');await shot(page,'app-menu-'+theme);
      await page.mouse.click(width-10,500);
      await Promise.all([page.waitForEvent('framenavigated'),page.locator('#appReload').click()]);await page.locator('#appReload').waitFor();
      await done();
    }
    ({page,done}=await open(browser,'/shipments',{signedIn:true}));await page.locator('#navigationToggle').waitFor();assert.equal(await page.locator('#appReload').count(),0,'The browser has its own reload button');
    assert.equal((await box(page,'header')).height,64);await done();
  },
  // ---- a saved sign-in outlives the browser's cookies when opened from the icon, never otherwise
  async session(browser){
    const token='a'.repeat(64);
    for(const app of [true,false]){
      const {page,done}=await open(browser,'/login',{app,extra:{'auth.php':{token}}});
      await page.fill('#username','fixture');await page.fill('#password','fixture');await page.locator('.login-submit').click();
      await page.locator('#rememberYes').click();await page.waitForURL(base+'/');await page.locator('#navigationToggle').waitFor();
      const kept=await page.evaluate(()=>JSON.parse(localStorage.getItem('qsl_session')));
      if(!app){assert.equal(kept,null,'The browser keeps it in the cookie only');await done();continue;}
      assert.equal(kept.value,token);assert.ok(Math.abs(kept.until-Date.now()-30*864e5)<6e4);
      await page.context().clearCookies();await page.evaluate(()=>sessionStorage.clear());await page.goto(base+'/shipments');   // seven days later
      await page.locator('#appReload').waitFor();assert.equal(new URL(page.url()).pathname,'/shipments');assert.equal(await page.evaluate(()=>sessionStorage.getItem('qsl_admin_token')),token);
      await page.locator('header button',{hasText:'退出登录'}).click();await page.waitForURL(url=>url.pathname==='/login');
      assert.equal(await page.evaluate(()=>localStorage.getItem('qsl_session')),null,'Signing out forgets it');await done();
    }
  },
  // ---- files: the share sheet when opened from the icon, a download in the browser
  async files(browser){
    const card=[{callsign:'BA1TEST',card_id:'X'}],start=page=>page.evaluate(c=>window.QslShipmentExport.download(c),card);
    let {page,done}=await open(browser,'/shipments',{app:true,signedIn:true});await page.waitForFunction(()=>window.QslShipmentExport);
    await page.evaluate(()=>{window.shared=[];window.answer='';navigator.canShare=()=>true;navigator.share=async({files})=>{window.shared.push([files[0].name,files[0].type,files[0].size]);if(window.answer)throw new DOMException('fixture',window.answer);};});
    let downloads=0;page.on('download',()=>downloads++);
    await start(page);await page.waitForFunction(()=>window.shared.length===1);const [name,type,size]=(await page.evaluate(()=>window.shared))[0];
    assert.match(name,/^QSL-\d{8}-1\.csv$/);assert.match(type,/^text\/csv/);assert.ok(size>20);
    await page.evaluate(()=>{window.answer='AbortError';});await start(page);await page.waitForTimeout(300);assert.equal(await page.getByRole('button',{name:'保存文件'}).count(),0,'Closed by the person');
    await page.evaluate(()=>{window.answer='NotAllowedError';});await start(page);const again=page.getByRole('button',{name:'保存文件'});await again.waitFor();
    assert.ok((await box(page,'[data-sonner-toast]')).y>=insets.top,'Message below the status bar');await shot(page,'app-save');
    await page.evaluate(()=>{window.answer='';});await again.click();await page.waitForFunction(()=>window.shared.length===4);assert.equal(downloads,0);await done();
    ({page,done}=await open(browser,'/shipments',{signedIn:true}));await page.waitForFunction(()=>window.QslShipmentExport);
    const [file]=await Promise.all([page.waitForEvent('download'),start(page)]);assert.match(file.suggestedFilename(),/^QSL-\d{8}-1\.csv$/);await done();
  },
};
(async()=>{
  const browser=await chromium.launch(),names=process.argv.slice(2),failed=[];
  try{
    await Promise.all(Object.entries(checks).filter(([name])=>!names.length||names.includes(name)).map(async([name,check])=>{try{await check(browser);console.log('ok',name);}catch(error){failed.push(name);console.error('FAIL',name,error);}}));
  }finally{await browser.close();}
  if(failed.length)process.exit(1);
  console.log('PASS: Home Screen: head tags and icons, steps per phone and language, names, settings card; opened from the icon: safe areas, reload, 16px fields, saved sign-in, files through the share sheet.');
})();
