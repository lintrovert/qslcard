const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
const fs=require('node:fs'),net=require('node:net'),{spawn}=require('node:child_process');
const project=path.join(__dirname,'..');
const base='http://127.0.0.1:8090';
// Radio status box (/widgets/on_air/<CALL>) with JavaScript switched off, like QRZ's no-script sandbox: the real page
// and helpers (backend/lib/widgets.php) over stand-in data — the switch, options and radios come from fixture.json
// (the real queries are checked in tests/widgets-smoke.php). On air fits the height Settings suggests at each size
// (small 320 px wide, medium and large full width), no sideways scrolling, long names shortened; off air, closed,
// unavailable. Then Settings → 控件 against a mocked API: three cards, current radios, sizes / theme / custom size
// changing link, code and preview, copy, each card saving only its own widget, errors, the log box locked while public
// logs are not allowed, no station, the link from 站点, both themes at 1280 / 390 / 320 px, no duplicate ids.
const fontPx={s:13,m:15,l:18};
const radioHeight=(text,rows)=>Math.round(fontPx[text]*(7.6+2.85*rows)+8);   // same formula as WidgetsTab.vue
async function sandbox(){
 const root=fs.mkdtempSync(path.join(os.tmpdir(),'qsl-widget-radio-'));
 for(const rel of ['dev-router.php','backend/lib/http-security.php','backend/lib/adif.php','public/api/widget-radio.php','public/assets/qsl-logo.svg']){
  fs.mkdirSync(path.dirname(path.join(root,rel)),{recursive:true});fs.copyFileSync(path.join(project,rel),path.join(root,rel));}
 fs.writeFileSync(path.join(root,'backend/lib/bootstrap.php'),['<?php','declare(strict_types=1);',
  '// test stand-in: the real security headers, a fixed site config, no database',
  "require_once __DIR__.'/http-security.php';",'qsl_security_headers();',
  "$GLOBALS['config']=['wavelog'=>['callsign'=>'BA1TEST']];",
  'function db() { return null; }','function oqrs_config(): array { return []; }',"function platform_permissions(array $user): array { return ['wavelog' => true]; }",''].join('\n'));
 for(const stub of ['oqrs.php','local-cache.php'])fs.writeFileSync(path.join(root,'backend/lib',stub),'<?php\n');
 fs.writeFileSync(path.join(root,'backend/lib/site-features.php'),'<?php\n// 站点功能: everything on\nfunction site_features(): array { return [\'widgets\' => true, \'requests\' => true]; }\nfunction site_feature(string $key): bool { return true; }\n');
 // the real widgets.php, its settings and radio reads swapped for fixture.json
 const real=fs.readFileSync(path.join(project,'backend/lib/widgets.php'),'utf8').replace('function widget_settings(','function widget_settings_real(').replace('function widget_radios(','function widget_radios_real(');
 fs.writeFileSync(path.join(root,'backend/lib/widgets.php'),real+String.raw`
function widget_fixture(): array { return json_decode(file_get_contents(dirname(__DIR__, 2) . '/fixture.json'), true); }
function widget_settings($pdo): array { $f = widget_fixture(); return ['radio' => ['enabled' => $f['enabled'], 'options' => $f['options'] + WIDGET_RADIO_DEFAULTS, 'embed' => widget_embed_defaults('radio')]]; }
function widget_radios(array $bridge): array {
    $f = widget_fixture();
    if (!empty($f['error'])) throw new RuntimeException('unreadable');
    return array_map(static fn($r) => widget_radio_row($r + ['seen' => time() - $r['ago']]), $f['radios']);
}
`);
 const fixture=state=>fs.writeFileSync(path.join(root,'fixture.json'),JSON.stringify({enabled:true,options:{},radios:[
  {radio:'IC-7300 with a rather long name for the shelf',frequency:14074000,mode:'FT8',power:100,ago:120},
  {radio:'IC-9700',frequency:435640000,frequency_rx:145935000,mode:'USB',mode_rx:'LSB',prop_mode:'SAT',sat_name:'RS-44',ago:600},
  {radio:'FT-991A',frequency:7030000,mode:'CW',ago:5*3600}],...state}));
 fixture({});
 const port=await new Promise(r=>{const s=net.createServer();s.listen(0,'127.0.0.1',()=>{const p=s.address().port;s.close(()=>r(p));});});
 const server=spawn(process.env.QSL_PHP||'php',['-S','127.0.0.1:'+port,'-t',path.join(root,'public'),path.join(root,'dev-router.php')],{cwd:root,stdio:'ignore'});
 const url='http://127.0.0.1:'+port;
 for(let i=0;i<100;i++){try{if((await fetch(url+'/widgets/on_air/BA1TEST')).status===200)break;}catch(_){}await new Promise(r=>setTimeout(r,100));}
 return {base:url,fixture,async stop(){await new Promise(r=>{if(server.exitCode!==null)return r();server.once('exit',r);server.kill();});fs.rmSync(root,{recursive:true,force:true,maxRetries:10,retryDelay:100});}};
}

