// Copies the Vite build into the site: hashed files to public/app/assets (old ones removed) and the page shells to
// public/<page>.html for every page that has moved to Vue. Run by `npm run build`.
import { cpSync, existsSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { createHash } from 'node:crypto'

const web = fileURLToPath(new URL('..', import.meta.url))
const pub = fileURLToPath(new URL('../../public/', import.meta.url))
const shells = {
  admin: ['index', 'shipments', 'received', 'logbook', 'dxcc', 'qso-map', 'card-map', 'eqsl', 'account', 'system', 'notifications', 'platform', 'qso-receipt', 'reply-plans'],
  public: ['login', 'register', 'password-reset', 'request', 'confirm', 'gallery', 'log'], // visitor pages: no sidebar, no admin token
}

for (const name of Object.keys(shells)) if (!existsSync(`${web}dist/${name}.html`)) throw new Error(`dist/${name}.html missing: run vite build first`)
rmSync(pub + 'app', { recursive: true, force: true })
cpSync(web + 'dist/assets', pub + 'app/assets', { recursive: true })
// Site scripts outside the build (served from public/, cached for an hour) get a fingerprint of their contents in the
// address, so a changed file reaches every browser at once. config.js stays as is: it is each site's own file.
const fingerprint = file => createHash('sha256').update(readFileSync(pub + file)).digest('hex').slice(0, 10)
const versioned = html => html.replace(/src="\/(theme-boot|config\.example)\.js"/g, (_, base) => `src="/${base}.js?v=${fingerprint(base + '.js')}"`)
for (const [name, pages] of Object.entries(shells)) {
  const shell = versioned(readFileSync(`${web}dist/${name}.html`, 'utf8'))
  // the tags that make a Home Screen icon open the whole site belong to the sign-in page, not to the other visitor pages
  const app = /[ \t]*<!-- app:start[\s\S]*?<!-- app:end -->\r?\n/
  if (name === 'public' && !app.test(shell)) throw new Error('public.html: app:start … app:end not found')
  for (const page of pages) writeFileSync(pub + page + '.html', name === 'public' && page !== 'login' ? shell.replace(app, '') : shell)
}
console.log(`published ${Object.values(shells).flat().map(p => p + '.html').join(', ')} and public/app/`)
