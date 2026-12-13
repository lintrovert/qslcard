// Operation log retention and archives (mocked APIs): 用户设置 → 数据 → 业务操作记录 and 系统设置 → 操作记录.
// Loaded only when the log card opens; keep-forever default; a custom period outside 30–3650 is refused before any
// request; saving sends the period, reports what moved, lists the archived months and reloads the live log; a month's
// 查看 reads back that UTC month with the card's filters, 加载更早记录 pages with the cursor, a filter change re-reads,
// archived text never renders as HTML; 下载 CSV fetches the whole range (no filters) and saves the file; a reversed
// range and a server error are explained. The platform card shows a stored custom period and names in archived rows.
// 1280 / 390 / 320 px, light and dark; no sideways scrolling, no duplicate ids, no page errors.
const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
const base='http://127.0.0.1:8090';
const businessActions={card_update:'编辑寄送记录',settings_audit:'修改操作记录保留期',audit_archive:'操作记录移入归档'};
const platformActions={create:'管理员创建账号',audit_retention:'修改操作记录保留期',audit_archive:'操作记录移入归档'};
const months=[{period:'2024-03',count:1,first_at:'2024-03-01T00:00:00Z',last_at:'2024-03-01T00:00:00Z',bytes:310},{period:'2024-02',count:2,first_at:'2024-02-03T04:05:06Z',last_at:'2024-02-20T10:00:00Z',bytes:2*1048576+5}];

const checks=async(page,label)=>{
  assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true,label+': no sideways scrolling');
  const ids=await page.locator('[id]').evaluateAll(els=>els.map(e=>e.id));assert.equal(new Set(ids).size,ids.length,label+': no duplicate ids');
};
const text=(page,id,part)=>page.waitForFunction(([id,part])=>document.getElementById(id)?.textContent.includes(part),[id,part]);

async function open(browser,{width,theme,log}){
  const page=await browser.newPage({locale:'zh-CN',viewport:{width,height:1000},colorScheme:theme,acceptDownloads:true});
  const errors=[],calls=[],state={days:log==='platform'?400:0,archives:log==='platform'?[months[1]]:[],lastRun:log==='platform'?'2026-12-12T03:00:00Z':null,lastMoved:log==='platform'?2:0,failRead:false,liveReads:0};
  page.on('pageerror',e=>errors.push(e.message));
  await page.addInitScript(theme=>{localStorage.setItem('qsl_theme',theme);localStorage.setItem('qsl_language','zh');sessionStorage.setItem('qsl_admin_token','test-token');},theme);
  const user={id:'a'.repeat(32),username:'member_a',callsign:'BG5TEST',status:'active',permissions:{cards:true},can_invite:0};
  await page.route('**/api/**',route=>{
    const req=route.request(),url=new URL(req.url()),name=url.pathname.split('/').pop();
    if(name==='site.php')return route.fulfill({json:{data:{site_name:'Test',account_login:false}}});
    if(name==='account.php')return route.fulfill({json:{data:{username:'Test',station_grid:'OM89XP',credentials_editable:true}}});
    if(name==='business-audit.php'){state.liveReads++;return route.fulfill({json:{data:{items:[{id:'90',actor:'Test',entity:'card',entity_id:'3',action:'card_update',details:{fields:['address']},created_at:'2026-12-10T08:00:00Z'}],next_before:null,actions:businessActions}}});}
    if(name==='platform-audit.php'){state.liveReads++;return route.fulfill({json:{data:{items:[],next_before:null,actions:platformActions}}});}
    if(name==='platform.php')return route.fulfill({json:{data:{is_admin:true,can_invite:true,registration_open:0,invites_enabled:1,invite_days:7,features:{cards:'寄送记录'},users:[user],invites:[]}}});
    if(name==='audit-archive.php'){
      assert.equal(req.headers()['x-admin-token'],'test-token');
      if(req.method()==='PUT'){
        const body=req.postDataJSON();calls.push(['PUT',body]);
        state.days=body.retention_days;state.archives=months;state.lastRun='2026-12-13T09:30:00Z';state.lastMoved=3;
        return route.fulfill({json:{data:{log,retention_days:state.days,last_run_at:state.lastRun,last_moved:3,archives:state.archives,moved:3}}});
      }
      const q=Object.fromEntries(url.searchParams);calls.push(['GET',q]);
      assert.equal(q.log,log);
      if(!q.from)return route.fulfill({json:{data:{log,retention_days:state.days,last_run_at:state.lastRun,last_moved:state.lastMoved,archives:state.archives,moved:0}}});
      if(q.format==='csv')return route.fulfill({headers:{'content-type':'text/csv; charset=utf-8','content-disposition':`attachment; filename="qsl-${log}-log-${q.from}-${q.to}.csv"`},body:'﻿id,time_utc\n1,2024-02-03 04:05:06\n'});
      if(state.failRead)return route.fulfill({status:500,json:{error:'操作记录归档读写失败，请检查本站数据库连接和读写权限。'}});
      if(log==='platform')return route.fulfill({json:{data:{items:[{id:'7',actor:'root',action:'create',target:user.id,target_name:'member_a',target_callsign:'BG5TEST',details:{method:'admin'},created_at:'2024-02-03 04:05:06'}],next_before:null,actions:platformActions}}});
      const items=q.before?[{id:'4',actor:'Test',entity:'card',entity_id:'3',action:'card_update',details:{fields:['sent_date']},created_at:'2024-02-03T04:05:06Z'}]
        :[{id:'5',actor:'<img src=x onerror=alert(1)>',entity:'card',entity_id:'3',action:'card_update',details:{record_no:'QSL-9',fields:['address']},created_at:'2024-02-20T10:00:00Z'}];
      return route.fulfill({json:{data:{items,next_before:q.before?null:'5',actions:businessActions}}});
    }
    return route.fulfill({json:{data:{}}});
  });
  return {page,errors,calls,state};
}

