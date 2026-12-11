// LogBook page (mocked APIs): local QSOs not yet in Wavelog shown with their badge, edit (only through the editor,
// seconds kept, notes about linked records), add (validation, server refusal shown, queued result), delete with
// confirmation, queued-edit list, statistics (tiles, bars, table view, filter sent), and the exports: CSV (BOM,
// formula guard, signed reports kept), Excel (.xlsx zip with the sheet) and PNG (no names / QTH). Desktop and phone.
const assert = require('node:assert/strict'), fs = require('node:fs');
const {chromium} = require('./playwright.cjs');

const indicators = {paper_image: false, eqsl_image: false, paper_received: false, eqsl_received: false};
const liveRows = () => [
  {id: null, local_id: 7, station_id: 1, call: 'HL1FFF', qso_date: '2026-03-02 09:00:00', band: '15m', mode: 'FT8', sync_state: 'pending_push', receipt_indicators: indicators},
  {id: 1, station_id: 1, call: 'JA1AAA', qso_date: '2026-02-01 10:00:30', band: '20m', mode: 'SSB', card_id: 5, receipt_indicators: indicators},
];
const fields = {station_id: 1, call: 'JA1AAA', time_on: '2026-02-01 10:00:30', band: '20m', freq_hz: 14200000, freq_rx_hz: null, mode: 'SSB', submode: '', rst_sent: '59', rst_rcvd: '57',
  gridsquare: 'PM95', tx_pwr: '100', name: 'Taro', qth: 'Tokyo', comment: '', notes: ''};
const stats = {totals: {qsos: 1234, calls: 900, first: '2020-01-01 00:00:00', last: '2026-03-02 09:00:00', paper_sent: 100, paper_rcvd: 80, eqsl_rcvd: 300, lotw_rcvd: 400, confirmed: 617, local_only: 2, dxcc_worked: 120, dxcc_confirmed: 95},
  bands: [{key: '20m', count: 700}, {key: '40m', count: 534}], modes: [{key: 'FT8', count: 1000}, {key: 'SSB', count: 234}], years: [{key: '2026', count: 1234}],
  months: [{key: '2026-01', count: 600}, {key: '2026-02', count: 634}], hours: [{key: '10', count: 1000}, {key: '23', count: 234}], continents: [{key: 'AS', count: 1000}, {key: 'EU', count: 234}],
  dxcc: [{adif: 339, name: 'JAPAN', prefix: 'JA', count: 500, confirmed: 400}]};
const exportRow = (i, extra = {}) => ({ref: 'r' + i, station_id: 1, station_call: 'BA1TEST', call: 'CALL' + i, time_on: `2026-02-0${1 + (i % 8)} 10:00:00`, band: '20m', mode: 'FT8', freq_hz: 14074000,
  rst_sent: '-10', rst_rcvd: '+05', gridsquare: 'PM95', name: 'Secret Name', qth: 'Secret QTH', country: 'Japan', dxcc: '339', tx_pwr: '100', comment: '', qsl_sent: 'Y', qsl_rcvd: 'N',
  qsl_rcvd_date: '', eqsl_rcvd: 'N', lotw_rcvd: 'Y', pending: false, ...extra});