(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'}),site=await sandbox();try{
 // ---- the radio status box, JavaScript off
 {const context=await browser.newContext({locale:'zh-CN',javaScriptEnabled:false});
  const first=await context.request.get(site.base+'/widgets/on_air/BA1TEST');
  assert.equal(first.status(),200);assert.equal(first.headers()['x-frame-options'],undefined);assert.match(first.headers()['content-security-policy'],/frame-ancestors \*;/);
  assert.ok(!/<script/i.test(await first.text()),'No script in the box');
  // [frame width, text size, theme, only the latest radio]
  for(const [width,text,theme,latest] of [[320,'s','dark',true],[400,'m','light',true],[1000,'m','dark',true],[640,'l','dark',true],[1000,'l','light',true],[640,'m','dark',false],[1000,'s','light',false]]){
   site.fixture({options:{only_latest:latest,show_power:!latest}});
   const height=radioHeight(text,latest?1:2),page=await context.newPage();await page.setViewportSize({width,height});
   await page.goto(`${site.base}/widgets/on_air/BA1TEST?${theme==='light'?'theme=light&':''}size=${text}`);
   assert.equal(await page.getAttribute('body','data-state'),'on');assert.equal(await page.getAttribute('html','data-theme'),theme);assert.equal(await page.getAttribute('html','class'),'size-'+text);
   assert.equal(await page.locator('#radioList li').count(),latest?1:2);
   assert.match(await page.textContent('#radioStatus'),/ON AIR · 在线/);assert.match(await page.textContent('#radioUpdated'),/Updated 2 min ago/);
   const fit=await page.evaluate(()=>({h:document.documentElement.scrollHeight,w:document.documentElement.scrollWidth,iw:innerWidth,
    name:(n=>n?n.scrollWidth>n.clientWidth&&getComputedStyle(n).textOverflow==='ellipsis':null)(document.querySelector('.name'))}));
   assert.ok(fit.h<=height&&fit.w<=fit.iw,`Fits ${width}×${height} (${text}, ${latest?'one radio':'two radios'}): ${JSON.stringify(fit)}`);
   if(width<=400)assert.equal(fit.name,true,'A long radio name is shortened, not wrapped');
   await page.screenshot({path:path.join(os.tmpdir(),`qsl-widget-radio-${width}-${text}-${theme}-${latest?1:2}.png`)});await page.close();
  }
  // off air (the newest radio is 5 hours old), with and without the last time seen
  site.fixture({radios:[{radio:'FT-991A',frequency:7030000,mode:'CW',ago:5*3600+60}]});
  {const page=await context.newPage();await page.setViewportSize({width:600,height:radioHeight('m',1)});await page.goto(site.base+'/widgets/on_air/BA1TEST');
   assert.equal(await page.getAttribute('body','data-state'),'off');assert.match(await page.textContent('#radioStatus'),/OFF AIR · 离线/);
   assert.match(await page.textContent('#radioUpdated'),/Last seen 5 h ago .* 上次在线：5 小时前/);assert.equal(await page.locator('#radioList').count(),0);
   await page.screenshot({path:path.join(os.tmpdir(),'qsl-widget-radio-off.png')});
   site.fixture({options:{last_seen:false},radios:[]});await page.reload();assert.match(await page.textContent('#radioUpdated'),/Not on the air right now/);await page.close();}
  // closed and unavailable
  site.fixture({enabled:false});const closed=await context.request.get(site.base+'/widgets/on_air/BA1TEST');
  assert.equal(closed.status(),404);assert.equal(closed.headers()['cache-control'],'no-store');assert.match(await closed.text(),/id="radioClosed"/);
  site.fixture({error:true});const broken=await context.request.get(site.base+'/widgets/on_air/BA1TEST');
  assert.equal(broken.status(),503);assert.match(await broken.text(),/data-state="unavailable"/);
  await context.close();}

 // ---- Settings → 控件 (mocked API)
 const fresh=()=>({widgets:{
   qcr:{enabled:true,embed:{theme:'dark',size:'m',width:0,height:240}},
   log:{enabled:false,embed:{theme:'dark',size:'m',width:0,height:610,qso_count:10}},
   radio:{enabled:false,embed:{theme:'dark',size:'m',width:0,height:165,text:'m'},options:{timeout_min:30,show_name:true,only_latest:true,last_seen:true,show_power:false}}},
  station:'BA1TEST',tenant:null,configured:true,wavelog:true,log_allowed:false,public_log:{enabled:0,show_time:0,search_enabled:1,recent_count:25},
  radio:{ok:true,error:'',now:2000000000,radios:[
   {radio:'IC-7300',frequency:14074000,frequency_rx:null,mode:'FT8',mode_rx:'',power:100,prop_mode:'',sat_name:'',seen:2000000000-120},
   {radio:'IC-9700',frequency:435640000,frequency_rx:145935000,mode:'USB',mode_rx:'LSB',power:null,prop_mode:'SAT',sat_name:'RS-44',seen:2000000000-7200}]}});
 async function open(width,theme,data=fresh()){
  const context=await browser.newContext({locale:'zh-CN',viewport:{width,height:1000},permissions:['clipboard-read','clipboard-write']});
  const page=await context.newPage(),errors=[],puts=[],state={data,fail:''};page.on('pageerror',e=>errors.push(e.message));
  await page.addInitScript(theme=>{sessionStorage.setItem('qsl_admin_token','fixture');localStorage.setItem('qsl_theme',theme);},theme);
  await page.route(url=>url.pathname.startsWith('/widgets/')||url.pathname==='/widget',r=>r.fulfill({contentType:'text/html',body:'<!doctype html><p>preview</p>'}));
  await page.route(url=>url.pathname.includes('/api/'),r=>{const url=new URL(r.request().url()),name=url.pathname.split('/').pop(),json=d=>r.fulfill({json:{data:d}});
   if(name==='site.php')return json({site_name:'T',account_login:true,authenticated:true,wavelog_available:true,requests_available:true});
   if(name==='widget-settings.php'){
    if(r.request().method()==='PUT'){const body=r.request().postDataJSON();puts.push(body);
     if(state.fail){const error=state.fail;state.fail='';return r.fulfill({status:422,json:{error}});}
     state.data.widgets=JSON.parse(JSON.stringify(body));}
    return json(state.data);}
   return json({});});
  await page.goto(`${base}/account#tab-widgets`);await page.waitForSelector('#widgetRadioCard');
  return {context,page,errors,puts,state};
 }
 const code=(page,name)=>page.inputValue(`#widget${name}Code`);
 {const {context,page,errors,puts,state}=await open(1280,'light');
  assert.equal(await page.getAttribute('#tab-widgets-button','aria-selected'),'true');
  for(const card of ['Radio','Qcr','Log'])assert.equal(await page.locator(`#widget${card}Card`).count(),1);
  // radios as read now: on air within the limit, off air beyond it
  const current=await page.textContent('#widgetRadioCurrent');
  assert.match(current,/IC-7300 · 14\.074 MHz · FT8\s*在线 · 2 分钟前/);assert.match(current,/IC-9700 · TX 435\.640 \/ RX 145\.935 MHz · USB · SAT RS-44\s*离线 · 2 小时前/);
  // defaults: medium, dark, full width
  assert.equal(await page.inputValue('#widgetRadioUrl'),`${base}/widgets/on_air/BA1TEST`);
  assert.equal(await code(page,'Radio'),`<iframe src="${base}/widgets/on_air/BA1TEST" width="100%" height="${radioHeight('m',1)}" frameborder="0" scrolling="no"></iframe>`);
  assert.equal(await code(page,'Qcr'),`<iframe class="oqrs-iframe" name="iframe" scrolling="no" src="${base}/widgets/qcr/BA1TEST" width="100%" height="240" frameborder="0"></iframe>`,'Request box code as before');
  assert.equal(await code(page,'Log'),`<iframe src="${base}/widgets/log/BA1TEST?qso_count=10" width="100%" height="610" frameborder="0" scrolling="auto"></iframe>`,'Log box code as before');
  assert.equal(await page.getAttribute('#widgetRadioPreview','src'),`${base}/widgets/on_air/BA1TEST`);
  assert.deepEqual(await page.$eval('#widgetRadioPreview',f=>[f.style.width,f.style.height]),['100%',radioHeight('m',1)+'px']);
  assert.equal(await page.getAttribute('#widgetRadioOpen','href'),`${base}/widgets/on_air/BA1TEST`);
  // sizes and theme change link, code and preview at once
  await page.selectOption('#widgetRadioSize','s');await page.selectOption('#widgetRadioTheme','light');
  assert.equal(await page.inputValue('#widgetRadioUrl'),`${base}/widgets/on_air/BA1TEST?theme=light&size=s`);
  assert.match(await code(page,'Radio'),new RegExp(`width="320" height="${radioHeight('s',1)}"`));
  assert.deepEqual(await page.$eval('#widgetRadioPreview',f=>[f.style.width,f.style.height]),['320px',radioHeight('s',1)+'px']);
  await page.selectOption('#widgetRadioSize','l');assert.match(await code(page,'Radio'),new RegExp(`size=l" width="100%" height="${radioHeight('l',1)}"`));
  // custom starts from the size that was showing
  await page.selectOption('#widgetRadioSize','custom');
  assert.equal(await page.inputValue('#widgetRadioWidth'),'');assert.equal(await page.inputValue('#widgetRadioHeight'),String(radioHeight('l',1)));assert.equal(await page.inputValue('#widgetRadioText'),'l');
  await page.fill('#widgetRadioWidth','500');await page.fill('#widgetRadioHeight','220');
  assert.match(await code(page,'Radio'),/size=l" width="500" height="220"/);
  await page.click('#widgetRadioLatest');assert.match(await page.textContent('#widgetRadioCard'),new RegExp(`建议 ${radioHeight('l',2)} 像素`));
  // copy link and code
  await page.click('#widgetRadioCopyUrl');assert.equal(await page.evaluate(()=>navigator.clipboard.readText()),await page.inputValue('#widgetRadioUrl'));
  await page.click('#widgetRadioCopyCode');assert.equal(await page.evaluate(()=>navigator.clipboard.readText()),await code(page,'Radio'));
  // an unsaved change on another card stays out of this card's save
  await page.selectOption('#widgetQcrTheme','light');
  await page.click('#widgetRadioEnabled');await page.click('#widgetRadioForm button[type=submit]');
  await page.waitForFunction(()=>document.getElementById('widgetRadioStatus')?.textContent.includes('控件设置已保存'));
  const body=puts.at(-1);
  assert.deepEqual(body.radio,{enabled:true,embed:{theme:'light',size:'custom',width:500,height:220,text:'l'},options:{timeout_min:30,show_name:true,only_latest:false,last_seen:true,show_power:false}});
  assert.deepEqual(body.qcr,fresh().widgets.qcr,'Request box sent as saved');assert.deepEqual(body.log,fresh().widgets.log);
  assert.equal(await page.inputValue('#widgetQcrTheme'),'light','The unsaved change is kept');
  // a refused save says why, on that card
  state.fail='在线判定时间须为 5–1440 分钟。';await page.click('#widgetRadioForm button[type=submit]');
  await page.waitForFunction(()=>document.getElementById('widgetRadioStatus')?.dataset.error==='true');
  assert.match(await page.textContent('#widgetRadioStatus'),/在线判定时间须为 5–1440 分钟/);
  // the log box: locked while public logs are not allowed; sizes set the QSO count and the height
  assert.ok(await page.locator('#widgetLogEnabled').isDisabled());assert.match(await page.textContent('#widgetLogNotAllowed'),/系统管理员尚未允许公开日志/);
  assert.equal(await page.textContent('#widgetLogPage'),'公开日志页面：未开放');
  await page.selectOption('#widgetLogSize','s');assert.match(await code(page,'Log'),/qso_count=5" width="100%" height="455"/);
  await page.selectOption('#widgetLogSize','custom');await page.selectOption('#widgetLogRows','25');
  assert.match(await code(page,'Log'),/qso_count=25" width="100%" height="455"/);assert.match(await page.textContent('#widgetLogCard'),/建议 1075 像素/);
  await page.selectOption('#widgetQcrSize','s');assert.match(await code(page,'Qcr'),/src="[^"]+\/widgets\/qcr\/BA1TEST\?theme=light" width="480" height="210"/);
  await page.screenshot({path:path.join(os.tmpdir(),'qsl-widgets-settings-1280-light.png'),fullPage:true});
  assert.deepEqual(await page.evaluate(()=>{const ids=[...document.querySelectorAll('[id]')].map(e=>e.id);return [...new Set(ids.filter((id,n)=>ids.indexOf(id)!==n))];}),[],'No duplicate ids');
  // the link from 站点 opens this tab
  await page.click('#tab-site-button');await page.click('#qrzWidgetLink');await page.waitForFunction(()=>document.getElementById('tab-widgets-button')?.getAttribute('aria-selected')==='true');
  assert.deepEqual(errors,[]);await context.close();}
 // no station call sign: no links for the radio and log boxes, the request box falls back to /widget
 {const data=fresh();data.station='';const {context,page,errors}=await open(1280,'dark',data);
  await page.waitForSelector('#widgetRadioNoStation');assert.equal(await page.locator('#widgetLogNoStation').count(),1);
  assert.equal(await page.inputValue('#widgetQcrUrl'),`${base}/widget`);assert.deepEqual(errors,[]);await context.close();}
 // both themes at phone widths: no sideways scrolling
 for(const [width,theme] of [[1280,'dark'],[390,'light'],[390,'dark'],[320,'dark']]){
  const {context,page,errors}=await open(width,theme);
  assert.equal(await page.evaluate(()=>document.documentElement.dataset.theme),theme);
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),`No sideways scrolling at ${width} (${theme})`);
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-widgets-settings-${width}-${theme}.png`),fullPage:true});
  assert.deepEqual(errors,[]);await context.close();
 }
 console.log('PASS: widgets — radio status box without scripts (fits the suggested height at small / medium / large, long names shortened, on / off air, last seen, closed, unavailable); Settings → 控件: three cards, current radios, size / theme / custom size update link, code and preview, copy, each card saves only its own widget, refused saves explained, log box locked while not allowed, no station, link from 站点, both themes at 1280 / 390 / 320 px, no duplicate ids');
 console.log(`Screenshots: ${os.tmpdir()}\\qsl-widget-radio-*.png, qsl-widgets-settings-*.png`);
}finally{await browser.close();await site.stop();}})().catch(e=>{console.error(e);process.exit(1);});
