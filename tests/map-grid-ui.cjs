const assert = require('node:assert/strict');
const path = require('node:path');
const os = require('node:os');
const {chromium} = require(process.env.QSL_NODE_MODULES ? path.join(process.env.QSL_NODE_MODULES, 'playwright') : 'playwright');
(async () => {
  const browser = await chromium.launch({headless: true, channel: 'chrome'});
  try {
    for (const type of ['tianditu_c', 'xyz']) {
      for (const width of [1280, 390]) {
        const page = await browser.newPage({locale:'zh-CN',viewport: {width, height: 900}, deviceScaleFactor: width === 390 ? 2 : 1});
        await page.addInitScript((()=>{if(location.pathname!=='/login'&&!sessionStorage.getItem('qsl_admin_token'))sessionStorage.setItem('qsl_admin_token','fixture')})); // a signed-in administrator (admin pages need one)
        const errors = []; page.on('pageerror', error => errors.push(error.message));
        await page.addInitScript(() => {
          window.gridLabels = [];
          const original = CanvasRenderingContext2D.prototype.fillText;
          CanvasRenderingContext2D.prototype.fillText = function(text, ...args) {
            if (this.canvas.classList.contains('maidenhead-grid')) window.gridLabels.push(String(text));
            return original.call(this, text, ...args);
          };
        });
        await page.route('**/api/site.php', route => route.fulfill({json: {data: {site_name: 'Grid Test'}}}));
        await page.route('**/api/received.php', route => route.fulfill({json: {data: {cards: [], origin_grid: 'OM89XP', map: {
          map_type: type, tile_url: type === 'tianditu_c' ? 'https://t0.tianditu.gov.cn/img_c/wmts?tk=fixture' : 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', attribution: 'TEST', show_labels: 0
        }}}}));
        // Tile imagery is not needed for overlay geometry; real tiles have a separate gallery test.
        await page.route('https://*.tianditu.gov.cn/**', route => route.fulfill({status: 204}));
        await page.route('https://tile.openstreetmap.org/**', route => route.fulfill({status: 204}));
        await page.goto('http://127.0.0.1:8090/received');
        await page.locator('.maidenhead-grid').waitFor();
        for (const [zoom, digits] of [[4, 2], [8, 4], [12, 6], [16, 8]]) {
          await page.evaluate(zoom => { window.gridLabels = []; map.setView(QslGrid.center('OM89XP'), zoom, {animate: false}); gridLayer.redraw(); }, zoom);
          assert.equal(await page.locator('.maidenhead-grid').getAttribute('data-precision'), String(digits));
          const state = await page.evaluate(() => {
            const canvas = document.querySelector('.maidenhead-grid');
            const bytes = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data;
            let drawn = 0; for (let i = 3; i < bytes.length; i += 4) if (bytes[i]) drawn++;
            return {drawn, labels: window.gridLabels, pointer: getComputedStyle(canvas).pointerEvents, width: canvas.width, size: map.getSize().x, ratio: Math.min(devicePixelRatio, 2)};
          });
          assert.ok(state.drawn > 100, 'Blank grid canvas');
          assert.ok(state.labels.length > 0, 'No locator labels');
          assert.ok(state.labels.every(code => code.length === digits && /^[A-R]{2}(?:\d{2}(?:[A-X]{2}(?:\d{2})?)?)?$/.test(code)));
          assert.equal(state.pointer, 'none');
          assert.equal(state.width, state.size * state.ratio);
        }
        await page.evaluate(() => { map.setView([0, 180.1], 8, {animate: false}); window.gridLabels = []; gridLayer.redraw(); });
        const labels = await page.evaluate(() => window.gridLabels);
        assert.ok(labels.some(code => code.startsWith('R')) && labels.some(code => code.startsWith('A')), 'Dateline labels did not wrap');
        await page.locator('#mapGrid').uncheck();
        assert.equal(await page.locator('.maidenhead-grid').count(), 0);
        await page.locator('#mapGrid').check();
        assert.equal(await page.locator('.maidenhead-grid').count(), 1);
        await page.locator('#mapHome').click();
        await page.locator('.station-marker').hover();
        await page.getByText('台站位置', {exact: true}).waitFor({state: 'visible'});
        await page.mouse.move(0, 0);
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
        await page.locator('#qslMap').screenshot({path: path.join(os.tmpdir(), `qsl-grid-test-${type}-${width}.png`)});
        assert.deepEqual(errors, []); await page.close();
      }
    }
    console.log('PASS: Maidenhead grid pixels/labels, 2/4/6/8 precision, geographic/Mercator, dateline wrapping, retina sizing, toggle, marker hover, desktop/mobile. Mock base tiles.');
  } finally { await browser.close(); }
})().catch(error => {console.error(error); process.exitCode = 1;});
