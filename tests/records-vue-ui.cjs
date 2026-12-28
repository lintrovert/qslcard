// Shipping records on the card shipping page (the separate records page was merged into it): list, stage tabs, search
// by address, side-panel editor (save payload, QR, tracking detection), new record, CSV import dialog, language switch,
// theme toggle, old /?card= links, phone layout. Mock APIs only; needs the PHP dev server on :8090.
const assert = require('node:assert/strict'), path = require('node:path');
const {chromium} = require('./playwright.cjs');
const shots = process.env.QSL_SHOTS || '';
const cards = [
  {id: 5, record_no: 'QSL-1', call_sign: 'JA1AAA', sent_date: '2026-11-01', received_date: null, address: 'Tokyo', return_address: '', status: 'sent', incoming_card_received: 0,
    public_token: 'a'.repeat(32), visitor_message: '', incoming_grid: '', incoming_received_at: null, qso_id: null, tracking_carrier: 'sf', tracking_no: 'SF123456789', tracking_status: 'in_transit'},
  {id: 6, record_no: 'QSL-2', call_sign: 'BV2XYZ', sent_date: '2026-10-01', received_date: '2026-10-20', address: 'Taipei', return_address: '', status: 'received', incoming_card_received: 1,
    public_token: 'b'.repeat(32), visitor_message: 'TNX', incoming_grid: 'PL05', incoming_received_at: '2026-10-21', qso_id: 9, notification_status: 'sent'},
];
const writes = [], saved = {};   // records written through the editor, read back by id after saving
async function api(route) {
  const request = route.request(), url = new URL(request.url()), name = url.pathname.split('/').pop();
  const json = data => route.fulfill({json: {data}});
  if (name === 'shipments.php') return json({cards, mail_enabled: true});
  if (name === 'cards.php' && request.method() === 'GET') { const id = url.searchParams.get('id');
    if (id && writes.length) await new Promise(r => setTimeout(r, 400)); // the read after a save is slow: closing the panel meanwhile must stick
    return json(id ? saved[id] || cards.find(c => String(c.id) === id) : cards); }
  if (name === 'cards.php') { const body = request.postDataJSON(); writes.push({method: request.method(), id: url.searchParams.get('id'), body}); const record = {...cards[0], ...body, id: Number(url.searchParams.get('id') || 7)}; saved[record.id] = record; return json(record); }
  if (name === 'cards-bulk.php') return json({parsed: 2, new: 1, duplicates: 1, invalid: 0, committed: false, problems: [{record: 3, call: 'X', reason: '呼号无效'}]});
  if (name === 'tracking.php') return json(url.searchParams.get('card_id') ? {auto: false, tracking: null} : {carriers: [{code: 'cn_letter', name: '中国邮政平信'}, {code: 'sf', name: '顺丰速运'}, {code: 'ems', name: 'EMS'}], auto: false, default: 'cn_letter'});
  if (name === 'settings.php') return json({return_address: 'PO Box 1'});
  if (name === 'card-images.php') return json([]);
  if (name === 'site.php') return json({site_name: 'Test Station', account_login: true, footer: {copyright_text: '© Test', icp_number: '京ICP备1号'}});
  return json({});
}
(async () => {
  const browser = await chromium.launch({headless: true, channel: 'chrome'});
  try {
    const page = await browser.newPage({locale:'zh-CN',viewport: {width: 1366, height: 900}}), errors = [];
    page.on('pageerror', e => errors.push(e.message));
    page.on('console', m => { if (m.type() === 'error' && !/favicon/.test(m.text())) errors.push(m.text()); });
    await page.addInitScript(() => { sessionStorage.setItem('qsl_admin_token', 't'); try { localStorage.setItem('qsl_language', 'zh'); localStorage.setItem('qsl_theme', 'light'); } catch (_) {} });
    await page.route('**/api/**', api);
    await page.goto('http://127.0.0.1:8090/shipments');   // the records ("/" is the home page now)
    const row = call => page.locator('#shipmentRows tr').filter({hasText: call});
    await row('JA1AAA').waitFor();
    assert.equal(await page.textContent('#countAll'), '2');
    assert.equal(await page.textContent('#countReceived'), '1');
    assert.match(await page.title(), /Test Station · 卡片寄送/);
    assert.equal(await page.locator('#siteNavigation a').count(), 12, 'brand + 首页 + 10 entries incl. the 地图 group (QSO / DXCC / card maps; 寄送记录 merged into 卡片寄送, 账号平台 into 设置)');
    assert.equal(await page.getAttribute('#siteNavigation a[href="/shipments"]:not([title])', 'aria-current'), 'page');
    assert.match(await page.textContent('#siteFooter'), /© Test.*京ICP备1号.*Powered By NPCTeam/s);
    if (shots) await page.screenshot({path: path.join(shots, 'records-light.png')});

    // stage tab, search (call sign / card ID / address)
    await page.click('button:has(#countReceived)');
    assert.equal(await page.locator('#shipmentRows tr').count(), 1);
    await page.click('button:has(#countAll)');
    await page.fill('#shipmentSearch', 'taipei');
    assert.equal(await page.locator('#shipmentRows tr').count(), 1);
    assert.match(await page.textContent('#shipmentRows'), /BV2XYZ/);
    await page.fill('#shipmentSearch', '');

    // edit an existing record: QR, return address preview, save payload
    await row('JA1AAA').locator('.record-edit').click();
    await page.waitForSelector('#qrImage');
    assert.match(await page.getAttribute('#publicLink', 'href'), /\/confirm\?token=a{32}$/);
    assert.equal(await page.getAttribute('#recordPrintLink', 'href'), '/shipments?card=5');
    assert.match(await page.textContent('#returnAddressPreview'), /默认回邮地址：PO Box 1/);
    if (shots) await page.screenshot({path: path.join(shots, 'records-editor.png')});
    await page.fill('#trackingNo', 'EA123456789CN');
    await page.waitForSelector('#trackingDetected');
    assert.equal(await page.inputValue('#trackingCarrier'), 'ems');
    await page.fill('#address', 'Tokyo 2');
    await page.click('button[form="cardForm"]');
    await page.waitForFunction(() => document.querySelector('[data-sonner-toast]'));
    const put = writes.find(w => w.method === 'PUT');
    assert.equal(put.id, '5');
    assert.equal(put.body.address, 'Tokyo 2');
    assert.equal(put.body.sent_date, '2026-11-01');
    assert.deepEqual(put.body.tracking, {carrier: 'ems', tracking_no: 'EA123456789CN', custom_url: '', status: 'in_transit', note: ''});
    assert.deepEqual(put.body.notification, {email: '', request_id: 0});
    await page.keyboard.press('Escape');
    await page.waitForTimeout(800);   // after the slow re-read has come back
    assert.equal(await page.locator('[role=dialog][data-state=open]').count(), 0, 'Panel closed right after saving reopened by itself');

    // new record: required fields block an empty save; date parts and switch work
    await page.click('#newBtn');
    await page.waitForSelector('#callSign');
    assert.equal(await page.locator('#qrBox').count(), 0);
    assert.equal(await page.locator('#sentYear').count(), 0, 'a new record waits to be mailed'); await page.locator('#recordState input').nth(1).check();
    assert.match(await page.inputValue('#sentYear'), /^\d{4}$/);
    await page.click('button[form="cardForm"]');
    assert.equal(writes.filter(w => w.method === 'POST').length, 0, 'invalid form not sent');
    await page.fill('#callSign', 'K1ABC'); await page.fill('#address', 'Boston');
    await page.fill('#sentYear', '2026'); await page.fill('#sentMonth', '02'); await page.fill('#sentDay', '30');
    await page.click('button[form="cardForm"]');
    assert.equal(writes.filter(w => w.method === 'POST').length, 0, 'Feb 30 rejected');
    await page.fill('#sentDay', '28');
    await page.click('#incomingCardReceived');
    await page.waitForSelector('#incomingDetails');
    await page.fill('#incomingGrid', 'fn42');
    await page.click('button[form="cardForm"]');
    await page.waitForFunction(() => document.querySelector('#qrImage'));
    const post = writes.find(w => w.method === 'POST');
    assert.equal(post.body.sent_date, '2026-02-28');
    assert.equal(post.body.incoming_card_received, true);
    assert.equal(post.body.incoming_grid, 'FN42');
    await page.keyboard.press('Escape');

    // CSV import under "more"
    await page.click('#toolsMenu');
    await page.getByRole('menuitem').click();
    await page.setInputFiles('#cardCsvFile', {name: 'a.csv', mimeType: 'text/csv', buffer: Buffer.from('呼号\n')});
    await page.click('#cardCsvPreview');
    await page.waitForFunction(() => /可导入 1/.test(document.querySelector('#cardCsvReport').textContent));
    assert.equal(await page.isEnabled('#cardCsvCommit'), true);
    await page.keyboard.press('Escape');

    // language switch redraws everything, and back
    await page.click('#languageToggle');
    await page.click('[role="menuitemradio"][data-language="en"]');
    await page.waitForFunction(() => document.documentElement.lang === 'en');
    const english = await page.textContent('main');
    assert.match(english, /New record|Add record/i);
    assert.doesNotMatch(english.replace(/经卡片局|京ICP备1号|中文|日本語/g, '')   /* language names stay in their own language */, /[一-鿿]/, 'no Chinese left on the page in English');
    assert.equal(await page.evaluate(() => localStorage.getItem('qsl_language')), 'en');
    await page.click('#languageToggle');
    await page.click('[role="menuitemradio"][data-language="zh"]');
    await page.waitForFunction(() => /新增记录/.test(document.querySelector('main').textContent));

    // theme toggle
    await page.click('#themeToggle');
    assert.equal(await page.evaluate(() => document.documentElement.dataset.theme), 'dark');
    assert.notEqual(await page.$eval('body', el => getComputedStyle(el).backgroundColor), 'rgb(255, 255, 255)', 'page turns dark at once');
    if (shots) await page.screenshot({path: path.join(shots, 'records-dark.png')});
    await page.click('#themeToggle');

    // ?card= opens that record; phone layout keeps navigation in a drawer
    const phone = await browser.newPage({locale:'zh-CN',viewport: {width: 390, height: 844}});
    await phone.addInitScript(() => { sessionStorage.setItem('qsl_admin_token', 't'); try { localStorage.setItem('qsl_language', 'zh'); localStorage.setItem('qsl_theme', 'light'); } catch (_) {} });
    await phone.route('**/api/**', api);
    await phone.goto('http://127.0.0.1:8090/?card=6');   // old record link: opens that record on card shipping
    await phone.waitForSelector('#qrImage');
    assert.equal(new URL(phone.url()).pathname, '/shipments');
    assert.equal(await phone.inputValue('#callSign'), 'BV2XYZ');
    assert.equal(await phone.getAttribute('#callSign', 'readonly'), '', 'QSO-linked call sign is read-only');
    assert.equal(await phone.isDisabled('#notificationEmail'), true, 'sent notice locks the fields');
    await phone.keyboard.press('Escape');
    assert.equal(await phone.evaluate(() => document.querySelector('#siteNavigation').getBoundingClientRect().right <= 0), true, 'navigation off-screen until opened');
    await phone.click('#navigationToggle');
    await phone.waitForFunction(() => document.querySelector('#siteNavigation').getBoundingClientRect().left >= 0);
    assert.equal(await phone.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'no horizontal scroll');
    if (shots) await phone.screenshot({path: path.join(shots, 'records-phone-nav.png')});

    assert.deepEqual(errors, []);
    console.log('records-vue-ui: ok');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exit(1); });
