// Received QSL page (list) and the card map, the record editor's received-card part and the map settings, at desktop and phone
// widths. Mock APIs only (no install, no database, no sign-in setup): four received cards with 4/6/8-character and
// missing grids, one image each, Tianditu EPSG:4490 tiles served from a local placeholder image.
const assert = require('node:assert/strict');
const path = require('node:path');
const os = require('node:os');
const {chromium} = require('./playwright.cjs');
const base = 'http://127.0.0.1:8090';
const prefix = 'TESTGL';
const originGrid = 'OM89XP';
const tianditu = 'https://t0.tianditu.gov.cn/img_c/wmts?tk=fixture';
const mapSettings = {map_type: 'tianditu_c', tile_url: tianditu, origin_grid: originGrid, attribution: '天地图', show_labels: 0};
(async () => {
  const browser = await chromium.launch({headless: true, channel: 'chrome'});
  const context = await browser.newContext({locale: 'zh-CN'});
  try {
    const maker = await context.newPage();
    const png = Buffer.from(await maker.evaluate(() => {
      const c = document.createElement('canvas'); c.width = 900; c.height = 570;
      const g = c.getContext('2d'); g.fillStyle = '#f5fafc'; g.fillRect(0, 0, 900, 570);
      g.fillStyle = '#176b5b'; g.fillRect(0, 0, 900, 140); g.fillStyle = 'white'; g.font = 'bold 64px sans-serif'; g.fillText('QSL TEST CARD', 35, 93);
      g.fillStyle = '#172018'; g.font = '32px sans-serif'; g.fillText('Maidenhead locator: OM89', 40, 235);
      g.fillText('Confirming our radio contact', 40, 310); g.fillText('73', 780, 500);
      return c.toDataURL('image/png').split(',')[1];
    }), 'base64');
    const tile = Buffer.from(await maker.evaluate(() => {
      const canvas = document.createElement('canvas'); canvas.width = canvas.height = 256;
      const g = canvas.getContext('2d'); g.fillStyle = '#e5eef0'; g.fillRect(0, 0, 256, 256);
      g.strokeStyle = '#becfd4'; g.strokeRect(0, 0, 256, 256);
      g.fillStyle = '#657d85'; g.font = '14px sans-serif'; g.fillText('TEST TILE (not live map)', 28, 130);
      return canvas.toDataURL('image/png').split(',')[1];
    }), 'base64');
    await maker.close();

    for (const width of [1280, 390]) {
      // four received cards (A..D, received Jan..Apr), one image each; D has no grid
      const cards = ['OM89', 'PM95aa', 'FN31PR12', ''].map((grid, i) => ({
        id: 101 + i, record_no: `QSL-${101 + i}`, call_sign: prefix + String.fromCharCode(65 + i), sent_date: '2026-01-01', received_date: null,
        address: 'UI fixture', return_address: '', status: 'sent', incoming_card_received: 1, public_token: String(i + 1).repeat(32), visitor_message: '',
        incoming_grid: grid, incoming_received_at: `2026-0${i + 1}-01 12:30:00`, qso_id: null}));
      const images = Object.fromEntries(cards.map((card, i) => [card.id, [{id: 201 + i, width: 900, height: 570}]]));
      let nextImage = 301;
      const page = await context.newPage(); await page.setViewportSize({width, height: 900});
      const errors = []; page.on('pageerror', error => { errors.push(error.message); console.error('PAGE ERROR:', error.message); });
      await page.addInitScript(() => sessionStorage.setItem('qsl_admin_token', 'fixture'));
      await page.route('https://*.tianditu.gov.cn/**', route => route.fulfill({contentType: 'image/png', body: tile}));
      await page.route('**/api/**', route => {
        const request = route.request(), url = new URL(request.url()), name = url.pathname.split('/').pop(), method = request.method();
        const json = (data, status = 200) => route.fulfill({status, json: {data}});
        if (name === 'site.php') return json({site_name: 'T', account_login: true, log_available: true, requests_available: true});
        if (name === 'received.php') return json({cards: [...cards].reverse().map(card => ({id: card.id, call_sign: card.call_sign, incoming_grid: card.incoming_grid,
          incoming_received_at: card.incoming_received_at, images: images[card.id]})), origin_grid: originGrid, map: mapSettings, public_gallery: null});
        if (name === 'card-images.php') {
          if (url.searchParams.get('id')) return route.fulfill({contentType: 'image/png', body: png});   // thumbnail or full image
          const cardId = Number(url.searchParams.get('card_id'));
          if (method === 'POST') { const image = {id: nextImage++, width: 900, height: 570}; images[cardId].push(image); return json({id: image.id}, 201); }
          return json(images[cardId].map(image => ({id: image.id})));
        }
        if (name === 'shipments.php') return json({cards, mail_enabled: false});
        if (name === 'cards.php') {
          const id = Number(url.searchParams.get('id')), card = cards.find(c => c.id === id);
          if (method === 'GET') return json(id ? card : cards);
          Object.assign(card, request.postDataJSON()); return json(card);
        }
        if (name === 'settings.php') return json({return_address: ''});
        if (name === 'tracking.php') return json(url.searchParams.get('card_id') ? {auto: false, tracking: null} : {carriers: [{code: 'cn_letter', name: '中国邮政平信'}], auto: false, default: 'cn_letter'});
        if (name === 'account.php') return json({username: 'admin', email: '', station_grid: originGrid, credentials_editable: true});
        if (name === 'map-settings.php') return json(mapSettings);
        return json({});   // other Settings-page reads are not part of this test
      });

      await page.goto(`${base}/received`);
      await page.waitForFunction(() => document.querySelectorAll('.received-row').length > 0);
      await page.locator('#receivedSearch').fill(prefix);
      assert.equal(await page.locator('.received-row').count(), 4);
      assert.equal(await page.locator('.received-row h3').first().textContent(), prefix + 'D');
      assert.ok((await page.locator('#receivedStatus').textContent()).includes('1 条'));
      assert.equal(await page.locator('#qslMap').count(), 0, 'The map moved to the card map page');
      assert.equal(await page.locator('#receivedMapLink').getAttribute('href'), '/card-map');
      assert.equal(await page.locator('.received-locate').count(), 3, 'Locate links only for cards with a grid');

      // the card map (Maps → card map), reached through its link without a page load
      await page.evaluate(() => { window.sameDocument = true; });
      await page.locator('#receivedMapLink').click(); await page.waitForURL(`${base}/card-map`);
      assert.ok(await page.evaluate(() => window.sameDocument), 'Router link, not a page load');
      await page.waitForFunction(() => window.markers?.length === 3);
      assert.equal(await page.evaluate(() => map.options.crs.code), 'EPSG:4490');
      assert.ok((await page.locator('#cardMapStatus').textContent()).includes('3'));
      await page.locator('#cardMapSearch').fill(prefix);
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
      await page.locator('#cardMapSearch').fill(prefix + 'A');
      assert.equal(await page.locator('.qsl-connection').count(), 1);
      await page.locator('#cardMapSearch').fill(prefix);
      await page.goto(`${base}/received`);
      await page.waitForFunction(() => document.querySelectorAll('.received-row').length > 0);
      for (const img of await page.locator('.received-photos img').all()) {
        await img.scrollIntoViewIfNeeded();
        await page.waitForFunction(element => element.complete && element.naturalWidth > 0, await img.elementHandle());
      }
      const four = page.locator('.received-row').filter({has: page.getByText(prefix + 'A', {exact: true})});
      await four.getByText('地图定位', {exact: true}).click();
      await page.waitForURL(`${base}/card-map?card=${cards[0].id}`);
      await page.waitForFunction(() => window.markers?.length === 3 && map.getZoom() >= 5);
      assert.equal(await page.locator('.qsl-connection').first().evaluate(el => getComputedStyle(el).display), 'none');
      await page.waitForFunction(() => [...document.querySelectorAll('.qsl-marker-content img')].some(img => img.complete && img.naturalWidth > 0));
      await page.waitForFunction(() => [...document.querySelectorAll('.leaflet-tile')].some(img => img.src.includes('tianditu.gov.cn/img_c/') && img.complete && img.naturalWidth > 0));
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

      // the record editor (old record link → card shipping with the record open): received-card details and images
      await page.goto(`${base}/?card=${cards[0].id}`);
      await page.waitForFunction(() => document.getElementById('incomingGrid')?.value === 'OM89');
      assert.ok(await page.locator('#incomingDetails').isVisible());
      assert.equal(await page.getAttribute('#incomingDateParts', 'data-value'), '2026-01-01');
      await page.locator('#incomingCardReceived').click();
      assert.equal(await page.locator('#incomingDetails').count(), 0);
      await page.locator('#incomingCardReceived').click();
      assert.equal(await page.locator('#incomingGrid').inputValue(), 'OM89');
      if (width === 1280) {
        await page.waitForFunction(() => document.querySelectorAll('#incomingImageList img').length === 1);
        await page.locator('#incomingImages').setInputFiles({name: 'back.png', mimeType: 'image/png', buffer: png});
        await page.click('button[form="cardForm"]');
        await page.waitForFunction(() => document.querySelectorAll('#incomingImageList img').length === 2);
        for (let i = 0; i < 100 && images[cards[0].id].length < 2; i++) await page.waitForTimeout(50);
        assert.equal(images[cards[0].id].length, 2, 'Saved right after choosing: the photo is still uploaded');
      }

      // map settings (Settings → Maps)
      await page.goto(`${base}/account#tab-maps`);
      await page.locator('#mapSettings summary').click();
      await page.waitForFunction(() => document.getElementById('mapSettingsFields')?.disabled === false);
      assert.equal(await page.locator('#mapType').inputValue(), 'tianditu_c');
      assert.ok((await page.locator('#mapTileUrl').inputValue()).startsWith('https://t0.tianditu.gov.cn/img_c/'));
      assert.deepEqual(errors, []);
      await page.close();
    }
    console.log('PASS: desktop/mobile received list and card map (4/6/8-character and missing grids, date order, routes, station marker, reduced motion, Tianditu EPSG:4490 tiles, zoomed thumbnails, image dialog), record editor received-card details and image upload, map settings. Mock APIs only.');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
