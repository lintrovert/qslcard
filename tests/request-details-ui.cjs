// Request details in card shipping (mocked API): the 详情 button, the request's QSO / recipient / message, the call
// sign's other QSOs ticked for the same envelope (one card or a card each, blocked QSOs), approve with the envelope,
// decline, restore and delete of a declined request, editing the recipient from the window, the envelope tag on its
// row, and printing an envelope with a card per QSO (a QR label per card, one address label). 1280 / 390 / 320,
// light and dark. Needs the dev server on 8090 (tests/local-env.ps1); no real data is touched.
const assert = require('node:assert/strict'), path = require('node:path'), os = require('node:os');
const {chromium} = require('./playwright.cjs');
const base = process.env.QSL_TEST_URL || 'http://127.0.0.1:8090';
const qso = (id, time, band, mode, extra = {}) => ({qso_id: id, call_sign: 'JA5BUN', time, band, mode, submode: '', freq: '14.074', freq_rx: '', rst_sent: '59', rst_rcvd: '57', grid: 'PM74', station_id: 1, station_callsign: 'BA1TEST', qsl_sent: 'N', qsl_sent_date: '', qsl_rcvd: 'N', qsl_rcvd_date: '', from_log: true, ...extra});
const related = (q, extra = {}) => ({...q, plan: null, card: null, member: false, block: '', ...extra});

function fixture() {
  const plans = {
    7: {id: 7, revision: 1, call_sign: 'JA5BUN', station_id: 1, origin: 'request', approval: 'pending', replied: false, scheduled: false, recipient_name: 'Taro', address: 'Bundle street 5\nOsaka', email: 'bundle@example.test', planned_date: null, notes: '', notice_language: 'ja', sync_status: 'none', sync_error: '', created_at: '2026-12-01 10:00:00', qso_id: 401, bundle_cards: 'one'},
    8: {id: 8, revision: 3, call_sign: 'JA6DEL', station_id: 1, origin: 'request', approval: 'declined', replied: false, scheduled: false, recipient_name: '', address: 'Delete road 6', email: '', planned_date: null, notes: '', notice_language: 'en', sync_status: 'none', sync_error: '', created_at: '2026-12-02 10:00:00', qso_id: 410, bundle_cards: 'one'},
    9: {id: 9, revision: 2, call_sign: 'JA7ENV', station_id: 1, origin: 'request', approval: 'approved', replied: false, scheduled: true, recipient_name: '', address: 'Envelope ave 7', email: '', planned_date: null, notes: '', notice_language: 'en', sync_status: 'ok', sync_error: '', created_at: '2026-12-03 10:00:00', qso_id: 420, bundle_cards: 'each'},
  };
  const members = {7: [], 8: [], 9: [402]};
  const card = (id, call, address) => ({id, record_no: `QSL-20261218-${String(id).padStart(8, '0')}`, call_sign: call, public_token: String(id).padStart(32, 'a'), created_at: '2026-12-18 09:00:00', address, status: 'pending', notification_email: '', notification_status: 'none'});
  const flowOf = plan => (plan.replied ? 'sent' : plan.approval === 'pending' ? 'review' : plan.approval === 'declined' ? 'declined' : 'pending');
  const rows = () => Object.values(plans).map(plan => {
    const row = plan.id === 9 ? card(21, plan.call_sign, plan.address) : {id: -plan.id, record_no: '', call_sign: plan.call_sign, address: plan.address, created_at: plan.created_at, status: 'pending'};
    Object.assign(row, {plan: {...plan}, flow_status: flowOf(plan), incoming_card_received: 0});
    if (members[plan.id].length) row.bundle = {cards: plan.bundle_cards, qsos: members[plan.id].map((id, i) => ({plan_id: 100 + id, qso_id: id, qso_time: '2026-02-0' + (i + 3) + ' 11:00:00', band: '40m', mode: 'CW', origin: 'extra', card_id: 22 + i, record_no: card(22 + i).record_no, sync_status: 'none', sync_error: ''})), labels: plan.bundle_cards === 'each' ? members[plan.id].map((_, i) => card(22 + i, plan.call_sign, plan.address)) : []};
    return row;
  });
  const details = id => {
    const plan = plans[id], m = new Set(members[id]);
    const list = id === 7 ? [
      related(qso(402, '2026-02-03 11:00:00', '40m', 'CW', {freq: '7.02', qsl_rcvd: 'Y'})),
      related(qso(403, '2026-02-05 12:00:00', '15m', 'SSB', {freq: '21.25', freq_rx: '21.3', station_id: 3, station_callsign: 'BA1TEST/P'})),
      related(qso(404, '2026-01-20 09:00:00', '10m', 'FT8', {qsl_sent: 'Y', qsl_sent_date: '2026-01-25'}), {block: 'sent'}),
      related(qso(405, '2026-01-10 08:00:00', '20m', 'FT8'), {plan: {id: 55, origin: 'request', approval: 'pending', replied: false, sync_status: 'none', sync_error: ''}, card: {id: 31, record_no: 'QSL-20261218-00000031', status: 'pending'}}),
    ] : id === 9 ? [related(qso(402, '2026-02-03 11:00:00', '40m', 'CW'))] : [];
    for (const item of list) item.member = m.has(item.qso_id);
    return {plan: {...plan}, qso: qso(plan.qso_id, '2026-02-01 10:00:00', '20m', 'FT8', {call_sign: plan.call_sign}), station_callsign: 'BA1TEST', message: id === 7 ? 'Thanks for the QSO 73\nSee you' : '', mailed: '',
      card: null, requests: [{id: 30 + id, status: 0}], related: list, bundle_cards: plan.bundle_cards, can_review: !plan.replied, can_delete: true};
  };
  return {plans, members, rows, details};
}

