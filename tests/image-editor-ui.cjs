const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
// Card pictures on the receipt page: a photographed card is cut out and straightened when it is chosen, a picture without
// a card and an eQSL stay whole; the editor moves corners and sides, turns, finds the card again and replaces a stored
// picture in place. Mock APIs only.
const base=process.env.QSL_TEST_URL||'http://127.0.0.1:8090';
// a card of 840 × 540 lying askew on a grey table (1600 × 1200); corners as [x, y] of the photo
const CORNERS=[[.2,.24],[.78,.2],[.81,.72],[.22,.75]];
const draw=corners=>{const c=document.createElement('canvas');c.width=1600;c.height=1200;const g=c.getContext('2d');
 g.fillStyle='#8a8f94';g.fillRect(0,0,1600,1200);for(let i=0;i<4000;i++){g.fillStyle=i%2?'#858a8f':'#8f949a';g.fillRect((i*577)%1600,(i*331)%1200,3,3);}
 if(corners){const p=corners.map(([x,y])=>[x*1600,y*1200]),shape=()=>{g.beginPath();p.forEach(([x,y],i)=>i?g.lineTo(x,y):g.moveTo(x,y));g.closePath();};
  shape();g.fillStyle='#1f6f43';g.fill();g.save();shape();g.clip();g.fillStyle='#cc3333';g.beginPath();g.arc((p[0][0]+p[2][0])/2,(p[0][1]+p[2][1])/2,120,0,7);g.fill();
  g.fillStyle='#ffd400';g.beginPath();g.arc(p[0][0]+130,p[0][1]+110,45,0,7);g.fill();g.restore();}   // the yellow dot marks the upper left corner
 return c.toDataURL('image/jpeg',.92).split(',')[1];};
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const [width,scheme] of [[1280,'light'],[390,'dark'],[320,'light']]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900},colorScheme:scheme}),errors=[],uploads=[];
  page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>d.accept());
  await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
  const make=async corners=>Buffer.from(await page.evaluate(draw,corners),'base64'),askew=await make(CORNERS),table=await make(null);
  const look=data=>page.evaluate(async b64=>{const i=await createImageBitmap(await (await fetch('data:image/jpeg;base64,'+b64)).blob()),c=document.createElement('canvas');c.width=i.width;c.height=i.height;const g=c.getContext('2d');g.drawImage(i,0,0);const at=(x,y)=>[...g.getImageData(Math.round(x*(i.width-1)),Math.round(y*(i.height-1)),1,1).data].slice(0,3);
   const yellow=[[.15,.2],[.85,.2],[.85,.8],[.15,.8]].map(([x,y])=>{let n=0;for(let a=-.09;a<=.09;a+=.01)for(let b=-.13;b<=.13;b+=.01){const [r,gr,bl]=at(Math.min(1,Math.max(0,x+a)),Math.min(1,Math.max(0,y+b)));if(r>200&&gr>170&&bl<110)n++;}return n;});
   return{width:i.width,height:i.height,rim:[[.01,.02],[.99,.02],[.99,.98],[.01,.98],[.5,.01],[.5,.99]].map(([x,y])=>at(x,y)),middle:at(.5,.5),dot:yellow.indexOf(Math.max(...yellow))};},data.toString('base64'));
  const near=(a,b)=>a.every((v,i)=>Math.abs(v-b[i])<40),GREEN=[31,111,67],files={5:askew};
  const row={qso_id:7,call_sign:'JA1TEST',time_on:'2026-10-01 03:04:05',freq_hz:14250000,band:'20m',mode:'SSB',qsl_rcvd:'Y',qsl_rcvd_date:'2026-10-20',eqsl_rcvd:'N',eqsl_rcvd_date:null,gallery_allowed:true,local_receipt:{type:'card',id:70,received:true,incoming_grid:'PM95',images:[{id:5,width:1600,height:1200}]},eqsl_images:[]};
  let refuse=false;
  await page.route('**/api/**',r=>{const u=new URL(r.request().url()),endpoint=u.pathname.split('/').pop(),method=r.request().method();
   if(endpoint==='site.php')return r.fulfill({json:{data:{site_name:'T',account_login:false,log_available:true}}});
   if(endpoint==='qso-receipt.php')return r.fulfill({json:{data:row}});
   if(endpoint==='card-images.php'){const id=u.searchParams.get('id');
    if(method==='POST'){if(refuse)return r.fulfill({status:422,json:{error:'存储空间不足。'}});const raw=r.request().postDataBuffer(),from=raw.indexOf('\r\n\r\n')+4,data=raw.subarray(from,raw.lastIndexOf('\r\n--'));uploads.push({search:u.search,data});if(id){files[id]=data;return r.fulfill({json:{data:{width:1,height:1}}});}return r.fulfill({status:201,json:{data:{id:(u.search.includes('eqsl')?'eqsl:':'')+(90+uploads.length)}}});}
    return r.fulfill({contentType:'image/jpeg',body:files[id]||askew});}
   return r.fulfill({json:{data:{}}});});
  await page.goto(base+'/qso-receipt?qso_id=7');await page.waitForFunction(()=>document.getElementById('receiptFields')?.disabled===false);
  const file=(name,buffer)=>({name,mimeType:'image/jpeg',buffer}),count=text=>page.waitForFunction(text=>document.getElementById('receiptImageCount').textContent===text,text);
  const note=text=>page.waitForFunction(text=>document.getElementById('imageEditorNote')?.textContent.includes(text),text),closed=()=>page.waitForFunction(()=>!document.getElementById('imageEditor').open),states=()=>page.$$eval('.receipt-photo footer span',l=>l.map(x=>x.textContent));
  // ---- chosen photos: the card alone, straight; a photo without a card as it is
  await page.locator('#receiptImages').setInputFiles([file('card.jpg',askew),file('table.jpg',table)]);await count('3 / 6');
  assert.deepEqual(await states(),['已保存','待上传 · 已裁切','待上传']);assert.match(await page.textContent('#receiptPhotoHint'),/自动裁切并校正倾斜/);
  const edit=page.getByTitle('编辑图片'),save=page.locator('#imageEditorSave');
  // ---- editing a chosen photo: what was done is shown; nothing changed, nothing to apply
  await edit.nth(1).click();await note('拖动圆点');assert.equal(await page.locator('[data-handle]').count(),8);assert.ok(await save.isDisabled());
  const spot=async name=>page.locator(`[data-handle=${name}]`).evaluate(e=>[parseFloat(e.style.left)/100,parseFloat(e.style.top)/100]);
  for(let i=0;i<4;i++){const p=await spot('corner'+i);assert.ok(Math.hypot(p[0]-CORNERS[i][0],p[1]-CORNERS[i][1])<.006,'Corner found: '+p);}
  assert.ok(await page.evaluate(()=>{const d=document.getElementById('imageEditor'),s=document.getElementById('imageEditorStage').getBoundingClientRect();return d.scrollWidth<=d.clientWidth+1&&document.documentElement.scrollWidth<=innerWidth+1&&s.left>=0&&s.right<=innerWidth&&Math.abs(s.width/s.height-4/3)<.02;}),'Fits');
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-image-editor-${scheme}-${width}.png`)});
  // by mouse, by keyboard, a whole side; never turned inside out
  const drag=async(name,dx,dy)=>{const box=await page.locator('#imageEditorStage').boundingBox(),b=await page.locator(`[data-handle=${name}]`).boundingBox(),x=b.x+b.width/2,y=b.y+b.height/2;await page.mouse.move(x,y);await page.mouse.down();await page.mouse.move(x+dx*box.width/2,y+dy*box.height/2);await page.mouse.move(x+dx*box.width,y+dy*box.height);await page.mouse.up();};
  await drag('corner0',.1,.1);let p=await spot('corner0');assert.ok(Math.abs(p[0]-.3)<.01&&Math.abs(p[1]-.34)<.01,'Dragged: '+p);assert.ok(await save.isEnabled());
  await page.locator('[data-handle=corner0]').focus();await page.keyboard.press('Shift+ArrowLeft');p=await spot('corner0');assert.ok(Math.abs(p[0]-.28)<.01&&Math.abs(p[1]-.34)<.01,'Arrow keys: '+p);
  const before=[await spot('corner1'),await spot('corner2')];await drag('side1',-.1,.2);const after=[await spot('corner1'),await spot('corner2')];assert.ok(after.every((q,i)=>Math.abs(q[0]-before[i][0]+.1)<.01&&Math.abs(q[1]-before[i][1])<.001),'A side moves across only');
  await drag('corner0',.9,.9);const c=[];for(let i=0;i<4;i++)c.push(await spot('corner'+i));assert.ok(c.every((q,i)=>{const r=c[(i+1)%4],s=c[(i+2)%4];return(r[0]-q[0])*(s[1]-r[1])-(r[1]-q[1])*(s[0]-r[0])>0;}),'Still a card');
  await page.click('#imageEditorFind');await note('已找到卡片边缘');for(let i=0;i<4;i++){const q=await spot('corner'+i);assert.ok(Math.hypot(q[0]-CORNERS[i][0],q[1]-CORNERS[i][1])<.006,'Found again');}
  // turned to the left: the picture and the handles
  await page.click('#imageEditorLeft');p=await spot('corner0');assert.ok(Math.abs(p[0]-CORNERS[0][1])<.006&&Math.abs(p[1]-1+CORNERS[0][0])<.006,'Handles turn with the picture: '+p);assert.equal(await page.locator('[data-handle=corner0]').getAttribute('aria-label'),'左下角');
  await drag('side0',-.1,.2);const turned=await spot('corner0');assert.ok(Math.abs(turned[0]-p[0]+.1)<.012&&Math.abs(turned[1]-p[1])<.001,'What is now the left side moves sideways');await page.click('#imageEditorFind');await note('已找到卡片边缘');
  await save.click();await closed();
  // ---- the whole picture on request; closing keeps things as they were
  await edit.nth(2).click();await note('拖动圆点');await page.click('#imageEditorFind');await note('未找到需要裁切的边缘');await page.click('#imageEditorRight');await page.click('#imageEditorClose');await closed();
  await page.click('#receiptSave');await page.waitForFunction(()=>document.getElementById('receiptStatus').textContent.includes('收卡已保存'));
  assert.deepEqual(uploads.map(u=>u.search),['?card_id=70','?card_id=70']);
  const cut=await look(uploads[0].data);assert.ok(cut.height>cut.width&&Math.abs(cut.height/cut.width-1.505)<.06,'Card alone, on its side: '+cut.width+'×'+cut.height);assert.ok(cut.rim.every(v=>near(v,GREEN)),'No table left: '+JSON.stringify(cut.rim));assert.ok(near(cut.middle,[204,51,51]));assert.equal(cut.dot,3,'Turned to the left: upper left is now lower left');
  const whole=await look(uploads[1].data);assert.deepEqual([whole.width,whole.height],[1600,1200],'A photo without a card stays whole');
  // ---- a stored picture: the card is looked for at once, the result takes its place
  uploads.length=0;await edit.nth(0).click();await note('已找到卡片边缘');assert.match(await page.textContent('#imageEditor footer'),/替换原图片/);
  refuse=true;await save.click();await page.waitForFunction(()=>document.getElementById('imageEditorError').textContent==='存储空间不足。');assert.ok(await page.evaluate(()=>document.getElementById('imageEditor').open),'Stays open when it could not be saved');refuse=false;
  const seen=await page.locator('.receipt-photo img').first().getAttribute('src');await save.click();await closed();await page.waitForFunction(()=>document.getElementById('receiptStatus').textContent==='图片已更新。');
  assert.deepEqual(uploads.map(u=>u.search),['?id=5']);const stored=await look(uploads[0].data);assert.ok(Math.abs(stored.width/stored.height-1.505)<.06&&stored.rim.every(v=>near(v,GREEN))&&stored.dot===0);
  await page.waitForFunction(old=>{const i=document.querySelector('.receipt-photo img');return i&&i.src&&i.src!==old;},seen);
  await edit.nth(0).click();await page.waitForFunction(()=>/图片保持原样|已占满图片/.test(document.getElementById('imageEditorNote').textContent));assert.ok(await save.isDisabled(),'Nothing left to do');await page.click('#imageEditorClose');await closed();
  // ---- an eQSL is a finished picture: whole unless edited
  uploads.length=0;await page.selectOption('#receiptKind','eqsl');await page.locator('#receiptImages').setInputFiles([file('eqsl.jpg',askew)]);await count('1 / 6');assert.deepEqual(await states(),['待上传']);
  await page.click('#receiptSave');await page.waitForFunction(()=>document.getElementById('receiptStatus').textContent.includes('eQSL 图片已保存'));const eqsl=await look(uploads[0].data);assert.deepEqual([eqsl.width,eqsl.height],[1600,1200]);
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'No horizontal scroll');assert.deepEqual(errors,[]);await page.close();
 }
 console.log('PASS: photographed cards cut and straightened when chosen, photos without a card and eQSLs left whole; editor with corners, sides, keyboard, turning, finding again; stored pictures replaced in place, errors kept in the window; 1280 / 390 / 320 px, light and dark. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
