const assert = require('node:assert/strict');
const path = require('node:path');
const os = require('node:os');
const { chromium } = require(process.env.QSL_NODE_MODULES ? path.join(process.env.QSL_NODE_MODULES, 'playwright') : 'playwright');
(async () => {
  const browser = await chromium.launch({ headless: true, channel: 'chrome' });
  const base = process.env.QSL_TEST_URL || 'http://127.0.0.1:8090';
  try {
    for (const width of [1280, 390]) {
      const page = await browser.newPage({locale:'zh-CN', viewport: { width, height: 900 } });
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      let submissions = 0;
      let failing = false;
      // All API calls are mocked; never submit to a live queue.
      await page.route('**/api/site.php', route => route.fulfill({json:{data:{site_name:'QSL Test'}}}));
      await page.route('**/api/oqrs.php*', async route => {
        if (route.request().method() === 'GET') return route.fulfill({json:{data:{stations:[{station_id:1,station_callsign:'TESTOWNER'}],eqsl_enabled:false}}});
        if (new URL(route.request().url()).searchParams.get('action') === 'match') return route.fulfill({json:{data:{matched:true,timezone:'UTC',utc:'2026-01-01 12:34:00',log_utc:'2026-01-01 12:34:00',band:'20m'}}});
        submissions++;
        const data = route.request().postDataJSON();
        assert.equal(data.callsign, 'TEST1');
        assert.equal(data.date, '2026-01-01');
        assert.equal(data.station_id, '1');
        await route.fulfill(failing ? {status: 503, json: {error: '测试服务暂不可用'}} : {json: {data: {accepted: true}}});
      });
      await page.goto(`${base}/request`);
      await page.locator('#oqrsManual').click(); // the full form (QSO not in the log)
      await page.waitForFunction(() => document.getElementById('oqrsFields')?.disabled===false);
      assert.equal(await page.locator('iframe').count(), 0);
      assert.equal(await page.getByText('公开 QSO 日志').count(), 0);
      await page.locator('#oqrsCallsign').fill('TEST1');
      await page.locator('#oqrsDateTimeYear').pressSequentially('202601011234');
      await page.locator('#oqrsFrequency').fill('14.074');
      await page.locator('#oqrsMode').fill('SSB');
      await page.locator('#oqrsSubmit').click();
      assert.equal(submissions, 0, 'Direct address should be required');
      await page.locator('#oqrsAddress').fill('测试收件人\n测试地址');
      failing = true;
      await page.locator('#oqrsSubmit').click();
      await page.waitForFunction(() => document.getElementById('oqrsStatus').textContent === '测试服务暂不可用');
      assert.equal(await page.locator('#oqrsCallsign').inputValue(), 'TEST1');
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
      await page.screenshot({path: path.join(os.tmpdir(), `qsl-oqrs-${width}.png`), fullPage: true});
      failing = false;
      await page.locator('#oqrsRoute').selectOption('B');
      await page.locator('#oqrsAddress').fill('');
      await page.locator('#oqrsSubmit').click();
      await page.waitForFunction(() => document.getElementById('oqrsStatus').textContent === '申请已提交，等待电台审核。');
      assert.equal(await page.locator('#oqrsCallsign').inputValue(), '');
      assert.equal(submissions, 2);
      assert.deepEqual(errors, []);
      await page.close();
    }
    console.log('PASS: desktop/mobile native OQRS form, frequency input, no iframe/public log, required address, bureau optional address, error retry and success reset. All API calls mocked.');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