(async()=>{
 const browser=await chromium.launch({headless:true,channel:'chrome'});
 try{
  for(const theme of ['light','dark'])for(const width of [1280,390,320]){
   const shot=name=>path.join(os.tmpdir(),`qsl-audit-archive-${name}-${theme}-${width}.png`),label=`${theme} ${width}`;
   // ---- 用户设置 → 数据: the business log
   {const {page,errors,calls,state}=await open(browser,{width,theme,log:'business'});
    await page.goto(base+'/account#tab-data');await page.locator('#businessAuditDetails').waitFor();
    await page.waitForTimeout(300);assert.equal(calls.length,0,label+': nothing read before the card opens');
    await page.locator('#businessAuditDetails summary').click();
    await text(page,'businessAuditRetentionLast','当前为永久保留');
    assert.equal(await page.locator('#businessAuditRetentionPreset').inputValue(),'0');
    assert.equal(await page.locator('#businessAuditArchiveEmpty').textContent(),'暂无归档。');
    // a custom period outside 30–3650 never leaves the page
    await page.locator('#businessAuditRetentionPreset').selectOption('custom');
    await page.locator('#businessAuditRetentionDays').fill('20');await page.locator('#businessAuditRetentionSave').click();
    await text(page,'businessAuditRetentionStatus','请输入 30–3650 之间的整数天数。');
    assert.equal(await page.locator('#businessAuditRetentionStatus').getAttribute('data-error'),'true');
    assert.equal(calls.filter(c=>c[0]==='PUT').length,0,label+': refused period not sent');
    // one year: saved, moved, months listed, live log reloaded
    const liveBefore=state.liveReads;
    await page.locator('#businessAuditRetentionPreset').selectOption('365');await page.locator('#businessAuditRetentionSave').click();
    await text(page,'businessAuditRetentionStatus','已保存，已将 3 条过期记录移入归档。');
    assert.deepEqual(calls.filter(c=>c[0]==='PUT').map(c=>c[1]),[{log:'business',retention_days:365}]);
    for(let i=0;i<100&&state.liveReads<=liveBefore;i++)await page.waitForTimeout(50);assert.ok(state.liveReads>liveBefore,label+': live log reloaded after the move');
    assert.equal(await page.locator('#businessAuditArchiveMonths li').count(),2);
    const monthsText=await page.locator('#businessAuditArchiveMonths').innerText();
    assert.match(monthsText,/2024-03[\s\S]*1 条 · 0\.3 KB/);assert.match(monthsText,/2024-02[\s\S]*2 条 · 2\.0 MB/);
    await text(page,'businessAuditRetentionLast','上次整理：');
    await checks(page,label+' business');
    // 查看 a month: that UTC month, the card's filter, rows rendered by the card, text only
    await page.locator('#businessAuditEntity').selectOption('card');
    await page.locator('#businessAuditArchiveMonths li').nth(1).getByRole('button',{name:'查看 2024-02 的归档'}).click();
    await page.waitForFunction(()=>document.querySelectorAll('#businessAuditArchiveList > div').length===1);
    let read=calls.filter(c=>c[0]==='GET'&&c[1].from).at(-1)[1];
    assert.deepEqual(read,{log:'business',from:'2024-02-01',to:'2024-02-29',entity:'card'});
    assert.equal(await page.locator('#businessAuditArchiveFrom').inputValue(),'2024-02-01');assert.equal(await page.locator('#businessAuditArchiveTo').inputValue(),'2024-02-29');
    const row=await page.locator('#businessAuditArchiveList').innerText();
    assert.match(row,/编辑寄送记录/);assert.match(row,/QSL-9/);assert.match(row,/修改：地址/);assert.match(row,/<img src=x/);
    assert.equal(await page.locator('#businessAuditArchiveList img').count(),0,label+': archived text never renders as HTML');
    await page.locator('#businessAuditArchiveMore').click();
    await page.waitForFunction(()=>document.querySelectorAll('#businessAuditArchiveList > div').length===2);
    assert.equal(calls.filter(c=>c[0]==='GET'&&c[1].from).at(-1)[1].before,'5');assert.ok(await page.locator('#businessAuditArchiveMore').isHidden());
    // the card's filter changes: the archive view follows
    await page.locator('#businessAuditEntity').selectOption('');
    await page.waitForFunction(()=>document.querySelectorAll('#businessAuditArchiveList > div').length===1);
    read=calls.filter(c=>c[0]==='GET'&&c[1].from).at(-1)[1];assert.equal(read.entity,undefined);assert.equal(read.before,undefined);
    await page.locator('#businessAuditRetention').scrollIntoViewIfNeeded();await page.screenshot({path:shot('business'),fullPage:true});
    // 下载 CSV of a month: the whole range, no filters
    const sent=calls.length;await page.locator('#businessAuditEntity').selectOption('card');
    for(let i=0;i<100&&!calls.slice(sent).some(c=>c[1].entity==='card'&&c[1].from);i++)await page.waitForTimeout(50);
    await page.waitForFunction(()=>!document.getElementById('businessAuditRetention').hasAttribute('aria-busy'));
    const [download]=await Promise.all([page.waitForEvent('download'),page.locator('#businessAuditArchiveMonths li').first().getByRole('button',{name:'下载 2024-03 的归档 CSV'}).click()]);
    assert.equal(download.suggestedFilename(),'qsl-business-log-2024-03-01-2024-03-31.csv');
    read=calls.filter(c=>c[0]==='GET'&&c[1].format==='csv').at(-1)[1];assert.deepEqual(read,{log:'business',from:'2024-03-01',to:'2024-03-31',format:'csv'});
    await text(page,'businessAuditArchiveStatus','已导出 CSV。');
    // a reversed range; a server error
    await page.locator('#businessAuditArchiveFrom').fill('2024-05-01');await page.locator('#businessAuditArchiveTo').fill('2024-04-01');
    const before=calls.length;await page.locator('#businessAuditArchiveRead').click();
    await text(page,'businessAuditArchiveStatus','开始日期不能晚于结束日期。');assert.equal(calls.length,before,label+': reversed range not sent');
    state.failRead=true;await page.locator('#businessAuditArchiveTo').fill('2024-06-01');await page.locator('#businessAuditArchiveRead').click();
    await text(page,'businessAuditArchiveStatus','操作记录归档读写失败');assert.equal(await page.locator('#businessAuditArchiveStatus').getAttribute('data-error'),'true');
    assert.equal(await page.locator('#businessAuditArchiveList > div').count(),0);
    await checks(page,label+' business after');
    assert.deepEqual(errors,[],label+': no page errors');await page.close();}

   // ---- 系统设置 → 操作记录: the platform log (a stored custom period, names in archived rows)
   {const {page,errors,calls}=await open(browser,{width,theme,log:'platform'});
    await page.goto(base+'/system#tab-audit');await page.locator('#platformAudit').waitFor();
    await page.waitForTimeout(300);assert.equal(calls.length,0,label+': platform archive not read before the card opens');
    await page.locator('#platformAudit summary').click();
    await text(page,'platformAuditRetentionLast','移入 2 条');
    assert.equal(await page.locator('#platformAuditRetentionPreset').inputValue(),'custom');assert.equal(await page.locator('#platformAuditRetentionDays').inputValue(),'400');
    await page.locator('#auditUser').selectOption('a'.repeat(32));
    await page.getByRole('button',{name:'查看 2024-02 的归档'}).click();
    await page.waitForFunction(()=>document.querySelectorAll('#platformAuditArchiveList > div').length===1);
    assert.deepEqual(calls.filter(c=>c[0]==='GET'&&c[1].from).at(-1)[1],{log:'platform',from:'2024-02-01',to:'2024-02-29',user:'a'.repeat(32)});
    const row=await page.locator('#platformAuditArchiveList').innerText();
    assert.match(row,/管理员创建账号/);assert.match(row,/2024-02-03 04:05:06 UTC/);assert.match(row,/对象：member_a · BG5TEST/);assert.match(row,/注册方式：管理员创建/);
    await page.locator('#platformAuditRetentionPreset').selectOption('730');await page.locator('#platformAuditRetentionSave').click();
    await text(page,'platformAuditRetentionStatus','已保存，已将 3 条过期记录移入归档。');
    assert.deepEqual(calls.filter(c=>c[0]==='PUT').map(c=>c[1]),[{log:'platform',retention_days:730}]);
    await page.locator('#platformAuditRetentionPreset').selectOption('0');await page.locator('#platformAuditRetentionSave').click();
    await text(page,'platformAuditRetentionStatus','已保存：所有记录都保留在操作记录中。');
    await checks(page,label+' platform');
    await page.locator('#platformAuditRetention').scrollIntoViewIfNeeded();await page.screenshot({path:shot('platform'),fullPage:true});
    assert.deepEqual(errors,[],label+': no page errors');await page.close();}
  }
  console.log('PASS: audit retention UI — lazy load, keep-forever default, refused custom period, save and move with months listed and live log reloaded, month readback with filters and paging, filter change re-reads, text-only rows, CSV download without filters, reversed range and server error, platform custom period and names; 1280/390/320 light and dark');
 }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
