// 用户设置 → 账号与安全 → 台站, mocked API: empty state, adding a station (DXCC and zones filled from the call sign), the list with
// default / inactive / no-request badges, editing, a refused save shown in the dialog, deleting after confirmation.
// Light desktop, dark phone and 320 px; no page errors or sideways overflow.
const assert = require('node:assert/strict');
const {chromium} = require('./playwright.cjs');
const base = 'http://127.0.0.1:8090';
const entities = [{adif: 318, name: 'China'}, {adif: 321, name: 'Hong Kong'}, {adif: 339, name: 'Japan'}];
(async () => {
  const browser = await chromium.launch({headless: true, channel: 'chrome'});
  try {
    for (const [width, theme] of [[1280, 'light'], [390, 'dark'], [320, 'light']]) {
      const page = await browser.newPage({locale: 'zh-CN', viewport: {width, height: 900}, deviceScaleFactor: width < 600 ? 2 : 1}), errors = [], posts = [];
      await page.addInitScript(t => { localStorage.setItem('qsl_theme', t); sessionStorage.setItem('qsl_admin_token', 'fixture'); }, theme);
      page.on('pageerror', e => errors.push(e.message));
      let stations = [];
      await page.route('**/api/**', async r => {
        const url = new URL(r.request().url()), name = url.pathname.split('/').pop();
        if (name === 'site.php') return r.fulfill({json: {data: {site_name: 'T', account_login: true}}});
        if (name === 'stations.php') {
          if (url.searchParams.get('guess')) return r.fulfill({json: {data: url.searchParams.get('guess') === 'BA1TEST' ? {adif: 318, name: 'China', cont: 'AS', cqz: 24, ituz: 44} : null}});
          if (r.request().method() === 'POST') {
            const body = JSON.parse(r.request().postData()); posts.push(body);
            if (body.action === 'save' && body.station.gridsquare === 'ZZ99') return r.fulfill({status: 422, json: {error: '网格应为 4、6 或 8 位梅登黑德网格，如 OM89 或 OM89AA。'}});
            if (body.action === 'save' && !body.id) stations = [...stations, {id: stations.length + 1, ...body.station, is_default: !stations.length || body.station.is_default}];
            if (body.action === 'save' && body.id) stations = stations.map(s => s.id === body.id ? {...s, ...body.station} : s);
            if (body.action === 'delete') stations = stations.filter(s => s.id !== body.id);
          }
          return r.fulfill({json: {data: {stations, entities}}});
        }
        return r.fulfill({json: {data: {}}});
      });
      await page.goto(`${base}/account#tab-stations`);
      await page.locator('#stationsEmpty').waitFor();
      assert.equal(await page.locator('#tab-account-button').getAttribute('aria-selected'), 'true', 'The account tab is chosen from the address of its stations');

      // add: DXCC and zones follow the call sign
      await page.locator('#stationAdd').click();
      await page.locator('#stationCallsign').fill('ba1test');
      await page.locator('#stationGridsquare').click();
      await page.waitForFunction(() => document.querySelector('#stationDxcc').value === '318');
      assert.equal(await page.locator('#stationCq').inputValue(), '24');
      assert.equal(await page.locator('#stationItu').inputValue(), '44');
      assert.match(await page.locator('#stationForm').innerText(), /按呼号推断：China/);
      assert.equal(await page.locator('#stationDefault').getAttribute('aria-checked'), 'true', 'First station is the default');
      await page.locator('#stationGridsquare').fill('OL72');
      await page.locator('#stationSave').click();
      await page.locator('#stationsList li').first().waitFor();
      const added = posts.at(-1);
      assert.equal(added.action, 'save'); assert.equal(added.id, undefined);
      assert.deepEqual({...added.station}, {callsign: 'ba1test', name: '', gridsquare: 'OL72', dxcc: 318, cq_zone: 24, itu_zone: 44, requests: true, active: true, is_default: true});
      assert.match(await page.locator('#stationsStatus').textContent(), /台站已保存/);
      assert.equal(await page.locator('#stationForm').count(), 0, 'Dialog closed');

      // a refused save stays in the dialog with the reason
      await page.locator('#stationAdd').click();
      await page.locator('#stationCallsign').fill('VR2YYY');
      await page.locator('#stationGridsquare').fill('ZZ99');
      await page.locator('#stationRequests').click();
      await page.locator('#stationSave').click();
      await page.locator('#stationFormStatus[data-error="true"]').waitFor();
      assert.match(await page.locator('#stationFormStatus').textContent(), /梅登黑德/);
      await page.locator('#stationGridsquare').fill('OL72');
      await page.locator('#stationSave').click();
      await page.locator('#stationsList li:nth-child(2)').waitFor();
      assert.equal(await page.locator('#stationsList li:nth-child(2) .stationNoRequests').count(), 1, 'Not taking requests shown');
      assert.equal(await page.locator('#stationsList li:nth-child(1) .stationDefault').count(), 1, 'Default shown');

      // edit: switch the second one off
      await page.locator('#stationsList li:nth-child(2) .stationEdit').click();
      assert.equal(await page.locator('#stationCallsign').inputValue(), 'VR2YYY');
      await page.locator('#stationActive').click();
      assert.equal(await page.locator('#stationDefault').isDisabled(), true, 'An inactive station cannot be the default');
      await page.locator('#stationSave').click();
      await page.locator('#stationsList li:nth-child(2) .stationInactive').waitFor();
      assert.equal(posts.at(-1).id, 2);

      // delete after confirmation
      page.once('dialog', d => d.accept());
      await page.locator('#stationsList li:nth-child(2) .stationDelete').click();
      await page.waitForFunction(() => document.querySelectorAll('#stationsList li').length === 1);
      assert.deepEqual(posts.at(-1), {action: 'delete', id: 2});

      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
      assert.ok(overflow <= 0, `No sideways overflow at ${width}px (${overflow})`);
      assert.deepEqual(errors, [], 'No page errors');
      await page.close();
    }
    console.log('PASS: 台站设置 — 空状态、按呼号填 DXCC/分区、新增、拒绝原因留在对话框、默认/停用/不接受申请标记、编辑、删除；1280 浅色、390 深色、320');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exit(1); });
