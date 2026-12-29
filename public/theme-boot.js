// Sets light/dark before the first paint on Vue pages (same "qsl_theme" setting as appearance.js: auto, light, dark).
// ?theme=dark|light (e.g. from the request box on a QRZ page) applies to this tab only ("qsl_theme_tab"), without
// changing the saved preference, until the visitor uses the theme button.
(() => {
  let preference = 'auto';
  try { const saved = localStorage.getItem('qsl_theme'); if (['auto', 'light', 'dark'].includes(saved)) preference = saved; } catch (_) {}
  try {
    const asked = new URLSearchParams(location.search).get('theme');
    if (asked === 'dark' || asked === 'light') sessionStorage.setItem('qsl_theme_tab', asked);
    const tab = sessionStorage.getItem('qsl_theme_tab');
    if (tab === 'dark' || tab === 'light') preference = tab;
  } catch (_) {}
  const dark = preference === 'auto' ? matchMedia('(prefers-color-scheme: dark)').matches : preference === 'dark';
  const root = document.documentElement;
  root.dataset.theme = dark ? 'dark' : 'light';
  // opened from a phone's Home Screen: styles and pages adapt to the missing browser bars
  if (navigator.standalone === true || matchMedia('(display-mode: standalone)').matches) root.dataset.app = '';
  // the phone's status bar takes the page's background colour (--background in styles.css), also after a switch
  const bar = document.head.appendChild(Object.assign(document.createElement('meta'), { name: 'theme-color' }));
  const paint = () => { bar.content = root.dataset.theme === 'dark' ? '#0b0d11' : '#ffffff'; };
  paint(); new MutationObserver(paint).observe(root, { attributes: true, attributeFilter: ['data-theme'] });
})();
