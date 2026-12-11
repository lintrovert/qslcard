// QSO map (Maps → QSO 地图), mocked APIs: grid-square circles and routes on the flat map, line / grid toggles,
// popups, filters sent to the server (bands in wavelength order), a half-typed date refused, the truncated and
// not-connected states, the table view, and the 3D globe (dots drawn where the projection puts them, hover names
// the square, drag / keys / reset, the choice remembered). Light desktop and dark phone; no page errors or overflow.
const assert = require('node:assert/strict');
const path = require('node:path');
const os = require('node:os');
const {chromium} = require('./playwright.cjs');
const base = 'http://127.0.0.1:8090';
const squares = [['OL72', 300, ['BG7ABC', 'BH7XYZ']], ['PM95', 120, ['JA1AAA', 'JA1BBB']], ['JO62', 60, ['DL1XYZ']], ['FN42', 40, ['K1ABC']],
  ['QF56', 25, ['VK2AAA']], ['IO91', 15, ['G4ABC']], ['KP20', 12, ['OH2AB']], ['GG66', 8, ['PY2AA']]]
  .map(([grid, qsos, calls]) => ({grid, qsos, calls: calls.length, confirmed: Math.round(qsos / 3), last: '2026-11-30 12:00:00', bands: ['20m', '40m', '160m'], call_list: calls}));
