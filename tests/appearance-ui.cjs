const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
async function setTheme(page,theme){if(await page.locator('html').getAttribute('data-theme')!==theme)await page.locator('#themeToggle').click();}
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'chrome'});
 try{
  for(const width of [1440,1101,1100,390,320]){
   const context=await browser.newContext({locale:'zh-CN',viewport:{width,height:1000},locale:'zh-CN',colorScheme:'light'}),page=await context.newPage(),errors=[];
   await page.addInitScript((()=>{if(location.pathname!=='/login'&&!sessionStorage.getItem('qsl_admin_token'))sessionStorage.setItem('qsl_admin_token','fixture')})); // a signed-in administrator (admin pages need one)
   let footer={copyright_text:'Copyright Fixture Station',icp_number:'测试 ICP 备案号',police_number:'测试公安备案号',police_url:'https://beian.mps.gov.cn/#/query/webSearch'},saves=0;
   page.on('pageerror',e=>errors.push(e.message));
   await page.route('**/*.js',route=>{
    const pathname=new URL(route.request().url()).pathname,name=pathname.split('/').pop();
    if(pathname.startsWith('/app/')||name==='theme-boot.js')return route.continue();
    return ['appearance.js','site.js','i18n.js','i18n-catalog.js','config.js','config.example.js','account.js','integration.js','integration-form.js','date-input.js'].includes(name)?route.continue():route.fulfill({contentType:'application/javascript',body:''});
   });
   await page.route('**/api/**',route=>{
    const req=route.request(),name=new URL(req.url()).pathname.split('/').pop();
    if(name==='site.php')return route.fulfill({json:{data:{site_name:'QSL Station',footer,wavelog_available:true,requests_available:true,account_login:true,mail_enabled:true}}});
    if(name==='appearance.php'){
     if(req.method()==='PUT'){footer=req.postDataJSON();saves++;assert.deepEqual(Object.keys(footer).sort(),['copyright_text','icp_number','police_number','police_url']);}
     return route.fulfill({json:{data:footer}});
    }
    if(name==='account.php')return route.fulfill({json:{data:{username:'Fixture',email:'',station_grid:'OM89XP',credentials_editable:true}}});
    if(name==='request-options.php')return route.fulfill({json:{data:{eqsl_enabled:false,eqsl_notice:'测试说明'}}});
    return route.fulfill({json:{data:{mode:'own',configured:true,is_admin:true}}});
   });
   // Settings → Wavelog (Vue): theme follows the system until chosen, the choice sticks, drafts survive switching
   await page.goto('http://127.0.0.1:8090/integration');await page.waitForFunction(()=>document.getElementById('integrationFields')?.disabled===false);
   assert.equal(await page.locator('html').getAttribute('data-theme'),'light');
   assert.equal(await page.locator('#themeToggle').getAttribute('data-current-theme'),'light');
   assert.equal(await page.locator('#themeToggle').count(),1);
   assert.equal(await page.evaluate(()=>localStorage.getItem('qsl_theme')),null);
   await page.emulateMedia({colorScheme:'dark'});await page.waitForFunction(()=>document.documentElement.dataset.theme==='dark');
   await setTheme(page,'light');await page.emulateMedia({colorScheme:'dark'});assert.equal(await page.locator('html').getAttribute('data-theme'),'light');
   await page.locator('[name=wl_mode]').selectOption('own');await page.locator('[name=wl_site_url]').fill('https://draft.example.test');
   for(const theme of ['light','dark']){
    await setTheme(page,theme);assert.equal(await page.locator('[name=wl_site_url]').inputValue(),'https://draft.example.test');
    // records page is the Vue app: same theme, site name, footer and credit; one logo visible
    await page.goto('http://127.0.0.1:8090/');await page.waitForFunction(()=>document.title.startsWith('QSL Station · '));
    assert.equal(await page.locator('html').getAttribute('data-theme'),theme);
    assert.equal(await page.locator('#themeToggle').getAttribute('data-current-theme'),theme);
    assert.equal(await page.locator('footer a[href="https://www.npcteam.com"]').getAttribute('rel'),'noopener noreferrer');
    assert.match(await page.locator('#siteFooter').textContent(),/Copyright Fixture Station.*Powered By NPCTeam/s);
    assert.equal(await page.locator('img[src="/assets/qsl-logo.svg"]:visible').count(),1,`records page must show exactly one logo at ${width}px`);
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),`records ${width} ${theme} overflow`);
    await page.screenshot({path:path.join(os.tmpdir(),`qsl-modern-index-${theme}-${width}.png`),fullPage:true});
    // received cards and the Wavelog log (Vue): same shell
    for(const vue of ['received','wavelog','eqsl','account','notifications','platform','qso-receipt?qso_id=1','integration']){
     await page.goto(`http://127.0.0.1:8090/${vue}`);await page.waitForFunction(()=>document.title.startsWith('QSL Station · '));
     assert.equal(await page.locator('html').getAttribute('data-theme'),theme);
     assert.equal(await page.locator('img[src="/assets/qsl-logo.svg"]:visible').count(),1,`${vue} page must show exactly one logo at ${width}px`);
     assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),`${vue} ${width} ${theme} overflow`);
    }
    // card shipping (Vue): same shell; printing shows only the labels, never the navigation or footer
    await page.goto('http://127.0.0.1:8090/shipments');await page.waitForFunction(()=>document.title.startsWith('QSL Station · '));
    assert.equal(await page.locator('html').getAttribute('data-theme'),theme);
    assert.equal(await page.locator('img[src="/assets/qsl-logo.svg"]:visible').count(),1,`shipments page must show exactly one logo at ${width}px`);
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),`shipments ${width} ${theme} overflow`);
    await page.screenshot({path:path.join(os.tmpdir(),`qsl-modern-shipments-${theme}-${width}.png`),fullPage:true});
    await page.emulateMedia({media:'print'});assert.equal(await page.locator('#siteFooter').isVisible(),false);assert.equal(await page.locator('#siteNavigation').isVisible(),false);await page.emulateMedia({media:'screen'});
    // visitor pages (Vue, light shell): same theme, station name, title, one logo, language menu and footer; no admin navigation
    for(const name of ['request','login','register','confirm','password-reset','gallery']){
     await page.goto(`http://127.0.0.1:8090/${name}.html`);await page.waitForFunction(()=>!!window.QSL_FEATURES&&document.title.startsWith('QSL Station · '));
     assert.equal(await page.locator('html').getAttribute('data-theme'),theme);
     assert.equal(await page.locator('.app-header [data-site-name]').textContent(),'QSL Station');
     assert.equal(await page.locator('.app-header .site-home-link').getAttribute('href'),'/');
     assert.equal(await page.locator('#siteNavigation').count(),0,`${name} has no admin navigation`);
     assert.equal(await page.locator('img[src="/assets/qsl-logo.svg"]:visible').count(),1,`${name} must show exactly one logo at ${width}px`);
     assert.ok(await page.locator('.app-header .qsl-logo').evaluate(img=>img.complete&&img.naturalWidth>0));
     assert.equal(await page.locator('#themeToggle').getAttribute('data-current-theme'),theme);
     assert.match(await page.locator('#siteFooter').textContent(),/Copyright Fixture Station.*Powered By NPCTeam/s);
     assert.equal(await page.locator('#siteFooter a[href="https://www.npcteam.com"]').getAttribute('rel'),'noopener noreferrer');
     // the request page chooses its language inside the form, not in the header
     if(name==='request'){assert.equal(await page.locator('#languageToggle').count(),0);assert.equal(await page.locator('#oqrsLanguage').count(),1);}
     else{
     const toggle=page.locator('#languageToggle'),menu=page.locator('#languageOptions');
     await page.evaluate(()=>window.scrollTo(0,0));
     const brand=await page.locator('.app-header .site-home-link').boundingBox(),button=await toggle.boundingBox();
     assert.ok(brand.x+brand.width<=button.x,`${name} station name overlaps the language button`);
     assert.equal(await menu.count(),0);await toggle.click();await menu.waitFor();
     await page.keyboard.press('Escape');await menu.waitFor({state:'detached'});
     await page.waitForFunction(()=>document.activeElement?.id==='languageToggle',null,{timeout:3000});
     }
     assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),`${name} ${width} ${theme} overflow`);
     if(['request','login','register','gallery'].includes(name))await page.screenshot({path:path.join(os.tmpdir(),`qsl-modern-${name}-${theme}-${width}.png`),fullPage:true});
    }
    await page.goto('http://127.0.0.1:8090/integration');await page.waitForFunction(()=>!!window.QSL_FEATURES);
    await page.locator('[name=wl_mode]').selectOption('own');await page.locator('[name=wl_site_url]').fill('https://draft.example.test');
   }
   await page.goto('http://127.0.0.1:8090/account#tab-site');await page.waitForFunction(()=>document.getElementById('appearanceFields')?.disabled===false); // Vue page renders after its script loads
   await page.locator('#copyrightText').fill('<img src=x onerror=alert(1)> Custom owner');await page.locator('#icpNumber').fill('自定义备案号');await page.locator('#appearanceForm button').click();
   await page.waitForFunction(()=>document.getElementById('appearanceStatus').textContent==='页脚信息已保存');
   // settings is a Vue page: the shell footer updates at once, as text, with only official record links
   assert.equal(saves,1);assert.equal(await page.locator('#siteFooter img').count(),0);assert.match(await page.locator('#siteFooter').textContent(),/<img src=x onerror=alert\(1\)> Custom owner/);
   assert.match(await page.locator('#siteFooter').textContent(),/Powered By NPCTeam/);
   assert.equal(await page.locator('#siteFooter a').first().getAttribute('href'),'https://beian.miit.gov.cn/');
   await page.locator('#policeNumber').fill('Unsafe link');await page.locator('#policeUrl').fill('https://evil.example.test/');await page.locator('#appearanceForm button').click();
   await page.waitForFunction(()=>document.getElementById('siteFooter').textContent.includes('Unsafe link'));
   assert.equal(await page.locator('#siteFooter a[href^="https://evil"]').count(),0,'Unofficial record link not linked');
   assert.equal(await page.locator('#siteFooter a[href="https://www.npcteam.com"]').count(),1);
   await page.locator(width>=1024?'#siteNavigation a[href="/"]':'header a[href="/"]').first().click(); // Vue shell: sidebar from 1024pxawait page.waitForURL('**/');
   await page.evaluate(()=>localStorage.removeItem('qsl_theme'));await page.reload();await page.emulateMedia({colorScheme:'light'});await page.waitForFunction(()=>document.documentElement.dataset.theme==='light');
   await page.emulateMedia({colorScheme:'dark'});await page.waitForFunction(()=>document.documentElement.dataset.theme==='dark');
   const second=await context.newPage();await second.addInitScript((()=>{if(location.pathname!=='/login'&&!sessionStorage.getItem('qsl_admin_token'))sessionStorage.setItem('qsl_admin_token','fixture')}));await second.emulateMedia({colorScheme:'dark'});await second.goto('http://127.0.0.1:8090/login');await setTheme(second,'light');
   await page.waitForFunction(()=>document.documentElement.dataset.theme==='light');await second.close();
   await page.goto('http://127.0.0.1:8090/install.php');await setTheme(page,'dark');
   assert.equal(await page.locator('.footer-credit').textContent(),'Powered By NPCTeam');assert.equal(await page.locator('html').getAttribute('data-theme'),'dark');
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
   assert.deepEqual(errors,[]);await context.close();
  }
  console.log('PASS: 15 pages in light/dark at 1440/1101/1100/390/320px; single logo, no repeated admin header name, home links, system preference, manual override/persistence, footer editing, fixed credit, XSS/link safety, no overflow, print exclusions. Business scripts isolated except account/integration; mock APIs only.');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
