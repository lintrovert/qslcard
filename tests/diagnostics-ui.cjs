const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require(path.join(process.env.QSL_NODE_MODULES,'playwright'));
// 系统设置 → 诊断: read only when its tab is opened; sections with their lines, problems first, states said in words as well
// as colour, counts in the summary; check again, clear the cache, start the background process (started / not started),
// an error answer; translated texts and filled-in numbers on an English page; light / dark, 1280 / 390 / 320 px. Mock APIs only.
const report=(more={})=>({checked_at:'2026-12-22T01:00:00Z',counts:{error:1,warn:1},sections:[
 {key:'server',title:'服务器',items:[{label:'PHP',value:'8.3.36 (fpm-fcgi)',state:'ok'},{label:'数据库延迟',value:'{0} 毫秒',args:['86'],state:'warn',hint:'每次查询都要等这么久。数据库和网站放在同一台服务器上时通常不到 1 毫秒。'}]},
 {key:'files',title:'文件与目录',items:[{label:'缓存目录',value:'可写入，{0} 个文件，共 {1}',args:[12,'340 KB'],state:'ok'},{label:'安装入口',value:'未锁定',state:'error',hint:'缺少 backend/install.lock，任何人都可能重新运行安装。'},{label:'最近一次备份',value:'校验通过',state:'ok',time:'2026-12-20T03:04:05Z'}]},
 {key:'worker',title:'后台任务',items:[{label:'定时任务',value:'{0} 项，其中 {1} 项最近一次失败',args:[4,0],state:'ok'}]}],...more});
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const [width,scheme,lang] of [[1280,'light','zh'],[390,'dark','zh'],[320,'light','en']]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900},colorScheme:scheme});const errors=[],calls=[];let started=true,broken=false;
  page.on('pageerror',e=>errors.push(e.message));
  await page.addInitScript(l=>{sessionStorage.setItem('qsl_admin_token','fixture');try{localStorage.setItem('qsl_language',l)}catch(_){}},lang);
  await page.route('**/api/**',r=>{const e=new URL(r.request().url()).pathname.split('/').pop(),m=r.request().method();
   if(e==='diagnostics.php'){const action=m==='POST'?r.request().postDataJSON().action:'GET';calls.push(action);
    if(broken)return r.fulfill({status:503,json:{error:'诊断暂时无法完成。'}});
    return r.fulfill({json:{data:report(action==='clear_cache'?{cleared:12}:action==='start_worker'?{started}:{})}});}
   if(e==='site.php')return r.fulfill({json:{data:{site_name:'T',account_login:true,log_available:true,requests_available:true,site_features:{}}}});
   if(e==='site-features.php')return r.fulfill({json:{data:{features:[]}}});
   return r.fulfill({json:{data:{}}});});
  await page.goto('http://127.0.0.1:8090/system#tab-site-features');await page.locator('#siteFeatures').waitFor();
  assert.deepEqual(calls,[],'nothing is checked before the tab is opened');
  await page.click('#tab-diagnostics-button');await page.locator('#diagnostics-files').waitFor();assert.deepEqual(calls,['GET']);assert.equal(new URL(page.url()).hash,'#tab-diagnostics');
  const text=await page.locator('#diagnostics').innerText();
  if(lang==='zh'){assert.match(text,/1 项有问题，1 项需要注意/);assert.match(text,/86 毫秒/);assert.match(text,/可写入，12 个文件，共 340 KB/);assert.match(text,/4 项，其中 0 项最近一次失败/);}
  else{assert.match(text,/1 with problems, 1 to look at/);assert.match(text,/86 ms/);assert.match(text,/writable, 12 files, 340 KB in all/);assert.ok(!/[\u4e00-\u9fff]/.test(text),'all translated: '+(text.match(/.*[\u4e00-\u9fff].*/)||[])[0]);}
  const files=page.locator('#diagnostics-files li');assert.equal(await files.first().getAttribute('data-state'),'error','problems first');assert.match(await files.first().textContent(),lang==='zh'?/（有问题）/:/Problem/);
  assert.equal(await files.nth(2).getAttribute('data-state'),'ok');assert.match(await files.nth(2).textContent(),/2026/);
  await page.click('#diagnosticsRefresh');await page.waitForFunction(()=>!document.querySelector('#diagnosticsRefresh').disabled);
  await page.click('#diagnosticsClearCache');await page.waitForFunction(()=>/12/.test(document.querySelector('#diagnosticsStatus').textContent));
  const status=page.locator('#diagnosticsStatus');
  await page.click('#diagnosticsStartWorker');await page.waitForFunction(()=>/正在运行|is running/.test(document.querySelector('#diagnosticsStatus').textContent));assert.equal(await status.getAttribute('data-error'),'false');
  started=false;await page.click('#diagnosticsStartWorker');await page.waitForFunction(()=>/没有启动|did not start/.test(document.querySelector('#diagnosticsStatus').textContent));assert.equal(await status.getAttribute('data-error'),'true');
  broken=true;await page.click('#diagnosticsRefresh');await page.waitForFunction(()=>/暂时无法|could not be completed/.test(document.querySelector('#diagnosticsStatus').textContent));assert.equal(await status.getAttribute('data-error'),'true');assert.equal(await files.count(),3,'the last report stays');
  assert.deepEqual(calls,['GET','GET','clear_cache','start_worker','start_worker','GET']);
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>document.documentElement.clientWidth),false,'no sideways scrolling at '+width);
  assert.equal(await page.evaluate(()=>{const ids=[...document.querySelectorAll('[id]')].map(e=>e.id);return ids.length-new Set(ids).size}),0,'ids are unique');
  await page.locator('#diagnostics').screenshot({path:path.join(os.tmpdir(),`qsl-diagnostics-${width}.png`)});
  assert.deepEqual(errors,[]);await page.close();}
 console.log('PASS: diagnostics tab');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exit(1)});