const map = {map_type: 'xyz', tile_url: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', attribution: 'TEST', show_labels: 0, origin_grid: 'OM89XP'};
(async () => {
  const browser = await chromium.launch({headless: true, channel: 'chrome'});
  try {
    for (const [width, theme] of [[1280, 'light'], [390, 'dark']]) {
      const page = await browser.newPage({locale: 'zh-CN', viewport: {width, height: 900}, deviceScaleFactor: width < 600 ? 2 : 1}), errors = [], requests = [];
      await page.addInitScript(t => { localStorage.setItem('qsl_theme', t); sessionStorage.setItem('qsl_admin_token', 'fixture'); }, theme);
      page.on('pageerror', e => errors.push(e.message));
      let mode = 'ok';
      await page.route('https://tile.openstreetmap.org/**', r => r.fulfill({status: 204}));
      await page.route('**/api/**', r => {
        const url = new URL(r.request().url()), name = url.pathname.split('/').pop();
        if (name === 'site.php') return r.fulfill({json: {data: {site_name: 'T', account_login: true, wavelog_available: true}}});
        if (name === 'qso-map.php') {
          requests.push(Object.fromEntries(url.searchParams));
          if (mode === 'off') return r.fulfill({json: {data: {configured: false, map, origin_grid: 'OM89XP'}}});
          return r.fulfill({json: {data: {configured: true, map, origin_grid: 'OM89XP', squares, truncated: mode === 'many', total: 700, located: 580,
            bands: ['15m', '160m', '20m', '40m', '6m', '2m', '70cm'], modes: ['CW', 'FT8', 'SSB'], stations: [1, 2]}}});
        }
        return r.fulfill({json: {data: {}}});
      });

      // flat map: one circle per square, a route from the station to each, popups
      await page.goto(`${base}/qso-map`);
      await page.waitForFunction(() => window.qsoCircles?.getLayers().length === 8);
      assert.deepEqual(requests.shift(), {}, 'First read has no filters');
      assert.equal(await page.evaluate(() => qsoLines.getLayers().length), 8);
      assert.match(await page.locator('#qsoMapStatus').textContent(), /8 个网格，580 条 QSO（共 700 条/);
      assert.ok(await page.evaluate(() => qsoCircles.getLayers()[0].getRadius() > qsoCircles.getLayers()[7].getRadius()), 'Circle size follows the QSO count');
      assert.ok(await page.evaluate(() => { const b = qsoMap.getBounds(); return qsoCircles.getLayers().every(c => b.contains(c.getLatLng())); }), 'All squares in view');
      await page.evaluate(() => qsoCircles.getLayers()[1].openPopup());
      const popup = await page.locator('.qso-map-popup').innerText();
      for (const text of ['PM95', '120 条 QSO，2 个呼号，40 条已确认', '160m · 40m · 20m', '最近通联 2026-11-30 12:00 UTC', 'JA1AAA JA1BBB']) assert.ok(popup.includes(text), `Popup has ${text}`);
      await page.evaluate(() => qsoMap.closePopup());
      await page.locator('#qsoMapLines').uncheck();
      assert.equal(await page.evaluate(() => qsoMap.hasLayer(qsoLines)), false);
      await page.locator('#qsoMapLines').check();
      assert.equal(await page.evaluate(() => qsoMap.hasLayer(qsoLines)), true);
      assert.equal(await page.locator('.maidenhead-grid').count(), 0, 'Grid overlay off by default');
      await page.locator('#qsoMapGrid').check(); await page.locator('.maidenhead-grid').waitFor();
      await page.locator('#qsoMapGrid').uncheck(); assert.equal(await page.locator('.maidenhead-grid').count(), 0);
      await page.locator('#qsoMapHome').click();
      assert.equal(await page.evaluate(() => qsoMap.getZoom()), 6);
      await page.locator('#qsoMapAll').click();
      assert.ok(await page.evaluate(() => qsoMap.getZoom() < 4));

      // filters: wavelength order, sent as query parameters; a half-typed date is refused
      assert.deepEqual(await page.locator('#qsoMapBand option').allTextContents(), ['全部波段', '160m', '40m', '20m', '15m', '6m', '2m', '70cm']);
      assert.ok(await page.locator('#qsoMapStation').isVisible(), 'Station filter shown when the log has several stations');
      await page.locator('#qsoMapCall').fill('ja1');
      await page.locator('#qsoMapBand').selectOption('20m'); await page.locator('#qsoMapMode').selectOption('FT8'); await page.locator('#qsoMapStation').selectOption('2');
      await page.locator('#qsoMapSinceYear').fill('2026');
      await page.locator('#qsoMapFilter button[type=submit]').click();
      await page.waitForTimeout(300);
      assert.equal(requests.length, 0, 'Half-typed date not searched');
      await page.locator('#qsoMapSinceYear').fill('');
      for (const [part, value] of [['Year', '2026'], ['Month', '01'], ['Day', '02']]) await page.locator(`#qsoMapSince${part}`).fill(value);
      mode = 'many';
      await page.locator('#qsoMapFilter button[type=submit]').click();
      await page.waitForFunction(() => document.getElementById('qsoMapStatus')?.textContent.includes('只显示'));
      assert.deepEqual(requests.shift(), {keyword: 'ja1', station_id: '2', band: '20m', mode: 'FT8', qso_since: '2026-01-02'});
      assert.match(await page.locator('#qsoMapStatus').textContent(), /只显示 QSO 最多的 8 个网格/);

      // the squares as a table
      await page.locator('#qsoMapTable summary').click();
      assert.equal(await page.locator('#qsoMapTable tbody tr').count(), 8);
      assert.deepEqual(await page.locator('#qsoMapTable tbody tr').first().locator('td').allTextContents(), ['OL72', '300', '2', '100', '160m · 40m · 20m', '2026-11-30']);
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'No overflow (map)');
      await page.screenshot({path: path.join(os.tmpdir(), `qsl-qso-map-${width}.png`), fullPage: true});

      // 3D globe: lazy chunk, dots where the orthographic projection puts them, hover tip, turning and reset
      await page.locator('#qsoMapGlobe').click();
      const globe = page.locator('#qsoGlobe'); await globe.waitFor();
      assert.equal(await globe.getAttribute('data-points'), '8');
      assert.equal(await page.evaluate(() => window.qsoMap), null, 'Flat map removed while the globe shows');
      const spot = async grid => page.evaluate(grid => {
        // the globe starts centred on (station longitude, 0.6 × station latitude)
        const rad = Math.PI / 180, [lat0, lng0] = QslGrid.center('OM89XP'), [lat, lng] = QslGrid.center(grid), phi0 = lat0 * 0.6 * rad
        const el = document.getElementById('qsoGlobe'), rect = el.getBoundingClientRect(), r = rect.width / 2 - 4, dl = (lng - lng0) * rad, phi = lat * rad
        const x = r * Math.cos(phi) * Math.sin(dl), y = r * (Math.cos(phi0) * Math.sin(phi) - Math.sin(phi0) * Math.cos(phi) * Math.cos(dl))
        const px = rect.width / 2 + x, py = rect.height / 2 - y, ratio = el.width / rect.width
        const [red, green, blue] = el.getContext('2d').getImageData(Math.round(px * ratio), Math.round(py * ratio), 1, 1).data
        return {x: rect.left + px, y: rect.top + py, rgb: [red, green, blue]};
      }, grid);
      await page.waitForTimeout(300);   // first frame
      const primary = await page.evaluate(() => { const c = document.createElement('canvas').getContext('2d'); c.fillStyle = getComputedStyle(document.documentElement).getPropertyValue('--primary').trim(); c.fillRect(0, 0, 1, 1); return [...c.getImageData(0, 0, 1, 1).data.slice(0, 3)]; });
      const japan = await spot('PM95');
      assert.ok(japan.rgb.every((v, i) => Math.abs(v - primary[i]) < 30), `Dot drawn in the primary colour at PM95 (${japan.rgb} vs ${primary})`);
      await page.mouse.move(japan.x, japan.y);
      await page.getByText(/^PM95 · 120 条 QSO/).waitFor();
      const before = await globe.evaluate(el => el.toDataURL());
      await page.mouse.down(); await page.mouse.move(japan.x + 120, japan.y + 30, {steps: 5}); await page.mouse.up();
      await page.waitForTimeout(100);
      assert.notEqual(await globe.evaluate(el => el.toDataURL()), before, 'Drag turns the globe');
      await page.locator('#qsoGlobeReset').click(); await page.waitForTimeout(100);
      assert.equal(await globe.evaluate(el => el.toDataURL()), before, 'Reset returns to the station view');
      await globe.focus(); await page.keyboard.press('ArrowLeft'); await page.keyboard.press('+'); await page.waitForTimeout(100);
      assert.notEqual(await globe.evaluate(el => el.toDataURL()), before, 'Keys turn and zoom');
      await page.keyboard.press('Home'); await page.waitForTimeout(100);
      assert.equal(await globe.evaluate(el => el.toDataURL()), before, 'Home resets');
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'No overflow (globe)');
      await page.screenshot({path: path.join(os.tmpdir(), `qsl-qso-globe-${width}.png`), fullPage: true});

      // the choice is remembered; not connected → no data, says so
      mode = 'off';
      await page.reload();
      await page.waitForFunction(() => document.getElementById('qsoMapStatus')?.textContent.includes('尚未连接 Wavelog'));
      assert.equal(await page.locator('#qsoMapGlobe').getAttribute('aria-pressed'), 'true');
      assert.equal(await page.locator('#qsoGlobe').getAttribute('data-points'), '0');
      assert.equal(await page.locator('#qsoMapTable').count(), 0);
      await page.locator('#qsoMapFlat').click();
      await page.waitForFunction(() => window.qsoCircles?.getLayers().length === 0);
      assert.deepEqual(errors, []);
      await page.close();
    }
    console.log('PASS: QSO map — circles sized by count, routes, popups, line/grid toggles, station and overview buttons, filters sent (bands by wavelength, half-typed date refused), truncated and not-connected states, table view; 3D globe dots at projected spots, hover tip, drag/keys/reset, view remembered; light desktop and dark phone. Mock APIs only.');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
