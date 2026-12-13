const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
// Public Log (/log?station=CALL, visitor page) with mocked answers: closed message; totals; the latest QSOs page by
// page (QSL marks labelled for screen readers, time column only when the owner allows it); the exact call-sign search
// (band × mode grid with ✓ / W, request link with the station, "not in the log", refusals); the activity calendar
// and its year switch; the grid-square map; band / mode / year bars, 24 months, top DXCC; only the public endpoint is
// used, never an admin token; no sideways scrolling at 1280 / 390 / 320 in light and dark. Then the owner's card in
// Settings → 个性化 (not allowed → note, link to 系统设置 for the system administrator, switch locked; saving; page
// link; link to 控件) and the system administrator's switch in 系统设置 → 系统功能.
const base='http://127.0.0.1:8090';
const png=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==','base64');
const map={map_type:'osm',tile_url:'https://tile.openstreetmap.org/{z}/{x}/{y}.png',attribution:'',show_labels:false};
const row=(i,time)=>({date:`2026-03-${String(28-i).padStart(2,'0')}`,time:time?`${String(i).padStart(2,'0')}:15`:'',call:i===0?'JA1AAA':`K${i}XY`,band:i%3?'20m':'40m',mode:i%2?'FT8':'SSB',rst_sent:'59',rst_rcvd:i%4?'57':'',
  qsl:{paper:[true,i===0],eqsl:[false,false],lotw:[true,i<2]}});
const recent=(page,time)=>({rows:Array.from({length:page===3?3:10},(_,i)=>row((page-1)*10+i,time)),page,pages:3,total:23,size:10});
const summary={totals:{qsos:1234,calls:987,confirmed:321,dxcc_worked:88,dxcc_confirmed:41,first:'2024-05-01',last:'2026-03-28'},
  bands:[{key:'20m',count:700},{key:'40m',count:400},{key:'15m',count:134}],modes:[{key:'FT8',count:900},{key:'SSB',count:300},{key:'CW',count:34}],
  years:[{key:'2024',count:200},{key:'2025',count:600},{key:'2026',count:434}],
  months:[{key:'2024-05',count:20},{key:'2025-06',count:80},{key:'2026-03',count:120}],
  dxcc:[{name:'Japan',prefix:'JA',count:300,confirmed:true},{name:'United States',prefix:'K',count:200,confirmed:false}]};
const calendar=year=>year===2025?{year:2025,years:[2026,2025,2024],days:[{date:'2025-01-06',count:3},{date:'2025-07-04',count:2}]}
  :{year:2026,years:[2026,2025,2024],days:[{date:'2026-01-01',count:1},{date:'2026-03-28',count:12},{date:'2026-03-27',count:4}]};
const squares={squares:[{grid:'PM95',qsos:30},{grid:'FN31',qsos:12},{grid:'JO62',qsos:3}],truncated:false,origin_grid:'OL72',map};
const found={call:'JA1AAA',qsos:3,first:'2025-05-01',last:'2026-03-28',cells:[{band:'20m',mode:'FT8',qsos:2,paper:false,eqsl:false,lotw:true},{band:'40m',mode:'SSB',qsos:1,paper:false,eqsl:false,lotw:false}]};

async function visitorPage(browser,{theme='light',width=1280,settings={show_time:false,search:true,map:true},closed=false}={}){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:1000}}),errors=[],requests=[];
  await page.addInitScript(t=>localStorage.setItem('qsl_theme',t),theme);page.on('pageerror',e=>errors.push(e.message));
  await page.route('https://tile.openstreetmap.org/**',r=>r.fulfill({contentType:'image/png',body:png}));
  await page.route(url=>url.pathname.includes('/api/'),r=>{const url=new URL(r.request().url()),q=url.searchParams;requests.push({path:url.pathname,query:Object.fromEntries(q),token:r.request().headers()['x-admin-token']||''});
    const json=(data,status=200)=>r.fulfill({status,json:status===200?{data}:{error:data}});
    if(url.pathname.endsWith('/site.php'))return json({site_name:'Fixture Station',account_login:true});
    if(!url.pathname.endsWith('/public-log.php'))return json('unexpected',404);
    if(closed)return json('通联日志未开放。',404);
    if(q.get('call')){const call=q.get('call');if(call==='BAD1/X/Y')return json('请输入有效的呼号。',422);if(call==='SLOW1')return json('请求过于频繁，请稍后再试。',429);
      return json(call==='JA1AAA'?found:{call,qsos:0,first:null,last:null,cells:[]});}
    if(q.get('map'))return json(squares);
    if(q.get('page'))return json({recent:recent(Number(q.get('page')),settings.show_time)});
    if(q.get('year'))return json({calendar:calendar(Number(q.get('year')))});
    return json({station:'BA1TEST',settings,summary,recent:recent(1,settings.show_time),calendar:calendar(2026)});});
  await page.goto(`${base}/log?station=ba1test`);
  return {page,errors,requests};
}

