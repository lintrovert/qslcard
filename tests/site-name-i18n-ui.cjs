// Switching language: the default site name (header, tab title, footer) follows the language while an owner's own
// name stays as written, and a message already on screen (an error stored as text) is re-translated. Mock APIs only.
const assert=require('node:assert/strict'),path=require('node:path');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});
try{
 const shell=page=>page.evaluate(()=>({title:document.title,header:document.querySelector('[data-site-name]')?.textContent.trim(),footer:document.querySelector('#siteFooter span')?.textContent.trim()}));
 const pick=async(page,label)=>{await page.locator('header button[aria-label="Language"]').click();await page.getByRole('menuitemradio',{name:label}).click();};
 for(const siteName of ['QSL 卡片寄送管理','Owner Station']){
  const page=await browser.newPage({locale:'en-US',viewport:{width:1280,height:900}}),errors=[];
  page.on('pageerror',e=>errors.push(e.message));
  await page.addInitScript(()=>{sessionStorage.setItem('qsl_admin_token','fixture');localStorage.setItem('qsl_language','en');});
  await page.route('**/api/**',route=>{
   const url=new URL(route.request().url());
   if(url.pathname.endsWith('site.php'))return route.fulfill({json:{data:{site_name:siteName,account_login:true}}});
   return route.fulfill({status:503,json:{error:'平台账号服务暂不可用。'}});
  });
  await page.goto('http://127.0.0.1:8090/shipments');
  const status=page.getByText('The account platform is unavailable.');await status.first().waitFor();
  const own=siteName!=='QSL 卡片寄送管理';
  let s=await shell(page);
  assert.equal(s.header,own?siteName:'QSL shipment manager');assert.ok(s.title.startsWith(own?siteName:'QSL shipment manager'));assert.match(s.footer,own?/Owner Station$/:/QSL shipment manager$/);
  await pick(page,'日本語');await page.waitForFunction(()=>document.documentElement.lang==='ja');
  await page.getByText('アカウント管理を利用できません。').first().waitFor();
  assert.equal(await page.getByText('The account platform is unavailable.').count(),0,'Stored English message re-translated');
  s=await shell(page);
  assert.equal(s.header,own?siteName:'QSLカード発送管理');assert.ok(s.title.startsWith(own?siteName:'QSLカード発送管理'));assert.match(s.footer,own?/Owner Station$/:/QSLカード発送管理$/);
  await pick(page,'中文');await page.waitForFunction(()=>document.documentElement.lang==='zh-Hans');
  await page.getByText('平台账号服务暂不可用。').first().waitFor();
  s=await shell(page);assert.equal(s.header,own?siteName:'QSL 卡片寄送管理');
  assert.deepEqual(errors,[]);await page.close();
 }
 console.log('PASS: default site name follows the language in header, tab title and footer; an owner name stays as written; a stored error message is re-translated on switch (en → ja → zh). Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
