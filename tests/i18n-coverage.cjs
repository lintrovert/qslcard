// Static check of the translation catalog: every row has en/ja/fr/ru with the same placeholders, and every Chinese
// string the i18n layer can reach (HTML text and attributes, t()/QslI18n.t() literals, QslI18n.html() fragments)
// has a translation. Language names in the language picker are deliberately left as they are.
const assert = require('node:assert/strict'), fs = require('node:fs'), path = require('node:path'), vm = require('node:vm');
const dir = path.join(__dirname, '..', 'public');
const ctx = {window: {}}; vm.createContext(ctx); vm.runInContext(fs.readFileSync(path.join(dir, 'i18n-catalog.js'), 'utf8'), ctx);
const catalog = ctx.window.QSL_TRANSLATIONS, chinese = /[㐀-鿿]/, keep = new Set(['中文', '日本語']);
const placeholders = s => (s.match(/\{\d+\}|\{no\}/g) || []).sort().join();
for (const [source, row] of Object.entries(catalog)) for (const language of ['en', 'ja', 'fr', 'ru']) {
  assert.ok(typeof row[language] === 'string' && row[language].trim(), `Missing ${language}: ${source}`);
  assert.equal(placeholders(row[language]), placeholders(source), `Placeholder mismatch (${language}): ${source}`);
  if (language !== 'ja') assert.ok(!chinese.test(row[language].replace(/快递100/g, '')), `Chinese left in ${language}: ${source}`);
}
const missing = new Map(), add = (text, where) => { text = text.trim(); if (text && chinese.test(text) && !catalog[text] && !keep.has(text)) missing.set(text, where); };
const unescape = s => s.replace(/\\n/g, '\n').replace(/\\'/g, "'").replace(/\\"/g, '"').replace(/\\\\/g, '\\');
for (const name of fs.readdirSync(dir).filter(n => /\.(html|js)$/.test(n))) {
  const source = fs.readFileSync(path.join(dir, name), 'utf8');
  if (name.endsWith('.html')) {
    const body = source.replace(/<script[\s\S]*?<\/script>/g, '').replace(/<style[\s\S]*?<\/style>/g, '').replace(/<!--[\s\S]*?-->/g, '');
    for (const m of body.matchAll(/>([^<>]+)</g)) add(m[1].replace(/&nbsp;/g, ' ').replace(/&amp;/g, '&'), name);
    for (const m of body.matchAll(/\s(?:title|placeholder|aria-label|alt|data-tool|data-tab)="([^"]*)"/g)) add(m[1], name);
  } else if (name.endsWith('.js') && !name.startsWith('i18n')) {
    for (const m of source.matchAll(/\bt\(\s*'((?:[^'\\]|\\.)*)'/g)) add(unescape(m[1]), name);
    for (const m of source.matchAll(/\bt\(\s*"((?:[^"\\]|\\.)*)"/g)) add(unescape(m[1]), name);
    for (const m of source.matchAll(/html\(\s*'((?:[^'\\]|\\.)*)'/g)) for (const n of unescape(m[1]).matchAll(/>([^<>]+)</g)) add(n[1], name);
    // fallback text in QslI18n.t(result.error || '...')
    for (const m of source.matchAll(/\.error\s*\|\|\s*'((?:[^'\\]|\\.)*)'/g)) add(unescape(m[1]), name);
  }
}
// Vue sources (web/src): every Chinese string literal goes through t(), so each one must be in the catalog. The CSV
// template text is a file the user downloads, not interface text.
const web = path.join(__dirname, '..', 'web', 'src');
const vueWalk = d => fs.readdirSync(d, {withFileTypes: true}).flatMap(e => e.isDirectory() ? vueWalk(path.join(d, e.name)) : /\.(ts|vue)$/.test(e.name) ? [path.join(d, e.name)] : []);
let vueFiles = 0;
// lib/print/text.ts is the per-language table of words printed on labels (each language written as itself), not page text.
for (const file of fs.existsSync(web) ? vueWalk(web) : []) {
  vueFiles++;
  if (path.relative(web, file).replace(/\\/g, '/') === 'lib/print/text.ts') continue;
  const source = fs.readFileSync(file, 'utf8').replace(/\/\/.*$/gm, '').replace(/<!--[\s\S]*?-->/g, '');
  for (const m of source.matchAll(/'((?:[^'\\\n]|\\.)*)'/g)) if (!/\\uFEFF|﻿|呼号,寄出日期|呼号,通联日期/.test(m[1])) add(unescape(m[1]), path.relative(web, file));
  if (file.endsWith('.vue')) {
    const template = source.replace(/<script[\s\S]*?<\/script>/g, '');
    for (const m of template.matchAll(/>([^<>{}]+)</g)) add(m[1], path.relative(web, file));
  }
}
assert.ok(vueFiles > 10, 'web/src scanned');
// Every Chinese literal in page scripts: dynamic text is translated by the observer in i18n.js only when the whole
// text is a catalog key, so Chinese must not be glued into templates or concatenations. Literals that are data
// (CSV column headers the server parses, the per-language table on the receipt page, a map provider's name) are listed.
const dataStrings = new Set(['天地图', '配送情報', '配送業者：', '追跡番号：', '状態：', '輸送中', '返送', '異常', '配達済み', '配送状況を見る', 'バーコード：']);
const {babelParse, traverse} = require(path.join(process.env.QSL_NODE_MODULES, 'playwright/lib/transform/babelBundle.js'));
const literal = (text, name) => {
  if (/^\uFEFF?呼号,/.test(text) || dataStrings.has(text.trim())) return;
  if (/<[a-z!/]/i.test(text)) {
    for (const m of text.matchAll(/>([^<>]+)</g)) literal(m[1], name);
    for (const m of text.matchAll(/(?:title|placeholder|aria-label|alt)="([^"]+)"/g)) literal(m[1], name);
    return;
  }
  add(text, name);
};
let glued = [];
for (const name of fs.readdirSync(dir).filter(n => n.endsWith('.js') && !/^(i18n|config)/.test(n))) {
  const source = fs.readFileSync(path.join(dir, name), 'utf8');
  traverse(babelParse(source, name), {
    StringLiteral(p) { if (chinese.test(p.node.value)) literal(p.node.value, name); },
    TemplateLiteral(p) {
      const pieces = p.node.quasis.map(q => q.value.cooked);
      if (!pieces.some(q => chinese.test(q))) return;
      if (p.node.expressions.length === 0) { literal(pieces[0], name); return; }
      // HTML templates: text between tags must be whole keys; any other Chinese next to an expression is glued.
      for (const piece of pieces) {
        const outside = piece.replace(/(?:title|placeholder|aria-label|alt)="[^"]*"/g, '').replace(/>[^<>]*</g, '><').replace(/^[^<>]*>|<[^<>]*$/g, '');
        if (/[<>]/.test(piece)) for (const m of piece.matchAll(/>([^<>]+)</g)) literal(m[1], name);
        if (chinese.test(/[<>]/.test(piece) ? outside : piece) && !dataStrings.has(piece.trim())) glued.push(`${name}: ${piece.trim().slice(0, 60)}`);
      }
    },
    BinaryExpression(p) {
      if (p.node.operator !== '+') return;
      for (const side of [p.node.left, p.node.right]) if (side.type === 'StringLiteral' && chinese.test(side.value) && !/^\uFEFF?呼号,|tianditu/.test(side.value)) glued.push(`${name}: ${side.value.slice(0, 60)}`);
    }
  });
}
assert.deepEqual(glued, [], 'Chinese glued into templates or concatenations; use t() with {0} placeholders');
// Translated text written with `el.textContent = …t(…)` would stay in the old language after a switch; scripts use
// QslI18n.set(el, source, values) / QslI18n.bind(el, () => text) / QslI18n.append(el, () => tail) instead.
const isT = n => n && n.type === 'CallExpression' && ((n.callee.type === 'Identifier' && n.callee.name === 't') ||
  (n.callee.type === 'MemberExpression' && n.callee.object?.name === 'QslI18n' && n.callee.property?.name === 't'));
