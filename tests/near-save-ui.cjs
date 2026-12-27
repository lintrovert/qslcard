const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
// The save beside a changed item (NearSave.vue) in 用户设置 and 系统设置, with mocked answers that remember what was
// saved: it appears only once the value differs and goes again when it is put back or saved; it sends the saved values
// with only that item changed; everything else typed stays; Enter does the same; wrong values are not sent; a refusal
// is shown and nothing typed is lost; items that belong together go together; the page's own save still sends
// everything. 1280 / 390 / 320 px, light and dark, no sideways scrolling.
const base='http://127.0.0.1:8090';
const copy=value=>JSON.parse(JSON.stringify(value));
const langs=['zh','en','ja','fr','ru'];
const template=()=>({enabled:true,bilingual:false,...Object.fromEntries(langs.flatMap(l=>[['subject_'+l,'S '+l],['body_'+l,'B '+l]]))});
const fresh=()=>({
  'appearance.php':{copyright_text:'Fixture',icp_number:'ICP 1',police_number:'',police_url:''},
  'public-log-settings.php':{allowed:true,enabled:true,show_time:false,search_enabled:true,map_enabled:true,recent_count:25,station:'BA1TEST'},
  'request-options.php':{eqsl_enabled:true,eqsl_notices:Object.fromEntries(langs.map(l=>[l,'N '+l])),eyeball_requires_card:true},
  'tracking.php':{provider:'none',interval_hours:12,key_17track:false,key_kuaidi100:false,public_tracking:false,auto_query:false},
  'map-settings.php':{map_type:'xyz',tile_url:'https://tile.openstreetmap.org/{z}/{x}/{y}.png',origin_grid:'PM95',attribution:'OSM',show_labels:0,overrides:{qso:null,dxcc:null,cards:null}},
  'mail-settings.php':{provider:'custom',auth_type:'password',oauth:{available:[],account:null,apps:{google:{client_id:'',secret_set:false},microsoft:{client_id:'',secret_set:false}},redirect_uri:'https://qsl.example.test/api/mail-oauth.php'},enabled:true,transport:'smtp',host:'smtp.example.test',port:587,encryption:'tls',auth:true,username:'station@example.test',from_address:'station@example.test',from_name:'Station',reply_to:'',timeout:15,password_set:true},
  'notification-settings.php':{settings:template(),defaults:template(),mail_ready:true,from_address:'station@example.test'},
  'platform.php':{is_admin:true,can_invite:true,registration_open:1,invites_enabled:1,invite_days:7,default_quota_mb:200,features:{},users:[],invites:[]},
  'widget-settings.php':{widgets:{qcr:{enabled:true,embed:{theme:'dark',size:'m',width:0,height:240}},log:{enabled:false,embed:{theme:'dark',size:'m',width:0,height:610,qso_count:10}}},
    station:'BA1TEST',tenant:null,configured:true,log:true,log_allowed:true,public_log:{enabled:1,show_time:0,search_enabled:1,recent_count:25}},
});
const store={   // how each PUT / POST changes what is saved
  'tracking.php':(s,b)=>Object.assign(s,{provider:b.provider,interval_hours:b.interval_hours,public_tracking:b.public_tracking,auto_query:b.auto_query,key_17track:s.key_17track||!!b['17track_key']}),
  'map-settings.php':(s,b)=>Object.assign(s,{...b,show_labels:b.show_labels?1:0}),
  'notification-settings.php':(s,b)=>Object.assign(s.settings,b),
  'platform.php':(s,b)=>Object.assign(s,b.action==='quota_default'?{default_quota_mb:b.mb}:b.action==='invite_policy'?{invite_days:b.days}:{}),
  'widget-settings.php':(s,b)=>{s.widgets=copy(b);},
};
async function open(browser,address,{width=1280,theme='light'}={}){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:1000}}),errors=[],state={data:fresh(),writes:[],refuse:''};
  await page.addInitScript(t=>{localStorage.setItem('qsl_theme',t);sessionStorage.setItem('qsl_admin_token','fixture');},theme);
  page.on('pageerror',e=>errors.push(e.message));
  await page.route(url=>url.pathname.startsWith('/widgets/')||url.pathname==='/widget',r=>r.fulfill({contentType:'text/html',body:'<!doctype html><p>preview</p>'}));
  await page.route(url=>url.pathname.includes('/api/'),r=>{
    const name=new URL(r.request().url()).pathname.split('/').pop(),method=r.request().method();
    if(name==='site.php')return r.fulfill({json:{data:{site_name:'Test',account_login:true,log_available:true,requests_available:true}}});
    const own=state.data[name];if(!own)return r.fulfill({status:403,json:{error:'模拟：此处不需要'}});
    if(method!=='GET'){const body=r.request().postDataJSON();state.writes.push(body);
      if(state.refuse){const error=state.refuse;state.refuse='';return r.fulfill({status:422,json:{error}});}
      (store[name]||Object.assign)(own,body);}
    return r.fulfill({json:{data:own}});
  });
  await page.goto(base+address);
  const near=label=>page.getByRole('button',{name:'保存：'+label,exact:true});
  const saved=async action=>{const n=state.writes.length;await action();for(let i=0;i<100&&state.writes.length===n;i++)await page.waitForTimeout(30);assert.equal(state.writes.length,n+1,'One request');await page.waitForTimeout(150);return state.writes.at(-1);};
  const done=async()=>{assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'No sideways scrolling at '+width);assert.deepEqual(errors,[]);await page.close();};
  return {page,state,near,saved,done};
}
const ready=(page,selector)=>page.waitForFunction(s=>{const e=document.querySelector(s);return e&&!e.disabled&&!e.closest('fieldset:disabled');},selector);
const shot=(page,name)=>page.screenshot({path:path.join(os.tmpdir(),`qsl-near-save-${name}.png`),fullPage:true});

