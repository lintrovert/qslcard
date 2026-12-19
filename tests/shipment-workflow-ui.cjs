const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
// RFC 4180 reader (quoted fields, doubled quotes, CR/LF inside quotes), same result as Python's csv.reader.
function parseCsv(text) {
  const rows = []; let row = [], field = '', quoted = false;
  for (let i = 0; i < text.length; i++) {
    const c = text[i];
    if (quoted) { if (c === '"') { if (text[i + 1] === '"') { field += '"'; i++; } else quoted = false; } else field += c; }
    else if (c === '"') quoted = true;
    else if (c === ',') { row.push(field); field = ''; }
    else if (c === '\n' || c === '\r') { if (c === '\r' && text[i + 1] === '\n') i++; row.push(field); rows.push(row); row = []; field = ''; }
    else field += c;
  }
  if (field || row.length) { row.push(field); rows.push(row); }
  return rows;
}
const {chromium} = require('./playwright.cjs');
const base = process.env.QSL_TEST_URL || 'http://127.0.0.1:8090';
const cards = Array.from({length: 28}, (_, index) => ({id: index + 1, record_no: `QSL-20261105-${String(index + 1).padStart(8, '0')}`, call_sign: `TEST${index + 1}`, sent_date: index < 3 ? '2026-11-05' : '2026-10-31', created_at: '2026-11-05 12:30:00', status: index % 2 ? 'sent' : 'received', incoming_card_received: index % 2 ? '0' : '1', incoming_received_at: index % 2 ? null : '2026-11-05 00:00:00', public_token: (index + 1).toString(16).padStart(32, '0'), address: '中国, 地址 "A"\n第二行', visitor_message: '=HYPERLINK("https://example.com")', incoming_grid: 'OM89', return_address: ' \t+SUM(1,2)'}));
(async () => {
  const browser = await chromium.launch({headless: true, channel: 'chrome'});
  try {
    const page = await browser.newPage({locale:'zh-CN',viewport: {width: 1280, height: 900}, bypassCSP: true}); // jsQR is injected as an inline script
    await page.addInitScript((()=>{if(location.pathname!=='/login'&&!sessionStorage.getItem('qsl_admin_token'))sessionStorage.setItem('qsl_admin_token','fixture')})); // a signed-in administrator (admin pages need one)
    const errors = [], writes = []; let data = cards;
    page.on('pageerror', e => errors.push(e.message));
    await page.route('**/api/**', route => {
      if (route.request().url().includes('/sync.php')) return route.fulfill({json: {data: {enabled: true, changed: false, version: 1, error: ''}}}); // the background Wavelog sync of signed-in pages
      if (route.request().method() !== 'GET') writes.push(route.request().method());
      return route.fulfill({json: {data: route.request().url().includes('site.php') ? {site_name: 'Test'} : data}});
    });
    await page.goto(base + '/shipments');
    await page.waitForFunction(() => document.querySelector('#countAll')?.textContent === '28');
    await page.locator('#shipmentFilterPanel summary').click();
    async function download() {
      const pending = page.waitForEvent('download'); await page.locator('#shipmentExport').click();
      const file = await pending;
      const text = fs.readFileSync(await file.path(), 'utf8'); assert.equal(text.charCodeAt(0), 0xfeff);
      const parsed = parseCsv(text.replace(/^﻿/, ''));
      return {name: file.suggestedFilename(), text, parsed};
    }
    const exported = await download();
    assert.equal(exported.parsed.length, 29); assert.match(exported.name, /-28\.csv$/);
    const headings = exported.parsed[0], row = exported.parsed[1];
    assert.equal(row[headings.indexOf('寄送地址')], cards[0].address);
    assert.equal(row[headings.indexOf('访客留言')], "'" + cards[0].visitor_message);
    assert.equal(row[headings.indexOf('本条回邮地址')], "'" + cards[0].return_address);
    assert.equal(row[headings.indexOf('收卡日期')], '2026-11-05');
    for (const card of cards) assert.equal(exported.text.includes(card.public_token), false);
    const dangerous = ['=1+1', '+SUM(1,2)', '-1+2', '@SUM(1,2)', '\t=1', '\r=1', '\n=1', '  =1', '\uFEFF=1'];
    const protectedCsv = await page.evaluate(values => QslShipmentExport.csv(values.map(visitor_message => ({visitor_message}))), dangerous);
    for (const value of dangerous) assert.ok(protectedCsv.includes('"\'' + value.replaceAll('"', '""') + '"'));
    await page.locator('#shipmentIncoming').selectOption('0'); assert.equal(await page.locator('#shipmentRows tr').count(), 14);
    await page.locator('[data-status="received"]').click(); assert.equal(await page.locator('#shipmentRows tr').count(), 0);
    assert.equal(await page.locator('#shipmentExport').isDisabled(), true);
    await page.locator('#shipmentReset').click();
    await page.locator('#shipmentFromYear').focus(); await page.keyboard.type('20261105');
    assert.equal(await page.locator('#shipmentFromDate').inputValue(), '2026-11-05');
    assert.equal(await page.locator('#shipmentRows tr').count(), 3);
    assert.equal((await download()).parsed.length, 4);
    await page.locator('#shipmentToYear').focus(); await page.keyboard.type('20261031');
    assert.match(await page.locator('#shipmentStatus').textContent(), /不能晚于/);
    assert.equal(await page.locator('#shipmentExport').isDisabled(), true);
    await page.locator('#shipmentToYear').focus(); await page.keyboard.type('20261105');
    assert.equal(await page.locator('#shipmentRows tr').count(), 3);
    await page.locator('#shipmentFromYear').fill('123456'); assert.equal(await page.locator('#shipmentFromYear').inputValue(), '1234');
    await page.locator('#shipmentFromMonth').fill('02'); await page.locator('#shipmentFromDay').fill('30');
    assert.match(await page.locator('#shipmentStatus').textContent(), /完整有效/);
    await page.locator('#shipmentReset').click();
    await page.locator('#shipmentRows input').first().check();
    await page.locator('#shipmentNext').click(); await page.locator('#shipmentRows input').first().check();
    await page.locator('#shipmentExportScope').selectOption('selected');
    const selected = await download(); assert.equal(selected.parsed.length, 3);
    assert.equal(selected.parsed[1][0], cards[0].record_no); assert.equal(selected.parsed[2][0], cards[25].record_no);
    await page.locator('#shipmentSort').selectOption('sent_asc');
    assert.equal(await page.locator('#selectedCount').textContent(), '2');
    assert.equal(await page.locator('#shipmentRows tr').first().getAttribute('data-card-id'), '4');
    await page.locator('#shipmentSearch').fill('TEST28');
    assert.equal(await page.locator('#selectedCount').textContent(), '0'); assert.equal(await page.locator('#shipmentExport').isDisabled(), true);
    await page.locator('#shipmentExportScope').selectOption('filtered'); assert.equal((await download()).parsed.length, 2);
    await page.locator('#shipmentReset').click();
    for (const width of [1280, 390, 320]) {
      await page.setViewportSize({width, height: 900});
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
      const bounds = await page.locator('#shipmentFilters input:not([type=hidden]), #shipmentFilters select').evaluateAll(nodes => nodes.every(n => n.getBoundingClientRect().width > 32));
      assert.equal(bounds, true);
      await page.screenshot({path: path.join(os.tmpdir(), `qsl-workflow-${width}.png`), fullPage: true});
    }
    data = []; await page.locator('#shipmentRefresh').click();
    await page.waitForFunction(() => document.querySelector('#countAll').textContent === '0' && !document.querySelector('#shipmentTestLabel').disabled);
    await page.locator('#shipmentTestLabel').click(); await page.locator('#labelPreset').selectOption('40x30'); await page.locator('#labelDpi').selectOption('300');
    await page.waitForFunction(() => !document.querySelector('#labelPrint').disabled);
    assert.match(await page.locator('#labelPreview').textContent(), /打印测试.*非签收凭据/s);
    assert.equal(await page.locator('#labelCopies').inputValue(), '1');
    assert.equal(await page.locator('#labelPrintRoot .qsl-print-label').getAttribute('data-url'), 'https://example.com/qsl-print-test?token=' + '0'.repeat(32));
    await page.addScriptTag({path: path.join(__dirname, 'vendor/jsQR.js')});
    const decoded = await page.locator('#labelPreview svg').evaluate(async svg => {
      const img = new Image(); img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(new XMLSerializer().serializeToString(svg)); await img.decode();
      const canvas = document.createElement('canvas'); canvas.width = canvas.height = Number(svg.dataset.modules) * 4;
      const ctx = canvas.getContext('2d'); ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
      return jsQR(ctx.getImageData(0, 0, canvas.width, canvas.height).data, canvas.width, canvas.height)?.data;
    });
    assert.equal(decoded, 'https://example.com/qsl-print-test?token=' + '0'.repeat(32));
    await page.locator('#labelOffsetX').fill('1.5'); await page.locator('#labelOffsetY').fill('-1.5');
    await page.locator('#labelResetOffset').click();
    assert.equal(await page.locator('#labelOffsetX').inputValue(), '0'); assert.equal(await page.locator('#labelOffsetY').inputValue(), '0');
    await page.evaluate(() => {window.printCount = 0; window.print = () => window.printCount++;});
    await page.locator('#labelPrint').click(); assert.equal(await page.evaluate(() => window.printCount), 1);
    await page.locator('#labelClose').click();
    data = cards; await page.locator('#shipmentRefresh').click();
    await page.waitForFunction(() => document.querySelector('#countAll')?.textContent === '28');
    await page.locator('#shipmentRows button[aria-label^="打印"]').first().click();
    await page.waitForFunction(() => !document.querySelector('#labelPrint').disabled);
    // label language: automatic = the recipient's (TEST… is not a Chinese call sign → English), fixed choices, remembered
    assert.equal(await page.locator('#labelLanguage').inputValue(), 'auto');
    assert.match(await page.locator('#labelPreview').textContent(), /Card ID.*Created at.*Scan on receipt/s);
    assert.doesNotMatch(await page.locator('#labelPreview').textContent(), /非签收凭据|收到请扫码签收/);
    const labelText = async code => { await page.locator('#labelLanguage').selectOption(code); await page.waitForFunction(() => !document.querySelector('#labelPrint').disabled); return page.locator('#labelPrintRoot').textContent(); };
    assert.match(await labelText('zh'), /卡片 ID.*生成时间.*收到请扫码签收/s);
    assert.match(await labelText('ja'), /カードID.*作成日時.*受領後にスキャン/s);
    assert.match(await labelText('fr'), /ID de carte.*Scannez à réception/s);
    assert.match(await labelText('ru'), /ID карточки.*Сканируйте при получении/s);
    assert.equal(await page.evaluate(() => localStorage.getItem('qsl_label_language')), 'ru');
    assert.match(await labelText('auto'), /Scan on receipt/);
    assert.equal(await page.locator('#labelPrintRoot .qsl-print-label').first().getAttribute('data-language'), 'en');
    // page size: the label's own by default; "use the printer's paper" leaves only the margins (wide labels on drivers
    // that ignore Chrome's landscape flag, checked on a DP30P with 60 × 40 labels), remembered per browser
    const pageCss = () => page.evaluate(() => document.getElementById('labelPageStyle').textContent);
    assert.equal(await page.locator('#labelPrinterPaper').isChecked(), false);
    assert.match(await pageCss(), /size: \d+(\.\d+)?mm \d+(\.\d+)?mm; margin: 0;/);
    await page.locator('#labelPrinterPaper').check(); await page.waitForFunction(() => !document.querySelector('#labelPrint').disabled);
    assert.equal(await pageCss(), '@page { size: portrait; margin: 0; }'); assert.equal(await page.evaluate(() => localStorage.getItem('qsl_label_printer_paper')), '1');
    await page.locator('#labelPrinterPaper').uncheck(); await page.waitForFunction(() => !document.querySelector('#labelPrint').disabled);
    assert.match(await pageCss(), /size: /); assert.equal(await page.evaluate(() => localStorage.getItem('qsl_label_printer_paper')), '0');
    // a larger offset (DP30P head ~3 mm off-centre) re-lays the label inside the remaining area instead of refusing it
    await page.locator('#labelPreset').selectOption('60x40');
    for (const [x, y] of [['3', '0'], ['-3', '2.5']]) {
      await page.locator('#labelOffsetX').fill(x); await page.locator('#labelOffsetY').fill(y);
      await page.waitForFunction(() => !document.querySelector('#labelPrint').disabled);
      assert.equal(await page.locator('#labelError').textContent(), '');
      const onLabel = await page.locator('#labelPrintRoot .qsl-print-label').first().evaluate(label => {
        const b = label.getBoundingClientRect(); return [...label.querySelectorAll('.label-qr, .label-info > *')].every(n => { const r = n.getBoundingClientRect(); return r.left >= b.left - .5 && r.right <= b.right + .5 && r.top >= b.top - .5 && r.bottom <= b.bottom + .5; });
      });
      assert.equal(onLabel, true, `offset ${x}/${y} stays on the label`);
    }
    await page.locator('#labelResetOffset').click(); await page.waitForFunction(() => !document.querySelector('#labelPrint').disabled);
    assert.deepEqual(await page.evaluate(() => [{call_sign: 'BA1TEST'}, {call_sign: 'JA1AAA/BY1PK'}, {call_sign: 'VR2YYY'}, {call_sign: 'JA1AAA'}, {call_sign: 'BA1TEST', plan: {address_source: 'request', notice_language: 'fr'}}, {call_sign: 'JA1AAA', plan: {address_source: 'qso', notice_language: 'ja'}}, {call_sign: 'W1AW', plan: {address_source: 'request', notice_language: 'xx'}}].map(QslLabel.language)), ['zh', 'zh', 'zh', 'en', 'fr', 'en', 'en']);
    assert.deepEqual(writes, []); assert.deepEqual(errors, []);
    console.log('PASS: CSV round-trip with quotes/newlines/BOM/formula protection/no tokens; filtered/all-page/selected exports; date boundaries and digit limits; sorting; mobile; empty-data test label; zero-offset reset; no business writes or physical print.');
  } finally {await browser.close();}
})().catch(error => {console.error(error); process.exit(1);});
