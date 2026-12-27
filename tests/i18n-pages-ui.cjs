// Public pages in all five languages at phone width: no Chinese left in en/fr/ru, no horizontal scroll,
// translated server errors and carrier names. Mock APIs only.
const assert = require('node:assert/strict'), path = require('node:path'), os = require('node:os');
const {chromium} = require('./playwright.cjs');
const chinese = /[一-鿿]/;
const tracking = {carrier: 'cn_letter', carrier_name: '中国邮政平信', carrier_name_en: 'China Post ordinary letter', tracking_no: '7000123456789', url: '', status: 'in_transit',
  carrier_names: {zh: '中国邮政平信', en: 'China Post ordinary letter', ja: '中国郵政 普通郵便', fr: 'China Post, lettre ordinaire', ru: 'Почта Китая, простое письмо'}};
function api(route) {
  const url = new URL(route.request().url()), name = url.pathname.split('/').pop(), method = route.request().method();
  if (name === 'register.php') {
    if (method === 'GET') return route.fulfill({json: {data: {registration_open: false, email_verification: true}}});
    return route.fulfill({status: 429, json: {error: '验证码发送过于频繁，请 42 秒后重试。', retry_after: 42}});
  }
  if (name === 'auth.php') return route.fulfill({status: 401, json: {error: '账号或密码错误。'}});
  if (name === 'password-reset.php') return route.fulfill({json: {data: {message: '如所填账号或邮箱符合找回条件，重置邮件将发送至已验证邮箱，请稍后查收。'}}});
  if (name === 'public.php') return route.fulfill({json: {data: {record_no: 'QSL-1', call_sign: 'JA1AAA', sent_date: '2026-11-01', received_date: null, status: 'sent', incoming_card_received: false, tracking}}});
  if (name === 'gallery.php') return route.fulfill({status: 404, json: {error: '公开图库尚未开放。'}});
  if (name === 'oqrs.php') return route.fulfill({json: {data: {stations: [{station_id: 1, station_callsign: 'BA1TEST'}], bands: ['20m'], eqsl_enabled: false}}});
  return route.fulfill({json: {data: {site_name: 'BA1TEST'}}});
}
const visibleText = page => page.evaluate(() => {
  const parts = [document.title]; const walk = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  while (walk.nextNode()) { const el = walk.currentNode.parentElement; if (!el || el.closest('script,style,[data-site-name],select#pageLanguage,#oqrsLanguage,#languageSwitcher,.language-switch,[data-i18n-skip]')) continue;
    if (el.closest('[hidden]') || getComputedStyle(el).display === 'none') continue; parts.push(walk.currentNode.textContent); }
  for (const el of document.querySelectorAll('input,textarea')) if (el.placeholder && el.offsetParent) parts.push(el.placeholder);
  for (const el of document.querySelectorAll('button')) if (el.offsetParent) parts.push(el.textContent);
  return parts.join('\n');
});
(async () => {
  const browser = await chromium.launch({headless: true, channel: 'chrome'});
  try {
    for (const language of ['zh', 'en', 'ja', 'fr', 'ru']) {
      const page = await browser.newPage({locale:'zh-CN',viewport: {width: 390, height: 900}}), errors = [];
      page.on('pageerror', e => errors.push(e.message)); page.on('dialog', d => d.dismiss());
      await page.addInitScript(code => { try { localStorage.setItem('qsl_language', code); } catch (_) {} }, language);
      await page.route('**/api/**', api);
      const check = async (label, extra) => {
        await page.waitForTimeout(250);
        const text = await visibleText(page);
        if (['en', 'fr', 'ru'].includes(language)) assert.ok(!chinese.test(text), `${label} (${language}) still shows Chinese: ` + text.split('\n').filter(s => chinese.test(s)).join(' | '));
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `${label} (${language}) scrolls sideways`);
        if (extra) await extra(text);
      };
      const t = source => page.evaluate(s => QslI18n.t(s), source);
      // A status line first shows a progress notice ("submitting", "loading"): wait until the page has rendered one (so its
      // dictionary is in), then for the final text itself, and return what is shown.
      const settled = async (id, source) => {
        await page.waitForFunction(i => document.getElementById(i)?.textContent.length > 0, id);
        const expected = await t(source);
        await page.waitForFunction(([i, text]) => document.getElementById(i)?.textContent === text, [id, expected]).catch(() => {});
        return [await page.locator('#' + id).textContent(), expected];
      };
      // sign-up: closed registration notice, verification label, translated rate-limit error with seconds
      await page.goto('http://127.0.0.1:8090/register');
      await page.waitForFunction(() => document.getElementById('registerCodeRow')?.hidden===false);
      await page.locator('#registerEmail').fill('a@example.test'); await page.locator('#registerSendCode').click();
      await page.waitForFunction(() => /42/.test(document.getElementById('registerStatus').textContent));
      assert.equal(await page.locator('#registerStatus').textContent(), await page.evaluate(() => QslI18n.t('验证码发送过于频繁，请 {0} 秒后重试。', [42])));
      await check('register');
      await page.screenshot({path: path.join(os.tmpdir(), `qsl-i18n-register-${language}.png`), fullPage: true});
      // sign-in: server error translated
      await page.goto('http://127.0.0.1:8090/login');
      await page.locator('#username').fill('x'); await page.locator('#password').fill('y'); await page.locator('#loginForm button[type=submit]').click();
      assert.equal(...(await settled('loginError', '账号或密码错误。')));
      await check('login');
      // password reset: request message from the server translated, then the code form
      await page.goto('http://127.0.0.1:8090/password-reset');
      await page.locator('#recoveryIdentifier').fill('someone'); await page.locator('#recoverySubmit').click();
      assert.equal(...(await settled('recoveryStatus', '如所填账号或邮箱符合找回条件，重置邮件将发送至已验证邮箱，请稍后查收。')));
      await check('password-reset');
      // receipt confirmation: shipping box and carrier name in the page language
      await page.goto('http://127.0.0.1:8090/confirm?token=' + 'a'.repeat(32));
      await page.waitForFunction(() => document.getElementById('trackingSection')?.hidden===false);
      const info = await page.locator('#trackingInfo').textContent();
      assert.ok(info.includes(tracking.carrier_names[language]) && info.includes('7000123456789'), `confirm carrier (${language}): ${info}`);
      await check('confirm');
      await page.screenshot({path: path.join(os.tmpdir(), `qsl-i18n-confirm-${language}.png`), fullPage: true});
      // request form and gallery error
      await page.goto('http://127.0.0.1:8090/request');
      await check('request look-up');
      await page.locator('#oqrsManual').click(); // the full form (QSO not in the log)
      await page.waitForFunction(() => document.getElementById('oqrsFields')?.disabled===false);
      await check('request');
      await page.goto('http://127.0.0.1:8090/gallery');
      assert.equal(...(await settled('galleryStatus', '公开图库尚未开放。')));
      assert.deepEqual(errors, [], `page errors (${language})`);
      await page.close();
    }
    // admin page: a server error from the platform API is shown in the page language
    for (const language of ['fr', 'zh']) {
      const page = await browser.newPage({locale:'zh-CN',viewport: {width: 390, height: 1200}}), errors = [];
      page.on('pageerror', e => errors.push(e.message)); page.on('dialog', d => d.accept());
      await page.addInitScript(code => { sessionStorage.setItem('qsl_admin_token', 't'); try { localStorage.setItem('qsl_language', code); } catch (_) {} }, language);
      const message = '默认配额须为 0–1048576 MB（0 表示不限）。';
      await page.route('**/api/**', route => {
        const name = new URL(route.request().url()).pathname.split('/').pop();
        if (name === 'platform.php') {
          if (route.request().method() === 'POST') return route.fulfill({status: 400, json: {error: message}});
          return route.fulfill({json: {data: {is_admin: true, can_invite: true, invites_enabled: 1, invite_days: 7, default_quota_mb: 200, registration_open: 1,
            users: [{id: 'a'.repeat(32), username: 'm1', email: '', callsign: '', status: 'active', can_invite: 0, permissions: {}, email_verified_at: null, storage_quota_mb: null, storage_estimate_bytes: 1048576, ban_until: null}],
            invites: [{code: 'ABCD-EFGH', token_hash: 'b'.repeat(64), issuer: 'root', issuer_name: 'root', issuer_callsign: '', recipient_callsign: '', used_by: null, revoked: 0, banned: 0, deleted: 0, expires_at: '2099-01-01 00:00:00'}],
            features: {cards: '寄送记录', gallery: '收卡图库与图片'}}}});
        }
        if (name === 'platform-audit.php') return route.fulfill({json: {data: {items: [], next_before: null, actions: {}}}});
        return route.fulfill({json: {data: {site_name: 'T', account_login: true}}});
      });
      await page.goto('http://127.0.0.1:8090/system#tab-features');   // 系统设置 → 系统功能 holds the default quota
      await page.waitForFunction(() => document.getElementById('defaultQuota')?.value === '200');
      await page.locator('#defaultQuota').fill('300');
      await page.locator('#defaultQuota').locator('xpath=ancestor::form//button[@type="submit"]').first().click();
      await page.waitForFunction(() => document.getElementById('platformStatus').textContent.includes('1048576'));
      // the platform page is Vue: switch language with its menu
      const vueSwitch = async code => { await page.click('#languageToggle'); await page.click(`[role="menuitemradio"][data-language="${code}"]`); await page.waitForFunction(c => document.documentElement.lang.startsWith(c), code); };
      if (language === 'fr') assert.ok(!chinese.test(await page.locator('#platformStatus').textContent()), 'French admin error still Chinese');
      else assert.equal(await page.locator('#platformStatus').textContent(), message);
      // script-rendered member and invite rows (statuses, buttons, usage, labels) follow the page language
      await page.click('#tab-users-button');await page.locator('#platformUsers').waitFor();
      const adminText = () => page.evaluate(() => {
        const parts = []; for (const id of ['platformUsers', 'inviteList', 'platformAdmin']) { const root = document.getElementById(id); if (!root) continue;
          const walk = document.createTreeWalker(root, NodeFilter.SHOW_TEXT); while (walk.nextNode()) { const el = walk.currentNode.parentElement; if (el && el.offsetParent !== null) parts.push(walk.currentNode.textContent); }
          for (const el of root.querySelectorAll('[placeholder],[title],[aria-label]')) parts.push(el.getAttribute('placeholder') || '', el.getAttribute('title') || '', el.getAttribute('aria-label') || ''); }
        return parts.join('\n');
      });
      if (language === 'fr') {
        const leftover = (await adminText()).split('\n').filter(s => chinese.test(s));
        assert.deepEqual(leftover, [], 'French platform page still shows Chinese');
        assert.ok((await adminText()).includes('Pas d’e-mail') && (await adminText()).includes('Environ 1.0 MB / 200 Mo utilisés'), 'translated member details');
        await vueSwitch('zh');
        await page.waitForFunction(() => document.getElementById('platformUsers').textContent.includes('约已用 1.0 MB / 200 MB'));
        assert.ok((await adminText()).includes('未填写邮箱'), 'Chinese restored after switching back');
        await vueSwitch('fr');
        await page.waitForFunction(() => document.getElementById('platformUsers').textContent.includes('Environ 1.0 MB'));
        assert.deepEqual((await adminText()).split('\n').filter(s => chinese.test(s)), [], 'French again after switching');
      } else {
        assert.ok((await adminText()).includes('未填写邮箱') && (await adminText()).includes('约已用 1.0 MB / 200 MB'), 'Chinese page unchanged');
      }
      assert.deepEqual(errors, []); await page.close();
    }
    console.log('PASS: register, login, password reset, receipt confirmation, request and gallery in zh/en/ja/fr/ru at 390 px: no Chinese left in en/fr/ru, no sideways scroll, server errors and carrier names translated; admin platform error in French and Chinese. Mock APIs only.');
  } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exitCode = 1; });
