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
  document.documentElement.dataset.theme = dark ? 'dark' : 'light';
})();
