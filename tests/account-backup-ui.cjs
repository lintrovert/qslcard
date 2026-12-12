const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
const item={name:'qsl-20261117-010203-abcdef.qslbackup',size:1454755,created_at:'2026-11-17T01:02:03Z',databases:1,tables:43,rows:1036,files:10,sha256:'a'.repeat(64),verified_at:'2026-11-17T01:02:09Z',verify_ok:true};
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 {const page=await browser.newPage({locale:'zh-CN'});await page.addInitScript(()=>sessionStorage.setItem('qsl_admin_token','member'));
  await page.route('**/api/**',r=>{const u=r.request().url();if(u.includes('backups.php'))return r.fulfill({status:403,json:{error:'仅系统管理员可操作。'}});if(u.includes('account.php'))return r.fulfill({json:{data:{username:'M',station_grid:'OM89XP',credentials_editable:true}}});return r.fulfill({json:{data:{site_name:'T',account_login:true}}});});
  await page.goto('http://127.0.0.1:8090/account#tab-data');await page.waitForTimeout(700);assert.equal(await page.locator('#backupSection').count(),0,'No backups in 用户设置');await page.close();}
 for(const theme of ['light','dark'])for(const width of [1280,390,320]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:1000}});const errors=[],posts=[];let state={directory_ready:true,key_ready:false,free_bytes:5e10,items:[]};
  await page.addInitScript(t=>{localStorage.setItem('qsl_theme',t);sessionStorage.setItem('qsl_admin_token','root');},theme);page.on('pageerror',e=>errors.push(e.message));
  page.on('dialog',d=>d.type()==='prompt'?d.accept(item.name):d.accept());
  await page.route('**/api/**',r=>{const u=r.request().url();
   if(u.includes('backups.php')){if(r.request().method()==='GET')return r.fulfill({json:{data:state}});const b=r.request().postDataJSON();posts.push(b);
    if(b.action==='init_key'){state={...state,key_ready:true};return r.fulfill({json:{data:state}});}
    if(b.action==='create'){state={...state,items:[item]};return r.fulfill({json:{data:{...state,result:item}}});}
    if(b.action==='verify')return r.fulfill({status:422,json:{error:'校验失败（BACKUP_AUTHENTICATION_FAILED）：备份已损坏或与密钥不匹配，请勿依赖此备份。'}});
    if(b.action==='delete'){state={...state,items:[]};return r.fulfill({json:{data:state}});}}
   if(u.includes('account.php'))return r.fulfill({json:{data:{username:'Root',station_grid:'OM89XP',credentials_editable:true}}});
   return r.fulfill({json:{data:{site_name:'T',account_login:true}}});});
  await page.goto('http://127.0.0.1:8090/system#tab-backup');await page.waitForFunction(()=>document.getElementById('backupSection')?.hidden===false);
  assert.equal(await page.locator('#backupDetails').getAttribute('open'),'','The 数据备份 tab shows the card opened');await page.waitForFunction(()=>/尚未生成备份密钥/.test(document.getElementById('backupKeyState').textContent));
  assert.ok(await page.locator('#backupCreate').isDisabled());await page.click('#backupInitKey');
  await page.waitForFunction(()=>/密钥已就绪/.test(document.getElementById('backupKeyState').textContent)&&!document.getElementById('backupCreate').disabled);
  assert.ok(await page.locator('#backupInitKey').isHidden());
  await page.click('#backupCreate');await page.waitForFunction(()=>/备份完成并已校验：1036 行/.test(document.getElementById('backupStatus').textContent));
  const listText=await page.textContent('#backupList');assert.match(listText,/qsl-20261117-010203-abcdef/);assert.match(listText,/1 个库 \/ 43 表 \/ 1036 行 \/ 10 文件/);assert.match(listText,/校验通过/);assert.match(listText,/1\.4 MB/);
  assert.equal(await page.locator('#backupList a').count(),0,'No download links');
  await page.click('#backupList button:has-text("重新校验")');await page.waitForFunction(()=>/校验失败/.test(document.getElementById('backupStatus').textContent));
  await page.click('#backupList button:has-text("删除")');await page.waitForFunction(()=>/已删除/.test(document.getElementById('backupStatus').textContent));
  assert.deepEqual(posts.map(p=>p.action),['init_key','create','verify','delete']);assert.equal(posts[3].confirm,item.name);
  await page.locator('#backupDetails').scrollIntoViewIfNeeded();await page.screenshot({path:path.join(os.tmpdir(),`qsl-account-backup-${theme}-${width}.png`),fullPage:true});
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'No horizontal scroll');assert.deepEqual(errors,[]);await page.close();
 }
 console.log('PASS: root-only backup section, key initialisation flow, create/verify/delete with typed confirmation, no download links, failure messages, light/dark desktop/mobile. Mock APIs only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
