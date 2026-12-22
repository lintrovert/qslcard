// The installer page: the station step (call sign required, grid optional) and what is sent. Runs its own PHP server over
// a copy of the page with a stand-in installer that only notes the input: no database, nothing is installed here
// (the real installation is tested in tests/install-smoke.php).
const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os'),fs=require('node:fs'),net=require('node:net'),{spawn}=require('node:child_process');
const {chromium}=require('./playwright.cjs');const project=path.join(__dirname,'..');
(async()=>{
 const root=fs.mkdtempSync(path.join(os.tmpdir(),'qsl-install-ui-')),noted=path.join(root,'input.json');
 for(const rel of ['public/install.php','public/install.js','public/appearance.js','public/styles.css','backend/lib/http-security.php']){fs.mkdirSync(path.dirname(path.join(root,rel)),{recursive:true});fs.copyFileSync(path.join(project,rel),path.join(root,rel));}
 fs.writeFileSync(path.join(root,'backend/lib/installer.php'),"<?php\nfunction install_permission_issues(string $root): array { return []; }\nfunction run_install(string $root, array $input): void {\n  if (!preg_match('/^(?=.*[0-9])[A-Za-z0-9\\/]{3,32}$/', (string) ($input['station_callsign'] ?? ''))) throw new RuntimeException('电台呼号格式不正确。');\n  file_put_contents($root . '/input.json', json_encode($input)); file_put_contents($root . '/backend/install.lock', 'x');\n}\n");
 const port=await new Promise(r=>{const s=net.createServer();s.listen(0,'127.0.0.1',()=>{const p=s.address().port;s.close(()=>r(p));});});
 const server=spawn(process.env.QSL_PHP||'php',['-S','127.0.0.1:'+port,'-t',path.join(root,'public')],{cwd:root,stdio:'ignore'}),url=`http://127.0.0.1:${port}/install.php`;
 let browser;try{
  for(let i=0;i<100;i++){try{if((await fetch(url)).ok)break;}catch(_){}await new Promise(r=>setTimeout(r,100));}
  browser=await chromium.launch({headless:true,channel:'chrome'});
  for(const [width,scheme] of [[1280,'light'],[390,'dark']]){
   fs.rmSync(noted,{force:true});fs.rmSync(path.join(root,'backend/install.lock'),{force:true});
   const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:900},colorScheme:scheme}),errors=[];page.on('pageerror',e=>errors.push(e.message));
   await page.goto(url);const call=page.getByLabel('电台呼号'),grid=page.getByLabel('网格（可选）');
   assert.equal(await call.getAttribute('required'),'');assert.equal(await grid.getAttribute('required'),null);
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'No horizontal scroll');
   page.setDefaultTimeout(8000);
   // every empty required field but the call sign: the browser stops at the call sign
   const required=await page.locator('form :is(input,select)[required]:not(:disabled)').evaluateAll(list=>list.filter(el=>el.type==='checkbox'||!el.value).map(el=>[el.name,el.type]));
   for(const [name,type] of required)if(name!=='station_callsign'){const box=page.locator(`form [name="${name}"]`);if(type==='checkbox')await box.check();else await box.fill(type==='email'?'a@example.test':type==='password'?'Fixture-Pass-123456':'fixture');}
   if(await page.locator('[name="confirm_install"]').count())await page.check('[name="confirm_install"]');
   await page.click('form button[type="submit"], form button:not([type])');assert.equal(await page.evaluate(()=>document.activeElement.name),'station_callsign','Asks for the call sign');assert.ok(!fs.existsSync(noted));
   // refused by the server: the message is shown and what was typed stays
   await call.fill('test');await grid.fill('om89');for(const [name,type] of required)if(type==='password')await page.fill(`form [name="${name}"]`,'Fixture-Pass-123456');
   await page.click('form button[type="submit"], form button:not([type])');await page.getByRole('alert').waitFor();assert.match(await page.getByRole('alert').textContent(),/呼号格式不正确/);
   assert.equal(await call.inputValue(),'test');assert.equal(await grid.inputValue(),'om89');
   for(const [name,type] of required)if(type==='password'&&!(await page.inputValue(`form [name="${name}"]`)))await page.fill(`form [name="${name}"]`,'Fixture-Pass-123456');
   await call.fill('ba1test');if(await page.locator('[name="confirm_install"]').count())await page.check('[name="confirm_install"]');
   await page.click('form button[type="submit"], form button:not([type])');await page.getByText('安装完成').waitFor();
   const sent=JSON.parse(fs.readFileSync(noted,'utf8'));assert.equal(sent.station_callsign,'ba1test');assert.equal(sent.station_grid,'om89');
   assert.equal((await page.goto(url)).status(),403,'Locked afterwards');assert.deepEqual(errors,[]);await page.close();
  }
  console.log('PASS: installer station step: call sign required, grid optional, kept after a refusal, sent once, locked afterwards, light/dark, desktop/phone.');
 }finally{if(browser)await browser.close();await new Promise(r=>{if(server.exitCode!==null)return r();server.once('exit',r);server.kill();});fs.rmSync(root,{recursive:true,force:true});}
})().catch(e=>{console.error(e);process.exitCode=1;});
