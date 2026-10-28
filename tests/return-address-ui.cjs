const assert = require('node:assert/strict');
const path = require('node:path');
const os = require('node:os');
const { chromium } = require(process.env.QSL_NODE_MODULES
  ? path.join(process.env.QSL_NODE_MODULES, 'playwright') : 'playwright');

(async () => {
  const browser = await chromium.launch({ headless: true, channel: 'chrome' });
  const base = process.env.QSL_TEST_URL || 'http://127.0.0.1:8090';
  try {
    for (const width of [1280, 390]) {
      const page = await browser.newPage({locale:'zh-CN', viewport: { width, height: 900 } });
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      let ownerAddress = 'Owner address\nHong Kong';
      let confirmed = false;
      let incomingReceived = false;
      await page.route('**/api/**', async route => {
        const request = route.request();
        const url = new URL(request.url());
        let data;
        if (url.pathname.endsWith('/site.php')) {
          data = { site_name: 'QSL Test', account_login: false, mail_enabled: false };
        } else if (url.pathname.endsWith('/settings.php')) {
          if (request.method() === 'PUT') ownerAddress = request.postDataJSON().return_address;
          data = { return_address: ownerAddress };
        } else if (url.pathname.endsWith('/cards.php')) {
          data = [];
        } else if (url.pathname.endsWith('/tracking.php')) {
          data = { carriers: [{ code: 'cn_letter', name: '中国邮政平信' }], auto: false, tracking: null };
        } else if (url.pathname.endsWith('/public.php')) {
          if (request.method() === 'POST') {
            assert.deepEqual(request.postDataJSON(), { visitor_message: '73!' });
            confirmed = true;
          }
          data = { call_sign: 'TEST', record_no: 'QSL-TEST', sent_date: '2026-10-30',
            status: confirmed ? 'received' : 'sent', received_date: confirmed ? '2026-10-30' : null,
            incoming_card_received: incomingReceived };
          if (confirmed && !incomingReceived) data.return_address = ownerAddress;
        } else if (request.method() === 'GET' && url.pathname.endsWith('.php')) {
          data = {}; // other Settings-page reads (account, sessions, appearance …) are not part of this test
        } else { throw new Error(`Unexpected API: ${url.pathname}`); }
        await route.fulfill({ json: { data } });
      });
      // the default address is edited in Settings → Shipping
      await page.goto(`${base}/account#tab-shipping`);
      // the section is open by default on the Settings page
      await page.waitForFunction(() => document.getElementById('ownerSettings').open);
      await page.waitForFunction(() => !document.getElementById('defaultReturnAddress').disabled);
      assert.equal(await page.locator('#defaultReturnAddress').inputValue(), ownerAddress);
      ownerAddress = 'Owner <img src=x onerror=alert(1)>\n' + 'LongAddress'.repeat(35);
      await page.locator('#defaultReturnAddress').fill(ownerAddress);
      await page.locator('#saveOwnerSettings').click();
      await page.waitForFunction(() => document.getElementById('ownerSettingsStatus').textContent === '默认地址已保存');
      // the records editor (Vue) previews it, as text
      await page.goto(`${base}/`);
      await page.click('#newBtn');
      await page.waitForFunction(owner => document.getElementById('returnAddressPreview')?.textContent.includes(owner), ownerAddress);
      assert.equal(await page.locator('#returnAddressPreview img').count(), 0);
      await page.locator('#returnAddress').fill('QSO override');
      assert.ok((await page.locator('#returnAddressPreview').textContent()).endsWith('QSO override'));
      await page.locator('#returnAddress').fill('');
      assert.ok((await page.locator('#returnAddressPreview').textContent()).includes(ownerAddress));
      await page.locator('#incomingCardReceived').click();
      assert.ok((await page.locator('#returnAddressPreview').textContent()).includes('已隐藏'));
      await page.locator('#incomingCardReceived').click();
      assert.ok((await page.locator('#returnAddressPreview').textContent()).includes(ownerAddress));
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
      await page.screenshot({ path: path.join(os.tmpdir(), `qsl-owner-admin-${width}.png`), fullPage: true });
      await page.goto(`${base}/confirm?token=fixture`);
      await page.waitForFunction(() => !document.getElementById('confirmButton').disabled);
      assert.equal(await page.locator('#returnAddressSection').isVisible(), false);
      assert.equal(await page.locator('#ownerReturnAddress').textContent(), '');
      await page.locator('#visitorMessage').fill('73!');
      await page.locator('#confirmButton').click();
      await page.locator('#returnAddressSection').waitFor({ state: 'visible' });
      assert.equal(await page.locator('#ownerReturnAddress').textContent(), ownerAddress);
      assert.equal(await page.locator('#ownerReturnAddress img').count(), 0);
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
      await page.screenshot({ path: path.join(os.tmpdir(), `qsl-owner-confirm-${width}.png`), fullPage: true });
      await page.reload();
      await page.locator('#returnAddressSection').waitFor({ state: 'visible' });
      assert.equal(await page.locator('#ownerReturnAddress').textContent(), ownerAddress);
      incomingReceived = true;
      await page.reload();
      await page.waitForFunction(() => !document.getElementById('confirmButton').disabled);
      assert.equal(await page.locator('#returnAddressSection').isVisible(), false);
      assert.equal(await page.locator('#ownerReturnAddress').textContent(), '');
      await page.screenshot({ path: path.join(os.tmpdir(), `qsl-incoming-received-${width}.png`), fullPage: true });
      incomingReceived = false;
      await page.reload();
      await page.locator('#returnAddressSection').waitFor({ state: 'visible' });
      assert.equal(await page.locator('#ownerReturnAddress').textContent(), ownerAddress);
      assert.deepEqual(errors, []);
      await page.close();
    }
    console.log('PASS: desktop/mobile default save, override preview, receipt visibility, revisit, safe text rendering, no horizontal overflow');
    console.log(`Screenshots: ${os.tmpdir()}\\qsl-owner-*.png`);
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
