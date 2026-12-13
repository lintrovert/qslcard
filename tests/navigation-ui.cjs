const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'chrome'});
 try{
  for(const width of [1280,390,320]){
   const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:950},locale:'en-GB'}),errors=[];
   await page.addInitScript((()=>{if(location.pathname!=='/login'&&!sessionStorage.getItem('qsl_admin_token'))sessionStorage.setItem('qsl_admin_token','fixture')})); // a signed-in administrator (admin pages need one)
   let features=true,failSite=false,posts=0;
   page.on('pageerror',e=>errors.push(e.message));
   await page.route('**/*.js*',route=>{
    const pathname=new URL(route.request().url()).pathname,name=pathname.split('/').pop();
    if(pathname.startsWith('/app/'))return route.continue();
    if(['appearance.js','site.js','i18n.js','i18n-catalog.js','config.js','config.example.js','integration.js','integration-form.js'].includes(name))return route.continue();
    return route.fulfill({contentType:'application/javascript',body:''});
   });
   await page.route('**/api/**',route=>{
    const req=route.request();
    // the background Wavelog sync of signed-in pages is not a save
    if(req.url().includes('/sync.php'))return route.fulfill({json:{data:{enabled:true,changed:false,version:1,error:''}}});
    if(req.method()!=='GET')posts++;
    if(req.url().includes('site.php'))return route.fulfill(failSite?{status:503,json:{error:'Unavailable'}}:{json:{data:{site_name:'Fixture Station',tenant_id:'a'.repeat(32),wavelog_available:features,requests_available:features,mail_enabled:true,account_login:true}}});
    return route.fulfill({json:{data:{mode:'own',configured:true,is_admin:true}}});
   });
   // Settings → Wavelog (Vue): the shell's phone menu, language menu and draft preservation
   await page.goto('http://127.0.0.1:8090/integration');
   await page.waitForFunction(()=>document.getElementById('integrationFields')?.disabled===false);
   if(width<1024){
    assert.equal(await page.locator('#siteNavigation').isVisible(),false);
    await page.locator('#navigationToggle').click();assert.equal(await page.locator('#navigationToggle').getAttribute('aria-expanded'),'true');
    await page.keyboard.press('Escape');assert.equal(await page.locator('#siteNavigation').isVisible(),false); // stays closed: its backdrop covers the header
   }
   await page.locator('#languageToggle').click();
   assert.equal(await page.locator('[role="menuitemradio"][aria-checked="true"]').getAttribute('data-language'),'en');
   await page.keyboard.press('Escape');
   await page.locator('#languageToggle').focus();await page.keyboard.press('ArrowDown');
   await page.waitForFunction(()=>document.activeElement?.getAttribute('role')==='menuitemradio');
   await page.keyboard.press('End');assert.equal(await page.locator('[data-language="ru"]').evaluate(el=>el===document.activeElement),true);
   await page.keyboard.press('ArrowDown');assert.equal(await page.locator('[data-language="zh"]').evaluate(el=>el===document.activeElement),true,'Menu wraps around');
   await page.keyboard.press('Home');await page.keyboard.press('Escape');
   assert.equal(await page.locator('[role="menuitemradio"]').count(),0,'Escape closes the language menu');
   await page.locator('[name=wl_mode]').selectOption('own');
   await page.locator('[name=wl_site_url]').fill('https://draft.example.test');
   assert.equal(await page.locator('#siteNavigation a:not([title])').count(),10);   // a member: 首页 … 用户设置 (邮件模板 is a 用户设置 tab, 系统设置 is for the system administrator), incl. the 地图 group's QSO / DXCC / card maps; 寄送记录 merged into 卡片寄送, 账号平台 into 设置
   assert.equal(await page.locator('#siteNavigation a[title]').first().getAttribute('href'),'/');
   const shippingLabels=new Set();
   for(const language of ['zh','en','ja','fr','ru','zh']){
    await page.locator('#languageToggle').click();await page.locator(`[role="menuitemradio"][data-language="${language}"]`).click();
    await page.waitForFunction(code=>document.documentElement.lang.startsWith(code),language);
    assert.equal(await page.locator('[role="menuitemradio"]').count(),0);
    assert.equal(await page.locator('[name=wl_site_url]').inputValue(),'https://draft.example.test','Draft kept across languages');
    const label=(await page.locator('#siteNavigation a[href="/shipments"]').textContent()).trim();shippingLabels.add(label);
    if(language==='zh')assert.equal(label,'卡片寄送');
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'No viewport overflow');
    assert.ok(await page.locator('#siteNavigation a span').evaluateAll(spans=>spans.filter(s=>s.offsetParent).every(s=>s.scrollWidth<=s.clientWidth+1)),'Labels fit');
    if(language==='ru'&&width===390)await page.screenshot({path:path.join(os.tmpdir(),'qsl-navigation-ru.png'),fullPage:true});
   }
   assert.equal(shippingLabels.size,5,'Navigation label follows each language');
   await page.screenshot({path:path.join(os.tmpdir(),`qsl-navigation-${width}.png`),fullPage:true});
   // records page is the Vue app: same entries, its own markup
   await page.goto('http://127.0.0.1:8090/index.html?card=3');await page.waitForURL('http://127.0.0.1:8090/shipments?record=3');   // old record links open that record on card shipping
   await page.waitForSelector('#siteNavigation a[aria-current="page"]',{state:'attached'});
   assert.equal(await page.locator('#siteNavigation a:not([title])').count(),10);   // a member: 首页 … 用户设置 (邮件模板 is a 用户设置 tab, 系统设置 is for the system administrator), incl. the 地图 group's QSO / DXCC / card maps; 寄送记录 merged into 卡片寄送, 账号平台 into 设置
   assert.equal(await page.locator('#siteNavigation a[aria-current="page"]').getAttribute('href'),'/shipments');
   await page.waitForFunction(()=>document.querySelector('#siteNavigation a[href^="/request"]').getAttribute('href').includes('tenant='));
   assert.equal(await page.locator('#siteNavigation a[href^="/request"]').getAttribute('href'),'/request?tenant='+'a'.repeat(32));
   await page.locator('#newBtn').waitFor({state:'attached'});assert.equal(await page.locator('#newBtn').count(),1);assert.equal(await page.locator('#shipmentRefresh').count(),1);
   await page.locator('#languageToggle').click();
   assert.equal(await page.locator('[role="menuitemradio"][aria-checked="true"]').getAttribute('data-language'),'zh');
   await page.keyboard.press('Escape');
   if(width<1101){assert.equal(await page.evaluate(()=>document.querySelector('#siteNavigation').getBoundingClientRect().right<=0),true);await page.locator('#navigationToggle').click();}
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
   // card shipping is also a Vue page: reached by client-side routing from the sidebar
   await page.locator('#siteNavigation a[href="/shipments"]').click();await page.waitForURL('http://127.0.0.1:8090/shipments');
   await page.waitForSelector('#shipmentRows',{state:'attached'});
   assert.equal(await page.locator('#siteNavigation a[aria-current="page"]').getAttribute('href'),'/shipments');
   assert.equal(await page.locator('#siteNavigation a:not([title])').count(),10);   // a member: 首页 … 用户设置 (邮件模板 is a 用户设置 tab, 系统设置 is for the system administrator), incl. the 地图 group's QSO / DXCC / card maps; 寄送记录 merged into 卡片寄送, 账号平台 into 设置
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
   // and so is received cards
   if(width<1101)await page.locator('#navigationToggle').click();
   await page.locator('#siteNavigation a[href="/received"]').click();await page.waitForURL('http://127.0.0.1:8090/received');
   await page.waitForSelector('#receivedList',{state:'attached'});
   assert.equal(await page.locator('#siteNavigation a[aria-current="page"]').getAttribute('href'),'/received');
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
   // and so is the Wavelog log
   if(width<1101)await page.locator('#navigationToggle').click();
   await page.locator('#siteNavigation a[href="/logbook"]').click();await page.waitForURL('http://127.0.0.1:8090/logbook');
   await page.waitForSelector('#wlRows',{state:'attached'});
   assert.equal(await page.locator('#siteNavigation a[aria-current="page"]').getAttribute('href'),'/logbook');
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
   // the 地图 group: opens and closes, remembered on this device; its pages are Vue routes too
   if(width<1101)await page.locator('#navigationToggle').click();
   const group=page.locator('#navGroup-maps');
   assert.equal(await group.getAttribute('aria-expanded'),'true');assert.equal(await group.getAttribute('aria-controls'),'navGroupItems-maps');
   await group.click();assert.equal(await group.getAttribute('aria-expanded'),'false');assert.ok(await page.locator('#navGroupItems-maps').isHidden());
   assert.deepEqual(await page.evaluate(()=>JSON.parse(localStorage.getItem('qsl_nav_closed'))),['maps']);
   await group.click();assert.equal(await group.getAttribute('aria-expanded'),'true');
   assert.deepEqual(await page.locator('#navGroupItems-maps a').evaluateAll(links=>links.map(a=>a.getAttribute('href'))),['/qso-map','/dxcc','/card-map']);
   await page.locator('#siteNavigation a[href="/qso-map"]').click();await page.waitForURL('http://127.0.0.1:8090/qso-map');
   await page.waitForSelector('#qsoMapStatus',{state:'attached'});
   assert.equal(await page.locator('#siteNavigation a[aria-current="page"]').getAttribute('href'),'/qso-map');
   assert.equal(await group.getAttribute('data-current'),'','The group shows it holds the current page');
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
   // and so are the eQSL proofs
   if(width<1101)await page.locator('#navigationToggle').click();
   await page.locator('#siteNavigation a[href="/eqsl"]').click();await page.waitForURL('http://127.0.0.1:8090/eqsl');
   await page.waitForSelector('#proofList',{state:'attached'});
   assert.equal(await page.locator('#siteNavigation a[aria-current="page"]').getAttribute('href'),'/eqsl');
   // and so is Settings (tabs kept in the address)
   if(width<1101)await page.locator('#navigationToggle').click();
   await page.locator('#siteNavigation a[href="/account"]').click();await page.waitForURL('http://127.0.0.1:8090/account');
   await page.waitForSelector('#tab-account',{state:'attached'});
   assert.equal(await page.locator('#siteNavigation a[aria-current="page"]').getAttribute('href'),'/account');
   await page.locator('#tab-shipping-button').click();await page.waitForURL('http://127.0.0.1:8090/account#tab-shipping');
   assert.ok(await page.locator('#tab-shipping').isVisible());assert.ok(await page.locator('#tab-account').isHidden());
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
   // and so are the mail templates: a 用户设置 tab, no menu entry; the old address opens that tab
   assert.equal(await page.locator('#siteNavigation a[href="/notifications"]').count(),0);
   await page.goto('http://127.0.0.1:8090/notifications');await page.waitForURL(/\/account\?kind=shipping#tab-templates$/);
   assert.equal(await page.locator('#tab-templates-button').getAttribute('aria-selected'),'true');
   assert.equal(await page.locator('#siteNavigation a[aria-current="page"]').getAttribute('href'),'/account');
   // 系统设置 is for the system administrator: no menu entry for a member; the old platform address opens their invite codes
   assert.equal(await page.locator('#siteNavigation a[href="/platform"], #siteNavigation a[href="/system"]').count(),0);
   await page.goto('http://127.0.0.1:8090/platform');await page.waitForURL('http://127.0.0.1:8090/account#tab-invites');
   await page.locator('#registerEntry').waitFor();assert.ok(await page.locator('#tab-account').isHidden());assert.equal(await page.locator('#tab-invites-button').getAttribute('aria-selected'),'true');
   assert.deepEqual(await page.evaluate(()=>{const ids=[...document.querySelectorAll('[id]')].map(e=>e.id);return [...new Set(ids.filter((id,n)=>ids.indexOf(id)!==n))];}),[],'No duplicate ids across the Settings tabs');
   assert.equal(await page.locator('#siteNavigation a[aria-current="page"]').getAttribute('href'),'/account');
    // the QSO receipt page (Vue) belongs to the QSO log entry in the sidebar
    await page.goto('http://127.0.0.1:8090/qso-receipt?qso_id=1');await page.waitForSelector('#receiptForm',{state:'attached'});
    assert.equal(await page.locator('#siteNavigation a[aria-current="page"]').getAttribute('href'),'/logbook');
     await page.waitForFunction(()=>document.querySelector('#siteNavigation a[href^="/request"]')?.getAttribute('href').includes('tenant='));
    assert.equal(await page.locator('#siteNavigation a[href^="/request"]').getAttribute('href'),'/request?tenant='+'a'.repeat(32));
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
    // optional features stay out of the menu when off, and also when the site settings cannot be read
    const gated='#siteNavigation a[href="/logbook"], #siteNavigation a[href="/eqsl"], #siteNavigation a[href^="/request"]';
    features=false;await page.goto('http://127.0.0.1:8090/integration');await page.waitForFunction(()=>window.QSL_FEATURES?.wavelog_available===false);
    assert.equal(await page.locator(gated).count(),0);
    failSite=true;await page.reload();await page.waitForFunction(()=>document.getElementById('integrationFields')?.disabled===false);
    await page.locator('#languageToggle').click();await page.locator('[role="menuitemradio"][data-language="fr"]').click();
    assert.equal(await page.locator(gated).count(),0);
   failSite=false;
   for(const name of ['request','confirm','login','register','password-reset','gallery']){ // visitor shell (Vue)
    await page.goto(`http://127.0.0.1:8090/${name}.html`);await page.waitForFunction(()=>!!window.QSL_FEATURES);
    assert.equal(await page.locator('#siteNavigation').count(),0);
    await page.locator(name==='request'?'#oqrsLanguage':'#languageToggle').waitFor({state:'attached'}); // the request page picks its language in the form
    assert.equal(await page.locator(name==='request'?'#oqrsLanguage':'#languageToggle').count(),1);
    assert.equal(await page.locator('.header-actions button').count(),0,'No admin controls on public pages');
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
   }
   assert.equal(posts,0,'Language and navigation must not save or send mail');assert.deepEqual(errors,[]);await page.close();
  }
  console.log('PASS: unified navigation across 10 admin pages; 5 languages, 1280/390/320px, draft preservation, tenant links, feature gating, site failure, public separation and no POST. Business scripts isolated except integration.');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