const containsT = n => { let found = false; const walk = x => { if (found || !x || typeof x !== 'object') return; if (Array.isArray(x)) { x.forEach(walk); return; } if (isT(x)) { found = true; return; } for (const k in x) if (!['start', 'end', 'loc', 'extra'].includes(k)) walk(x[k]); }; walk(n); return found; };
const unbound = [];
for (const name of fs.readdirSync(dir).filter(n => n.endsWith('.js') && !/^(i18n|config)/.test(n))) {
  const source = fs.readFileSync(path.join(dir, name), 'utf8');
  traverse(babelParse(source, name), {AssignmentExpression(p) {
    const n = p.node;
    if (n.left.type === 'MemberExpression' && !n.left.computed && n.left.property.name === 'textContent' && containsT(n.right))
      unbound.push(`${name}:${source.slice(0, n.start).split('\n').length}`);
  }});
}
assert.deepEqual(unbound, [], 'textContent assigned from t(); use QslI18n.set / bind / append so it follows a language switch');
// Label maps the server sends to pages (audit action names, feature names).
for (const file of ['lib/business-audit.php', 'lib/platform-audit.php', 'lib/platform.php', 'lib/reply-plans.php', 'api/business-audit.php', 'api/platform-audit.php', 'api/platform.php']) {
  const p = path.join(__dirname, '..', file.startsWith('api/') ? 'public' : 'backend', file);
  assert.ok(fs.existsSync(p), 'Label map file missing: ' + file);
  for (const m of fs.readFileSync(p, 'utf8').matchAll(/=>\s*'([^'\\]*[㐀-鿿][^'\\]*)'/g)) if (m[1].length <= 24 && !/[぀-ヿ]/.test(m[1])) add(m[1], file);
}
// Server messages shown on pages: JSON error/message values and exception texts. The installer page has no
// translation layer, so installer.php is excluded. Messages built as "prefix：" + detail need the prefix.
const backend = path.join(__dirname, '..', 'backend');
const walk = d => fs.readdirSync(d, {withFileTypes: true}).flatMap(e => e.isDirectory() ? (/^(vendor|cache|tenant-config)$/.test(e.name) ? [] : walk(path.join(d, e.name))) : [path.join(d, e.name)]);
let serverCount = 0;
for (const file of [path.join(__dirname, '..', 'public', 'api'), path.join(backend, 'lib'), path.join(backend, 'cli')].flatMap(walk).filter(f => f.endsWith('.php') && !f.endsWith('installer.php'))) {
  const source = fs.readFileSync(file, 'utf8');
  for (const m of source.matchAll(/(?:'(?:error|message|warning|delivery_warning|reason)'\s*=>\s*|Exception\(\s*|json_error\(\s*|fail\(\s*)'((?:[^'\\]|\\.)*)'(\s*\.)?/g)) {
    const text = m[1].replace(/\\'/g, "'");
    if (!chinese.test(text)) continue;
    if (m[2] && !text.endsWith('：')) continue; // other concatenations (counts, file names) stay as sent
    serverCount++; add(text, path.relative(path.join(__dirname, '..'), file));
  }
}
assert.deepEqual([...missing].map(([text, where]) => `${where}: ${text}`), [], 'Untranslated reachable strings');
// The prefix rule in i18n.js: exact keys win; "prefix：detail" keeps the detail; Chinese pages are untouched.
const runtime = language => {
  const sandbox = {window: {QSL_TRANSLATIONS: catalog}, localStorage: {getItem: () => language, setItem() {}}, navigator: {languages: [language]},
    document: {documentElement: {}, addEventListener() {}}, CustomEvent: class {}, MutationObserver: class { observe() {} },
    Node: {TEXT_NODE: 3, ELEMENT_NODE: 1}};
  sandbox.window.window = sandbox.window; vm.createContext(sandbox);
  vm.runInContext(fs.readFileSync(path.join(dir, 'i18n.js'), 'utf8').replace('window.QslI18n =', 'window.QslI18n = globalThis.QslI18n ='), sandbox);
  return sandbox.QslI18n;
};
const fr = runtime('fr'), zh = runtime('zh');
assert.equal(fr.t('邮件设置不完整：smtp_host'), 'Réglages e-mail incomplets : smtp_host');
assert.equal(fr.t('请先登录管理员账号。'), catalog['请先登录管理员账号。'].fr);
assert.equal(fr.t('上次拉取失败：{0}', ['x']), catalog['上次拉取失败：{0}'].fr.replace('{0}', 'x'));
assert.equal(fr.t('没有这个前缀：abc'), '没有这个前缀：abc');
assert.equal(zh.t('邮件设置不完整：smtp_host'), '邮件设置不完整：smtp_host');
console.log(`PASS: ${Object.keys(catalog).length} catalog rows complete in en/ja/fr/ru with matching placeholders; every page string, script literal and server label, and ${serverCount} server messages translated; no Chinese glued into templates; prefix rule.`);
