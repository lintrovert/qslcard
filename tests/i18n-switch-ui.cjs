// Language switching on admin list pages: lists drawn by scripts are rebuilt in the new language and come back in
// Chinese after switching back; form fields keep what was typed. Mock APIs only.
const assert = require('node:assert/strict'), path = require('node:path');
const {chromium} = require(path.join(process.env.QSL_NODE_MODULES, 'playwright'));
const chinese = /[一-鿿]/;
const card = {id: 5, record_no: 'QSL-1', call_sign: 'JA1AAA', sent_date: '2026-11-01', received_date: null, address: 'Tokyo', return_address: '', status: 'pending', incoming_card_received: 1,
  public_token: 'a'.repeat(32), created_at: '2026-11-01 00:00:00', visitor_message: '', incoming_grid: 'PM95', incoming_received_at: '2026-10-01', wavelog_qso_id: 77};
const received = {id: 5, call_sign: 'JA1AAA', record_no: 'QSL-1', incoming_received_at: '2026-10-01', incoming_grid: '', images: [], public: true};
function api(route) {
  const url = new URL(route.request().url()), name = url.pathname.split('/').pop();
  const json = data => route.fulfill({json: {data}});
  if (name === 'shipments.php') return json({cards: [card], mail_enabled: true});
  if (name === 'cards.php') return json([card]);
  if (name === 'received.php') return json({cards: [received], origin_grid: 'OM89XP', public_gallery: null,
    map: {map_type: 'xyz', tile_url: 'https://tiles.example.test/{z}/{x}/{y}.png', origin_grid: 'OM89XP', show_labels: 0, attribution: 'Test tiles'}});
  if (name === 'account.php') return json({username: 'm1', email: '', station_grid: 'OM89XP', credentials_editable: true, storage: {limited: true, used_bytes: 1048576, limit_bytes: 209715200}});
  if (name === 'account-sessions.php') return json({sessions: [{id: 's1', current: true, created_at: '2026-11-01T00:00:00Z', last_seen_at: '2026-11-02T00:00:00Z', expires_at: '2026-12-01T00:00:00Z', user_agent: 'Test'}]});
  if (name === 'site.php') return json({site_name: 'T', account_login: true});
  if (name === 'register.php') return route.request().method() === 'GET' ? json({registration_open: true, email_verification: true}) : json({sent: true, retry_after: 60});
  return json({});
}
const textOf = (page, selector) => page.evaluate(sel => [...document.querySelectorAll(sel)].map(el => el.innerText).join('\n'), selector);
// sign-up is a Vue visitor page: switch from the header language menu
const switchTo = async (page, code) => { await page.click('#languageToggle'); await page.click(`[role="menuitemradio"][data-language="${code}"]`); await page.waitForFunction(c => document.documentElement.lang.startsWith(c), code); };
(async () => {
  const browser = await chromium.launch({headless: true, channel: 'chrome'});
  try {
    const page = await browser.newPage({locale:'zh-CN',viewport: {width: 1280, height: 1000}}), errors = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.addInitScript(() => { sessionStorage.setItem('qsl_admin_token', 't'); try { localStorage.setItem('qsl_language', 'zh'); } catch (_) {} });
    await page.route('**/api/**', api);

    // card shipping (records merged in): list rows (stage badge, "对方来卡" state)
    await page.goto('http://127.0.0.1:8090/shipments');
    await page.waitForFunction(() => document.querySelector('#shipmentRows tr')?.textContent.includes('JA1AAA'));
    assert.match(await textOf(page, '#shipmentRows'), /待寄出/);
    // a Vue page: switch with its language menu
    const vueSwitch = async code => { await page.click('#languageToggle'); await page.click(`[role="menuitemradio"][data-language="${code}"]`); await page.waitForFunction(c => document.documentElement.lang.startsWith(c), code); };
    await vueSwitch('fr');
    const fr = await textOf(page, '#shipmentRows');
    assert.ok(!chinese.test(fr), 'cards list still Chinese in French: ' + fr);
    assert.match(fr, /À envoyer[\s\S]*Reçue/);
    await vueSwitch('zh');
    assert.match(await textOf(page, '#shipmentRows'), /待寄出[\s\S]*已收到/);

    // received cards: rows and the count line
    await page.goto('http://127.0.0.1:8090/received');
    await page.waitForFunction(() => document.getElementById('receivedCount')?.textContent.includes('1'));
    await vueSwitch('fr'); // received cards is a Vue page too
    const receivedFr = await textOf(page, '#receivedCount, #receivedList');
    assert.ok(!chinese.test(receivedFr), 'received list still Chinese in French: ' + receivedFr);
    await vueSwitch('zh');
    assert.match(await textOf(page, '#receivedCount'), /条记录/);

    // account: storage line and session list; the grid field keeps what was typed
    await page.goto('http://127.0.0.1:8090/account');
    await page.waitForFunction(() => document.getElementById('accountStorage')?.textContent.includes('MB'));
    await page.locator('#stationGrid').fill('PM95');
    await vueSwitch('fr'); // settings is a Vue page too
    assert.match(await textOf(page, '#accountStorage'), /^Utilisé/);
    assert.equal(await page.locator('#stationGrid').inputValue(), 'PM95', 'typed value kept');
    await vueSwitch('zh');
    assert.match(await textOf(page, '#accountStorage'), /^已用 1\.0 MB \/ 200\.0 MB/);
    assert.deepEqual(errors, []);

    // page opened in French: a label set with t() in French maps back to Chinese through the reverse table
    const french = await browser.newPage({locale:'zh-CN',viewport: {width: 1280, height: 1000}});
    await french.addInitScript(() => { sessionStorage.setItem('qsl_admin_token', 't'); try { localStorage.setItem('qsl_language', 'fr'); } catch (_) {} });
    await french.route('**/api/**', api);
    await french.goto('http://127.0.0.1:8090/account');
    await french.waitForFunction(() => document.getElementById('accountStorage')?.textContent.includes('Mo'));
    const notSet = await french.locator('#accountEmail').textContent();
    assert.ok(notSet && !chinese.test(notSet), 'email placeholder shown in French: ' + notSet);
    await french.click('#languageToggle'); await french.click('[role="menuitemradio"][data-language="zh"]'); await french.waitForFunction(() => document.documentElement.lang.startsWith('zh'));
    assert.equal(await french.locator('#accountEmail').textContent(), '未设置');
    assert.match(await textOf(french, '#accountStorage'), /^已用/);
    await french.close();

    // form page: status line and countdown button built from templates follow the switch; typed input stays
    await page.goto('http://127.0.0.1:8090/register');
    await page.waitForFunction(() => document.getElementById('registerCodeRow')?.hidden===false);
    await page.locator('#registerEmail').fill('new@example.test');
    await page.locator('#registerSendCode').click();
    await page.waitForFunction(() => document.getElementById('registerStatus').textContent.includes('验证码已发送'));
    await switchTo(page, 'fr');
    const status = await page.locator('#registerStatus').textContent(), button = await page.locator('#registerSendCode').textContent();
    assert.ok(!chinese.test(status) && status.includes('new@example.test'), 'status in French: ' + status);
    assert.match(button, /Renvoi dans \d+ s/);
    assert.equal(await page.locator('#registerEmail').inputValue(), 'new@example.test');
    await page.waitForTimeout(1100);
    assert.match(await page.locator('#registerSendCode').textContent(), /Renvoi dans \d+ s/, 'countdown keeps the new language');
    await switchTo(page, 'zh');
    assert.match(await page.locator('#registerStatus').textContent(), /^验证码已发送到 new@example\.test/);
    assert.match(await page.locator('#registerSendCode').textContent(), /秒后可重发/);
    console.log('PASS: cards list, received cards and account storage rebuilt in French and back in Chinese on language switch; typed field kept; French-built labels map back to Chinese; sign-up status line and countdown follow the switch. Mock APIs only.');
  } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exitCode = 1; });
