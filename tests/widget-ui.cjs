const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
const fs=require('node:fs'),net=require('node:net'),{spawn}=require('node:child_process');
const SITE_CALL='BA1TEST'; // the site's own call sign in the stand-in config
const project=path.join(__dirname,'..');
async function sandbox(){
 const root=fs.mkdtempSync(path.join(os.tmpdir(),'qsl-widget-'));
 for(const rel of ['dev-router.php','backend/lib/http-security.php','public/api/widget.php','public/request.html','public/login.html','public/shipments.html','public/assets/qsl-logo.svg']){
  fs.mkdirSync(path.dirname(path.join(root,rel)),{recursive:true});fs.copyFileSync(path.join(project,rel),path.join(root,rel));}
 fs.writeFileSync(path.join(root,'backend/lib/bootstrap.php'),['<?php','declare(strict_types=1);',
  '// test stand-in: the real security headers, a fixed site config, no database',
  "require_once __DIR__.'/http-security.php';",'qsl_security_headers();',
  'function db() { return null; }',`function station_callsign($pdo): string { return '${SITE_CALL}'; }`,''].join('\n'));
 fs.writeFileSync(path.join(root,'backend/lib/worker.php'),"<?php\nfunction qsl_worker_ensure(bool $force = false): void {}   // no background worker in this test\n");
 // the owner's switch (设置 → 控件; the real one is checked in tests/widgets-smoke.php): off while closed.txt exists
 fs.writeFileSync(path.join(root,'backend/lib/widgets.php'),"<?php\nfunction widget_site_open(string $name): bool { return true; }   // 站点功能: on\nfunction widget_enabled($pdo, string $name): bool { return !is_file(dirname(__DIR__, 2) . '/closed.txt'); }\n");
 const port=await new Promise(r=>{const s=net.createServer();s.listen(0,'127.0.0.1',()=>{const p=s.address().port;s.close(()=>r(p));});});
 const server=spawn(process.env.QSL_PHP||'php',['-S','127.0.0.1:'+port,'-t',root,path.join(root,'dev-router.php')],{cwd:root,stdio:'ignore'});
 const base='http://127.0.0.1:'+port;
 for(let i=0;i<100;i++){try{if((await fetch(base+'/widget')).ok)break;}catch(_){}await new Promise(r=>setTimeout(r,100));}
 // stop: wait for PHP to exit (Windows keeps the folder busy until then), then remove the copy
 return {base,close(on){const f=path.join(root,'closed.txt');on?fs.writeFileSync(f,'x'):fs.rmSync(f,{force:true});},async stop(){await new Promise(r=>{if(server.exitCode!==null)return r();server.once('exit',r);server.kill();});fs.rmSync(root,{recursive:true,force:true,maxRetries:10,retryDelay:100});}};
}
// Request box for QRZ.com biographies (/widgets/qcr/<CALL> or /widget, in a 240 px iframe). QRZ's biography sandbox runs no scripts, so the
// box is rendered by the server and tested with JavaScript switched off: station from ?station= (or the site's own
// call sign), the form opens the dark (or light) request page in a new tab with station and call sign; any site may
// frame it (every other page keeps DENY); switched off by the owner it shows a short notice instead; QSO card or EYEBALL (no QSO); fits 240 px at desktop and phone widths.
// Runs its own PHP server on a free port over a temporary copy of the router, the widget and the header code, with a
// stand-in bootstrap (same security headers, the site's call sign from a fixed config): no database and no install needed.
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'}),site=await sandbox();try{
 const context=await browser.newContext({locale:'zh-CN',javaScriptEnabled:false});
 const widget=await context.request.get(site.base+'/widget?station=BA1TEST');
 assert.equal(widget.status(),200);assert.equal(widget.headers()['x-frame-options'],undefined,'No X-Frame-Options on the widget');
 assert.match(widget.headers()['content-security-policy'],/frame-ancestors \*;/,'Any site may frame the widget');
 assert.ok(!/<script/i.test(await widget.text()),'No script in the widget');
 for(const page of ['/request','/login','/shipments']){const r=await context.request.get(site.base+page);assert.equal(r.headers()['x-frame-options'],'DENY',page+' must stay unframable');}
 // a malformed ?station= is refused by the real station lookup (platform.php): checked in tests/platform-smoke.php
 // Short address /widgets/qcr/<CALL> (nothing to encode in QRZ's editor): same box, same headers
 const byPath=await context.request.get(site.base+'/widgets/qcr/BA1TEST');
 assert.equal(byPath.status(),200);assert.equal(byPath.headers()['x-frame-options'],undefined);assert.match(byPath.headers()['content-security-policy'],/frame-ancestors \*;/);
 assert.equal((await context.request.get(site.base+'/widgets/qcr/%3Cb%3Ex')).status(),404,'Malformed path station refused');
 // [width, theme, station, shown, path address, visitor call sign ('' = left empty, asked on the request page), EYEBALL]
 for(const [width,theme,station,shown,byPathForm,call,eyeball] of [[1000,'dark','ba1test','BA1TEST',false,'vr2zzz',false],[360,'dark','BA1TEST','BA1TEST',false,'vr2zzz',false],[700,'light','VR2ABC','VR2ABC',false,'vr2zzz',false],[600,'dark','','BA1TEST',false,'vr2zzz',true],[700,'dark','BA1TEST','BA1TEST',true,'',false],[360,'light','VR2ABC','VR2ABC',true,'vr2zzz',true]]){
  const page=await context.newPage();await page.setViewportSize({width,height:240});
  await page.goto(byPathForm?`${site.base}/widgets/qcr/${station}${theme==='light'?'?theme=light':''}`:`${site.base}/widget?${station?'station='+station+'&':''}${theme==='light'?'theme=light':''}`);
  assert.equal(await page.getAttribute('html','data-theme'),theme);
  assert.equal(await page.textContent('#widgetStation'),shown);assert.equal(await page.textContent('#widgetStationZh'),shown);
  assert.ok(await page.evaluate(()=>document.documentElement.scrollHeight<=240&&document.documentElement.scrollWidth<=innerWidth),'Fits a 240 px frame at '+width);
  assert.equal((await page.textContent('button[type=submit]')).trim(),'Submit / 提交');assert.equal(await page.isChecked('#widgetKindQso'),true,'QSO card by default');
  if(eyeball)await page.check('#widgetKindEyeball');
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-widget-${width}-${theme}-${shown}.png`)});
  if(call)await page.fill('#widgetCall',call);
  const [opened]=await Promise.all([context.waitForEvent('page'),page.click('button[type=submit]')]);
  await opened.waitForLoadState('domcontentloaded');const u=new URL(opened.url());
  assert.equal(u.pathname,'/request');assert.equal(u.searchParams.get('station'),shown);assert.equal(u.searchParams.get('theme'),theme);assert.equal(u.searchParams.get('callsign'),call);assert.equal(u.searchParams.get('type'),eyeball?'eyeball':'qso');
  await opened.close();await page.close();
 }
 // switched off (设置 → 控件): a short notice, no form, not cached
 site.close(true);const closed=await context.request.get(site.base+'/widgets/qcr/BA1TEST');
 assert.equal(closed.status(),404);assert.equal(closed.headers()['cache-control'],'no-store');
 {const page=await context.newPage();await page.setViewportSize({width:600,height:240});await page.goto(site.base+'/widgets/qcr/BA1TEST');
  assert.match(await page.textContent('#widgetClosed'),/switched off/);assert.equal(await page.locator('#widgetForm').count(),0);
  assert.ok(await page.evaluate(()=>document.documentElement.scrollHeight<=240));await page.close();}
 site.close(false);assert.equal((await context.request.get(site.base+'/widgets/qcr/BA1TEST')).status(),200,'Back on');
 console.log('PASS: QRZ request box — rendered without scripts (works in QRZ\'s no-script sandbox), framable by any site (other pages stay DENY), switched off → notice, station from /widgets/qcr/<CALL>, ?station= or the site\'s own call sign, QSO card or Eyeball (type=), may be sent with the call sign empty, opens the dark / light request page with station and call sign in a new tab, Submit / 提交, fits 240 px at 1000 / 700 / 600 / 360 px.');
}finally{await browser.close();await site.stop();}})().catch(e=>{console.error(e);process.exit(1);});
