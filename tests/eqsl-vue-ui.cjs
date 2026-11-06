// eQSL proofs page (Vue): list, safe text, proof image, confirm payload with cancel, plan note. Mock APIs only.
const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
const png=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==','base64');
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const [width,theme] of [[1280,'light'],[390,'dark']]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900},colorScheme:theme,locale:'zh-CN'}),errors=[],posts=[];let accept=false;
  page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>accept?d.accept():d.dismiss());
  await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','fixture'));
  await page.route('**/api/**',r=>{const u=new URL(r.request().url()),name=u.pathname.split('/').pop();
   if(name==='site.php')return r.fulfill({json:{data:{site_name:'T',account_login:true,requests_available:true}}});
   if(name==='eqsl-proofs.php'){
    if(r.request().method()==='POST'){posts.push(r.request().postDataJSON());return r.fulfill({json:{data:{plan_created:true}}});}
    if(u.searchParams.get('id'))return r.fulfill({contentType:'image/png',body:png});
    return r.fulfill({json:{data:[{id:3,callsign:'JA1EQS',qso_utc:'2026-11-01 12:00:00',frequency:'14.074',email:'v@example.test',message:'<img src=x onerror=alert(1)> 73',reply_route:'D',reply_address:'1-2-3 Test\nTokyo',plan_id:null,qso_id:55,approved_at:null}]}});
   }
   return r.fulfill({json:{data:{}}});});
  await page.goto('http://127.0.0.1:8090/eqsl');await page.waitForSelector('#proofList article');
  assert.equal(await page.locator('#proofList img').count(),0,'Message rendered as text');
  assert.match(await page.locator('.eqsl-reply').textContent(),/纸卡回寄：直邮 · 1-2-3 Test/);
  await page.getByRole('button',{name:'查看凭证'}).click();await page.waitForFunction(()=>document.querySelector('#proofList img')?.complete);
  assert.equal(await page.locator('#proofQso3').inputValue(),'55');
  await page.getByRole('button',{name:'确认eQSL卡收妥'}).click();assert.equal(posts.length,0,'Cancel sends nothing');
  accept=true;await page.getByRole('button',{name:'确认eQSL卡收妥'}).click();await page.waitForFunction(()=>/已转入卡片寄送/.test(document.getElementById('proofList').textContent));
  assert.equal(posts.length,1);assert.equal(posts[0].id,3);assert.equal(posts[0].qso_id,55);assert.equal(posts[0].confirm_received,true);assert.match(posts[0].received_date,/^\d{4}-\d{2}-\d{2}$/);
  assert.ok(await page.getByRole('button',{name:'重新确认收妥'}).isVisible());
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-eqsl-${width}-${theme}.png`),fullPage:true});
  assert.deepEqual(errors,[]);await page.close();
 }
 console.log('PASS: eQSL proofs list, text-safe message, proof image, cancel/confirm payload, plan note, light desktop / dark mobile. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
