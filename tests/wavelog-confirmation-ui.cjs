// LogBook page: "LogBook" naming (old /wavelog address redirects), record type switches query at once, received-card rows link to the receipt page
// (photos and status) and to their existing shipping record or reply plan — never offering to create a second one.
// Mock APIs only.
const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const width of [1280,390]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900},locale:'zh-CN'}),errors=[],queries=[];
  page.on('pageerror',e=>errors.push(e.message));
  await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
  await page.route('**/api/**',r=>{const u=new URL(r.request().url()),name=u.pathname.split('/').pop();
   if(name==='site.php')return r.fulfill({json:{data:{site_name:'T',account_login:true,wavelog_available:true}}});
   if(name==='qso-log.php')return r.fulfill({json:{data:{configured:false}}});
   if(name==='wavelog.php'){const resource=u.searchParams.get('resource');queries.push(resource);
    const rows=resource==='confirmation'
     ?[{id:7,qso_id:7,call:'JA1RCV',qso_date:'2026-11-01 10:00:00',band:'20m',mode:'FT8',confirmation_date:'2026-11-10',type:'qsl',card_id:5},{id:8,qso_id:8,call:'BV2NEW',qso_date:'2026-11-02 10:00:00',band:'40m',mode:'SSB',confirmation_date:'2026-11-11',type:'qsl',card_id:null,plan_id:null},{id:9,qso_id:9,call:'VK2PLAN',qso_date:'2026-11-03 10:00:00',band:'15m',mode:'CW',confirmation_date:'2026-11-12',type:'qsl',card_id:null,plan_id:3}]
     :[{id:1,call:'JA1QSO',qso_date:'2026-11-01 09:00:00',band:'20m',mode:'FT8',receipt_indicators:{paper_image:false,eqsl_image:false,paper_received:false,eqsl_received:false}},{id:2,call:'JA2DONE',qso_date:'2026-11-01 08:00:00',band:'20m',mode:'FT8',card_id:4,receipt_indicators:{paper_image:true,eqsl_image:false,paper_received:true,eqsl_received:false}}];
    return r.fulfill({json:{data:{rows,meta:{total:rows.length,total_pages:1,has_more:false}}}});}
   return r.fulfill({json:{data:{}}});});
  await page.goto('http://127.0.0.1:8090/wavelog?keyword=');await page.waitForFunction(()=>document.querySelectorAll('#wlRows tr').length===2);
  assert.equal(new URL(page.url()).pathname,'/logbook','Old address redirects to LogBook');
  // QSO view: an open QSO offers receipt entry and a new record; a received, shipped one offers view and edit
  const open=page.locator('#wlRows tr').nth(0),done=page.locator('#wlRows tr').nth(1);
  assert.equal(await open.locator('a',{hasText:'收卡与图片'}).count(),1);assert.equal(await open.getByRole('button',{name:'建立寄送记录'}).count(),1);assert.equal(await open.locator('.wl-select input').count(),1);
  assert.equal(await done.locator('a',{hasText:'查看收卡信息'}).getAttribute('href'),'/qso-receipt?qso_id=2');
  assert.equal(await done.locator('a',{hasText:'修改寄送记录 #4'}).getAttribute('href'),'/shipments?record=4');
  assert.equal(await done.getByRole('button',{name:'建立寄送记录'}).count(),0,'No duplicate record offered');assert.equal(await done.locator('.wl-select input').count(),0);
  assert.equal(await page.locator('h1').textContent(),'LogBook');
  assert.ok((await page.title()).endsWith('LogBook'));
  if(width<1024)await page.locator('#navigationToggle').click();
  assert.equal((await page.locator('#siteNavigation a[href="/logbook"]').textContent()).trim(),'LogBook');
  if(width<1024)await page.keyboard.press('Escape');
  // choosing the record type queries at once (no 查询 click)
  await page.locator('#wlResource').selectOption('confirmation');
  await page.waitForFunction(()=>document.querySelectorAll('#wlRows tr').length===3);
  assert.deepEqual(queries,['qso','confirmation']);
  const first=page.locator('#wlRows tr').first();
  assert.equal(await first.locator('a',{hasText:'查看收卡信息'}).getAttribute('href'),'/qso-receipt?qso_id=7');
  assert.equal(await first.locator('a',{hasText:'修改寄送记录 #5'}).getAttribute('href'),'/shipments?record=5');
  const planned=page.locator('#wlRows tr').nth(2);
  assert.equal(await planned.locator('a',{hasText:'修改回卡安排'}).getAttribute('href'),'/shipments?edit=3');
  assert.equal(await planned.getByRole('button',{name:'建立寄送记录'}).count(),0,'Scheduled reply is edited, not duplicated');
  assert.equal(await page.locator('#wlRows tr').nth(1).getByRole('button',{name:'建立寄送记录'}).count(),1);
  assert.equal(await page.locator('#wlRows').textContent().then(text=>/\bqsl\b/.test(text)),false,'No bare type label');
  await page.locator('#wlRows tr').nth(1).getByRole('button',{name:'建立寄送记录'}).click();await page.waitForURL('http://127.0.0.1:8090/shipments');
  assert.equal(await page.evaluate(()=>JSON.parse(sessionStorage.getItem('qsl_selected_qso')||'null')?.id)??null,null,'card shipping consumed the QSO (new record panel)');
  await page.goBack();await page.waitForSelector('#wlRows');
  await page.locator('#wlResource').selectOption('qso');await page.waitForFunction(()=>document.querySelectorAll('#wlRows tr').length===2);
  assert.deepEqual(queries.slice(-1),['qso']);
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-wavelog-confirmation-${width}.png`),fullPage:true});
  assert.deepEqual(errors,[]);await page.close();
 }
 console.log('PASS: LogBook naming (old address redirects), record type queries at once, received / shipped QSOs offer view and edit (shipping record or reply plan) instead of creating, desktop/mobile. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
