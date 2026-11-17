// Vite build for the Vue frontend. Output goes to web/dist; scripts/publish.mjs then copies it into ../public
// (hashed files under public/app/, one HTML file per page that has moved to Vue).
import { defineConfig, type Plugin } from 'vite'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'
import { fileURLToPath } from 'node:url'
import { readFileSync } from 'node:fs'
import vm from 'node:vm'

// The translation dictionary stays in public/i18n-catalog.js (shared with the remaining plain pages). The site's CSP
// does not allow evaluating code in the browser, so it is turned into data at build time: one module per language
// (virtual:qsl-catalog/en …, each { 中文原文: 译文 }), so a page downloads only the language it shows.
const catalogFile = fileURLToPath(new URL('../public/i18n-catalog.js', import.meta.url))
const prefix = 'virtual:qsl-catalog/'
function catalog(): Plugin {
  return {
    name: 'qsl-catalog',
    resolveId: id => (id.startsWith(prefix) ? '\0' + id : undefined),
    load(id) {
      if (!id.startsWith('\0' + prefix)) return
      const lang = id.slice(prefix.length + 1)
      if (!['en', 'ja', 'fr', 'ru'].includes(lang)) throw new Error(`unknown catalog language: ${lang}`)
      this.addWatchFile(catalogFile)
      const context: { window: { QSL_TRANSLATIONS?: Record<string, Record<string, string>> } } = { window: {} }
      vm.createContext(context)
      vm.runInContext(readFileSync(catalogFile, 'utf8'), context)
      const rows = Object.entries(context.window.QSL_TRANSLATIONS || {})
      return 'export default ' + JSON.stringify(Object.fromEntries(rows.filter(([, row]) => row?.[lang]).map(([source, row]) => [source, row[lang]])))
    },
  }
}

export default defineConfig({
  base: '/app/',
  plugins: [vue(), tailwindcss(), catalog()],
  resolve: { alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) } },
  build: {
    outDir: 'dist',
    emptyOutDir: true,
    rollupOptions: { input: { admin: fileURLToPath(new URL('./admin.html', import.meta.url)), public: fileURLToPath(new URL('./public.html', import.meta.url)) } },
  },
  server: {
    // `npm run dev`: the PHP dev server (php -S 127.0.0.1:8090 dev-router.php) answers API and static requests.
    proxy: Object.fromEntries(['/api', '/vendor', '/assets', '/config.js', '/config.example.js', '/theme-boot.js'].map(p => [p, 'http://127.0.0.1:8090'])),
  },
})
