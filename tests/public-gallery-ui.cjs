const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
// Tool panels live in dialogs opened from the page's "Tools" menu (ui.js).
const openTool=async(page,name)=>{await page.locator('details.ui-menu > summary').click();await page.locator('.ui-menu-item',{hasText:name}).click();};

const png=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==','base64');
const items=[{call_sign:'JA1PUB',month:'2026-11',grid:'PM95',images:[{id:'c1',width:640,height:400},{id:'c2',width:640,height:400}]},{call_sign:'<img src=x onerror=alert(1)>',month:'2026-10',grid:'PL05',images:[{id:'q3',width:640,height:400}]},
  ...Array.from({length:35},(_,i)=>({call_sign:'BV'+i,month:'2026-09',grid:'',images:[{id:'c'+(100+i),width:640,height:400}]}))];
const map={map_type:'osm',tile_url:'https://tile.openstreetmap.org/{z}/{x}/{y}.png',attribution:'',show_labels:false};
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
  // Closed gallery
  {const page=await browser.newPage({locale:'zh-CN'});await page.route('**/api/gallery.php*',r=>r.fulfill({status:404,json:{error:'公开图库尚未开放。'}}));await page.route('**/api/site.php*',r=>r.fulfill({json:{data:{site_name:'T'}}}));
   await page.goto('http://127.0.0.1:8090/gallery');await page.waitForFunction(()=>document.getElementById('galleryStatus').textContent.includes('尚未开放'));
   assert.ok(await page.locator('#qslMap').isHidden());await page.close();}
  for(const theme of ['light','dark'])for(const width of [1280,390,320]){
   const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:1000}});const errors=[],requests=[];
   await page.addInitScript(t=>localStorage.setItem('qsl_theme',t),theme);page.on('pageerror',e=>errors.push(e.message));
   await page.route('https://tile.openstreetmap.org/**',r=>r.fulfill({contentType:'image/png',body:png}));
   await page.route('**/api/**',r=>{const url=new URL(r.request().url());requests.push(url.pathname+url.search+' '+(r.request().headers()['x-admin-token']||''));
     if(url.pathname.endsWith('/site.php'))return r.fulfill({json:{data:{site_name:'Fixture Station',account_login:true}}});
     if(url.pathname.endsWith('/gallery.php')){if(url.searchParams.get('image'))return r.fulfill({contentType:'image/png',body:png});return r.fulfill({json:{data:{site_name:'Fixture Station',items,origin_grid:'OM89XP',map}}});}
     return r.fulfill({status:404,json:{error:'unexpected'}});});
   await page.goto('http://127.0.0.1:8090/gallery');
   await page.waitForFunction(()=>document.querySelectorAll('#galleryWall figure').length===30);
   assert.match(await page.textContent('#galleryCount'),/37/);assert.equal(await page.locator('#galleryWall img[src*="onerror"]').count(),0);assert.equal(await page.locator('#galleryWall figcaption img').count(),0,'Call sign rendered as text');
   assert.match(await page.textContent('#galleryWall figure:first-child figcaption'),/JA1PUB.*PM95 · 2026-11.*2 张/);
   await page.click('#galleryMore');await page.waitForFunction(()=>document.querySelectorAll('#galleryWall figure').length===37);assert.ok(await page.locator('#galleryMore').isHidden());
   await page.fill('#gallerySearch','ja1');await page.waitForFunction(()=>document.querySelectorAll('#galleryWall figure').length===1);
   await page.click('#galleryWall figure button');await page.waitForSelector('dialog.photo-dialog[open]');
   assert.match(await page.getAttribute('dialog .photo-full','src'),/image=c1$/);await page.click('dialog [aria-label="下一张"]');assert.match(await page.getAttribute('dialog .photo-full','src'),/image=c2$/);
   assert.ok(await page.locator('dialog [aria-label="下一张"]').isDisabled());await page.keyboard.press('Escape');
   await page.fill('#gallerySearch','');await page.waitForFunction(()=>document.querySelectorAll('.qsl-marker').length+document.querySelectorAll('.marker-cluster').length>0);
   assert.ok(requests.every(r=>!/ [^ ]+$/.test(r)),'Public page never sends an admin token');assert.ok(!requests.some(r=>/card-images|received\.php/.test(r)),'Public page uses only public endpoints');
   await page.screenshot({path:path.join(os.tmpdir(),`qsl-public-gallery-${theme}-${width}.png`),fullPage:true});
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'No horizontal scroll');assert.deepEqual(errors,[]);await page.close();
  }
  // Admin controls on the received page
  {const page=await browser.newPage({locale:'zh-CN',viewport:{width:390,height:900}});const posts=[];const errors=[];page.on('pageerror',e=>errors.push(e.message));
   await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
   await page.route('https://tile.openstreetmap.org/**',r=>r.fulfill({contentType:'image/png',body:png}));
   await page.route('**/api/**',r=>{const url=new URL(r.request().url());
     if(url.pathname.endsWith('/site.php'))return r.fulfill({json:{data:{site_name:'T',account_login:true,authenticated:true}}});
     if(url.pathname.endsWith('/received.php'))return r.fulfill({json:{data:{cards:[{id:5,call_sign:'JA1PUB',incoming_grid:'PM95',incoming_received_at:'2026-11-03 00:00:00',images:[{id:9,width:640,height:400,hidden:false},{id:'qso:4',width:640,height:400,hidden:true}]}],origin_grid:'OM89XP',map,public_gallery:{enabled:false}}}});
     if(url.pathname.endsWith('/gallery-settings.php')){const body=r.request().postDataJSON();posts.push(body);return r.fulfill({json:{data:body.action==='switch'?{enabled:body.enabled}:{image:body.image,hidden:body.action==='hide'}}});}
     if(url.pathname.endsWith('/card-images.php'))return r.fulfill({contentType:'image/png',body:png});
     return r.fulfill({json:{data:{}}});});
   await page.goto('http://127.0.0.1:8090/received');await page.waitForFunction(()=>!document.getElementById('publicGalleryBar').hidden);
   assert.ok(await page.locator('#publicGalleryLink').isHidden());await page.check('#publicGalleryEnabled'); // the switch is shown on the (Vue) page itselfawait page.waitForFunction(()=>document.getElementById('publicGalleryStatus').textContent.includes('已开放'));
   assert.deepEqual(posts[0],{action:'switch',enabled:true});assert.ok(await page.locator('#publicGalleryLink').isVisible());await page.keyboard.press('Escape');
   const buttons=page.locator('.gallery-visibility');assert.match(await buttons.nth(0).textContent(),/公开中/);assert.match(await buttons.nth(1).textContent(),/已隐藏/);
   await buttons.nth(0).click();await page.waitForFunction(()=>document.querySelector('.gallery-visibility').textContent.includes('已隐藏'));assert.deepEqual(posts[1],{action:'hide',image:'9'});
   await buttons.nth(1).click();await page.waitForFunction(()=>document.querySelectorAll('.gallery-visibility')[1].textContent.includes('公开中'));assert.deepEqual(posts[2],{action:'show',image:'qso:4'});
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));assert.deepEqual(errors,[]);await page.close();}
  {const page=await browser.newPage({locale:'zh-CN'});await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
   await page.route('**/api/**',r=>{const url=new URL(r.request().url());if(url.pathname.endsWith('/received.php'))return r.fulfill({json:{data:{cards:[{id:5,call_sign:'M1',incoming_grid:'',images:[{id:9,width:1,height:1}]}],origin_grid:'OM89XP',map,public_gallery:null}}});return r.fulfill({json:{data:{site_name:'T',account_login:true}}});});
   await page.goto('http://127.0.0.1:8090/received');await page.waitForSelector('.received-row');
   assert.ok(await page.locator('#publicGalleryBar').isHidden()&&await page.locator('.gallery-visibility').count()===0,'Members see no public gallery controls');await page.close();}
  console.log('PASS: public gallery closed state, wall/paging/search, text-safe captions, lightbox navigation, map markers, public endpoints only without token, admin switch and per-image hide/show, member view without controls, light/dark desktop/mobile.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
