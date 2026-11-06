const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
// Request page look-up flow: call sign -> the visitor's QSOs (band, mode; no dates) -> tick one or more -> only the date
// of each; dates pre-checked once per visit when the address is reached, checked again on submit; one submission for
// several QSOs; eQSL only for a single QSO; ?callsign= (QRZ snippet) looks up at once; the manual form stays reachable.
// Settings: the QRZ snippet points at this site's request page. Mock APIs only.
const qsos=[{id:12,station_id:1,station_callsign:'BA1TEST',band:'15m',mode:'SSB'},{id:11,station_id:1,station_callsign:'BA1TEST',band:'20m',mode:'FT8'},{id:10,station_id:1,station_callsign:'BA1TEST',band:'20m',mode:'FT8'}];
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const [width,lang] of [[1280,'zh'],[390,'en']]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900}});const errors=[],lookups=[],verifies=[],posts=[],stationsAsked=[];let wrong=null;
  page.on('pageerror',e=>errors.push(e.message));
  await page.addInitScript(l=>{try{localStorage.setItem('qsl_language',l)}catch(_){}} ,lang);
  await page.route('**/api/**',async r=>{const u=new URL(r.request().url()),e=u.pathname.split('/').pop(),a=u.searchParams.get('action');
   if(e==='oqrs.php'&&a==='directory'){assert.equal(u.searchParams.get('station'),null,'Station list asked for the whole site');return r.fulfill({json:{data:{stations:[{callsign:'BA1TEST'},{callsign:'VR2ABC'}]}}});}
   if(e==='oqrs.php')stationsAsked.push(u.searchParams.get('station'));
   if(e==='oqrs.php'&&a==='lookup'){lookups.push(u.searchParams.get('callsign'));return r.fulfill({json:{data:{callsign:u.searchParams.get('callsign').toUpperCase(),qsos:u.searchParams.get('callsign').toUpperCase()==='NOBODY'?[]:qsos}}});}
   if(e==='oqrs.php'&&a==='verify'){const b=r.request().postDataJSON();verifies.push(b);return r.fulfill({json:{data:{results:b.qsos.map(q=>({ok:q.date!==wrong}))}}});}
   if(e==='oqrs.php'&&r.request().method()==='POST'){const b=r.request().postDataJSON();posts.push(b);
    const bad=b.qsos.map((q,i)=>q.date===wrong?'#'+(i+1):null).filter(Boolean);
    return bad.length?r.fulfill({status:422,json:{error:'以下 QSO 的通联日期与日志不符，请核对：'+bad.join(', '),failed:bad}}):r.fulfill({json:{data:{accepted:true,count:b.qsos.length}}});}
   if(e==='oqrs.php')return r.fulfill({json:{data:{stations:[{station_id:1,station_callsign:'BA1TEST'}],bands:['20m','15m'],eqsl_enabled:true}}});
   return r.fulfill({json:{data:{site_name:'BA1TEST'}}});});
  // ?callsign= from the QRZ snippet: looked up at once
  await page.goto('http://127.0.0.1:8090/request?callsign=ja1aaa');
  await page.waitForSelector('#oqrsQsoList');
  assert.deepEqual(lookups,['JA1AAA']);assert.equal(await page.inputValue('#oqrsLookupCall'),'JA1AAA');
  // station picker before "your call sign": this page's station chosen, every station listed
  await page.waitForFunction(()=>document.querySelectorAll('#oqrsStationPick option').length===2);
  assert.equal(await page.inputValue('#oqrsStationPick'),'BA1TEST');
  assert.deepEqual(await page.$$eval('#oqrsStationPick option',o=>o.map(x=>x.value)),['BA1TEST','VR2ABC']);
  assert.ok(await page.$eval('#oqrsStationPick',s=>s.compareDocumentPosition(document.getElementById('oqrsLookupCall'))&Node.DOCUMENT_POSITION_FOLLOWING),'Station comes before the visitor\'s call sign');
  const rows=await page.$$eval('#oqrsQsoList li',l=>l.map(x=>x.textContent.replace(/\s+/g,' ').trim()));
  assert.equal(rows.length,3);assert.ok(rows.every(t=>!/2026|:\d\d/.test(t)),'No dates or times shown: '+rows);
  assert.match(rows[0],/#1.*15 m.*SSB.*BA1TEST/);
  assert.ok(await page.isDisabled('#oqrsPickConfirm'),'Nothing ticked yet');
  await page.check('[data-qso="12"]');await page.check('[data-qso="10"]');
  assert.match(await page.textContent('#oqrsPickConfirm'),lang==='zh'?/已选 2 条/:/2 selected/);
  await page.click('#oqrsPickConfirm');await page.waitForSelector('#oqrsPicked');
  assert.equal(await page.locator('#oqrsPicked [data-picked]').count(),2);
  assert.equal(await page.locator('#oqrsDateTime').count(),0,'No time / frequency / mode fields for picked QSOs');
  assert.equal(await page.locator('#oqrsRoute option[value="E"]').count(),0,'eQSL only for a single QSO');
  // date and time to the minute ("202606020731" tidied to "2026-06-02 07:31"); the tolerance is never shown
  assert.ok(!/50/.test(await page.textContent('#oqrsPicked')),'No tolerance mentioned');
  // the time box fits inside its QSO row, digits shown in full
  assert.ok(await page.$eval('#oqrsQsoDate_0',box=>{const row=box.closest('[data-picked]').getBoundingClientRect(),b=box.getBoundingClientRect();const parts=[...box.querySelectorAll('input:not([type=date])')];parts.forEach((p,i)=>{p.value=i?'88':'8888';});const ok=b.right<=row.right+1&&parts.every(p=>p.scrollWidth<=p.clientWidth+1);parts.forEach(p=>{p.value='';});return ok;}),'Time box inside its row at '+width);
  assert.equal(await page.getAttribute('#oqrsQsoDate_0Year','placeholder'),lang==='zh'?'年':'YYYY');
  await page.fill('#oqrsQsoDate_0Year','202606020731');
  assert.equal(await page.getAttribute('#oqrsQsoDate_0','data-value'),'2026-06-02 07:31');
  await page.fill('#oqrsQsoDate_1Year','2026-05-03 12:00');wrong='2026-05-03';
  // the first visit to the address checks them once
  await page.click('#oqrsAddress');await page.waitForFunction(()=>!!document.querySelector('#oqrsPicked .text-destructive'));
  assert.equal(verifies.length,1);assert.deepEqual(verifies[0],{callsign:'JA1AAA',qsos:[{qso_id:12,date:'2026-06-02',time:'07:31'},{qso_id:10,date:'2026-05-03',time:'12:00'}]});
  assert.equal(await page.getAttribute('#oqrsQsoDate_1','aria-invalid'),'true');
  await page.click('#oqrsMessage');await page.click('#oqrsAddress');await page.waitForTimeout(300);
  assert.equal(verifies.length,1,'Pre-check only once per visit');
  // submit with the wrong date: refused, the second one marked
  await page.selectOption('#oqrsRoute','B');await page.fill('#oqrsMessage','73');
  await page.click('#oqrsSubmit');await page.waitForFunction(()=>/#2/.test(document.getElementById('oqrsStatus').textContent));
  // fix it and submit: one request body for both QSOs
  wrong=null;await page.fill('#oqrsQsoDate_1Year','202605010844');await page.click('#oqrsSubmit');
  await page.waitForSelector('#oqrsLookupCard');
  const sent=posts.at(-1);
  assert.deepEqual(sent.qsos,[{qso_id:12,date:'2026-06-02',time:'07:31'},{qso_id:10,date:'2026-05-01',time:'08:44'}]);
  assert.equal(sent.callsign,'JA1AAA');assert.equal(sent.qslroute,'B');assert.equal(sent.message,'73');assert.equal(sent.language,lang);
  assert.match(await page.textContent('#oqrsStatus'),lang==='zh'?/已提交 2 条申请/:/2 requests sent/);
  // a single QSO may use eQSL; "not in the log" opens the full form with the call sign
  await page.click('#oqrsLookup');await page.waitForSelector('#oqrsQsoList');await page.check('[data-qso="11"]');await page.click('#oqrsPickConfirm');
  assert.equal(await page.locator('#oqrsRoute option[value="E"]').count(),1);
  await page.click('#oqrsBack');await page.waitForSelector('#oqrsLookupCard');
  await page.fill('#oqrsLookupCall','nobody');await page.click('#oqrsLookup');await page.waitForSelector('#oqrsNoQso');
  await page.click('#oqrsManual');await page.waitForFunction(()=>document.getElementById('oqrsFields')?.disabled===false);
  assert.equal(await page.inputValue('#oqrsCallsign'),'NOBODY');assert.equal(await page.locator('#oqrsDateTime').count(),1);
  // switching station: ?station= in the address, the station's data and look-up asked with it
  await page.click('#oqrsBack');await page.waitForSelector('#oqrsLookupCard');
  await page.fill('#oqrsLookupCall','ja1aaa');const askedBefore=stationsAsked.length;
  await page.selectOption('#oqrsStationPick','VR2ABC');
  await page.waitForFunction(()=>new URL(location.href).searchParams.get('station')==='VR2ABC');
  for(let i=0;i<30&&!stationsAsked.slice(askedBefore).includes('VR2ABC');i++)await page.waitForTimeout(100);
  assert.ok(stationsAsked.slice(askedBefore).every(s=>s==='VR2ABC')&&stationsAsked.length>askedBefore,'Requests go to the chosen station: '+stationsAsked);
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-oqrs-lookup-${lang}-${width}.png`),fullPage:true});
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'No horizontal scroll');assert.deepEqual(errors,[]);await page.close();
 }
 // Settings -> Site: the QRZ snippet
 {const page=await browser.newPage({locale:'zh-CN',viewport:{width:1280,height:900}});await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
  await page.route('**/api/**',r=>{const e=new URL(r.request().url()).pathname.split('/').pop();
   if(e==='request-options.php')return r.fulfill({json:{data:{eqsl_enabled:false,eqsl_notice:'x',eqsl_notices:{zh:'x',en:'y',ja:'z',fr:'w',ru:'v'},eqsl_notices_written:{zh:'x',en:'',ja:'',fr:'',ru:''}}}});
   return r.fulfill({json:{data:e==='site.php'?{site_name:'T',requests_available:true,wavelog_available:true}:e==='oqrs.php'?{stations:[{station_id:1,station_callsign:'BA1TEST'}]}:{}}})});
  await page.goto('http://127.0.0.1:8090/account#tab-site');await page.waitForSelector('#qrzSnippet');
  const code=await page.inputValue('#qrzSnippet');
  // the iframe at the Wavelog-style address with this site's station call sign, 240 px tall
  await page.waitForFunction(()=>document.querySelector('#qrzSnippet')?.value.includes('/widgets/qcr/'));
  assert.equal(await page.inputValue('#qrzSnippet'),'<iframe class="oqrs-iframe" name="iframe" scrolling="no" src="http://127.0.0.1:8090/widgets/qcr/BA1TEST" width="100%" height="240" frameborder="0"></iframe>');
  assert.equal(await page.getAttribute('#qrzSnippetPreview','href'),'http://127.0.0.1:8090/widgets/qcr/BA1TEST','Preview link opens the widget');
  // five-language notice fields, blanks show the built-in text as a hint
  assert.equal(await page.inputValue('#eqslNoticeText'),'x');assert.equal(await page.getAttribute('#eqslNotice_en','placeholder'),'y');await page.close();}
 // the widget's ?theme=dark: dark for that tab, the saved light preference untouched
 {const page=await browser.newPage({locale:'zh-CN',colorScheme:'light'});await page.addInitScript(()=>{try{if(!sessionStorage.getItem('seeded')){localStorage.setItem('qsl_theme','light');sessionStorage.setItem('seeded','1')}}catch(_){}});
  await page.route('**/api/**',r=>r.fulfill({json:{data:new URL(r.request().url()).pathname.endsWith('oqrs.php')?{stations:[{station_id:1,station_callsign:'BA1TEST'}],bands:[]}:{site_name:'T'}}}));
  await page.goto('http://127.0.0.1:8090/request?theme=dark&callsign=ja1aaa');
  assert.equal(await page.getAttribute('html','data-theme'),'dark');assert.equal(await page.evaluate(()=>localStorage.getItem('qsl_theme')),'light');
  await page.goto('http://127.0.0.1:8090/request');assert.equal(await page.getAttribute('html','data-theme'),'dark','Stays dark in that tab');await page.close();}
 console.log('PASS: request look-up flow — ?callsign= looks up at once, QSOs listed without dates or times, single / multiple selection, only the date per QSO, eQSL only for one QSO, pre-check once per visit at the address, wrong date named on submit, one submission for several QSOs, back to look-up afterwards, manual form for QSOs not in the log; Settings QRZ snippet and five-language notice fields; 1280 zh / 390 en. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exit(1);});
