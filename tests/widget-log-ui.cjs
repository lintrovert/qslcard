const assert=require('node:assert/strict'),path=require('node:path'),os=require('node:os');
const {chromium}=require('./playwright.cjs');
const fs=require('node:fs'),net=require('node:net'),{spawn}=require('node:child_process');
const project=path.join(__dirname,'..');
// Stand-in data layer (the real queries, switches, privacy and rate limit are checked in tests/public-log-smoke.php):
// 23 QSOs, newest first; JA1AAA worked on two band / mode cells; settings read from fixture.json so the test can
// switch the time of day, the search and the log itself.
const STANDIN=String.raw`<?php
function public_log_station($pdo): string { return 'BA1TEST'; }
function public_log_fixture(): array { return json_decode(file_get_contents(dirname(__DIR__, 2) . '/fixture.json'), true); }
function public_log_settings($pdo): array { $f = public_log_fixture(); return ['enabled' => $f['enabled'], 'show_time' => $f['show_time'], 'search_enabled' => $f['search'], 'map_enabled' => 1, 'recent_count' => 10]; }
function public_log_allowed(): bool { return true; }
function public_log_summary($pdo): array {
    return ['totals' => ['qsos' => 23, 'calls' => 21, 'confirmed' => 4, 'dxcc_worked' => 12, 'dxcc_confirmed' => 3, 'first' => '2025-01-02', 'last' => '2026-03-01'],
        'bands' => [['key' => '20m', 'count' => 14], ['key' => '40m', 'count' => 6], ['key' => '15m', 'count' => 3]],
        'modes' => [['key' => 'FT8', 'count' => 15], ['key' => 'SSB', 'count' => 6], ['key' => 'CW', 'count' => 2]],
        'years' => [['key' => '2025', 'count' => 9], ['key' => '2026', 'count' => 14]]];
}
function public_log_recent($pdo, int $page, int $size, bool $showTime): array {
    $pages = max(1, (int) ceil(23 / $size)); $page = min($page, $pages); $rows = [];
    for ($i = ($page - 1) * $size; $i < min(23, $page * $size); $i++) {
        $rows[] = ['date' => sprintf('2026-03-%02d', 28 - $i), 'time' => $showTime ? sprintf('%02d:%02d', $i, $i) : '', 'call' => $i === 0 ? 'JA1AAA' : sprintf('K%dXY', $i), 'band' => $i % 3 ? '20m' : '40m',
            'mode' => $i % 2 ? 'FT8' : 'SSB', 'rst_sent' => '59', 'rst_rcvd' => $i % 4 ? '57' : '', 'qsl' => ['paper' => [true, $i === 0], 'eqsl' => [false, false], 'lotw' => [true, $i < 3]]];
    }
    return ['rows' => $rows, 'page' => $page, 'pages' => $pages, 'total' => 23, 'size' => $size];
}
function public_log_call($value): ?string { $c = strtoupper(trim((string) $value)); return preg_match('/^(?=.*\d)[A-Z0-9]{1,8}(?:\/[A-Z0-9]{1,4})?$/D', $c) ? $c : null; }
function oqrs_rate_limit($pdo, string $client, string $method, bool $answer = true): bool { return true; }
function public_log_search($pdo, string $call, bool $showTime): array {
    if ($call !== 'JA1AAA') return ['call' => $call, 'qsos' => 0, 'first' => null, 'last' => null, 'cells' => []];
    return ['call' => 'JA1AAA', 'qsos' => 3, 'first' => '2025-05-01', 'last' => '2026-03-28', 'cells' => [
        ['band' => '20m', 'mode' => 'FT8', 'qsos' => 2, 'paper' => false, 'eqsl' => false, 'lotw' => true], ['band' => '40m', 'mode' => 'SSB', 'qsos' => 1, 'paper' => false, 'eqsl' => false, 'lotw' => false]]];
}
`;
async function sandbox(){
 const root=fs.mkdtempSync(path.join(os.tmpdir(),'qsl-widget-log-'));
 for(const rel of ['dev-router.php','backend/lib/http-security.php','public/api/widget-log.php','public/request.html','public/assets/qsl-logo.svg']){
  fs.mkdirSync(path.dirname(path.join(root,rel)),{recursive:true});fs.copyFileSync(path.join(project,rel),path.join(root,rel));}
 fs.writeFileSync(path.join(root,'backend/lib/bootstrap.php'),['<?php','declare(strict_types=1);',
  '// test stand-in: the real security headers, a fixed site config, no database',
  "require_once __DIR__.'/http-security.php';",'qsl_security_headers();',
  "function db() { return null; }","function logbook_allowed(): bool { return true; }",''].join('\n'));
 fs.writeFileSync(path.join(root,'backend/lib/worker.php'),"<?php\nfunction qsl_worker_ensure(bool $force = false): void {}   // no background worker in this test\n");
 fs.writeFileSync(path.join(root,'backend/lib/public-log.php'),STANDIN);
 // the box's own switch (设置 → 控件) stands in as fixture.json's "enabled"
 fs.writeFileSync(path.join(root,'backend/lib/widgets.php'),"<?php\nfunction widget_site_open(string $name): bool { return true; }   // 站点功能: on\nfunction widget_enabled($pdo, string $name): bool { return !empty(public_log_fixture()['enabled']); }\n");
 const fixture=state=>fs.writeFileSync(path.join(root,'fixture.json'),JSON.stringify({enabled:1,show_time:0,search:1,...state}));
 fixture({});
 const port=await new Promise(r=>{const s=net.createServer();s.listen(0,'127.0.0.1',()=>{const p=s.address().port;s.close(()=>r(p));});});
 const server=spawn(process.env.QSL_PHP||'php',['-S','127.0.0.1:'+port,'-t',path.join(root,'public'),path.join(root,'dev-router.php')],{cwd:root,stdio:'ignore'});
 const base='http://127.0.0.1:'+port;
 for(let i=0;i<100;i++){try{if((await fetch(base+'/widgets/log/BA1TEST')).status===200)break;}catch(_){}await new Promise(r=>setTimeout(r,100));}
 return {base,fixture,async stop(){await new Promise(r=>{if(server.exitCode!==null)return r();server.once('exit',r);server.kill();});fs.rmSync(root,{recursive:true,force:true,maxRetries:10,retryDelay:100});}};
}
// Public Log box for QRZ.com biographies (/widgets/log/<CALL>): QRZ runs no scripts, so everything is tested with
// JavaScript switched off — no script in the page, framable by any site; totals and the three panels (two on a
// phone, RST hidden there); no sideways scrolling at phone and desktop widths; the height the Settings card suggests
// (250 + 50 for the search + 31 per row) holds the box at QRZ's width; paging links and the search form answer inside
// the frame and keep theme and size; the request link carries station and call sign; bad input is refused; the time
// of day only when the owner allows it; no search form when switched off; closed → 404 page.
(async()=>{const browser=await chromium.launch({headless:true,channel:'chrome'}),site=await sandbox();try{
 const context=await browser.newContext({locale:'en-US',javaScriptEnabled:false});
 const first=await context.request.get(site.base+'/widgets/log/BA1TEST');
 assert.equal(first.status(),200);assert.equal(first.headers()['x-frame-options'],undefined);
 assert.match(first.headers()['content-security-policy'],/frame-ancestors \*;/);
 assert.ok(!/<script/i.test(await first.text()),'No script in the box');
 assert.equal(first.headers()['cache-control'],'public, max-age=300');

 // layout: [width, theme, rows] — suggested height checked at QRZ's biography width
 for(const [width,theme,rows] of [[760,'dark',10],[760,'light',5],[760,'dark',25],[360,'dark',10]]){
  const page=await context.newPage();await page.setViewportSize({width,height:800});
  await page.goto(`${site.base}/widgets/log/BA1TEST?${theme==='light'?'theme=light&':''}qso_count=${rows}`);
  assert.equal(await page.getAttribute('html','data-theme'),theme);
  assert.equal(await page.textContent('#logStation'),'BA1TEST Logbook / 通联日志');
  assert.match(await page.textContent('#logTotals'),/23\s*QSOs.*21\s*calls.*DXCC\s*12\s*worked.*3\s*confirmed/s);
  assert.equal(await page.locator('#logRecent tbody tr').count(),Math.min(rows,23));
  assert.equal(await page.locator('.panel:visible').count(),width<600?2:3,'Panels at '+width);
  assert.equal(await page.locator('#logRecent th.hide-s').isVisible(),width>=600,'RST column at '+width);
  assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'No sideways scrolling at '+width);
  if(width===760){const h=await page.evaluate(()=>Math.ceil(document.body.getBoundingClientRect().height));assert.ok(h<=250+50+rows*31,`Suggested height holds ${rows} rows: ${h}`);}
  await page.screenshot({path:path.join(os.tmpdir(),`qsl-widget-log-${width}-${theme}-${rows}.png`),fullPage:true});
  await page.close();
 }

 // paging inside the frame keeps theme and size
 const page=await context.newPage();await page.setViewportSize({width:760,height:700});
 await page.goto(site.base+'/widgets/log/BA1TEST?theme=light&qso_count=10');
 assert.equal(await page.locator('#logPrev').count(),0,'No newer page on page 1');
 assert.match(await page.textContent('#logPaging'),/Page 1 \/ 3/);
 await page.click('#logNext');
 let u=new URL(page.url());assert.equal(u.pathname,'/widgets/log/BA1TEST');assert.deepEqual(Object.fromEntries(u.searchParams),{theme:'light',qso_count:'10',page:'2'});
 assert.equal(await page.getAttribute('html','data-theme'),'light');assert.match(await page.textContent('#logPaging'),/Page 2 \/ 3/);
 await page.click('#logNext');assert.equal(await page.locator('#logNext').count(),0,'No older page on the last');
 assert.equal(await page.locator('#logRecent tbody tr').count(),3);
 await page.click('#logPrev');assert.equal(new URL(page.url()).searchParams.get('page'),'2');
 // QSL marks are labelled for screen readers
 assert.equal(await page.locator('#logRecent .qsl').first().getAttribute('aria-label'),'Paper QSL: sent, not received');

 // search inside the frame (GET form, keeps theme and size; lower case accepted)
 await page.fill('#logCall','ja1aaa');await page.press('#logCall','Enter');
 u=new URL(page.url());assert.deepEqual(Object.fromEntries(u.searchParams),{theme:'light',qso_count:'10',call:'ja1aaa'});
 assert.equal(await page.inputValue('#logCall'),'JA1AAA');
 assert.match(await page.textContent('#logSearchResult'),/JA1AAA: 3 QSOs · 2025-05-01 – 2026-03-28/);
 assert.deepEqual(await page.locator('#logSearchResult tbody tr').allInnerTexts(),['20m\tFT8\t2\t✓ LoTW','40m\tSSB\t1\t—']);
 const request=new URL(await page.getAttribute('#logRequest','href'),site.base);
 assert.equal(request.pathname,'/request');assert.deepEqual(Object.fromEntries(request.searchParams),{station:'BA1TEST',callsign:'JA1AAA',theme:'light'});
 assert.equal(await page.getAttribute('#logRequest','target'),'_blank');
 const searched=await context.request.get(page.url());assert.equal(searched.headers()['cache-control'],'no-store','Search answers are not cached');
 await page.fill('#logCall','K9ZZZ');await page.press('#logCall','Enter');
 assert.match(await page.textContent('#logSearchResult'),/K9ZZZ: not in the log/);assert.equal(await page.locator('#logRequest').count(),0);
 await page.fill('#logCall','<b>x');await page.press('#logCall','Enter');
 assert.match(await page.textContent('#logSearchResult.error'),/Not a valid call sign/);assert.equal(await page.locator('b:text("x")').count(),0,'Input escaped');
 await page.screenshot({path:path.join(os.tmpdir(),'qsl-widget-log-search.png'),fullPage:true});

 // owner choices: time of day shown; search switched off
 site.fixture({show_time:1,search:0});await page.goto(site.base+'/widgets/log/BA1TEST?call=JA1AAA');
 assert.equal(await page.locator('#logSearch').count(),0,'No search form');assert.equal(await page.locator('#logSearchResult').count(),0,'No search answer');
 assert.deepEqual(await page.locator('#logRecent thead th').allInnerTexts(),['Date (UTC) / 日期','Time / 时间','Call / 呼号','Band / 波段','Mode / 模式','RST S/R','QSL']);
 assert.equal(await page.textContent('#logRecent tbody tr:first-child td:nth-child(2)'),'00:00');
 // a call sign that is not this site's, and a closed log
 assert.equal((await context.request.get(site.base+'/widgets/log/XX1XX')).status(),404);
 site.fixture({enabled:0});const closed=await context.request.get(site.base+'/widgets/log/BA1TEST');
 assert.equal(closed.status(),404);assert.equal(closed.headers()['cache-control'],'no-store');
 await page.goto(site.base+'/widgets/log/BA1TEST');assert.match(await page.textContent('#logClosed'),/not available/);
 assert.equal(await page.locator('#logRecent').count(),0);
 console.log('PASS: QRZ Public Log box — no script (works in QRZ\'s no-script sandbox), framable by any site, totals and panels (two on a phone, RST hidden), no sideways scrolling, the suggested frame height holds 5 / 10 / 25 rows, paging and search inside the frame keep theme and size, request link with station and call sign, search answers not cached, bad input refused and escaped, time of day only when allowed, no search when switched off, other call signs and closed log → 404.');
}finally{await browser.close();await site.stop();}})().catch(e=>{console.error(e);process.exit(1);});