(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
  // closed
  {const {page,errors}=await visitorPage(browser,{closed:true});await page.waitForSelector('#logError');
   assert.equal(await page.textContent('#logError'),'通联日志未开放。');assert.equal(await page.locator('#logRecent').count(),0);assert.deepEqual(errors,[]);await page.close();}

  for(const theme of ['light','dark'])for(const width of [1280,390,320]){
    const {page,errors,requests}=await visitorPage(browser,{theme,width});
    await page.waitForSelector('#logRecent tbody tr');
    assert.equal(await page.textContent('#logTitle'),'BA1TEST 通联日志');
    assert.equal(await page.textContent('[data-stat="qsos"] strong'),'1,234');assert.equal(await page.textContent('[data-stat="dxcc"] strong'),'88 (41)');
    assert.equal(await page.textContent('[data-stat="confirmed"] strong'),'321 · 26%');
    assert.equal(requests[0].query.station,'BA1TEST','Station from the address, upper case');
    if(width===1280){
      // latest QSOs: no time column, marks labelled, paging
      assert.deepEqual(await page.locator('#logRecent thead th').allInnerTexts(),['日期（UTC）','呼号','波段','模式','RST 发 / 收','QSL']);
      assert.equal(await page.locator('#logRecent tbody tr').count(),10);
      assert.equal(await page.getAttribute('#logRecent tbody tr:first-child [role=img]','aria-label'),'纸质 QSL 卡: 已寄出，已收到');
      assert.equal(await page.textContent('#logRecent tbody tr:first-child td:nth-child(5)'),'59 / —');
      assert.ok(await page.locator('#logNewer').isDisabled());
      await page.click('#logOlder');await page.waitForFunction(()=>document.getElementById('logPageInfo')?.textContent.includes('第 2 / 3 页'));
      assert.equal(await page.textContent('#logRecent tbody tr:first-child td:nth-child(2)'),'K10XY');
      await page.click('#logOlder');await page.waitForFunction(()=>document.querySelectorAll('#logRecent tbody tr').length===3);assert.ok(await page.locator('#logOlder').isDisabled());
      await page.click('#logNewer');await page.waitForFunction(()=>document.getElementById('logPageInfo')?.textContent.includes('第 2 / 3 页'));
      assert.deepEqual(requests.filter(r=>r.query.page).map(r=>r.query.page),['2','3','2']);
      // search: grid of modes × bands (longest wavelength first), ✓ / W, request link
      await page.fill('#logCall','ja1aaa');await page.press('#logCall','Enter');await page.waitForSelector('#logFoundGrid');
      assert.equal(requests.find(r=>r.query.call).query.call,'JA1AAA');
      assert.match(await page.textContent('#logFound'),/JA1AAA · 3 条 QSO · 2025-05-01 — 2026-03-28 UTC/);
      assert.deepEqual(await page.locator('#logFoundGrid thead th').allInnerTexts(),['模式','40m','20m']);
      assert.deepEqual(await page.locator('#logFoundGrid tbody tr').evaluateAll(rows=>rows.map(r=>[...r.children].map(c=>c.textContent.trim()))),[['FT8','·','✓已确认：LoTW'],['SSB','W已通联，未确认','·']],'Cells with screen-reader text');
      assert.equal(await page.getAttribute('#logRequest','href'),'/request?callsign=JA1AAA&station=BA1TEST');
      await page.fill('#logCall','K9ZZZ');await page.click('#logSearch button[type=submit]');
      await page.waitForFunction(()=>document.getElementById('logFound')?.textContent.includes('日志中没有 K9ZZZ 的通联记录。'));assert.equal(await page.locator('#logRequest').count(),0);
      await page.fill('#logCall','bad1/x/y');await page.press('#logCall','Enter');await page.waitForSelector('#logSearchError');
      assert.equal(await page.textContent('#logSearchError'),'请输入有效的呼号。');
      await page.fill('#logCall','slow1');await page.press('#logCall','Enter');await page.waitForFunction(()=>document.getElementById('logSearchError')?.textContent==='请求过于频繁，请稍后再试。');
      // calendar: days coloured by count, year switch
      assert.match(await page.textContent('#logCalendar'),/2026 年有 3 天通联，共 17 条 QSO/);
      assert.equal(await page.getAttribute('#logCalendar [data-count="12"]','title'),'2026-03-28: 12 条 QSO');
      assert.match(await page.getAttribute('#logCalendar [data-count="12"]','class'),/bg-primary(\s|$)/);assert.match(await page.getAttribute('#logCalendar [data-count="1"]','class'),/bg-primary\/25/);
      await page.selectOption('#logYear','2025');await page.waitForFunction(()=>document.getElementById('logCalendar')?.textContent.includes('2025 年有 2 天通联，共 5 条 QSO'));
      // heat map of grid squares: the heat canvas is painted, small dots carry the labels, a density legend
      await page.waitForFunction(()=>window.publicLogMap);
      assert.equal(await page.evaluate(()=>{let n=0;window.publicLogMap.eachLayer(l=>{if(l instanceof window.L.CircleMarker&&l.getTooltip())n++;});return n;}),3);
      assert.equal(await page.evaluate(()=>{let r=0;window.publicLogMap.eachLayer(l=>{if(l instanceof window.L.CircleMarker)r=Math.max(r,l.getRadius());});return r;}),2,'small dots over the heat');
      await page.waitForSelector('#logMap canvas.qso-heat');
      assert.ok(await page.evaluate(()=>{const c=document.querySelector('#logMap canvas.qso-heat'),d=c.getContext('2d').getImageData(0,0,c.width,c.height).data;let n=0;for(let i=3;i<d.length;i+=4)if(d[i]>0)n++;return n;})>500,'heat painted');
      assert.match(await page.textContent('#logMapLegend'),/QSO 密度\s*少\s*多/);
      assert.equal(await page.textContent('section[aria-label="通联热力图"] h2'),'通联热力图');
      await page.locator('#logMap').screenshot({path:require('node:path').join(require('node:os').tmpdir(),'qsl-public-log-heat.png')});
      // centred on the station at the smallest zoom where the map fills the frame; no zooming out past it; grid only when zoomed in
      const view=await page.evaluate(()=>{const m=window.publicLogMap,s=window.QslGrid.center('OL72'),c=m.getCenter(),w=m.getPixelWorldBounds().getSize(),z=m.getSize();return {lng:Math.abs(c.lng-s[1]),fills:w.x>=z.x&&w.y>=z.y,atMin:m.getZoom()===m.getMinZoom(),grid:document.querySelectorAll('#logMap canvas.maidenhead-grid').length};});
      assert.ok(view.lng<0.5&&view.fills&&view.atMin&&view.grid===0,'Station-centred, frame filled, no grid at first: '+JSON.stringify(view));
      await page.evaluate(()=>window.publicLogMap.setZoom(0,{animate:false}));assert.ok(await page.evaluate(()=>{const m=window.publicLogMap;return m.getZoom()===m.getMinZoom()&&m.getMinZoom()>0||m.getMinZoom()===0;}),'Cannot zoom out past the filled view');
      await page.evaluate(()=>{const m=window.publicLogMap;m.setZoom(m.getMinZoom()+2,{animate:false});});await page.waitForSelector('#logMap canvas.maidenhead-grid');
      await page.evaluate(()=>{const m=window.publicLogMap;m.setZoom(m.getMinZoom(),{animate:false});});await page.waitForFunction(()=>!document.querySelector('#logMap canvas.maidenhead-grid'));
      // bars, months, DXCC
      assert.deepEqual(await page.locator('[data-chart="band"] .truncate').allInnerTexts(),['20m','40m','15m']);
      assert.deepEqual(await page.locator('[data-chart="year"] .truncate').allInnerTexts(),['2026','2025','2024'],'Newest year first');
      assert.equal(await page.locator('[data-chart="month"] [title]').count(),24);
      assert.equal(await page.getAttribute('[data-chart="month"] [title]:last-child','title'),'2026-03: 120');
      assert.match(await page.textContent('[data-chart="dxcc"] tbody tr:first-child'),/Japan\s*JA\s*300\s*✓/);
      // visitors only reach public endpoints, never with an admin token
      assert.ok(requests.every(r=>!r.token),'No admin token');assert.ok(requests.every(r=>/\/(site|public-log)\.php$/.test(r.path)),'Only public endpoints: '+requests.map(r=>r.path));
    }
    await page.waitForFunction(()=>window.publicLogMap||document.getElementById('logMapStatus')?.textContent!=='正在读取');
    await page.screenshot({path:path.join(os.tmpdir(),`qsl-public-log-${theme}-${width}.png`),fullPage:true});
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),`No sideways scrolling at ${width} (${theme})`);
    assert.deepEqual(errors,[]);await page.close();
  }

  // owner choices: time of day shown, no search, no map
  {const {page,errors,requests}=await visitorPage(browser,{settings:{show_time:true,search:false,map:false}});await page.waitForSelector('#logRecent tbody tr');
   assert.equal(await page.locator('#logRecent thead th:nth-child(2)').textContent(),'时间（UTC）');assert.equal(await page.textContent('#logRecent tbody tr:first-child td:nth-child(2)'),'00:15');
   assert.equal(await page.locator('#logSearch').count(),0);assert.equal(await page.locator('#logMap, #logMapStatus').count(),0);
   assert.ok(!requests.some(r=>r.query.map),'Map not asked for');assert.deepEqual(errors,[]);await page.close();}

  // the owner's card (Settings → 个性化)
  for(const width of [1280,320]){
    const context=await browser.newContext({locale:'zh-CN',viewport:{width,height:1000},permissions:['clipboard-read','clipboard-write']});
    const page=await context.newPage(),errors=[],puts=[],posts=[];page.on('pageerror',e=>errors.push(e.message));
    await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
    const stored={enabled:0,show_time:0,search_enabled:1,map_enabled:1,recent_count:25,allowed:false,station:'BA1TEST',tenant:null,configured:true};
    await page.route(url=>url.pathname.includes('/api/'),r=>{const url=new URL(r.request().url()),name=url.pathname.split('/').pop();
      const json=data=>r.fulfill({json:{data}});
      if(name==='site.php')return json({site_name:'T',account_login:true,authenticated:true,wavelog_available:true});
      if(name==='platform.php'&&r.request().method()==='POST'){const body=r.request().postDataJSON();posts.push(body);if(body.action==='public_log')stored.allowed=!!body.enabled;return json({ok:true});}
      if(name==='public-log-settings.php'){if(r.request().method()==='PUT'){const body=r.request().postDataJSON();puts.push(body);
        Object.assign(stored,{enabled:+body.enabled,show_time:+body.show_time,search_enabled:+body.search_enabled,map_enabled:+body.map_enabled,recent_count:body.recent_count});}return json(stored);}
      return json({});});   // other Settings reads are not part of this test
    // the site-wide switch is in 系统设置 → 系统功能 only: here the system administrator gets a note with a link there
    await page.goto(`${base}/account#tab-site`);await page.waitForSelector('#publicLogNotAllowed');
    assert.ok(await page.locator('#publicLogEnabled').isDisabled(),'Locked while not allowed');
    assert.equal(await page.locator('#publicLogGlobal, #publicLogAllowAll').count(),0,'No site-wide switch in 用户设置');
    assert.match(await page.textContent('#publicLogNotAllowed'),/系统设置 → 站点功能/);assert.equal(await page.getAttribute('#publicLogSystemLink','href'),'/system#tab-site-features');
    stored.allowed=true;await page.reload();await page.waitForFunction(()=>document.querySelector('#publicLogForm fieldset')?.disabled===false);
    assert.equal(await page.locator('#publicLogNotAllowed').count(),0);
    assert.equal(await page.locator('#publicLogEnabled').isDisabled(),false,'Unlocked once allowed');
    await page.click('#publicLogEnabled');await page.click('#publicLogTime');await page.selectOption('#publicLogCount','50');
    await page.click('#publicLogForm button[type=submit]');await page.waitForFunction(()=>document.getElementById('publicLogStatus')?.textContent.includes('公开日志设置已保存'));
    assert.deepEqual(puts.at(-1),{enabled:true,show_time:true,search_enabled:true,map_enabled:true,recent_count:50});
    assert.equal(await page.getAttribute('#publicLogLink','href'),`${base}/log?station=BA1TEST`);
    // the box for other sites has its own switch and code under 控件 (tests/widgets-ui.cjs); this card links there
    assert.equal(await page.locator('#publicLogSnippet').count(),0);
    assert.ok((await page.getAttribute('#publicLogWidgetLink','href')).endsWith('#tab-widgets'));
    await page.locator('#publicLogSettings').screenshot({path:path.join(os.tmpdir(),`qsl-public-log-settings-${width}.png`)});
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'No sideways scrolling in Settings at '+width);
    assert.deepEqual(errors,[]);await context.close();
  }

  // a member: no site-wide switch, only the note while it is not allowed
  {const page=await browser.newPage({locale:'zh-CN',viewport:{width:1280,height:900}}),errors=[];page.on('pageerror',e=>errors.push(e.message));
   await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','0123456789abcdef0123456789abcdef.fixture'));
   await page.route(url=>url.pathname.includes('/api/'),r=>{const name=new URL(r.request().url()).pathname.split('/').pop(),json=data=>r.fulfill({json:{data}});
     if(name==='site.php')return json({site_name:'T',account_login:true,authenticated:true,wavelog_available:true,tenant_id:'0123456789abcdef0123456789abcdef'});
     if(name==='public-log-settings.php')return json({enabled:0,show_time:0,search_enabled:1,map_enabled:1,recent_count:25,allowed:false,station:'BA1AA',tenant:'0123456789abcdef0123456789abcdef',configured:true});
     return json({});});
   await page.goto(`${base}/account#tab-site`);await page.waitForSelector('#publicLogNotAllowed');
   assert.match(await page.textContent('#publicLogNotAllowed'),/系统管理员尚未允许公开日志/);assert.equal(await page.locator('#publicLogGlobal, #publicLogNotAllowed a').count(),0,'No site-wide switch for members');
   assert.ok(await page.locator('#publicLogEnabled').isDisabled());assert.deepEqual(errors,[]);await page.close();}

  // the system administrator's switch (系统设置 → 站点功能 → 公开日志)
  {const page=await browser.newPage({locale:'zh-CN',viewport:{width:1280,height:1000}}),writes=[],errors=[];page.on('pageerror',e=>errors.push(e.message));
   let allowed=false;
   await page.route('**/api/**',async r=>{const url=r.request().url();if(url.includes('/site.php'))return r.fulfill({json:{data:{site_name:'QSL',account_login:false}}});
     if(url.includes('site-features.php')){let changed=[];if(r.request().method()==='POST'){const body=r.request().postDataJSON();writes.push(body);if(body.enabled!==allowed)changed=['public_log'];allowed=body.enabled;}
       return r.fulfill({json:{data:{features:[{key:'public_log',enabled:allowed,default:false}],changed}}});}
     return r.fulfill({json:{data:{}}});});
   await page.goto(`${base}/system#tab-site-features`);await page.waitForSelector('#siteFeature_public_log[data-enabled]');
   assert.equal(await page.getAttribute('#siteFeatureSwitch_public_log','aria-checked'),'false');
   await page.click('#siteFeatureSwitch_public_log');await page.waitForFunction(()=>document.getElementById('siteFeatureSwitch_public_log')?.getAttribute('aria-checked')==='true');
   assert.deepEqual(writes.at(-1),{action:'set',key:'public_log',enabled:true});
   await page.click('#siteFeatureSwitch_public_log');await page.waitForFunction(()=>document.getElementById('siteFeatureSwitch_public_log')?.getAttribute('aria-checked')==='false');
   assert.deepEqual(writes.at(-1),{action:'set',key:'public_log',enabled:false});assert.deepEqual(errors,[]);await page.close();}
  console.log('PASS: Public Log page (closed message, totals, paging with labelled QSL marks, time only when allowed, exact search grid with ✓ / W and request link, not found, refusals, calendar and year switch, grid-square heat map, bars / 24 months / top DXCC, public endpoint only, no admin token, 1280 / 390 / 320 light and dark without sideways scrolling, search / map switched off); owner card (locked until allowed, save, page link, QRZ code with theme / rows / height, copy); administrator switch. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exit(1);});
