// Playwright for the browser tests (tests/*-ui.cjs): `const {chromium} = require('./playwright.cjs')`.
// The tests mock the API and check pages, so they assume an installed site. In a fresh checkout nothing is installed
// yet: "/" redirects to the installer and public/config.js does not exist. For pages opened through this module, on the
// local test server only:
//  - "/" (and "/index.html") that would redirect to the installer is answered with the page shell public/index.html,
//  - a missing /config.js is answered with an empty script (public/config.example.js already holds the defaults).
// Anything else, including both addresses on an installed site, is passed through unchanged.
const path = require('node:path');
const fs = require('node:fs');
const playwright = require(process.env.QSL_NODE_MODULES ? path.join(process.env.QSL_NODE_MODULES, 'playwright') : 'playwright');

const shell = path.join(__dirname, '..', 'public', 'index.html');
const testServer = url => (url.hostname === '127.0.0.1' || url.hostname === 'localhost') && ['/', '/index.html', '/config.js'].includes(url.pathname);

async function asInstalled(context) {
  await context.route(testServer, async route => {
    let response;
    try { response = await route.fetch(); } catch { return route.continue(); }
    const pathname = new URL(route.request().url()).pathname;
    if (pathname === '/config.js') {
      if (response.status() !== 404) return route.fulfill({response});
      return route.fulfill({contentType: 'application/javascript; charset=utf-8', body: '// no local config.js: the defaults of config.example.js apply\n'});
    }
    if (new URL(response.url()).pathname !== '/install.php') return route.fulfill({response});
    return route.fulfill({contentType: 'text/html; charset=utf-8', body: fs.readFileSync(shell)});
  });
}

for (const type of [playwright.chromium, playwright.firefox, playwright.webkit]) {
  if (!type || type.__qslAsInstalled) continue;
  const launch = type.launch.bind(type);
  type.launch = async (options = {}) => {
    const browser = await launch(options);
    const newContext = browser.newContext.bind(browser), newPage = browser.newPage.bind(browser);
    browser.newContext = async (opts = {}) => { const context = await newContext(opts); await asInstalled(context); return context; };
    browser.newPage = async (opts = {}) => { const page = await newPage(opts); await asInstalled(page.context()); return page; };
    return browser;
  };
  type.__qslAsInstalled = true;
}

module.exports = playwright;