(async () => {
  const browser = await chromium.launch({headless: true, channel: 'chrome'});
  try {
    for (const [width, theme] of [[1280, 'light'], [390, 'dark'], [320, 'light'], [1280, 'dark']]) {
      const page = await browser.newPage({locale: 'zh-CN', viewport: {width, height: 1000}, colorScheme: theme, bypassCSP: true});
      const errors = [], posts = [], state = fixture(), dialogs = [];
      page.on('pageerror', e => errors.push(e.message));
      page.on('dialog', d => { dialogs.push(d.message()); d.accept(); });
      await page.addInitScript(() => { sessionStorage.setItem('qsl_admin_token', 'fixture'); window.print = () => { window.printCalls = (window.printCalls || 0) + 1; }; });
      await page.route('**/api/**', async route => {
        const req = route.request(), url = new URL(req.url()), input = req.method() === 'GET' ? null : req.postDataJSON();
        let data;
        if (url.pathname.endsWith('site.php')) data = {site_name: 'QSL Fixture', account_login: true, log_available: true};
        else if (url.pathname.endsWith('settings.php')) data = {return_address: 'Owner street'};
        else if (url.pathname.endsWith('tracking.php')) data = {carriers: [{code: 'cn_letter', name: '中国邮政平信'}], default: 'cn_letter', auto: false};
        else if (url.pathname.endsWith('notifications.php')) data = input ? [] : {enabled: true, rows: []};
        else if (url.pathname.endsWith('shipments.php')) {
          if (url.searchParams.has('details')) data = state.details(Number(url.searchParams.get('details')));
          else if (!input) data = {cards: state.rows(), requests_allowed: true, mail_enabled: true, sync_error: ''};
          else if (input.action === 'edit') { posts.push(['edit', input.id, input.revision]); Object.assign(state.plans[input.id], {address: input.address, revision: state.plans[input.id].revision + 1}); data = {saved: true}; }
          else if (input.action === 'delete') { posts.push(['delete', JSON.stringify(input.items)]); for (const i of input.items) { assert.equal(i.revision, state.plans[i.plan].revision); delete state.plans[i.plan]; } data = {deleted: input.items.length}; }
          else { posts.push([input.action]); data = state.rows().filter(r => input.plans.some(p => p.id === r.plan?.id)); }
        } else if (url.pathname.endsWith('reply-plans.php')) {
          const plan = state.plans[input.id];
          posts.push([input.action, input.id, input.revision, input.bundle ? JSON.stringify(input.bundle) : '']);
          assert.equal(input.revision, plan.revision, 'actions carry the current revision');
          if (input.bundle) { state.members[input.id] = input.bundle.qsos; plan.bundle_cards = input.bundle.cards; }
          if (input.action === 'approve') plan.approval = 'approved', plan.scheduled = true;
          if (input.action === 'decline') plan.approval = 'declined';
          if (input.action === 'restore') plan.approval = 'pending';
          plan.revision++; data = {...plan};
        } else throw Error('Unexpected ' + url.pathname);
        await route.fulfill({json: {data}});
      });
      await page.goto(base + '/shipments');
      await page.waitForFunction(() => document.getElementById('countAll')?.textContent === '3');
      const rowOf = call => page.locator('#shipmentRows tr').filter({hasText: call});
      const dialog = page.locator('#requestDetailDialog');
      const waitIdle = () => page.waitForFunction(() => document.querySelector('#requestDetailDialog [aria-busy]')?.getAttribute('aria-busy') === 'false');

      // the envelope tag on its row; every request row has 详情
      assert.match(await rowOf('JA7ENV').textContent(), /同封 2 张卡/);
      assert.equal(await page.locator('#shipmentRows .request-detail').count(), 3);

      // details of a request in review
      await rowOf('JA5BUN').locator('.request-detail').click();
      await page.waitForFunction(() => document.getElementById('requestDetailDialog').open && document.getElementById('requestDetailQso'));
      await waitIdle();
      const text = await dialog.textContent();
      for (const part of ['JA5BUN', '待审核', '2026-02-01 10:00:00', '14.074', '59 / 57', 'PM74', 'BA1TEST', 'Taro', 'bundle@example.test', '日本語', 'Thanks for the QSO 73', '同呼号关联 QSO（4）']) assert.ok(text.includes(part), 'details show ' + part);
      assert.equal(await page.locator('#requestDetailAddress').evaluate(el => getComputedStyle(el).whiteSpace), 'pre-wrap');
      const box = id => page.locator(`#requestDetailRelated li[data-qso-id="${id}"] input[type=checkbox]`);
      assert.equal(await box(402).isDisabled(), false);
      assert.equal(await box(403).isDisabled(), true, 'another station call sign cannot share one card');
      assert.equal(await box(404).isDisabled(), true, 'a mailed QSO cannot be added');
      assert.equal(await box(405).isDisabled(), true, 'a QSO with a card record cannot share one card');
      assert.match(await page.locator('#requestDetailRelated li[data-qso-id="404"]').textContent(), /已寄出/);
      assert.match(await page.locator('#requestDetailRelated li[data-qso-id="405"]').textContent(), /另有申请（待审核）/);
      assert.match(await page.locator('#requestDetailRelated li[data-qso-id="405"]').textContent(), /已有卡片记录，仅支持每个 QSO 一张卡/, 'an unticked QSO says why it cannot share one card');
      assert.match(await page.locator('#requestDetailRelated li[data-qso-id="403"]').textContent(), /其他电台呼号，仅支持每个 QSO 一张卡/);
      assert.equal(await page.locator('#requestDetailSave').count(), 0);
      assert.ok(await page.locator('#requestDetailApprove').isVisible() && await page.locator('#requestDetailDecline').isVisible());
      assert.equal(await page.locator('#requestDetailDelete').count(), 1);
      // a card each: the other station and the QSO with a card may come along
      await box(402).check();
      await dialog.locator('input[name=requestDetailCards][value=each]').check();
      assert.equal(await box(403).isDisabled(), false); assert.equal(await box(405).isDisabled(), false);
      await box(403).check();
      assert.match(await page.locator('#requestDetailEnvelope').textContent(), /本信封共 3 个 QSO/);
      // back to one card: the ticked other-station QSO is flagged, approving is blocked until it is fixed
      await dialog.locator('input[name=requestDetailCards][value=one]').check();
      assert.match(await page.locator('#requestDetailRelated li[data-qso-id="403"]').textContent(), /其他电台呼号/);
      assert.equal(await page.locator('#requestDetailApprove').isDisabled(), true);
      await box(403).uncheck();
      assert.ok(await page.locator('#requestDetailSave').isVisible());
      await page.screenshot({path: path.join(os.tmpdir(), `qsl-request-details-${width}-${theme}.png`), fullPage: false});
      assert.ok(await page.evaluate(() => { const d = document.getElementById('requestDetailDialog'); return d.scrollWidth <= d.clientWidth + 1; }), 'no sideways scrolling in the window');
      // approve with the envelope
      await page.locator('#requestDetailApprove').click();
      await page.waitForFunction(() => document.getElementById('requestDetailStatus').textContent.includes('已同意'));
      assert.deepEqual(posts.at(-1), ['approve', 7, 1, JSON.stringify({cards: 'one', qsos: [402]})]);
      assert.deepEqual(dialogs, [], 'a decision that can be changed is not asked about');
      assert.equal(await page.locator('#requestDetailApprove').count(), 0, 'approved: no review buttons');
      assert.equal(await box(402).isChecked(), true, 'the saved envelope is read back');
      assert.match(await page.locator('#requestDetailStage').textContent(), /待寄出/);
      // the recipient edited from the window: the edit carries the current revision and the window reads it back
      await page.locator('#requestDetailEdit').click();
      await page.waitForFunction(() => document.getElementById('shipmentPlanDialog').open);
      await page.locator('#shipmentPlanAddress').fill('Moved street 8');
      await page.locator('#shipmentPlanForm button[type=submit]').click();
      await page.waitForFunction(() => !document.getElementById('shipmentPlanDialog').open && document.getElementById('requestDetailAddress')?.textContent === 'Moved street 8');
      assert.deepEqual(posts.at(-1), ['edit', 7, 2]);
      await page.locator('#requestDetailClose').click();
      await page.waitForFunction(() => !document.getElementById('requestDetailDialog').open);
      await page.waitForFunction(() => [...document.querySelectorAll('#shipmentRows tr')].some(tr => tr.textContent.includes('JA5BUN') && tr.textContent.includes('一卡 2 个 QSO')));

      // a declined request: restore to review, decline again, delete
      await rowOf('JA6DEL').locator('.request-detail').click();
      await page.waitForFunction(() => document.getElementById('requestDetailDialog').open && document.getElementById('requestDetailRestore'));
      assert.ok(await page.locator('#requestDetailDelete').isVisible() && await page.locator('#requestDetailApprove').textContent().then(s => s.includes('改为同意')));
      assert.match(await dialog.textContent(), /该呼号无其他 QSO。/);
      assert.match(await page.locator('#requestDetailMessage').textContent(), /无留言/);
      await page.locator('#requestDetailRestore').click();
      await page.waitForFunction(() => document.getElementById('requestDetailStatus').textContent.includes('已恢复待审核'));
      assert.equal(posts.at(-1)[0], 'restore');
      assert.equal(await page.locator('#requestDetailDelete').count(), 1, 'a request can be deleted at any stage');
      await page.locator('#requestDetailDecline').click();
      await page.waitForFunction(() => document.getElementById('requestDetailStatus').textContent.includes('已设为未同意'));
      await page.locator('#requestDetailDelete').click();
      await page.waitForFunction(() => document.getElementById('deleteDialog').open);
      assert.match(await page.locator('#deleteDialog').textContent(), /JA6DEL[\s\S]*访客提交的申请/); // asked a second time
      await page.locator('#deleteDialogRun').click();
      await page.waitForFunction(() => !document.getElementById('requestDetailDialog').open && !document.getElementById('deleteDialog').open);
      assert.equal(posts.at(-1)[0], 'delete');
      await page.waitForFunction(() => document.getElementById('countAll').textContent === '2');

      // an envelope with a card each prints a QR label per card and one address label
      await rowOf('JA7ENV').locator('input[type=checkbox]').check();
      await page.locator('#printSelected').click();
      await page.waitForFunction(() => document.getElementById('labelDialog').open && /· 2 张/.test(document.getElementById('labelSheets').textContent));
      await page.locator('#labelType').selectOption('address');
      await page.waitForFunction(() => /· 1 张/.test(document.getElementById('labelSheets').textContent));
      await page.locator('#labelClose').click();

      // the ship window names the envelope's other QSOs
      await rowOf('JA7ENV').locator('button').filter({hasText: '确认寄出'}).click();
      await page.waitForFunction(() => document.getElementById('shipmentShipDialog').open);
      assert.match(await page.locator('#shipmentShipEnvelope').textContent(), /另外 1 个 QSO/);
      assert.deepEqual(errors, []);
      await page.close();
    }
    console.log('PASS: request details (QSO, recipient, message), the call sign\'s other QSOs with one card / a card each and blocked ones, approve with the envelope, edit recipient from the window, restore / decline / delete a declined request, envelope tag, a QR label per card and one address label, ship note; 1280/390/320 light and dark. Mocked API.');
  } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exitCode = 1; });
