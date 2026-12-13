// Home page (Vue, "/"), mocked APIs: stage tiles open card shipping on that stage, the new-record shortcut opens the
// panel there, old /?card= links still open the record, features the account lacks are left out, the last answer
// shows at once on the next visit, errors are reported, and the page fits phones in both themes.
const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
const base='http://127.0.0.1:8090';
const full={shipments:{review:3,pending:12,sent:1234,received:56,declined:2},received:{cards:40,qsos:7},eqsl_waiting:4,log:{qsos:15873,synced_at:new Date(Date.now()-5*60000).toISOString().replace(/\.\d+Z$/,'Z')},wavelog:true,requests:true,
 recent:[{id:'9',action:'card_create',label:'新建寄送记录',call_sign:'JA1ZZZ',count:null,created_at:new Date(Date.now()-3600000).toISOString().replace(/\.\d+Z$/,'Z')},{id:'8',action:'card_bulk_create',label:'批量新建寄送记录',call_sign:'',count:5,created_at:'2026-12-01T08:00:00Z'}]};
full.user={name:'fixture',callsign:'BA1TEST'};
const member={...full,eqsl_waiting:null,log:null,wavelog:false,requests:false,recent:[],user:{name:'member_b',callsign:''}};
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'chrome'});
 try{
  for(const width of [1280,390,320]){
   const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900}}),errors=[];
   await page.addInitScript(()=>{if(!sessionStorage.getItem('qsl_admin_token'))sessionStorage.setItem('qsl_admin_token','fixture');try{if(!localStorage.getItem('qsl_language'))localStorage.setItem('qsl_language','zh')}catch{}});
   let home=full,homeStatus=200,homeDelay=0,homeCalls=0,shipmentCalls=0;
   page.on('pageerror',e=>errors.push(e.message));
   await page.route('**/*.js*',route=>{
    const pathname=new URL(route.request().url()).pathname,name=pathname.split('/').pop();
    if(pathname.startsWith('/app/')||['appearance.js','site.js','i18n.js','i18n-catalog.js','config.js','config.example.js'].includes(name))return route.continue();
    return route.fulfill({contentType:'application/javascript',body:''});
   });
   await page.route('**/api/**',async route=>{
    const url=route.request().url();
    if(url.includes('site.php'))return route.fulfill({json:{data:{site_name:'Fixture Station',tenant_id:'a'.repeat(32),wavelog_available:home.wavelog,requests_available:home.requests,mail_enabled:true,account_login:true}}});
    if(url.includes('home.php')){homeCalls++;if(homeDelay)await new Promise(r=>setTimeout(r,homeDelay));return route.fulfill(homeStatus===200?{json:{data:home}}:{status:homeStatus,json:{error:'首页数据暂时无法读取。'}});}
    if(url.includes('shipments.php')){shipmentCalls++;return route.fulfill({json:{data:{cards:[{id:5,record_no:'QSL-5',call_sign:'JA1ZZZ',status:'sent',flow_status:'sent',address:'',created_at:'2026-12-01 00:00:00'}],requests_allowed:false,mail_enabled:true,sync_error:'',import:{has_more:false}}}});}
    return route.fulfill({json:{data:[]}});
   });

   // the home page: no request to card shipping (that is the slow one), numbers and links
   await page.goto(base+'/');
   await page.waitForSelector('#homeShipments [data-stage="sent"] strong:text("1,234")');
   assert.equal(shipmentCalls,0,'home page never loads the shipping list');
   assert.equal(await page.title(),'Fixture Station · 首页');
   // the banner: site name, date and UTC time on the small line; the greeting with the call sign as the title
   assert.equal(await page.textContent('#homeSiteName'),'Fixture Station');
   assert.match(await page.textContent('#homeClock'),/ · UTC \d\d:\d\d$/);
   assert.match(await page.textContent('#homeTitle'),/^(早上好|下午好|晚上好)，BA1TEST$/);
   assert.match(await page.textContent('#homeMotto'),/[\u4e00-\u9fff].*。$/,'an amateur-radio line under the greeting');
   if(width<1024)await page.locator('#navigationToggle').click();
   assert.equal(await page.locator('#siteNavigation a[aria-current="page"]').getAttribute('href'),'/');
   assert.equal(await page.locator('#siteNavigation [data-nav-section="home"] p').count(),0,'the home entry has no section title');
   if(width<1024)await page.keyboard.press('Escape');
   assert.deepEqual(await page.locator('#homeShipments [data-stage] strong').allTextContents(),['3','12','1,234','56']);
   assert.equal(await page.textContent('[data-stat="received"] strong'),'47');
   assert.equal(await page.textContent('[data-stat="log"] strong'),'15,873');
   assert.match(await page.textContent('[data-stat="log"]'),/同步于 5分钟前/);
   assert.equal(await page.textContent('[data-stat="eqsl"] strong'),'4');
   assert.equal(await page.getAttribute('#homeRequestPage','href'),'/request?tenant='+'a'.repeat(32));
   assert.deepEqual((await page.locator('#homeRecent li').allTextContents()).map(s=>s.replace(/\s+/g,' ').trim()),['新建寄送记录 · JA1ZZZ1小时前',(await page.locator('#homeRecent li').nth(1).textContent()).replace(/\s+/g,' ').trim()]);
   assert.match(await page.textContent('#homeRecent li:nth-child(2)'),/批量新建寄送记录 · 5 条/);
   assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true,'no sideways scrolling at '+width);
   for(const scheme of ['light','dark']){
    await page.emulateMedia({colorScheme:scheme});await page.evaluate(s=>{document.documentElement.dataset.theme=s;document.documentElement.classList.toggle('dark',s==='dark')},scheme);
    await page.waitForTimeout(400);   // colour transitions
    await page.screenshot({path:path.join(os.tmpdir(),`qsl-home-${width}-${scheme}.png`),fullPage:true});
   }

   // a stage tile opens card shipping on that stage
   await page.click('#homeShipments [data-stage="sent"]');
   await page.waitForURL(base+'/shipments?status=sent');
   await page.waitForSelector('button[data-status="sent"][aria-pressed="true"]');
   assert.equal(shipmentCalls,1);

   // back home: the kept answer shows before the fresh one arrives
   homeDelay=1500;const before=homeCalls;
   await page.goBack();await page.waitForURL(base+'/');
   await page.waitForSelector('#homeShipments [data-stage="pending"] strong:text("12")',{timeout:800});
   assert.equal(homeCalls,before+1,'fresh numbers requested');homeDelay=0;
   await page.waitForFunction(()=>!document.getElementById('homeRefresh').disabled);

   // the new-record shortcut opens the panel on card shipping and drops ?new from the address
   await page.click('#homeNewRecord');
   await page.waitForSelector('#callSign');
   await page.waitForURL(base+'/shipments');

   // old shipping-record links: /?card=5 and /index.html?card=5 open that record
   await page.goto(base+'/?card=5');await page.waitForURL(base+'/shipments?record=5');
   await page.goto(base+'/index.html');await page.waitForURL(base+'/');

   // a member without Wavelog: no log, eQSL or request-page entries; empty activity
   home=member;await page.evaluate(()=>sessionStorage.clear());await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
   await page.goto(base+'/');await page.waitForSelector('#homeRecent p:text("暂无业务操作记录。")');
   assert.equal(await page.locator('[data-stat="log"], [data-stat="eqsl"], #homeRequestPage').count(),0);
   assert.equal(await page.locator('[data-stat="received"]').count(),1);
   assert.match(await page.textContent('#homeTitle'),/^(早上好|下午好|晚上好)，member_b$/,'no call sign: greeted by user name');

   // the server failing: the message, and the refresh button tries again
   homeStatus=500;await page.evaluate(()=>sessionStorage.removeItem('qsl-home-v1:root'));await page.reload();
   await page.waitForSelector('#homeStatus:text("首页数据暂时无法读取。")');
   homeStatus=200;home=full;await page.click('#homeRefresh');
   await page.waitForSelector('#homeShipments [data-stage="review"] strong:text("3")');
   assert.equal(await page.textContent('#homeStatus'),'');assert.match(await page.textContent('#homeUpdated'),/^更新于 \d{2}:\d{2}$/);

   // English
   await page.evaluate(()=>localStorage.setItem('qsl_language','en'));await page.reload();
   await page.waitForSelector('#homeOverviewTitle:text("Overview")');
   assert.match(await page.textContent('[data-stat="eqsl"]'),/eQSL proofs to confirm/);
   assert.match(await page.textContent('#homeTitle'),/^Good (morning|afternoon|evening), BA1TEST$/);
   assert.doesNotMatch(await page.textContent('#homeMotto'),/[\u4e00-\u9fff]/,'the line is translated');
   assert.equal(await page.evaluate(()=>new Set([...document.querySelectorAll('[id]')].map(e=>e.id)).size===document.querySelectorAll('[id]').length),true,'no duplicate ids');
   assert.deepEqual(errors,[]);
   await page.close();
  }
  console.log('PASS: home page — one small request (never the shipping list), stage tiles open card shipping on that stage, new-record shortcut, old /?card= links, features the account lacks left out, kept answer shown at once, server error and retry, English, 1280/390/320 px light and dark, no sideways scrolling.');
 }finally{await browser.close()}
})().catch(e=>{console.error(e);process.exit(1)});
