const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'});try{
 for(const width of [1280,390,320]){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:1000}}),errors=[],writes=[];
  page.on('pageerror',e=>errors.push(e.message));page.on('dialog',d=>d.accept(d.type()==='prompt'?'member_a':undefined));
  const data={is_admin:true,can_invite:true,registration_open:0,invites_enabled:1,invite_days:7,features:{cards:'寄送记录',gallery:'图片'},users:[{id:'a'.repeat(32),username:'member_a',callsign:'VR2ABC',status:'active',permissions:{cards:true,gallery:true},can_invite:1}],invites:[{token_hash:'b'.repeat(64),code:'c'.repeat(48),issuer_name:'member_a',issuer_callsign:'VR2ABC',recipient_callsign:'JA1ABC',used_by:'d'.repeat(32),expires_at:'2030-01-01 12:00:00',revoked:0,banned:0,deleted:0}]};
  await page.route('**/api/**',async route=>{let result=data;if(route.request().url().includes('site.php'))result={site_name:'QSL',account_login:false,tenant_id:data.is_admin?null:'a'.repeat(32)};else if(route.request().method()==='POST'){writes.push(route.request().postDataJSON());result={ok:true,code:'e'.repeat(48)};}await route.fulfill({json:{data:result}});});
  // the old address opens 系统设置 → 用户管理; policy and invite codes are in 注册与邀请
  await page.goto('http://127.0.0.1:8090/platform');await page.waitForURL('http://127.0.0.1:8090/system#tab-users');await page.getByText('VR2ABC',{exact:true}).waitFor();
  assert.equal(await page.locator('#inviteList').isVisible(),false);
  await page.click('#tab-registration-button');await page.waitForURL('http://127.0.0.1:8090/system#tab-registration');
  assert.match(await page.locator('#inviteList').textContent(),/JA1ABC/);assert.equal(await page.locator('#platformUsers').isVisible(),false);
  await page.locator('#inviteDays').fill('14');await page.getByRole('button',{name:'保存策略'}).click();await page.waitForFunction(()=>document.getElementById('platformStatus').textContent==='');assert.equal(writes.at(-1).days,14);
  await page.click('#tab-users-button');
  await page.getByRole('button',{name:'长期封禁',exact:true}).click();await page.waitForFunction(()=>document.getElementById('platformStatus').textContent==='');assert.equal(writes.at(-1).action,'ban');
  await page.getByRole('button',{name:'删除账号',exact:true}).click();await page.waitForFunction(()=>document.getElementById('platformStatus').textContent==='');assert.equal(writes.at(-1).confirm_username,'member_a');
  await page.click('#tab-registration-button');
  await page.getByRole('button',{name:'删除邀请码',exact:true}).click();await page.waitForFunction(()=>document.getElementById('platformStatus').textContent==='');assert.equal(writes.at(-1).action,'delete_invite');
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-platform-${width}.png`),fullPage:true});assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth),false);
  // a member: the old address opens their own invite codes in 用户设置
  data.is_admin=false;data.users=[];await page.goto('http://127.0.0.1:8090/platform');await page.waitForURL('http://127.0.0.1:8090/account#tab-invites');await page.locator('#inviteList').waitFor();await page.waitForFunction(()=>document.getElementById('platformStatus')?.textContent==='');assert.equal(await page.locator('#platformAdmin').isVisible(),false);assert.equal(await page.getByRole('button',{name:'封禁邀请码',exact:true}).count(),0);
  await page.goto('http://127.0.0.1:8090/register');await page.locator('[name=callsign]').waitFor();assert.equal(await page.locator('[name=callsign]').isVisible(),true);
  assert.deepEqual(errors,[]);await page.close();
 }console.log('PASS: platform desktop/mobile forms, invite attribution, policy, ban/delete confirmations, role visibility, registration callsign. Mock API only.');
}finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1;});
