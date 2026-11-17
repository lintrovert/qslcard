window.QslI18n = (() => {
  const supported = ['zh', 'en', 'ja', 'fr', 'ru'];
  const normalize = value => String(value || '').toLowerCase().split(/[-_]/)[0];
  let saved = '';
  try { saved = localStorage.getItem('qsl_language') || ''; } catch (_) {}
  let language = supported.includes(saved) ? saved : (navigator.languages || [navigator.language]).map(normalize).find(code => supported.includes(code)) || 'zh';
  const texts = new WeakMap(), attrs = new WeakMap();
  // Server messages like "邮件设置不完整：主机" are a known prefix ending in "：" plus a detail; translate the prefix.
  function prefixed(source) {
    if (language === 'zh' || typeof source !== 'string') return null;
    const cut = source.indexOf('：');
    if (cut < 1 || cut === source.length - 1) return null;
    const head = source.slice(0, cut + 1), row = window.QSL_TRANSLATIONS?.[head];
    return row?.[language] ? row[language] + source.slice(cut + 1) : null;
  }
  function t(source, values = []) {
    if (typeof source !== 'string') return source;
    // During a switch, text that was already translated into the old language (e.g. a server message) maps back first.
    if (switchingFrom && !window.QSL_TRANSLATIONS?.[source]) source = recover(source) ?? source;
    const translated = window.QSL_TRANSLATIONS?.[source]?.[language] || prefixed(source) || source;
    return translated.replace(/\{(\d+)\}/g, (match, index) => index < values.length ? String(values[index]) : match);
  }
  const attributeNames = ['title', 'placeholder', 'aria-label', 'alt'];
  // While switching language, text a script produced with t() in the old language is mapped back to its Chinese
  // source through a reverse table of that language (only where the translation is unique), then re-translated.
  let switchingFrom = null;
  const reverseTables = {};
  function recover(text) {
    if (!switchingFrom || switchingFrom === 'zh' || typeof text !== 'string') return null;
    if (!reverseTables[switchingFrom]) {
      const table = new Map();
      for (const [source, row] of Object.entries(window.QSL_TRANSLATIONS || {})) {
        const shown = row?.[switchingFrom]?.trim();
        if (!shown || shown === source || /\{\d+\}/.test(shown)) continue;
        table.set(shown, table.has(shown) && table.get(shown) !== source ? null : source);
      }
      reverseTables[switchingFrom] = table;
    }
    const key = text.trim(), source = key && reverseTables[switchingFrom].get(key);
    return source ? text.replace(key, source) : null;
  }
  // Each node remembers its Chinese source and what was last shown. If a script has since replaced the text,
  // the current text is the new source; otherwise the remembered source is translated again.
  function translateText(node) {
    if (node.parentElement?.closest('script,style,textarea,[data-site-name],[data-i18n-skip]')) return;
    const previous = texts.get(node), current = node.textContent;
    let source = previous && current === previous.shown ? previous.source : current;
    if (!window.QSL_TRANSLATIONS?.[source.trim()]) source = recover(source) ?? source;
    const key = source.trim();
    if (!window.QSL_TRANSLATIONS?.[key]) { texts.delete(node); return; }
    const shown = source.replace(key, t(key));
    texts.set(node, {source, shown});
    if (current !== shown) node.textContent = shown;
  }
  function translateAttribute(el, name) {
    if (el.closest('[data-i18n-skip]')) return;
    const memory = attrs.get(el) || {}, previous = memory[name], current = el.getAttribute(name);
    let source = previous && current === previous.shown ? previous.source : current;
    if (source && !window.QSL_TRANSLATIONS?.[source]) source = recover(source) ?? source;
    if (!source || !window.QSL_TRANSLATIONS?.[source]) { delete memory[name]; attrs.set(el, memory); return; }
    const shown = t(source);
    memory[name] = {source, shown}; attrs.set(el, memory);
    if (current !== shown) el.setAttribute(name, shown);
  }
  function translate(root = document) {
    if (root.nodeType === Node.TEXT_NODE) { translateText(root); return; }
    const walk = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    while (walk.nextNode()) translateText(walk.currentNode);
    const elements = root.nodeType === Node.ELEMENT_NODE ? [root, ...root.querySelectorAll('*')] : [...root.querySelectorAll('*')];
    for (const el of elements) for (const name of attributeNames) if (el.hasAttribute(name)) translateAttribute(el, name);
  }
  // Text that scripts insert or change after load (lists, statuses, dialogs) is translated as it appears.
  // Chinese pages are left alone; switching language re-translates the whole page through setLanguage().
  new MutationObserver(records => {
    if (language === 'zh') return;
    for (const record of records) {
      if (record.type === 'childList') { for (const node of record.addedNodes) if (node.nodeType === Node.ELEMENT_NODE || node.nodeType === Node.TEXT_NODE) translate(node); }
      else if (record.type === 'characterData') translateText(record.target);
      else if (record.target.nodeType === Node.ELEMENT_NODE) translateAttribute(record.target, record.attributeName);
    }
  }).observe(document.documentElement, {subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: attributeNames});
  // set(el, source, values): write t(source, values) as the element's text and remember the Chinese source, so a
  // language switch can rewrite status lines and labels built from templates. String values that are catalog keys
  // (or server messages with a known prefix) are translated too. An element whose text a script has replaced since
  // is forgotten rather than overwritten.
  // Only the element's own text is written: a label that later receives an <input> keeps it on a rewrite.
  const bound = new Map();
  function textSlot(el) {
    if (el.nodeType === Node.TEXT_NODE || !el.children?.length) return el;
    for (const child of el.childNodes) if (child.nodeType === Node.TEXT_NODE) return child;
    const slot = document.createTextNode(''); el.prepend(slot); return slot;
  }
  const render = entry => entry.render ? String(entry.render() ?? '') : t(entry.source, entry.values.map(value => typeof value === 'string' ? t(value) : value));
  function remember(el, entry) {
    // Lists re-render often; forget detached elements before the registry grows large.
    if (bound.size > 3000) for (const node of bound.keys()) if (!node.isConnected) bound.delete(node);
    bound.set(el, entry);
  }
  function set(el, source, values = []) {
    if (!el) return;
    if (typeof source !== 'string') { bound.delete(el); el.textContent = source ?? ''; return source; }
    const entry = {source, values}; entry.shown = render(entry);
    el.textContent = entry.shown; remember(el, entry);
    return entry.shown;
  }
  // bind(el, () => text): for text assembled from several pieces; the function runs again on a language switch.
  function bind(el, fn) {
    if (!el) return;
    const entry = {render: fn}; entry.shown = render(entry);
    el.textContent = entry.shown; remember(el, entry);
    return entry.shown;
  }
  // append(el, () => tail): `el.textContent += tail`, keeping the whole line rewritable.
  function append(el, fn) {
    if (!el) return;
    const entry = bound.get(el), slot = textSlot(el);
    const head = entry && slot.textContent === entry.shown ? (entry.render || (() => render(entry))) : (snapshot => () => snapshot)(el.textContent);
    return bind(el, () => head() + String(fn() ?? ''));
  }
  function rebind() {
    for (const [el, entry] of [...bound]) {
      const slot = el.isConnected && textSlot(el);
      if (!slot || slot.textContent !== entry.shown) { bound.delete(el); continue; }
      let shown;
      try { shown = render(entry); } catch (_) { bound.delete(el); continue; }
      slot.textContent = shown; entry.shown = shown;
    }
  }
  function html(source) {
    const template = document.createElement('template'); template.innerHTML = source;
    translate(template.content); return template.innerHTML;
  }
  function setLanguage(value) {
    const code = normalize(value);
    if (!supported.includes(code)) return;
    const from = language; language = code;
    try { localStorage.setItem('qsl_language', code); } catch (_) {}
    document.documentElement.lang = code === 'zh' ? 'zh-Hans' : code;
    switchingFrom = from === code ? null : from;
    rebind();
    try { translate(); } finally { switchingFrom = null; }
    // Pages listen for this to rebuild lists whose text was assembled from templates and values.
    window.dispatchEvent(new CustomEvent('qsl-language-change', {detail: code}));
  }
  document.documentElement.lang = language === 'zh' ? 'zh-Hans' : language;
  document.addEventListener('DOMContentLoaded', () => translate());
  return {t, set, bind, append, html, translate, setLanguage, get language() {return language;}, supported};
})();
