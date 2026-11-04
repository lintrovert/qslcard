const assert = require('node:assert/strict');
const path = require('node:path');
const os = require('node:os');
const { chromium } = require(process.env.QSL_NODE_MODULES ? path.join(process.env.QSL_NODE_MODULES, 'playwright') : 'playwright');
(async () => {
  const browser = await chromium.launch({headless: true, channel: 'chrome'});
  try {
    for (const width of [1280, 390]) {
      const page = await browser.newPage({locale:'zh-CN',viewport: {width, height: 900}});
      const queries = [];
      await page.route('**/api/site.php', route => route.fulfill({json: {data: {site_name: 'QSL Test', account_login: false, mail_enabled: false}}}));
      await page.route('**/api/wavelog.php?**', route => {
        const params = new URL(route.request().url()).searchParams;
        queries.push(Object.fromEntries(params));
        const pageNumber = Number(params.get('page'));
        return route.fulfill({json: {data: {
          rows: [{id: pageNumber, call: pageNumber === 1 ? 'BA1TEST' : 'JA1BA1/P', qso_date: '2026-01-01', band: '20m', mode: 'SSB'}],
          meta: {total: 26, total_pages: 2, has_more: pageNumber === 1}
        }}});
      });
      await page.goto('http://127.0.0.1:8090/wavelog');
      await page.waitForFunction(() => !document.getElementById('wlRefresh').disabled);
      await page.locator('#wlCall').fill('ba1');
      await page.locator('#wlSinceYear').fill('2026-01-01');
      await page.locator('#wlFilter button[type="submit"]').click();
      await page.waitForFunction(() => !document.getElementById('wlRefresh').disabled);
      assert.equal(queries.at(-1).keyword, 'ba1');
      assert.equal(queries.at(-1).callsign, undefined);
      assert.equal(queries.at(-1).page, '1');
      await page.locator('#wlNext').click();
      await page.waitForFunction(() => document.getElementById('wlRows').textContent.includes('JA1BA1/P'));
      assert.equal(queries.at(-1).page, '2');
      assert.equal(queries.at(-1).qso_since, '2026-01-01');
      assert.equal(queries.at(-1).keyword, 'ba1');
      assert.ok(await page.locator('#wlNext').isDisabled());
      await page.screenshot({path: path.join(os.tmpdir(), `qsl-keyword-${width}.png`), fullPage: true});
      await page.locator('#wlCall').fill('test');
      await page.locator('#wlFilter button[type="submit"]').click();
      await page.waitForFunction(() => !document.getElementById('wlRefresh').disabled);
      assert.equal(queries.at(-1).page, '1');
      assert.equal(queries.at(-1).keyword, 'test');
      await page.close();
    }
    console.log('PASS: desktop/mobile keyword parameter, preserved date filter, pagination and search page reset');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
