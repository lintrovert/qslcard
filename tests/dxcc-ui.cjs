const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
// DXCC map: every entity as a dot (green worked / red not), the hover card (name, prefix, region, latest QSOs with how
// each is confirmed; "not worked" for red ones), the search box above the map (name or prefix, keyboard and click,
// the map moves there and opens the entity's QSOs), the "only confirmed counts" switch, totals, text-only cards (no
// HTML from the data), not-configured notice, 1280 / 390 px light and dark. Mock APIs only.
const qso=(call,time,band,mode,c={})=>({call,time,band,mode,qsl:false,lotw:false,eqsl:false,...c});
const entities=[
 {adif:339,name:'JAPAN',prefix:'JA',cont:'AS',cqz:25,ituz:45,lat:35.7,lon:139.8,worked:{count:7,confirmed:2,bands:['20m','15m'],qsos:[qso('JA1AAA','2026-06-01 23:30','15m','SSB',{lotw:true}),qso('JA1BBB','2026-05-01 08:44','20m','FT8',{qsl:true}),...Array.from({length:5},(_,i)=>qso('JA9X'+i,'2026-04-0'+(i+1)+' 10:00','20m','FT8'))]}},
 {adif:321,name:'HONG KONG',prefix:'VR',cont:'AS',cqz:24,ituz:44,lat:22.3,lon:114.2,worked:{count:1,confirmed:0,bands:['40m'],qsos:[qso('VR2ZZZ','2026-11-18 10:45','40m','FT8')]}},
 {adif:24,name:'BOUVET',prefix:'3Y/B',cont:'AF',cqz:38,ituz:67,lat:-54.4,lon:3.4,worked:null},
 {adif:999,name:'<IMG SRC=X ONERROR=ALERT(1)>',prefix:'XX',cont:'OC',cqz:31,ituz:61,lat:-10,lon:-150,worked:null},
];
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const [width,theme] of [[1280,'light'],[390,'dark']]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900},colorScheme:theme}),errors=[],dialogs=[];
  page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>{dialogs.push(d.message());d.dismiss();});
  await page.addInitScript(theme=>{sessionStorage.setItem('qsl_admin_token','fixture');localStorage.setItem('qsl_theme',theme);localStorage.setItem('qsl_language','zh')},theme);
  await page.route('**/tile.openstreetmap.org/**',r=>r.fulfill({status:204,body:''}));
  await page.route('**/api/**',r=>{const e=new URL(r.request().url()).pathname.split('/').pop();
   if(e==='dxcc.php')return r.fulfill({json:{data:{configured:true,entities,totals:{entities:4,worked:2,confirmed:1},from:'mirror',origin_grid:'OM89XP',map:{map_type:'xyz',tile_url:'https://tile.openstreetmap.org/{z}/{x}/{y}.png',attribution:'OSM',show_labels:0}}}});
   return r.fulfill({json:{data:e==='site.php'?{site_name:'T',wavelog_available:true,requests_available:true}:{}}})});
  await page.goto('http://127.0.0.1:8090/dxcc');await page.waitForSelector('#dxccMap .leaflet-interactive',{state:'attached'});
  // a dot per entity: green worked, red not
  const fills=await page.$$eval('#dxccMap path.leaflet-interactive',p=>p.map(x=>x.getAttribute('fill')));
  assert.equal(fills.length,4);assert.equal(fills.filter(f=>f==='#16a34a').length,2);assert.equal(fills.filter(f=>f==='#dc2626').length,2);
  assert.match(await page.textContent('#dxccTotals'),/已完成 2 \/ 4 个实体/);
  // the navigation lists the page under the log section
  if(width>=1024)assert.equal(await page.locator('a[href="/dxcc"]').count()>0,true);
  // search: by prefix, keyboard; the map opens Japan's QSOs
  await page.fill('#dxccSearch','ja');
  assert.equal(await page.locator('#dxccResults [role=option]').first().textContent().then(s=>s.includes('Japan')),true);
  await page.press('#dxccSearch','Enter');
  await page.waitForSelector('.dxcc-popup .dxcc-card');
  const popup=await page.textContent('.dxcc-popup .dxcc-card');
  assert.match(popup,/Japan/);assert.match(popup,/JA/);assert.match(popup,/亚洲 · CQ 25 · ITU 45/);assert.match(popup,/已通联 7 次，已确认 2 次/);
  assert.match(popup,/JA1AAA/);assert.match(popup,/LoTW/);assert.match(popup,/纸卡/);assert.match(popup,/未确认/);
  assert.equal(await page.locator('.dxcc-popup .dxcc-qsos li').count(),7);
  // by name, with the mouse
  await page.fill('#dxccSearch','bouv');await page.locator('#dxccResults [role=option]').first().dispatchEvent('mousedown');
  await page.waitForFunction(()=>document.querySelector('.dxcc-popup')?.textContent.includes('Bouvet'));
  assert.match(await page.textContent('.dxcc-popup'),/尚未通联/);assert.match(await page.textContent('.dxcc-popup'),/非洲/);
  // the hover card on a dot (desktop; a fresh page, no card open)
  if(width>=1024){
   await page.reload();await page.waitForSelector('#dxccMap .leaflet-interactive',{state:'attached'});
   // real mouse over a visible green dot shows its card (the latest 5 QSOs, then how many more)
   const map=await page.locator('#dxccMap').boundingBox();let hovered='';
   const dots=await page.$$eval('#dxccMap path.leaflet-interactive[fill="#16a34a"]',ps=>ps.map(p=>p.getBoundingClientRect()).map(r=>({x:r.left+r.width/2,y:r.top+r.height/2})));
   for(const d of dots.filter(d=>d.x>map.x&&d.x<map.x+map.width&&d.y>map.y&&d.y<map.y+map.height)){await page.mouse.move(d.x,d.y);await page.waitForTimeout(150);hovered=(await page.locator('.dxcc-tooltip').allTextContents()).join(' ');if(hovered.includes('Japan'))break;await page.mouse.move(map.x+5,map.y+5);}
   assert.match(hovered,/Japan/);assert.match(hovered,/亚洲 · CQ 25/);assert.match(hovered,/JA1AAA/);assert.match(hovered,/另有 2 条通联记录/);assert.equal(await page.locator('.dxcc-tooltip .dxcc-qsos li').count(),5);
  }
  // only confirmed counts: Hong Kong (worked, unconfirmed) turns red
  await page.click('#dxccConfirmedOnly');
  await page.waitForFunction(()=>[...document.querySelectorAll('#dxccMap path.leaflet-interactive')].filter(p=>p.getAttribute('fill')==='#16a34a').length===1);
  assert.match(await page.textContent('#dxccTotals'),/已完成 1 \/ 4/);
  // names from the data are text, never HTML
  await page.fill('#dxccSearch','onerror');await page.press('#dxccSearch','Enter');await page.waitForSelector('.dxcc-popup');
  assert.equal(await page.locator('.dxcc-popup img').count(),0);assert.deepEqual(dialogs,[]);
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'No sideways scroll at '+width);
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-dxcc-${width}-${theme}.png`)});
  assert.deepEqual(errors,[]);await page.close();
 }
 // no Wavelog: a notice instead of the map
 {const page=await browser.newPage({locale:'zh-CN'});await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
  await page.route('**/api/**',r=>r.fulfill({json:{data:new URL(r.request().url()).pathname.endsWith('dxcc.php')?{configured:false}:{site_name:'T',wavelog_available:true}}}));
  await page.goto('http://127.0.0.1:8090/dxcc');await page.waitForSelector('#dxccNotConfigured');assert.equal(await page.locator('#dxccMap').count(),0);await page.close();}
 console.log('PASS: DXCC map — a dot per entity (green worked / red not), totals, search by prefix (keyboard) and name (mouse) moving the map and opening the QSOs with region and confirmations, hover card, only-confirmed switch, text-only cards, not-configured notice, 1280 light / 390 dark. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exit(1);});