const checks={
  // ---- text fields: the footer
  async footer(browser,options,tag){
    const {page,state,near,saved,done}=await open(browser,'/system#tab-features',options);
    await ready(page,'#copyrightText');await page.waitForFunction(()=>document.getElementById('copyrightText').value==='Fixture');
    assert.equal(await page.locator('.near-save').count(),0,'Nothing changed, no button');
    await page.fill('#copyrightText','New owner');await near('版权声明').waitFor();
    await page.fill('#copyrightText','Fixture');assert.equal(await near('版权声明').count(),0,'Put back: the button goes');
    await page.fill('#copyrightText','New owner');await page.fill('#icpNumber','ICP 2');
    // beside the field, not below the form
    const [field,button]=[await page.locator('#copyrightText').boundingBox(),await near('版权声明').boundingBox()];
    assert.ok(Math.abs((field.y+field.height)-(button.y+button.height))<=2&&button.x>=field.x+field.width,'Right beside the field');
    await page.locator('#appearanceForm').scrollIntoViewIfNeeded();await shot(page,'footer-'+tag);
    assert.deepEqual(await saved(()=>near('版权声明').click()),{copyright_text:'New owner',icp_number:'ICP 1',police_number:'',police_url:''},'Only this item');
    assert.equal(await near('版权声明').count(),0);assert.equal(await page.inputValue('#icpNumber'),'ICP 2','The other one stays as typed');assert.equal(await near('ICP备案号').count(),1);
    await page.getByText('已保存',{exact:true}).first().waitFor();
    // Enter in the field saves only this field, and the focus stays
    await page.fill('#policeNumber','P 1');const enter=await saved(()=>page.press('#policeNumber','Enter'));
    assert.equal(enter.police_number,'P 1');assert.equal(enter.icp_number,'ICP 1');assert.equal(await page.evaluate(()=>document.activeElement.id),'policeNumber');
    // a wrong value is not sent
    await page.fill('#policeUrl','not an address');const n=state.writes.length;await near('公安备案链接').click();await page.waitForTimeout(200);assert.equal(state.writes.length,n,'Checked first');
    await page.fill('#policeUrl','https://example.test/');state.refuse='公安备案链接无效。';
    await saved(()=>near('公安备案链接').click());await page.getByText('公安备案链接无效。').first().waitFor();
    assert.equal(await page.inputValue('#policeUrl'),'https://example.test/','A refusal loses nothing');assert.equal(await near('公安备案链接').count(),1);
    // the page's own save sends everything
    assert.deepEqual(await saved(()=>page.click('#appearanceForm button[type=submit]')),{copyright_text:'New owner',icp_number:'ICP 2',police_number:'P 1',police_url:'https://example.test/'});
    assert.equal(await page.locator('#appearanceForm .near-save').count(),0);
    await done();
  },
  // ---- one language of a notice, a switch, the public log
  async site(browser,options,tag){
    const {page,near,saved,done}=await open(browser,'/account#tab-site',options);await ready(page,'#eqslNoticeText');
    await page.fill('#eqslNoticeText','Changed');await page.click('#eyeballRequiresCard');await shot(page,'site-'+tag);
    const notice=await saved(()=>near('收到对方 Eyeball 卡后再寄出').click());assert.equal(notice.eyeball_requires_card,false);assert.equal(notice.eqsl_notices.zh,'N zh');
    assert.equal(await page.inputValue('#eqslNoticeText'),'Changed');
    // the public log: a switch and a number
    await page.click('#publicLogTime');const log=await saved(()=>near('显示通联时间（时:分）').click());assert.equal(log.show_time,true);assert.equal(log.recent_count,25);
    await done();
  },
  // ---- a service goes with the key typed for it; the map address with its type
  async services(browser,options,tag){
    {const {page,near,saved,done}=await open(browser,'/account#tab-services',options);
     await ready(page,'#trackingProvider');await page.click('#trackingPublic');
     const open_=await saved(()=>near('向访客开放物流查询').click());assert.equal(open_.public_tracking,true);assert.equal(open_.provider,'none');
     await shot(page,'services-'+tag);await done();}
    {const {page,near,saved,done}=await open(browser,'/account#tab-maps',options);
     await ready(page,'#mapTileUrl');await page.fill('#mapAttribution','Mine');await page.fill('#mapTileUrl','https://tiles.example.test/{z}/{x}/{y}.png');
     await shot(page,'maps-'+tag);
     const map=await saved(()=>page.press('#mapTileUrl','Enter'));assert.equal(map.tile_url,'https://tiles.example.test/{z}/{x}/{y}.png');assert.equal(map.attribution,'OSM');assert.deepEqual(map.overrides,{qso:null,dxcc:null,cards:null});
     assert.equal(await page.inputValue('#mapAttribution'),'Mine');
     const all=await saved(()=>page.click('#mapSettingsForm button[type=submit]'));assert.equal(all.attribution,'Mine');
     await done();}
  },
  // ---- the mail server: the name alone; server, account and password as one
  async mail(browser,options,tag){
    const {page,near,saved,done}=await open(browser,'/system#tab-mail',options);
    await ready(page,'#mailFromName');await page.fill('#mailFromName','New name');await page.fill('#mailHost','smtp.new.test');await page.fill('#mailPassword','fixture-word');
    const name=await saved(()=>near('发件人名称').click());assert.equal(name.from_name,'New name');assert.equal(name.host,'smtp.example.test','The server typed is not part of it');assert.equal(name.password,'');
    assert.equal(await page.inputValue('#mailHost'),'smtp.new.test');assert.equal(await page.inputValue('#mailPassword'),'fixture-word');
    await shot(page,'mail-'+tag);
    const server=await saved(()=>page.press('#mailHost','Enter'));assert.equal(server.host,'smtp.new.test');assert.equal(server.password,'fixture-word','Server and password go together');
    assert.equal(await page.locator('#mailServerForm .near-save').count(),0);
    await done();
  },
  // ---- mail templates: one text, then the whole template
  async templates(browser,options,tag){
    const {page,near,saved,done}=await open(browser,'/notifications?kind=shipping',options);
    await ready(page,'#subject_zh');await page.fill('#subject_zh','Subject 2');await page.fill('#body_en','Body 2');await page.check('#notificationBilingual');
    await shot(page,'templates-'+tag);
    const one=await saved(()=>page.press('#subject_zh','Enter'));assert.equal(one.subject_zh,'Subject 2');assert.equal(one.body_en,'B en');assert.equal(one.bilingual,false);
    assert.equal(await page.inputValue('#body_en'),'Body 2');assert.equal(await page.isChecked('#notificationBilingual'),true);
    const both=await saved(()=>near('附上双语').click());assert.equal(both.bilingual,true);assert.equal(both.body_en,'B en');
    const all=await saved(()=>page.click('#notificationSave'));assert.equal(all.body_en,'Body 2');assert.equal(await page.locator('.near-save').count(),0);
    await done();
  },
  // ---- widgets: a switch, the theme, and the size with what it stands for
  async widgets(browser,options,tag){
    const {page,near,saved,done}=await open(browser,'/account#tab-widgets',options);
    await page.waitForSelector('#widgetLogCard');const card=page.locator('#widgetLogCard');const beside=label=>card.getByRole('button',{name:'保存：'+label,exact:true});
    await page.click('#widgetLogEnabled');await page.selectOption('#widgetLogTheme','light');await page.selectOption('#widgetLogSize','l');
    await shot(page,'widgets-'+tag);
    const theme=await saved(()=>beside('外观').click());assert.equal(theme.log.embed.theme,'light');assert.equal(theme.log.enabled,false);assert.equal(theme.log.embed.size,'m');
    const size=await saved(()=>beside('大小').click());assert.equal(size.log.embed.size,'l');assert.equal(size.log.embed.qso_count,20);assert.ok(size.log.embed.height>610);assert.equal(size.log.enabled,false);
    const on=await saved(()=>beside('启用此控件').click());assert.equal(on.log.enabled,true);assert.equal(on.log.embed.size,'l');assert.deepEqual(on.qcr,fresh()['widget-settings.php'].widgets.qcr);
    await done();
  },
  // ---- 系统设置: the default quota and the days of an invite code
  async platform(browser,options){
    const {page,near,saved,done}=await open(browser,'/system#tab-features',options);
    await ready(page,'#defaultQuota');await page.waitForFunction(()=>document.getElementById('defaultQuota').value==='200');
    await page.fill('#defaultQuota','300');assert.deepEqual(await saved(()=>near('成员默认配额（MB，0 表示不限）').click()),{action:'quota_default',mb:300});
    assert.equal(await page.inputValue('#defaultQuota'),'300');assert.equal(await page.locator('.near-save').count(),0);
    await done();
  },
};
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
  for(const [width,theme] of [[1280,'light'],[390,'dark'],[320,'light']]){
    const failed=(await Promise.all(Object.entries(checks).map(([name,check])=>check(browser,{width,theme},`${width}-${theme}`).then(()=>null,error=>`${name} ${width} ${theme}: ${error.stack}`)))).filter(Boolean);
    if(failed.length)throw new Error(failed.join('\n\n'));
  }
  console.log('PASS near save: appears beside a changed item, saves only it, keeps the rest, checks, refusals, groups, whole save, phones and dark');
}finally{await browser.close();}})().catch(error=>{console.error(error);process.exitCode=1;});
