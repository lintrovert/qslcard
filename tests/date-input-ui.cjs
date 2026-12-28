// Date field on the records editor (Vue DateParts): digits only, continuous typing across segments, paste, leap
// dates, padding, arrow-key stepping, "today", date-only save payload, QSO prefill leaves the date empty, no overflow.
const assert = require('node:assert/strict');
const path = require('node:path');
const os = require('node:os');
const {chromium} = require('./playwright.cjs');
const value = (page, prefix) => page.locator(`#${prefix}DateParts`).getAttribute('data-value');
(async () => {
  const browser = await chromium.launch({headless: true, channel: 'chrome'});
  try {
    for (const width of [1280, 390, 320]) {
      const page = await browser.newPage({locale:'zh-CN',viewport: {width, height: 900}});
      const errors = []; page.on('pageerror', error => errors.push(error.message));
      let cards = []; let payload;
      await page.addInitScript(() => sessionStorage.setItem('qsl_admin_token', 'fixture'));
      await page.route('**/api/**', async route => {
        const url = new URL(route.request().url()); let data;
        if (url.pathname.endsWith('/site.php')) data = {site_name: 'QSL Test', account_login: false};
        else if (url.pathname.endsWith('/settings.php')) data = {return_address: ''};
        else if (url.pathname.endsWith('/card-images.php')) data = [];
        else if (url.pathname.endsWith('/tracking.php')) data = {carriers: [{code: 'cn_letter', name: '中国邮政平信'}], tracking: null};
        else if (url.pathname.endsWith('/shipments.php')) data = {cards, mail_enabled: true};   // records live on card shipping
        else if (url.pathname.endsWith('/cards.php')) {
          if (route.request().method() === 'GET') data = url.searchParams.get('id') ? cards.find(card => String(card.id) === url.searchParams.get('id')) : cards;
          else {
            payload = route.request().postDataJSON();
            data = {...payload, id: 1, record_no: 'DATE-TEST', public_token: 'f'.repeat(32), status: 'sent', incoming_card_received: payload.incoming_card_received ? 1 : 0}; cards = [data];
          }
        } else throw new Error('Unexpected API: ' + url.pathname);
        await route.fulfill({json: {data}});
      });
      await page.goto('http://127.0.0.1:8090/shipments');
      await page.click('#newBtn');
      await page.locator('#recordState input').nth(1).check();   // mailed already: with a date
      await page.waitForSelector('#sentYear');
      const today = await page.evaluate(() => {
        const d = new Date(); return [d.getFullYear(), String(d.getMonth() + 1).padStart(2, '0'), String(d.getDate()).padStart(2, '0')].join('-');
      });
      assert.equal(await value(page, 'sent'), today, 'new record defaults to today');
      await page.locator('#sentYear').fill('123456');
      assert.equal(await page.locator('#sentYear').inputValue(), '1234');
      await page.locator('#sentYear').focus();
      await page.keyboard.type('20261031');
      assert.equal(await value(page, 'sent'), '2026-10-31');
      assert.equal(await page.locator('#sentMonth').inputValue(), '10');
      assert.equal(await page.locator('#sentDay').inputValue(), '31');

      await page.locator('#incomingCardReceived').click();
      await page.waitForSelector('#incomingYear');
      assert.equal(await value(page, 'incoming'), today);
      await page.locator('#incomingYear').focus();
      await page.keyboard.type('20261031');
      assert.equal(await value(page, 'incoming'), '2026-10-31');
      await page.keyboard.type('999');
      assert.equal(await page.locator('#incomingDay').inputValue(), '31', 'digit limit');
      await page.locator('#incomingMonth').focus();
      await page.keyboard.type('ab');
      assert.equal(await page.locator('#incomingMonth').inputValue(), '10', 'letters ignored');
      await page.keyboard.type('02');
      assert.equal(await value(page, 'incoming'), '', 'Feb 31 is not a date');
      assert.equal(await page.locator('#incomingDay').evaluate(el => el.checkValidity()), false);
      await page.locator('#incomingYear').evaluate(el => {
        const data = new DataTransfer(); data.setData('text', '2024-2-29');
        el.dispatchEvent(new ClipboardEvent('paste', {clipboardData: data, bubbles: true, cancelable: true}));
      });
      assert.equal(await value(page, 'incoming'), '2024-02-29', 'paste with separators');
      await page.locator('#incomingYear').focus(); await page.keyboard.type('2023');
      assert.equal(await value(page, 'incoming'), '', 'not a leap year');
      await page.locator('#incomingMonth').fill('3'); await page.locator('#incomingDay').focus();
      assert.equal(await page.locator('#incomingMonth').inputValue(), '03', 'padded on blur');
      await page.locator('#incomingDay').fill('15'); await page.locator('#incomingDay').press('ArrowUp');
      assert.equal(await value(page, 'incoming'), '2023-03-16', 'arrow keys step the segment');
      await page.locator('#incomingToday').click();
      assert.equal(await value(page, 'incoming'), today);
      await page.locator('#incomingYear').focus(); await page.keyboard.type('20261031');

      await page.locator('#callSign').fill('TESTDATE'); await page.locator('#address').fill('Test address');
      await page.click('button[form="cardForm"]');
      await page.waitForSelector('#qrImage');
      assert.equal(payload.incoming_received_at, '2026-10-31');
      assert.equal(payload.sent_date, '2026-10-31');
      assert.equal(Object.hasOwn(payload, 'received_date'), false);
      await page.locator('#incomingCardReceived').click();
      await page.click('button[form="cardForm"]');
      await page.waitForFunction(() => !document.querySelector('button[form="cardForm"]').disabled && document.querySelector('#incomingCardReceived[data-state="unchecked"]'));
      assert.equal(payload.incoming_received_at, '2026-10-31', 'switching off keeps the saved date');

      await page.click('#resetBtn');
      await page.locator('#callSign').fill('NOTRECEIVED'); await page.locator('#address').fill('Test');
      const before = payload;
      await page.click('button[form="cardForm"]');
      await page.waitForFunction(() => document.querySelector('#qrRecordNo'));
      await page.waitForFunction(() => !document.querySelector('button[form="cardForm"]').disabled);
      assert.notEqual(payload, before);
      assert.equal(payload.incoming_received_at, null);
      await page.locator('#incomingCardReceived').click();
      await page.locator('#incomingDateParts').scrollIntoViewIfNeeded();
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
      for (const group of await page.locator('#cardForm [id$="DateParts"]').all()) {
        const box = await group.boundingBox();
        assert.ok(box.x >= 0 && box.x + box.width <= width, 'date field inside the viewport');
        assert.ok(await group.evaluate(el => el.scrollWidth <= el.clientWidth + 1), 'date controls overflow');
      }
      await page.screenshot({path: path.join(os.tmpdir(), `qsl-date-${width}.png`)});

      await page.evaluate(() => sessionStorage.setItem('qsl_selected_qso', JSON.stringify({id: 9, call: 'TESTQSO', qso_date: '2026-10-01'})));
      await page.reload();
      await page.locator('#recordState input').nth(1).check();   // still to be mailed by default
      await page.waitForSelector('#sentYear');
      assert.equal(await page.locator('#sentYear').inputValue(), '');
      assert.equal(await value(page, 'sent'), '');
      assert.equal(await page.locator('#sentYear').evaluate(el => el.checkValidity()), false);
      assert.match(await page.textContent('#qsoAssociation'), /QSO #9 · TESTQSO/);
      assert.deepEqual(errors, []); await page.close();
    }
    console.log('PASS: date segments, default today, continuous typing, paste, digit limits, leap dates, padding, arrow keys, date-only save, switch-off keeps date, QSO prefill, desktop/mobile. Mock API.');
  } finally { await browser.close(); }
})().catch(error => {console.error(error); process.exitCode = 1;});
