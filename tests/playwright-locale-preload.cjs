// Test-only: make Playwright contexts default to zh-CN, matching the Chinese UI the browser tests assert on.
// Loaded via NODE_OPTIONS from tests/local-env.ps1. Tests that pass an explicit locale keep it.
const path = require('path');
const target = process.env.QSL_NODE_MODULES ? path.join(process.env.QSL_NODE_MODULES, 'playwright') : 'playwright';
let playwright;
try { playwright = require(target); } catch (_) { return; }
const locale = process.env.QSL_TEST_LOCALE || 'zh-CN';
for (const type of [playwright.chromium, playwright.firefox, playwright.webkit]) {
  if (!type || type.__qslLocalePatched) continue;
  const launch = type.launch.bind(type);
  type.launch = async (options = {}) => {
    const browser = await launch(options);
    const newContext = browser.newContext.bind(browser), newPage = browser.newPage.bind(browser);
    browser.newContext = (opts = {}) => newContext({locale, ...opts});
    browser.newPage = (opts = {}) => newPage({locale, ...opts});
    return browser;
  };
  type.__qslLocalePatched = true;
}
