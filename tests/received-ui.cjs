const assert = require('node:assert/strict');
const path = require('node:path');
const os = require('node:os');
const {chromium} = require(process.env.QSL_NODE_MODULES ? path.join(process.env.QSL_NODE_MODULES, 'playwright') : 'playwright');
(async () => {
  const browser = await chromium.launch({headless: true, channel: 'chrome'});
  const context = await browser.newContext({locale:'zh-CN'});
  const api = 'http://127.0.0.1:8090/api';
  const headers = {'X-Admin-Token': process.env.QSL_TEST_ADMIN_TOKEN || ''};
  const ids = [];
  const prefix = 'TESTGL' + Date.now().toString().slice(-6);
  const mockTiles = process.env.QSL_MAP_TILE_FIXTURE === '1';
  try {
    const maker = await context.newPage();
    const png = await maker.evaluate(() => {
      const c = document.createElement('canvas'); c.width = 900; c.height = 570;
      const g = c.getContext('2d'); g.fillStyle = '#f5fafc'; g.fillRect(0, 0, 900, 570);
      g.fillStyle = '#176b5b'; g.fillRect(0, 0, 900, 140); g.fillStyle = 'white'; g.font = 'bold 64px sans-serif'; g.fillText('QSL TEST CARD', 35, 93);
      g.fillStyle = '#172018'; g.font = '32px sans-serif'; g.fillText('Maidenhead locator: OM89', 40, 235);
      g.fillText('Confirming our radio contact', 40, 310); g.fillText('73', 780, 500);
      return c.toDataURL('image/png').split(',')[1];
    });
    const tilePng = await maker.evaluate(() => {
      const canvas = document.createElement('canvas'); canvas.width = canvas.height = 256;
      const g = canvas.getContext('2d'); g.fillStyle = '#e5eef0'; g.fillRect(0, 0, 256, 256);
      g.strokeStyle = '#becfd4'; g.strokeRect(0, 0, 256, 256);
      g.fillStyle = '#657d85'; g.font = '14px sans-serif'; g.fillText('TEST TILE (not live map)', 28, 130);
      return canvas.toDataURL('image/png').split(',')[1];
    });
    await maker.close();
    for (const [i, grid] of ['OM89', 'PM95aa', 'FN31PR12', ''].entries()) {
      const res = await context.request.post(`${api}/cards.php`, {headers, data: {call_sign: prefix + String.fromCharCode(65 + i), sent_date: '2026-01-01', address: 'UI fixture', incoming_card_received: true, incoming_received_at: `2026-0${i + 1}-01T12:30`, incoming_grid: grid}});
      assert.equal(res.status(), 201); const card = (await res.json()).data; ids.push(card.id);
      const uploaded = await context.request.post(`${api}/card-images.php?card_id=${card.id}`, {headers, multipart: {image: {name: 'fixture.png', mimeType: 'image/png', buffer: Buffer.from(png, 'base64')}}});
      assert.equal(uploaded.status(), 201);
    }
    for (const width of [1280, 390]) {
      const page = await context.newPage(); await page.setViewportSize({width, height: 900});
      if (mockTiles) await page.route('https://*.tianditu.gov.cn/**', route => route.fulfill({contentType: 'image/png', body: Buffer.from(tilePng, 'base64')}));
      const errors = []; page.on('pageerror', error => { errors.push(error.message); console.error('PAGE ERROR:', error.message); });
      page.on('requestfailed', request => { if (request.url().includes('tianditu.gov.cn/') && request.failure()?.errorText !== 'net::ERR_ABORTED') console.error('Tile network error:', request.failure()?.errorText); });
      page.on('response', response => { if (response.url().includes('tianditu.gov.cn/') && (response.status() !== 200 || !(response.headers()['content-type'] || '').includes('image'))) console.error('Tile response:', response.status(), response.headers()['content-type']); });
      if (headers['X-Admin-Token']) await page.addInitScript(token => sessionStorage.setItem('qsl_admin_token', token), headers['X-Admin-Token']);
      await page.goto('http://127.0.0.1:8090/received');
      await page.waitForFunction(() => document.querySelectorAll('.received-row').length > 0).catch(async error => {
        console.error(await page.locator('#receivedStatus').textContent());
        await page.screenshot({path: path.join(os.tmpdir(), 'qsl-gallery-failure.png'), fullPage: true});
        throw error;
      });
      await page.locator('#receivedSearch').fill(prefix);
      assert.equal(await page.evaluate(() => map.options.crs.code), 'EPSG:4490');
      assert.equal(await page.locator('.received-row').count(), 4);
      assert.equal(await page.locator('.received-row h3').first().textContent(), prefix + 'D');
      assert.ok((await page.locator('#receivedStatus').textContent()).includes('1 条'));
      await page.locator('#mapAll').click();
      assert.ok(await page.evaluate(() => map.getZoom() < 5));
      assert.ok(await page.evaluate(() => markers.every(item => map.getBounds().contains(item.marker.getLatLng())) && map.getBounds().contains(origin.getLatLng())));
      assert.equal(await page.locator('.qsl-connection').count(), 3);
      assert.ok(await page.evaluate(() => connections.getLayers().every(line => line.getLatLngs()[0].equals(origin.getLatLng()))));
      assert.equal(await page.locator('.qsl-connection').first().evaluate(el => getComputedStyle(el).animationName), 'qsl-route-flow');
      assert.equal(await page.locator('.qsl-connection').first().evaluate(el => getComputedStyle(el).display), 'block');
      assert.equal(await page.evaluate(() => origin.getTooltip().options.permanent), false);
      const stationGeometry = await page.evaluate(() => {
        const marker = origin.getElement().getBoundingClientRect();
        const img = origin.getElement().querySelector('img').getBoundingClientRect();
        const rect = map.getContainer().getBoundingClientRect();
        const point = map.latLngToContainerPoint(origin.getLatLng());
        return {
          size: [marker.width, marker.height],
          image: [img.width, img.height],
          dx: img.x + img.width / 2 - marker.x - marker.width / 2,
          dy: img.y + img.height / 2 - marker.y - marker.height / 2,
          anchorX: marker.x + marker.width / 2 - rect.x - point.x,
          anchorY: marker.y + marker.height / 2 - rect.y - point.y,
        };
      });
      assert.deepEqual(stationGeometry.size, [26, 26]);
      assert.deepEqual(stationGeometry.image, [16, 16]);
      for (const key of ['dx', 'dy', 'anchorX', 'anchorY']) assert.ok(Math.abs(stationGeometry[key]) < 1, `${key}: marker not centered`);
      await page.locator('.station-marker').hover();
      await page.getByText('台站位置', {exact: true}).waitFor({state: 'visible'});
      await page.mouse.move(0, 0);
      await page.emulateMedia({reducedMotion: 'reduce'});
      assert.equal(await page.locator('.qsl-connection').first().evaluate(el => getComputedStyle(el).animationName), 'none');
      await page.emulateMedia({reducedMotion: 'no-preference'});
      await page.waitForFunction(() => {
        const tiles = [...document.querySelectorAll('.leaflet-tile')];
        return tiles.length && tiles.every(img => img.complete && img.naturalWidth > 0);
      });
      await page.screenshot({path: path.join(os.tmpdir(), `qsl-overview-${width}.png`), fullPage: true});
      await page.locator('#receivedSearch').fill(prefix + 'A');
      assert.equal(await page.locator('.qsl-connection').count(), 1);
      await page.locator('#receivedSearch').fill(prefix);
      for (const img of await page.locator('.received-photos img').all()) {
        await img.scrollIntoViewIfNeeded();
        await page.waitForFunction(element => element.complete && element.naturalWidth > 0, await img.elementHandle());
      }
      const four = page.locator('.received-row').filter({has: page.getByText(prefix + 'A', {exact: true})});
      await four.getByText('地图定位', {exact: true}).click();
      assert.equal(await page.locator('.qsl-connection').first().evaluate(el => getComputedStyle(el).display), 'none');
      await page.waitForFunction(() => [...document.querySelectorAll('.qsl-marker-content img')].some(img => img.complete && img.naturalWidth > 0));
      await page.waitForFunction(() => [...document.querySelectorAll('.leaflet-tile')].some(img => img.src.includes('tianditu.gov.cn/img_c/') && img.complete && img.naturalWidth > 0), null, {timeout: 20000}).catch(async error => {
        console.error('Map status:', await page.locator('#mapStatus').textContent());
        console.error('Tile geometry:', await page.evaluate(() => [...document.querySelectorAll('.leaflet-tile')].slice(0, 3).map(img => { const url = new URL(img.src); return [url.searchParams.get('TILEMATRIX'), url.searchParams.get('TILECOL'), url.searchParams.get('TILEROW')]; })));
        await page.screenshot({path: path.join(os.tmpdir(), 'qsl-tiles-failure.png'), fullPage: true});
        throw error;
      });
      await page.locator('.leaflet-popup-content .gallery-photo').waitFor({state: 'visible'});
      await page.waitForFunction(() => {
        const current = [...document.querySelectorAll('.leaflet-tile')].filter(img => new URL(img.src).searchParams.get('TILEMATRIX') === String(map.getZoom() + 1));
        return current.length > 0 && current.every(img => img.complete && img.naturalWidth > 0) && !map._panAnim?._inProgress;
      });
      await page.screenshot({path: path.join(os.tmpdir(), `qsl-received-${width}.png`), fullPage: true});
      await page.locator('.leaflet-popup-content .gallery-photo').click();
      await page.waitForFunction(() => { const img = document.querySelector('.photo-dialog .photo-full'); return img?.complete && img.naturalWidth > 0; });
      assert.ok(await page.locator('.photo-dialog').isVisible());
      await page.keyboard.press('Escape');
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
      await page.goto(`http://127.0.0.1:8090/?card=${ids[0]}`);
      // records page (Vue editor in a side panel)
      await page.waitForFunction(() => document.getElementById('incomingGrid')?.value === 'OM89');
      assert.ok(await page.locator('#incomingDetails').isVisible());
      assert.equal(await page.getAttribute('#incomingDateParts', 'data-value'), '2026-01-01');
      await page.locator('#incomingCardReceived').click();
      assert.equal(await page.locator('#incomingDetails').count(), 0);
      await page.locator('#incomingCardReceived').click();
      assert.equal(await page.locator('#incomingGrid').inputValue(), 'OM89');
      if (width === 1280) {
        await page.waitForFunction(() => document.querySelectorAll('#incomingImageList img').length === 1);
        await page.locator('#incomingImages').setInputFiles({name: 'back.png', mimeType: 'image/png', buffer: Buffer.from(png, 'base64')});
        await page.click('button[form="cardForm"]');
        await page.waitForFunction(() => document.querySelectorAll('#incomingImageList img').length === 2).catch(async error => { console.error('Upload status:', await page.locator('#incomingImageStatus').textContent(), await page.locator('[data-sonner-toast]').allTextContents()); throw error; });
      }
      await page.goto('http://127.0.0.1:8090/account#tab-shipping');
      await page.locator('#mapSettings summary').click();
      await page.waitForFunction(() => !document.getElementById('mapSettingsFields').disabled);
      assert.equal(await page.locator('#mapType').inputValue(), 'tianditu_c');
      assert.ok((await page.locator('#mapTileUrl').inputValue()).startsWith('https://t0.tianditu.gov.cn/img_c/'));
      assert.deepEqual(errors, []);
      await page.close();
    }
    console.log(`PASS: desktop/mobile gallery, 4/6/8 grids, date order, ${mockTiles ? 'MOCK' : 'LIVE'} Tianditu EPSG:4490 tiles, zoom thumbnails, image dialog/upload, editable map settings. Fixtures cleaned.`);
  } finally {
    for (const id of ids) await context.request.delete(`${api}/cards.php?id=${id}`, {headers});
    await browser.close();
  }
})().catch(error => {console.error(error); process.exitCode = 1;});
