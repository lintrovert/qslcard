const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
const base='http://127.0.0.1:8090/';
const cards=Array.from({length:1000},(_,i)=>({id:i+1,record_no:`QSL-${i+1}`,call_sign:`TEST${i+1}`,address:i===4?'Hong Kong':'Tokyo',status:i%2?'received':'sent',public_token:(i+1).toString(16).padStart(32,'0'),created_at:'2026-11-01 12:00:00',sent_date:'2026-11-01',incoming_card_received:0}));
const deferred=()=>{let resolve;const promise=new Promise(r=>resolve=r);return {promise,resolve};};
(async()=>{
 const browser=await chromium.launch({headless:true,channel:'chrome'});
 try{
  for(const width of [1440,390]){
   const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:950},locale:'zh-CN'}),errors=[];let cardReads=0,slowRefresh=false;
   const waiting=deferred(),release=deferred();
   await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
   page.on('pageerror',e=>errors.push(e.message));
   await page.route('**/api/**',async route=>{
    const url=new URL(route.request().url());assert.equal(route.request().method(),'GET');let data;
    if(url.pathname.endsWith('/site.php'))data={site_name:'Fixture',account_login:true,wavelog_available:true,requests_available:true};
    else if(url.pathname.endsWith('/settings.php'))data={return_address:'Owner address'};
    else if(url.pathname.endsWith('/card-images.php'))data=[];
    else if(url.pathname.endsWith('/tracking.php'))data={carriers:[],auto:false,tracking:null};
    else if(url.pathname.endsWith('/cards.php'))data=cards.find(card=>String(card.id)===url.searchParams.get('id'));
    else if(url.pathname.endsWith('/shipments.php')){cardReads++;if(slowRefresh){slowRefresh=false;waiting.resolve();await release.promise;data={cards:[{...cards[0],call_sign:'FRESH'}],mail_enabled:true};}else data={cards,mail_enabled:true};}
    else throw Error(url.pathname);
    await route.fulfill({json:{data}});
   });
   // card shipping (records merged in): 1000 records, filtered locally; the editor is a side panel
   await page.goto(base+'shipments');await page.waitForFunction(()=>document.getElementById('countAll')?.textContent==='1000');
   const firstRow=page.locator('#shipmentRows tr').first();
   const call=await firstRow.locator('strong').first().textContent();
   const startAt=Date.now();await firstRow.locator('.record-edit').click();
   await page.waitForSelector('#address');const openMs=Date.now()-startAt;
   assert.equal(await page.locator('#address').inputValue(),cards.find(card=>card.call_sign===call.trim()).address);
   await page.keyboard.press('Escape');await page.waitForSelector('#address',{state:'detached'});
   const before=cardReads;
   await page.locator('#shipmentSearch').fill('hong kong');assert.equal(await page.locator('#shipmentRows tr').count(),1,'Search by address');
   await page.locator('#shipmentSearch').fill('test');await page.click('button:has(#countReceived)');assert.equal(await page.locator('#shipmentRows tr').count(),25,'First page of 500');
   await page.locator('#shipmentSearch').fill('%');assert.equal(await page.locator('#shipmentRows tr').count(),0);
   await page.locator('#shipmentSearch').fill('');await page.click('button:has(#countAll)');assert.equal(cardReads,before,'Typing and stage filtering make no requests');
   // a slow refresh keeps the list usable, then shows the new result
   slowRefresh=true;await page.locator('#shipmentRefresh').click();await waiting.promise;assert.equal(await page.locator('#shipmentRows tr').count(),25,'List kept while refreshing');
   release.resolve();await page.waitForFunction(()=>document.getElementById('countAll').textContent==='1');assert.match(await page.locator('#shipmentRows').textContent(),/FRESH/);
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
   console.log(JSON.stringify({width,rows:1000,open_editor_ms:openMs,filter_requests:cardReads-before-1}));
   assert.deepEqual(errors,[]);await page.close();

   const log=await browser.newPage({locale:'zh-CN',viewport:{width,height:950},locale:'zh-CN'}),arrival=deferred(),finish=deferred();let phase='initial';
   log.on('pageerror',e=>errors.push(e.message));
   await log.route('**/api/**',async route=>{
    const url=new URL(route.request().url());assert.equal(route.request().method(),'GET');
    if(url.pathname.endsWith('/site.php'))return route.fulfill({json:{data:{site_name:'Fixture',account_login:false,wavelog_available:true}}});
    let call='ORIGINAL';const current=phase;
    if(current==='slow'){arrival.resolve();await finish.promise;call='STALE';}
    else if(current==='new')call='LATEST';
    else if(current==='error')return route.fulfill({status:503,json:{error:'Fixture unavailable'}});
    else if(current==='forbidden')return route.fulfill({status:403,json:{error:'Fixture access denied'}});
    try{await route.fulfill({json:{data:{rows:[{id:1,call,qso_date:'2026-11-01',band:'20m',mode:'FT8'}],meta:{total:1,total_pages:1,has_more:false}}}});}catch(e){if(current!=='slow')throw e;}
   });
   await log.goto(base+'wavelog');await log.waitForFunction(()=>document.querySelector('#wlRows tr'));
   phase='slow';await log.locator('#wlRefresh').click();await arrival.promise;assert.match(await log.locator('#wlRows').textContent(),/ORIGINAL/);assert.equal(await log.locator('#wlRows').evaluate(el=>el.inert),true);
   phase='new';await log.locator('#wlCall').fill('LATEST');await log.locator('#wlFilter [type=submit]').click();await log.waitForFunction(()=>document.getElementById('wlRows').textContent.includes('LATEST'));finish.resolve();await log.waitForLoadState('networkidle');assert.ok(!(await log.locator('#wlRows').textContent()).includes('STALE'));
   phase='error';await log.locator('#wlRefresh').click();await log.waitForFunction(()=>document.getElementById('wlStatus').textContent==='Fixture unavailable');assert.match(await log.locator('#wlRows').textContent(),/LATEST/);assert.equal(await log.locator('#wlRows').evaluate(el=>el.inert),false);
   assert.ok(await log.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));await log.screenshot({path:path.join(os.tmpdir(),`qsl-responsive-${width}.png`)});
   phase='forbidden';await log.locator('#wlRefresh').click();await log.waitForFunction(()=>document.getElementById('wlStatus').textContent==='Fixture access denied');assert.equal(await log.locator('#wlRows tr').count(),0,'Revoked access clears existing rows');
   assert.deepEqual(errors,[]);await log.close();
  }
  console.log('PASS: 1000 records on card shipping filtered locally (address search, stage tab, no requests), editor opens the right record, list kept during a slow refresh, retained QSO rows, newest result only, failure recovery and permission clearing; desktop/mobile. Mock APIs only.');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
