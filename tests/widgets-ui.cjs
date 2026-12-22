const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
const base='http://127.0.0.1:8090';
// Settings → 控件 against a mocked API: two cards (QSL request box, QSO log box), sizes / theme / custom size changing
// link, code and preview, copy, each card saving only its own widget, errors, the log box locked while public logs are
// not allowed, no station, the link from 站点, both themes at 1280 / 390 / 320 px, no duplicate ids.

(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 const fresh=()=>({widgets:{
   qcr:{enabled:true,embed:{theme:'dark',size:'m',width:0,height:240}},
   log:{enabled:false,embed:{theme:'dark',size:'m',width:0,height:610,qso_count:10}}},
  station:'BA1TEST',tenant:null,configured:true,log:true,log_allowed:false,public_log:{enabled:0,show_time:0,search_enabled:1,recent_count:25}});
 async function open(width,theme,data=fresh()){
  const context=await browser.newContext({locale:'zh-CN',viewport:{width,height:1000},permissions:['clipboard-read','clipboard-write']});
  const page=await context.newPage(),errors=[],puts=[],state={data,fail:''};page.on('pageerror',e=>errors.push(e.message));
  await page.addInitScript(theme=>{sessionStorage.setItem('qsl_admin_token','fixture');localStorage.setItem('qsl_theme',theme);},theme);
  await page.route(url=>url.pathname.startsWith('/widgets/')||url.pathname==='/widget',r=>r.fulfill({contentType:'text/html',body:'<!doctype html><p>preview</p>'}));
  await page.route(url=>url.pathname.includes('/api/'),r=>{const url=new URL(r.request().url()),name=url.pathname.split('/').pop(),json=d=>r.fulfill({json:{data:d}});
   if(name==='site.php')return json({site_name:'T',account_login:true,authenticated:true,log_available:true,requests_available:true});
   if(name==='widget-settings.php'){
    if(r.request().method()==='PUT'){const body=r.request().postDataJSON();puts.push(body);
     if(state.fail){const error=state.fail;state.fail='';return r.fulfill({status:422,json:{error}});}
     state.data.widgets=JSON.parse(JSON.stringify(body));}
    return json(state.data);}
   return json({});});
  await page.goto(`${base}/account#tab-widgets`);await page.waitForSelector('#widgetQcrCard');
  return {context,page,errors,puts,state};
 }
 const code=(page,name)=>page.inputValue(`#widget${name}Code`);
 {const {context,page,errors,puts,state}=await open(1280,'light');
  assert.equal(await page.getAttribute('#tab-widgets-button','aria-selected'),'true');
  for(const card of ['Qcr','Log'])assert.equal(await page.locator(`#widget${card}Card`).count(),1);
  assert.equal(await page.locator('[id^=widget][id$=Card]').count(),2);
  // defaults: medium, dark, full width
  assert.equal(await page.inputValue('#widgetQcrUrl'),`${base}/widgets/qcr/BA1TEST`);
  assert.equal(await code(page,'Qcr'),`<iframe class="oqrs-iframe" name="iframe" scrolling="no" src="${base}/widgets/qcr/BA1TEST" width="100%" height="240" frameborder="0"></iframe>`,'Request box code as before');
  assert.equal(await code(page,'Log'),`<iframe src="${base}/widgets/log/BA1TEST?qso_count=10" width="100%" height="610" frameborder="0" scrolling="auto"></iframe>`,'Log box code as before');
  assert.equal(await page.getAttribute('#widgetQcrPreview','src'),`${base}/widgets/qcr/BA1TEST`);
  assert.deepEqual(await page.$eval('#widgetQcrPreview',f=>[f.style.width,f.style.height]),['100%','240px']);
  assert.equal(await page.getAttribute('#widgetQcrOpen','href'),`${base}/widgets/qcr/BA1TEST`);
  // sizes and theme change link, code and preview at once
  await page.selectOption('#widgetQcrSize','s');await page.selectOption('#widgetQcrTheme','light');
  assert.equal(await page.inputValue('#widgetQcrUrl'),`${base}/widgets/qcr/BA1TEST?theme=light`);
  assert.match(await code(page,'Qcr'),/theme=light" width="480" height="210"/);
  assert.deepEqual(await page.$eval('#widgetQcrPreview',f=>[f.style.width,f.style.height]),['480px','210px']);
  // custom starts from the size that was showing
  await page.selectOption('#widgetQcrSize','custom');
  assert.equal(await page.inputValue('#widgetQcrWidth'),'480');assert.equal(await page.inputValue('#widgetQcrHeight'),'210');
  await page.fill('#widgetQcrWidth','500');await page.fill('#widgetQcrHeight','220');
  assert.match(await code(page,'Qcr'),/theme=light" width="500" height="220"/);
  // copy link and code
  await page.click('#widgetQcrCopyUrl');assert.equal(await page.evaluate(()=>navigator.clipboard.readText()),await page.inputValue('#widgetQcrUrl'));
  await page.click('#widgetQcrCopyCode');assert.equal(await page.evaluate(()=>navigator.clipboard.readText()),await code(page,'Qcr'));
  // an unsaved change on another card stays out of this card's save
  await page.selectOption('#widgetLogTheme','light');
  await page.click('#widgetQcrEnabled');await page.click('#widgetQcrForm button[type=submit]');
  await page.waitForFunction(()=>document.getElementById('widgetQcrStatus')?.textContent.includes('控件设置已保存'));
  const body=puts.at(-1);
  assert.deepEqual(body.qcr,{enabled:false,embed:{theme:'light',size:'custom',width:500,height:220}});
  assert.deepEqual(body.log,fresh().widgets.log,'Log box sent as saved');assert.deepEqual(Object.keys(body),['qcr','log']);
  assert.equal(await page.inputValue('#widgetLogTheme'),'light','The unsaved change is kept');await page.selectOption('#widgetLogTheme','dark');
  // a refused save says why, on that card
  state.fail='控件高度须为 60–2000 像素。';await page.click('#widgetQcrForm button[type=submit]');
  await page.waitForFunction(()=>document.getElementById('widgetQcrStatus')?.dataset.error==='true');
  assert.match(await page.textContent('#widgetQcrStatus'),/控件高度须为 60–2000 像素/);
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
 // no station call sign: no link for the log box, the request box falls back to /widget
 {const data=fresh();data.station='';const {context,page,errors}=await open(1280,'dark',data);
  await page.waitForSelector('#widgetLogNoStation');
  assert.equal(await page.inputValue('#widgetQcrUrl'),`${base}/widget`);assert.deepEqual(errors,[]);await context.close();}
 // both themes at phone widths: no sideways scrolling
 for(const [width,theme] of [[1280,'dark'],[390,'light'],[390,'dark'],[320,'dark']]){
  const {context,page,errors}=await open(width,theme);
  assert.equal(await page.evaluate(()=>document.documentElement.dataset.theme),theme);
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),`No sideways scrolling at ${width} (${theme})`);
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-widgets-settings-${width}-${theme}.png`),fullPage:true});
  assert.deepEqual(errors,[]);await context.close();
 }
 console.log('PASS: widgets — Settings → 控件: two cards, size / theme / custom size update link, code and preview, copy, each card saves only its own widget, refused saves explained, log box locked while not allowed, no station, link from 站点, both themes at 1280 / 390 / 320 px, no duplicate ids');
 console.log(`Screenshots: ${os.tmpdir()}\\qsl-widgets-settings-*.png`);
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exit(1);});
