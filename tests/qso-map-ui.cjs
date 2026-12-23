// QSO map (Maps → QSO 地图), mocked APIs: grid-square circles and routes on the flat map, the dots / lines / heat layer
// choice (heat strongest at the busiest square, nothing far from any square, legend, small dots that still open
// popups, remembered), grid toggle, popups, filters sent to the server (bands in wavelength order), a half-typed date
// refused, the truncated and not-connected states, the table view, and the 3D globe (dots drawn where the projection
// puts them, hover names the square, drag / keys / reset, heat on the globe, the choice remembered). Light desktop
// and dark phone; no page errors or overflow.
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
      const page = await browser.newPage({locale: 'zh-CN', viewport: {width, height: 900}, deviceScaleFactor: width < 600 ? 2 : 1}), errors = [], requests = [], logRequests = [];
      await page.addInitScript(t => { localStorage.setItem('qsl_theme', t); sessionStorage.setItem('qsl_admin_token', 'fixture'); }, theme);
      page.on('pageerror', e => errors.push(e.message));
      let mode = 'ok';
      await page.route('https://tile.openstreetmap.org/**', r => r.fulfill({status: 204}));
      await page.route('**/api/**', r => {
        const url = new URL(r.request().url()), name = url.pathname.split('/').pop();
        if (name === 'site.php') return r.fulfill({json: {data: {site_name: 'T', account_login: true, log_available: true}}});
        if (name === 'qso-map.php') {
          requests.push(Object.fromEntries(url.searchParams));
          if (mode === 'off') return r.fulfill({json: {data: {configured: true, map, origin_grid: 'OM89XP', squares: [], truncated: false, total: 0, located: 0, bands: [], modes: [], stations: []}}});
          return r.fulfill({json: {data: {configured: true, map, origin_grid: 'OM89XP', squares, truncated: mode === 'many', total: 700, located: 580,
            bands: ['15m', '160m', '20m', '40m', '6m', '2m', '70cm'], modes: ['CW', 'FT8', 'SSB'], stations: [{id: 1, callsign: 'BA1TEST', name: ''}, {id: 2, callsign: 'BA1TEST/P', name: 'Portable'}]}}});
        }
        // the LogBook's QSO log under the map
        if (name === 'logbook.php') {
          logRequests.push(Object.fromEntries(url.searchParams));
          return r.fulfill({json: {data: {rows: [{id: 11, call: 'JA1ABC', qso_date: '2026-01-02 03:04:00', band: '20m', mode: 'FT8', frequency_hz: 14074000, rst_sent: '-10', rst_rcvd: '-12', receipt_indicators: {}}], meta: {total: 1, total_pages: 1, has_more: false}}}});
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
      // layers: dots, lines (default), heat
      assert.equal(await page.locator('#qsoMapLines').getAttribute('aria-pressed'), 'true', 'Lines by default');
      assert.equal(await page.evaluate(() => qsoMap.hasLayer(qsoHeat)), false);
      await page.locator('#qsoMapDots').click();
      assert.equal(await page.evaluate(() => qsoMap.hasLayer(qsoLines)), false);
      assert.equal(await page.evaluate(() => qsoCircles.getLayers().length), 8, 'Circles stay without the routes');
      await page.locator('#qsoMapLines').click();
      assert.equal(await page.evaluate(() => qsoMap.hasLayer(qsoLines)), true);
      assert.equal(await page.locator('#qsoMapHeatLegend').count(), 0);
      await page.locator('#qsoMapHeat').click();
      assert.deepEqual(await page.evaluate(() => [qsoMap.hasLayer(qsoLines), qsoMap.hasLayer(qsoHeat)]), [false, true], 'Heat replaces the routes');
      assert.equal(await page.locator('#qsoMapHeat').getAttribute('aria-pressed'), 'true');
      assert.ok(await page.evaluate(() => qsoCircles.getLayers().every(c => c.getRadius() === 2)), 'Small dots over the heat');
      assert.match(await page.locator('#qsoMapHeatLegend').innerText(), /QSO 密度\s*少\s*多/);
      const heatAt = latLng => page.evaluate(latLng => {
        const canvas = document.querySelector('#qsoMapCanvas canvas.qso-heat'), p = qsoMap.latLngToContainerPoint(latLng);
        return canvas.getContext('2d').getImageData(Math.round(p.x), Math.round(p.y), 1, 1).data[3];
      }, latLng);
      const [busy, quiet, empty] = [await heatAt(await page.evaluate(() => QslGrid.center('OL72'))), await heatAt(await page.evaluate(() => QslGrid.center('GG66'))), await heatAt([-60, -150])];
      assert.ok(busy > quiet && quiet > 0 && empty === 0, `Heat strongest at the busiest square, none far away (${busy} / ${quiet} / ${empty})`);
      await page.evaluate(() => qsoCircles.getLayers()[1].openPopup());
      assert.ok((await page.locator('.qso-map-popup').innerText()).includes('PM95'), 'Dots over the heat still open popups');
      await page.evaluate(() => qsoMap.closePopup());
      const zoomedOut = await heatAt(await page.evaluate(() => QslGrid.center('PM95')));
      await page.evaluate(() => qsoMap.setView(QslGrid.center('PM95'), 6));
      assert.ok(await heatAt(await page.evaluate(() => QslGrid.center('PM95'))) > 0 && zoomedOut > 0, 'Heat redrawn after zooming');
      await page.screenshot({path: path.join(os.tmpdir(), `qsl-qso-heat-${width}.png`)});
      await page.locator('#qsoMapLines').click();
      assert.equal(await page.evaluate(() => qsoMap.hasLayer(qsoHeat)), false);
      assert.ok(await page.evaluate(() => qsoCircles.getLayers()[0].getRadius() > 2), 'Sized circles again');
      assert.equal(await page.locator('.maidenhead-grid').count(), 0, 'Grid overlay off by default');
      await page.locator('#qsoMapGrid').check(); await page.locator('.maidenhead-grid').waitFor();
      await page.locator('#qsoMapGrid').uncheck(); assert.equal(await page.locator('.maidenhead-grid').count(), 0);
      await page.locator('#qsoMapHome').click();
      assert.equal(await page.evaluate(() => qsoMap.getZoom()), 6);
      await page.locator('#qsoMapAll').click();
      assert.ok(await page.evaluate(() => qsoMap.getZoom() < 4));

      // the LogBook's QSO log right under the map: rows, no filter form or row selection of its own
      await page.waitForSelector('#qsoMapLog #wlRows tr');
      assert.match(await page.locator('#qsoMapLog').textContent(), /QSO 日志[\s\S]*JA1ABC/);
      assert.equal(await page.locator('#qsoMapLog #wlFilter, #qsoMapLog .wl-select, #qsoMapLog #logSyncBar').count(), 0, 'Embedded log: no own filters, selection or sync bar');
      assert.ok(await page.evaluate(() => { const map = document.querySelector('section[aria-label="QSO 地图"]'); return map.nextElementSibling === document.getElementById('qsoMapLog'); }), 'Log right under the map');
      assert.deepEqual(logRequests.at(-1), {resource: 'qso', page: '1'}, 'All QSOs at first');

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
      await page.waitForFunction(() => document.getElementById('qsoMapStatus')?.textContent.includes('仅显示'));
      assert.deepEqual(requests.shift(), {keyword: 'ja1', station_id: '2', band: '20m', mode: 'FT8', qso_since: '2026-01-02'});
      await page.waitForFunction(() => true);
      await page.waitForTimeout(200);
      assert.deepEqual(logRequests.at(-1), {resource: 'qso', page: '1', keyword: 'ja1', station_id: '2', band: '20m', mode: 'FT8', qso_since: '2026-01-02'}, 'The log follows the map query');
      assert.match(await page.locator('#qsoMapStatus').textContent(), /仅显示 QSO 最多的 8 个网格/);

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
      await globe.evaluate(el => el.scrollIntoView({block: 'center'}));   // the whole globe on screen, also on a phone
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
      // heat on the globe: the sea next to PM95 turns blue; the dot is small and the tip still works
      const beside = async () => { const s = await spot('PM95'); return page.evaluate(({x, y}) => { const el = document.getElementById('qsoGlobe'), r = el.getBoundingClientRect(), k = el.width / r.width; return [...el.getContext('2d').getImageData(Math.round((x - r.left + 9) * k), Math.round((y - r.top) * k), 1, 1).data.slice(0, 3)]; }, s); };
      await page.locator('#qsoMapDots').click(); await page.waitForTimeout(150);
      assert.equal(await globe.getAttribute('data-layer'), 'dots');
      const plain = await beside();
      await page.locator('#qsoMapHeat').click(); await page.waitForTimeout(150);
      assert.equal(await globe.getAttribute('data-layer'), 'heat');
      const hot = await beside();
      assert.ok(hot[2] - hot[0] > 25 && hot.some((v, i) => Math.abs(v - plain[i]) > 20), `Heat drawn on the globe (${hot} vs ${plain})`);
      assert.ok(await page.locator('#qsoMapHeatLegend').isVisible(), 'Legend with the globe');
      const again = await spot('PM95');   // clicking the toolbar may have scrolled the page
      await page.mouse.move(again.x, again.y); await page.getByText(/^PM95 · 120 条 QSO/).waitFor();
      await page.screenshot({path: path.join(os.tmpdir(), `qsl-qso-globe-heat-${width}.png`)});
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'No overflow (globe)');
      await page.screenshot({path: path.join(os.tmpdir(), `qsl-qso-globe-${width}.png`), fullPage: true});

      // the choice is remembered; no QSOs → says so
      mode = 'off';
      await page.reload();
      await page.waitForFunction(() => document.getElementById('qsoMapStatus')?.textContent.includes('暂无符合条件且带网格的 QSO'));
      assert.equal(await page.locator('#qsoMapGlobe').getAttribute('aria-pressed'), 'true');
      assert.equal(await page.locator('#qsoMapHeat').getAttribute('aria-pressed'), 'true', 'Layer remembered');
      assert.equal(await page.locator('#qsoMapHeatLegend').count(), 0, 'No legend without squares');
      assert.equal(await page.locator('#qsoGlobe').getAttribute('data-points'), '0');
      assert.equal(await page.locator('#qsoMapTable').count(), 0);
      await page.locator('#qsoMapFlat').click();
      await page.waitForFunction(() => window.qsoCircles?.getLayers().length === 0);
      assert.deepEqual(errors, []);
      await page.close();
    }
    console.log('PASS: QSO map — circles sized by count, routes, popups, dots/lines/heat layers (heat by QSO count, legend, globe heat, remembered), grid toggle, station and overview buttons, filters sent (bands by wavelength, half-typed date refused), truncated and not-connected states, table view, the LogBook QSO log under the map following the map query; 3D globe dots at projected spots, hover tip, drag/keys/reset, view remembered; light desktop and dark phone. Mock APIs only.');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