(async () => {
  const browser = await chromium.launch({headless: true, channel: 'chrome'});
  try {
    for (const [width, theme] of [[1280, 'light'], [390, 'dark']]) {
      const page = await browser.newPage({locale: 'zh-CN', viewport: {width, height: 900}, acceptDownloads: true}), errors = [], posts = [], gets = [], dialogs = [];
      let createRefusal = false;
      await page.addInitScript(t => { localStorage.setItem('qsl_theme', t); sessionStorage.setItem('qsl_admin_token', 'fixture'); }, theme);
      page.on('pageerror', e => errors.push(e.message)); page.on('dialog', d => { dialogs.push(d.message()); d.accept(); });
      const status = () => ({configured: true, stations: [1, 2], counts: {synced: 1232, pending_push: 1}, total: 1234, receipt_pending: 0, receipt_discarded: 0, stale: false,
        edit_pending: 1, edit_discarded: 0, bands: ['160m', '40m', '20m', '15m'], last_run: {status: 'ok', finished_at: '2026-12-11T01:00:00Z'}});
      await page.route('**/api/**', r => {
        const url = new URL(r.request().url()), name = url.pathname.split('/').pop(), q = url.searchParams;
        if (name === 'site.php') return r.fulfill({json: {data: {site_name: 'T', account_login: true, wavelog_available: true}}});
        if (name === 'wavelog.php') return r.fulfill({json: {data: {rows: liveRows(), meta: {total: 2, total_pages: 1, has_more: false, cache: {hit: false}}}}});
        if (name !== 'qso-log.php') return r.fulfill({json: {data: {}}});
        if (r.request().method() === 'POST') {
          const body = r.request().postDataJSON(); posts.push(body);
          if (body.action === 'create' && createRefusal) return r.fulfill({status: 400, json: {error: '日志中已有这条 QSO（同台站、呼号、波段、模式，时间相差 50 分钟以内），不会重复添加。'}});
          const result = body.action === 'create' ? {state: 'queued', ref: 'l9'} : body.action === 'delete' ? {state: 'deleted', ref: body.ref} : {state: 'saved', ref: body.ref};
          return r.fulfill({json: {data: {...status(), result}}});
        }
        gets.push(url.search);
        if (q.get('edit')) return r.fulfill({json: {data: {ref: q.get('edit'), origin: 'wavelog', live: true, queued: false, sync_state: 'synced', sync_error: '', links: {card_id: 5}, fields, stations: [1, 2], bands: ['20m', '15m']}}});
        if (q.get('edits')) return r.fulfill({json: {data: {items: [{id: 3, kind: 'update', ref: 'r1', call_sign: 'JA1AAA', qso_time: '2026-02-01 10:00:30', state: 'pending', reason: '', created_at: '2026-12-11 01:00:00'}]}}});
        if (q.get('stats')) return r.fulfill({json: {data: stats}});
        if (q.get('rows')) {
          const offset = Number(q.get('offset')), limit = Number(q.get('limit'));
          const all = Array.from({length: 3}, (_, i) => exportRow(i + 1, i === 0 ? {comment: '=HYPERLINK("x")', name: '山田', pending: true} : {}));
          return r.fulfill({json: {data: {rows: all.slice(offset, offset + limit), total: 3, all: 3, offset, has_more: false}}});
        }
        return r.fulfill({json: {data: status()}});
      });
      await page.goto('http://127.0.0.1:8090/logbook');
      await page.waitForFunction(() => document.querySelectorAll('.wl-row-actions').length === 2);
      const rowOf = call => page.locator('#wlRows tr', {hasText: call});

      // a QSO not yet in Wavelog: badge, no receipt / shipping links, still editable
      assert.equal((await rowOf('HL1FFF').locator('.wl-local').textContent()).trim(), '待推送');
      assert.equal(await rowOf('HL1FFF').locator('a[href^="/qso-receipt"]').count(), 0, 'No receipt link before the QSO is in Wavelog');
      assert.equal(await rowOf('HL1FFF').locator('.wl-edit').count(), 1);
      assert.equal(await rowOf('JA1AAA').locator('.wl-local').count(), 0);
      assert.equal(await rowOf('JA1AAA').locator('a[href^="/qso-receipt"]').count(), 1);

      // edit a Wavelog QSO: loads it, shows the linked shipping record, keeps the stored seconds, sends the form
      await rowOf('JA1AAA').locator('.wl-edit').click();
      await page.waitForFunction(() => document.getElementById('qsoCall')?.value === 'JA1AAA');
      assert.ok(gets.some(s => s.includes('edit=r1')), 'Editor loads the QSO');
      assert.match(await page.getByRole('dialog').textContent(), /已有寄送记录 #5/);
      assert.equal(await page.locator('#qsoFreq').inputValue(), '14.2');
      await page.locator('#qsoName').fill('Taro Yamada');
      await page.locator('#qsoSave').click();
      await page.waitForFunction(() => /已保存 JA1AAA 的修改并写入 Wavelog/.test(document.getElementById('logEditNote')?.textContent || ''));
      let post = posts.at(-1);
      assert.equal(post.action, 'update'); assert.equal(post.ref, 'r1');
      assert.equal(post.qso.name, 'Taro Yamada'); assert.equal(post.qso.time_on, '2026-02-01 10:00:30', 'Seconds kept when the minute is unchanged'); assert.equal(post.qso.freq_mhz, '14.2');
      assert.equal(await page.getByRole('dialog').count(), 0, 'Editor closed after saving');

      // add: required fields checked in the browser, the server's refusal shown, then a queued result
      await page.locator('#logAdd').click(); await page.waitForSelector('#qsoCall');
      const before = posts.length;
      await page.locator('#qsoSave').click(); await page.waitForTimeout(200);
      assert.equal(posts.length, before, 'Empty call sign is not sent');
      await page.locator('#qsoCall').fill('bv2eee'); await page.locator('#qsoMode').fill('FT8'); await page.locator('#qsoFreq').fill('21.074');
      createRefusal = true;
      await page.locator('#qsoSave').click();
      await page.waitForFunction(() => /不会重复添加/.test(document.getElementById('qsoEditorMessage')?.textContent || ''));
      assert.equal(posts.at(-1).action, 'create'); assert.equal(posts.at(-1).qso.call, 'BV2EEE'); assert.equal(posts.at(-1).qso.station_id, '1');
      createRefusal = false;
      await page.locator('#qsoSave').click();
      await page.waitForFunction(() => /已新增 BV2EEE。Wavelog 暂时无法连接/.test(document.getElementById('logEditNote')?.textContent || ''));

      // delete the QSO not in Wavelog yet: the confirmation says it cannot be restored
      await rowOf('HL1FFF').locator('.wl-delete').click();
      await page.waitForFunction(() => /已删除 HL1FFF/.test(document.getElementById('logEditNote')?.textContent || ''));
      assert.match(dialogs.at(-1), /HL1FFF.*还没有写入 Wavelog/);
      assert.deepEqual({action: posts.at(-1).action, ref: posts.at(-1).ref}, {action: 'delete', ref: 'l7'});

      // queued edits: the status bar offers the list
      await page.waitForFunction(() => !document.getElementById('logEditsToggle')?.hidden);
      await page.locator('#logEditsToggle').click();
      await page.waitForFunction(() => /JA1AAA/.test(document.getElementById('logEditList')?.textContent || ''));
      assert.match(await page.locator('#logEditList').textContent(), /修改/);

      // statistics follow the call-sign filter
      await page.locator('#wlCall').fill('ja'); await page.locator('#wlFilter button[type=submit]').click();
      await page.locator('#toolsMenu').click(); await page.getByRole('menuitem', {name: '统计'}).click();
      await page.waitForSelector('#logStats [data-stat="qsos"]');
      assert.ok(gets.some(s => s.includes('stats=1') && s.includes('keyword=ja')), 'Statistics use the filter');
      assert.match(await page.locator('[data-stat="qsos"]').textContent(), /1,234/);
      assert.match(await page.locator('[data-stat="dxcc"]').textContent(), /120 \(95\)/);
      assert.match(await page.locator('[data-stat="confirmed"]').textContent(), /50%/);
      assert.match(await page.locator('[data-chart="continent"]').textContent(), /亚洲/);
      assert.match(await page.locator('[data-chart="dxcc"]').textContent(), /JAPAN/);
      await page.locator('[data-chart="hour"] summary').click();
      assert.equal(await page.locator('[data-chart="hour"] table tbody tr').count(), 24, 'Hour table lists all 24 hours');
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'No horizontal scroll with statistics open');
      await page.keyboard.press('Escape'); await page.waitForFunction(() => !document.getElementById('logStats'));

      // exports
      await page.locator('#toolsMenu').click(); await page.getByRole('menuitem', {name: '导出表格 / 图片'}).click();
      await page.waitForSelector('#logExport');
      const download = async button => { const [d] = await Promise.all([page.waitForEvent('download'), page.locator(button).click()]); return {name: d.suggestedFilename(), data: fs.readFileSync(await d.path())}; };
      const csvFile = await download('#exportCsv');
      const text = csvFile.data.toString('utf8');
      assert.ok(csvFile.name.endsWith('.csv') && text.startsWith('﻿呼号,通联时间（UTC）'), 'CSV with BOM and header: ' + text.slice(0, 40));
      assert.ok(text.includes(`"'=HYPERLINK(""x"")"`), 'Formula-looking text is neutralised');
      assert.ok(text.includes(',-10,+05,') || text.includes(',-10,\'+05,'), 'Signed reports kept: ' + text.split('\n')[1]);
      assert.match(text, /山田/); assert.equal(text.trim().split(/\r?\n/).length, 4, 'Header + 3 rows');
      assert.ok(gets.some(s => s.includes('rows=1') && s.includes('keyword=ja')), 'Export uses the filter');
      const xlsxFile = await download('#exportXlsx');
      assert.ok(xlsxFile.name.endsWith('.xlsx') && xlsxFile.data.subarray(0, 2).toString() === 'PK', 'xlsx is a zip');
      const raw = xlsxFile.data.toString('utf8');
      for (const part of ['[Content_Types].xml', 'xl/workbook.xml', 'xl/worksheets/sheet1.xml', 'xl/styles.xml']) assert.ok(raw.includes(part), 'xlsx contains ' + part);
      assert.ok(raw.includes('CALL2') && raw.includes('山田') && raw.includes('HYPERLINK') && !raw.includes('<f>'), 'Sheet has the rows as text, no formulas');
      assert.match(await page.locator('#exportMessage').textContent(), /已导出 3 条 QSO/);
      const png = await download('#exportPng');
      assert.ok(png.name.endsWith('.png') && png.data.subarray(1, 4).toString() === 'PNG', 'PNG file');
      assert.ok(png.data.readUInt32BE(16) >= 1000, 'Drawn at 2x: ' + png.data.readUInt32BE(16));
      assert.match(await page.locator('#exportMessage').textContent(), /已生成图片（3 条 QSO）/);

      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'No horizontal scroll');
      assert.deepEqual(errors, []);
      await page.close();
    }
    console.log('PASS: LogBook desktop/phone, light/dark — local QSO badge, edit through the editor (linked record note, seconds kept), add (browser check, server refusal, queued), delete with confirmation, queued-edit list, statistics (tiles, bars, hour table, filter), CSV (BOM, formula guard, signed reports), xlsx zip, PNG at 2x. Mock APIs only.');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exit(1); });
