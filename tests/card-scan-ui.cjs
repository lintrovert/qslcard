// 拍照录卡: the settings card in 用户设置 → 第三方接口 and the dialog on the received-cards page. Everything is mocked: no
// recognition service is called, no key exists.
const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');const base='http://127.0.0.1:8090';
const models={qwen:{fast:'qwen3.7-flash',careful:'qwen3.7-plus',pro:'qwen4-max'},mimo:{fast:'mimo-v2.6-flash',careful:'mimo-v2.6-flash',pro:'mimo-v2.6-pro'}};
const settings=()=>({enabled:false,provider:'qwen',mode:'careful',workspace:'',monthly_limit:300,providers:{qwen:{key:false,models:models.qwen},mimo:{key:false,models:models.mimo}},usage:{month:'2026-12',scans:7,prompt_tokens:38000,completion_tokens:3500},updated_at:null});
const match=(id,call,time,extra={})=>({qso_id:id,call_sign:call,time_on:time,band:'20m',mode:'SSB',freq_hz:14250000,freq_rx_hz:null,gridsquare:'PM95',station_callsign:'BA1TEST',received:false,received_date:null,has_image:false,entry:0,checks:{call:'exact',date:'same',time:'same',band:'same',mode:'same'},suggested:true,...extra});
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 const maker=await browser.newPage();const png=Buffer.from(await maker.evaluate(()=>{const c=document.createElement('canvas');c.width=900;c.height=600;const g=c.getContext('2d');g.fillStyle='#dceaf4';g.fillRect(0,0,900,600);g.fillStyle='#173';g.font='bold 60px sans-serif';g.fillText('JA1TEST',40,90);return c.toDataURL('image/png').split(',')[1];}),'base64');
 // a card lying askew on a table: the picture side has a green edge, its corners are at the given places
 const table=async(corners,edge)=>Buffer.from(await maker.evaluate(([corners,edge])=>{const c=document.createElement('canvas');c.width=1600;c.height=1200;const g=c.getContext('2d');g.fillStyle='#43352c';g.fillRect(0,0,1600,1200);const at=(u,v)=>[0,1].map(i=>(corners[0][i]*(1-u)+corners[1][i]*u)*(1-v)+(corners[3][i]*(1-u)+corners[2][i]*u)*v),area=(a,b,color)=>{g.fillStyle=color;g.beginPath();[[a,a],[b,a],[b,b],[a,b]].forEach(([u,v],i)=>i?g.lineTo(...at(u,v)):g.moveTo(...at(u,v)));g.closePath();g.fill();};area(0,1,edge);area(.08,.92,'#8fc3ea');area(.4,.6,'#c33');return c.toDataURL('image/jpeg',.95).split(',')[1];},[corners,edge]),'base64');
 const askew=await table([[260,250],[1330,190],[1375,880],[300,945]],'#2fae57'),plain=Buffer.from(await maker.evaluate(()=>{const c=document.createElement('canvas');c.width=1200;c.height=900;const g=c.getContext('2d');g.fillStyle='#9a8b7a';g.fillRect(0,0,1200,900);return c.toDataURL('image/jpeg').split(',')[1];}),'base64');
 const look=bytes=>maker.evaluate(async data=>{const b=await createImageBitmap(await(await fetch('data:image/jpeg;base64,'+data)).blob()),c=document.createElement('canvas');c.width=b.width;c.height=b.height;const g=c.getContext('2d');g.drawImage(b,0,0);const at=(x,y)=>[...g.getImageData(Math.round(x*(b.width-1)),Math.round(y*(b.height-1)),1,1).data].slice(0,3);return{width:b.width,height:b.height,rim:[at(.012,.012),at(.988,.012),at(.988,.988),at(.012,.988),at(.5,.012),at(.5,.988),at(.012,.5),at(.988,.5)],middle:at(.5,.5)};},bytes.toString('base64'));
 const near=(a,b)=>a.every((v,i)=>Math.abs(v-b[i])<=24),GREEN=[47,174,87];
 for(const [width,scheme] of [[1280,'light'],[390,'dark']]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900},colorScheme:scheme});
  const errors=[],asked=[];page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>{asked.push(d.message());void d.accept();});
  await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
  let conf=settings(),siteOn=true,configured=true,denied=false,refuseRead='',failImage=0;const puts=[],tests=[],reads=[],matchAsks=[],receipts=[],images=[],stored=[];let list=0,photos=[{side:'picture',box:null},{side:'data',box:null}];
  let matches=[match(7,'JA1TEST','2026-10-01 03:04:05'),match(8,'JA1TEST','2026-10-01 05:00:00',{band:'40m',freq_hz:7100000,received:true,received_date:'2026-11-02',has_image:true,suggested:false,checks:{call:'exact',date:'same',time:'offset',band:'differ',mode:'unknown'}})];
  const state=()=>({ready:siteOn&&configured&&conf.enabled&&conf.providers[conf.provider].key,configured,site_enabled:siteOn,settings:conf});
  await page.route('**/api/**',async r=>{const u=new URL(r.request().url()),name=u.pathname.split('/').pop(),m=r.request().method(),json=(data,status=200)=>r.fulfill({status,json:status<400?{data}:{error:data}});
   if(name==='site.php')return json({site_name:'QSL Test',account_login:true,authenticated:true,log_available:true,requests_available:true,gallery_available:true,site_features:{card_scan:siteOn}});
   if(name==='received.php'){list++;return json({cards:[],origin_grid:'OM89XP',map:{},public_gallery:null});}
   if(name==='card-scan.php'){
    if(denied)return json('当前账号无通联日志或收卡图片权限，无法使用拍照录卡。',403);
    if(m==='GET')return json(state());
    if(m==='PUT'){const b=r.request().postDataJSON();puts.push(b);if(b.monthly_limit===5001)return json('每月识别上限须为 1～5000 次。',422);
     const {key,...rest}=b;conf={...conf,...rest};if(key!==undefined)conf.providers[b.provider]={...conf.providers[b.provider],key:key!==''};return json(state());}
    if((r.request().headers()['content-type']||'').startsWith('multipart/')){reads.push(r.request().postDataBuffer().toString('latin1'));if(refuseRead)return json(refuseRead,502);
     return json({card:{call:'JA1TEST',grid:'PM95',qsos:[{date:'2026-10-01',swapped:'2026-01-10',time:'03:04',band:'20m',mode:'SSB',rst:'59'}]},photos,matches,usage:{scans:8,limit:300}});}
    const b=r.request().postDataJSON();if(b.action==='test'){tests.push(b);return json({ok:true,ms:321});}
    matchAsks.push(b);return json({matches});
   }
   if(name==='qso-receipt.php'){const b=r.request().postDataJSON();receipts.push(b);return json({qso_id:b.qso_id,local_receipt:{type:b.qso_id===7?'card':'qso',id:b.qso_id*10,received:true,images:[]}});}
   if(name==='card-images.php'){images.push(u.search);const raw=r.request().postDataBuffer(),from=raw.indexOf('\r\n\r\n')+4;stored.push(raw.subarray(from,raw.lastIndexOf('\r\n--')));if(failImage&&images.length===failImage){failImage=0;return json('图片保存失败，请重试。',500);}return json({id:images.length},201);}
   return json({});});

  // settings: shown under 第三方接口, Qwen by default, the key is write-only
  await page.goto(base+'/account#tab-services');await page.waitForFunction(()=>document.getElementById('cardScanFields')?.disabled===false);
  assert.equal(await page.inputValue('#cardScanProvider'),'qwen','Qwen is the default');assert.equal(await page.inputValue('#cardScanMode'),'careful');
  assert.match(await page.locator('#cardScanMode option:checked').textContent(),/准确（推荐） · qwen3\.7-plus/);
  assert.match(await page.textContent('#cardScanUsage'),/本月已识别 7 次，用量 41,500 token/);assert.match(await page.textContent('#cardScanPrivacy'),/阿里云（北京）.*姓名和地址/s);
  assert.equal(await page.getAttribute('#cardScanKey','placeholder'),'未设置');assert.ok(await page.locator('#cardScanTest').isDisabled(),'Nothing to test without a key');assert.equal(await page.locator('#cardScanRemoveKey').count(),0);
  await page.fill('#cardScanKey','fixture-key-value');await page.click('#cardScanTest');await page.waitForFunction(()=>/密钥可用（321 毫秒）/.test(document.getElementById('cardScanStatus').textContent));
  assert.deepEqual(tests[0],{action:'test',provider:'qwen',mode:'careful',workspace:'',key:'fixture-key-value'});assert.equal(puts.length,0,'A test saves nothing');
  await page.click('#cardScanEnabled');await page.click('#cardScanSave');await page.waitForFunction(()=>/已保存/.test(document.getElementById('cardScanStatus').textContent));
  assert.deepEqual(puts[0],{enabled:true,monthly_limit:300,provider:'qwen',mode:'careful',workspace:'',key:'fixture-key-value'});
  assert.equal(await page.inputValue('#cardScanKey'),'','The key does not stay on the page');assert.equal(await page.getAttribute('#cardScanKey','placeholder'),'已设置，留空不修改');
  await page.fill('#cardScanLimit','500');await page.click('#cardScanSave');await page.waitForFunction(()=>document.getElementById('cardScanFields').disabled===false&&/已保存/.test(document.getElementById('cardScanStatus').textContent));
  assert.ok(!('key' in puts[1]),'A saved key is kept');assert.equal(puts[1].monthly_limit,500);
  await page.selectOption('#cardScanProvider','mimo');assert.match(await page.locator('#cardScanMode option:checked').textContent(),/mimo-v2\.6-flash/);assert.equal(await page.getAttribute('#cardScanKey','placeholder'),'未设置','Each service has its own key');
  assert.equal(await page.locator('#cardScanWorkspace').count(),0,'The workspace belongs to Qwen');assert.match(await page.textContent('#cardScanPrivacy'),/小米 MiMo/);
  assert.equal(await page.locator('#cardScanProvider option').count(),2);await page.selectOption('#cardScanProvider','qwen');
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'No horizontal scroll');await page.locator('#cardScanSettings').scrollIntoViewIfNeeded();await page.screenshot({path:path.join(os.tmpdir(),`qsl-card-scan-settings-${scheme}-${width}.png`)});

  // the dialog: two photos, read, corrected, matched, saved
  await page.goto(base+'/received');await page.click('#cardScanOpen');await page.waitForSelector('#cardScanFiles',{state:'attached'});assert.ok(await page.locator('#cardScanRead').isDisabled());
  const photo=name=>({name,mimeType:'image/png',buffer:png});
  await page.setInputFiles('#cardScanFiles',[photo('a.png'),photo('b.png'),photo('c.png')]);await page.waitForFunction(()=>/最多识别 2 张/.test(document.getElementById('cardScanMessage').textContent));assert.equal(await page.locator('#cardScanPhotos img').count(),0);
  await page.setInputFiles('#cardScanFiles',photo('front.png'));await page.waitForFunction(()=>document.querySelectorAll('#cardScanPhotos img').length===1);
  await page.setInputFiles('#cardScanFiles',photo('back.png'));await page.waitForFunction(()=>document.querySelectorAll('#cardScanPhotos img').length===2);assert.equal(await page.locator('#cardScanFiles').count(),0,'Two photos are enough');
  refuseRead='识别服务暂时不可用，请稍后重试。';await page.click('#cardScanRead');await page.waitForFunction(()=>/识别服务暂时不可用/.test(document.getElementById('cardScanMessage').textContent));
  assert.equal(await page.getAttribute('#cardScanMessage','data-error'),'true');assert.equal(await page.locator('#cardScanPhotos img').count(),2,'The photos stay for another try');
  refuseRead='';await page.click('#cardScanRead');await page.waitForSelector('#cardScanMatches');
  assert.equal((reads.at(-1).match(/name="images\[\]"/g)||[]).length,2);assert.ok(!/filename="(front|back)\.png"/.test(reads.at(-1)),'File names are not sent');
  assert.equal(await page.inputValue('#cardScanCall'),'JA1TEST');assert.equal(await page.inputValue('#cardScanGrid'),'PM95');assert.equal(await page.inputValue('#cardScanBand0'),'20m');assert.equal(await page.inputValue('#cardScanMode0'),'SSB');
  assert.match(await page.textContent('#cardScanEntries'),/信号报告 59.*也可能是 2026-01-10/s);assert.match(await page.textContent('#cardScanCount'),/8 \/ 300/);
  const boxes=page.locator('#cardScanMatches input');assert.equal(await boxes.nth(0).isChecked(),true,'The clear match is ticked');assert.equal(await boxes.nth(1).isChecked(),false);
  assert.match(await page.locator('.cardScanChecks').nth(0).textContent(),/呼号一致.*日期一致.*时间一致.*波段一致.*模式一致/s);
  const second=await page.locator('.cardScanChecks').nth(1).textContent();assert.match(second,/可能为当地时间.*波段不同.*已收卡 2026-11-02.*已有图片/s);assert.doesNotMatch(second,/模式/,'Nothing is said about a field the card does not give');
  assert.equal(receipts.length,0,'Nothing is saved before the owner confirms');
  // only the picture side is kept unless the owner says otherwise; a photo without clear edges stays whole
  const keep=page.locator('.cardScanKeep input');assert.deepEqual([await keep.nth(0).isChecked(),await keep.nth(1).isChecked()],[true,false]);assert.match(await page.locator('.cardScanKeep').nth(0).textContent(),/保存图案面.*保留原图/s);assert.match(await page.locator('.cardScanKeep').nth(1).textContent(),/保存信息面/);
  assert.match(await page.textContent('#cardScanKept'),/默认只保存图案面/);await keep.nth(0).uncheck();assert.match(await page.textContent('#cardScanKept'),/^未勾选照片/);await keep.nth(0).check();await keep.nth(1).check();
  // corrected by hand: the list below is marked as old until matched again
  await page.fill('#cardScanBand0','40m');await page.waitForSelector('#cardScanEdited');await page.click('#cardScanMatch');await page.waitForFunction(()=>!document.getElementById('cardScanEdited'));
  assert.deepEqual(matchAsks[0],{action:'match',call:'JA1TEST',qsos:[{date:'2026-10-01',time:'03:04',band:'40m',mode:'SSB',date_text:'01/10/2026'}]});
  await page.fill('#cardScanGrid','ZZ99');await page.click('#cardScanSaveReceipts');await page.waitForFunction(()=>/网格格式不正确/.test(document.getElementById('cardScanMessage').textContent));assert.equal(receipts.length,0);await page.fill('#cardScanGrid','pm95');
  await page.waitForFunction(()=>document.getElementById('cardScanMessage').textContent==='',null,{timeout:3000});assert.match(await page.locator('.cardScanZoom').first().getAttribute('href'),/^blob:/,'The photo opens in full for checking');
  await boxes.nth(1).check();assert.match(await page.textContent('#cardScanMany'),/每条 QSO/);await page.locator('#cardScanReceivedYear').focus();await page.keyboard.type('20261220');
  assert.ok(await page.evaluate(()=>{const d=document.getElementById('cardScanDialog');return d.scrollWidth<=d.clientWidth+1&&document.documentElement.scrollWidth<=innerWidth+1;}),'No horizontal scroll in the dialog');
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-card-scan-${scheme}-${width}.png`)});
  // the second image of the second QSO fails: the next click finishes only what is missing
  const before=list;failImage=4;await page.click('#cardScanSaveReceipts');await page.waitForFunction(()=>/未完成：图片保存失败/.test(document.getElementById('cardScanMessage').textContent));
  assert.deepEqual(receipts,[{qso_id:7,kind:'paper',received:true,received_date:'2026-12-20',confirm_callsign:'JA1TEST',incoming_grid:'PM95'},{qso_id:8,kind:'paper',received:true,received_date:'2026-11-02',confirm_callsign:'JA1TEST',incoming_grid:'PM95'}],'An earlier receipt keeps its date');
  assert.ok(await page.locator('#cardScanCall').isDisabled(),'What is half saved cannot be changed');assert.ok(await keep.nth(1).isDisabled(),'Nor which photos are kept');assert.ok(await boxes.nth(0).isDisabled(),'A finished QSO stays ticked');assert.ok(await boxes.nth(1).isEnabled(),'The failing one may be left out');
  await page.click('#cardScanSaveReceipts');await page.waitForFunction(()=>/已登记 JA1TEST 的 2 条 QSO/.test(document.getElementById('cardScanMessage').textContent));
  assert.equal(receipts.length,2,'Receipts are not sent twice');assert.deepEqual(images,['?card_id=70','?card_id=70','?receipt_id=80','?receipt_id=80','?receipt_id=80']);assert.ok(list>before,'The list behind is loaded again');
  assert.equal(await page.locator('#cardScanPhotos img').count(),0,'Ready for the next card');

  // a card askew on a table: cut out and straightened, the other side not stored
  const scan=async(files,told)=>{photos=told;for(const [i,file] of files.entries()){await page.setInputFiles('#cardScanFiles',file);await page.waitForFunction(n=>document.querySelectorAll('#cardScanPhotos img').length===n,i+1);}await page.click('#cardScanRead');await page.waitForSelector('#cardScanMatches');};
  const taken=(name,buffer)=>({name,mimeType:'image/jpeg',buffer}),one=async()=>{const from=stored.length;await page.click('#cardScanSaveReceipts');await page.waitForFunction(()=>/已登记 JA1TEST 的 1 条 QSO/.test(document.getElementById('cardScanMessage').textContent));return stored.slice(from);};
  const roughly=[.15,.17,.87,.8];   // left, top, right, bottom as a service would say, a little off
  for(const box of [roughly,null]){
   await scan([taken('back.jpg',plain),taken('front.jpg',askew)],[{side:'data',box:null},{side:'picture',box}]);assert.deepEqual([await keep.nth(0).isChecked(),await keep.nth(1).isChecked()],[false,true],'The order of the photos does not matter');
   assert.equal(await page.textContent('.cardScanWhole'),'使用原图');if(box)await page.screenshot({path:path.join(os.tmpdir(),`qsl-card-scan-crop-${scheme}-${width}.png`)});
   const saved=await one();assert.equal(saved.length,1,'One image: the picture side');const cut=await look(saved[0]);
   assert.ok(Math.abs(cut.width/cut.height-1072/696)<.03&&cut.width>1040&&cut.width<1110,'The card alone: '+JSON.stringify(cut));assert.ok(cut.rim.every(c=>near(c,GREEN)),'No table left, nothing of the card lost: '+JSON.stringify(cut.rim));assert.ok(near(cut.middle,[204,51,51]));
  }
  // the whole photo on request; one side with everything on it; no picture side: nothing stored unless ticked
  await scan([taken('front.jpg',askew)],[{side:'both',box:roughly}]);assert.ok(await keep.nth(0).isChecked());await page.click('.cardScanWhole');assert.equal(await page.textContent('.cardScanWhole'),'使用裁切图');const whole=await look((await one())[0]);assert.deepEqual([whole.width,whole.height],[1600,1200]);
  // photographed on its side or upside down: turned the way its text reads, also when its edges are not clear
  await scan([taken('front.jpg',askew)],[{side:'picture',box:roughly,turn:1}]);const side=await look((await one())[0]);assert.ok(Math.abs(side.height/side.width-1072/696)<.03,'On its side: '+side.width+'×'+side.height);assert.ok(side.rim.every(c=>near(c,GREEN)));
  await scan([taken('back.jpg',plain)],[{side:'picture',box:null,turn:3}]);assert.equal(await page.textContent('.cardScanWhole'),'使用原图');const before3=await look(plain),turned=await look((await one())[0]);assert.deepEqual([turned.width,turned.height],[before3.height,before3.width],'Whole photo turned');
  await scan([taken('back.jpg',plain)],[{side:'data',box:null}]);assert.match(await page.textContent('#cardScanKept'),/未识别到图案面/);assert.equal((await one()).length,0,'The receipt without an image');
  await scan([taken('front.jpg',askew),taken('back.jpg',plain)],[]);assert.match(await page.textContent('#cardScanKept'),/未识别到图案面/);assert.match(await page.locator('.cardScanKeep').nth(0).textContent(),/保存照片/);await page.click('#cardScanAgain');

  // no matching QSO: said plainly, nothing to save
  matches=[];await page.setInputFiles('#cardScanFiles',photo('front.png'));await page.waitForFunction(()=>document.querySelectorAll('#cardScanPhotos img').length===1);await page.click('#cardScanRead');await page.waitForSelector('#cardScanNone');assert.ok(await page.locator('#cardScanSaveReceipts').isDisabled());
  await page.click('#cardScanClose');await page.waitForFunction(()=>!document.getElementById('cardScanDialog')?.open);

  // removing the key switches it off, and the dialog then points to the settings
  await page.goto(base+'/account#tab-services');await page.waitForFunction(()=>document.getElementById('cardScanFields')?.disabled===false);await page.click('#cardScanRemoveKey');await page.waitForFunction(()=>/密钥已删除/.test(document.getElementById('cardScanStatus').textContent));
  assert.match(asked.at(-1),/删除已保存的 API 密钥/);assert.deepEqual(puts.at(-1),{enabled:false,provider:'qwen',key:''});
  await page.goto(base+'/received');await page.click('#cardScanOpen');await page.waitForSelector('#cardScanSetup');assert.match(await page.textContent('#cardScanSetup'),/尚未开启/);assert.equal(await page.getAttribute('#cardScanSetup a','href'),'/account#tab-services');assert.equal(await page.locator('#cardScanFiles').count(),0);

  // a site without its own reading instructions: said in both places, and it cannot be switched on
  configured=false;await page.goto(base+'/account#tab-services');await page.waitForSelector('#cardScanUnconfigured');await page.waitForFunction(()=>document.getElementById('cardScanFields')?.disabled===false);assert.ok(await page.locator('#cardScanEnabled').isDisabled());
  await page.goto(base+'/received');await page.click('#cardScanOpen');await page.waitForSelector('#cardScanSetup');assert.match(await page.textContent('#cardScanSetup'),/尚未配置识别说明/);assert.equal(await page.locator('#cardScanSetup a').count(),0);configured=true;

  // an account without the log or card images gets no settings; a site that switched it off gets no button
  denied=true;await page.goto(base+'/account#tab-services');await page.waitForSelector('#trackingSettings');await page.waitForFunction(()=>!document.getElementById('cardScanSettings'));denied=false;
  siteOn=false;await page.goto(base+'/received');await page.waitForSelector('#receivedSearch, input[type="search"]',{state:'attached'});assert.equal(await page.locator('#cardScanOpen').count(),0);
  assert.deepEqual(errors,[]);await page.close();
 }
 console.log('PASS: card scanning settings (Qwen default, write-only key, test, per-service key, limit), photos, reading, correcting, matching, only the picture side kept, cut out and straightened, the whole photo on request, confirming, continuing after a failed image, no match, key removal, a site without instructions, denied and switched-off accounts, light/dark, desktop/phone.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
