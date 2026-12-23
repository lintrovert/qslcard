// Site settings (name, footer, feature switches) and the light/dark theme, shared by the shell and pages.
import { computed, reactive, ref } from 'vue'
import { apiBase, token } from './api'
import type { Agreement } from './agreement'
import { t } from './i18n'
import { clearSession } from './session'

export interface SiteFooter { copyright_text?: string; icp_number?: string; police_number?: string; police_url?: string }
export interface Site {
  site_name: string; account_login?: boolean; tenant_id?: string; footer?: SiteFooter
  log_available?: boolean; requests_available?: boolean; mail_enabled?: boolean
  agreement?: Agreement   // signed-in accounts: what they agreed to (lib/agreement.ts)
  site_features?: Record<string, boolean>   // 系统设置 → 站点功能: what is on for the whole site (see lib/site-features.ts)
}

// The installer's default name, kept by sites that never renamed themselves.
export const DEFAULT_SITE_NAME = 'QSL 卡片寄送管理'
export const site = reactive<Site>({ site_name: DEFAULT_SITE_NAME })
// The name shown in the header, tab title and footer: the default name follows the chosen language; a name the
// owner typed is the owner's own and is shown as written.
export const siteName = computed(() => {
  const name = (site.site_name || '').trim()
  return !name || name === DEFAULT_SITE_NAME ? t(DEFAULT_SITE_NAME) : name
})
export const siteLoaded = ref(false)
// the system administrator (the site's own account, not a member station): sees 系统设置 (the server checks again)
export const systemAdmin = computed(() => siteLoaded.value && !site.tenant_id)

// Visitor pages (sign-in, sign-up, request, confirmation, gallery) are marked <html data-public>: they read the
// site of the station in ?tenant= and never send the admin token.
const isPublic = document.documentElement.hasAttribute('data-public')
const tenant = () => { const value = new URLSearchParams(location.search).get('tenant') || ''; return /^[a-f0-9]{32}$/.test(value) ? value : '' }
// visitor pages may name the station by call sign instead (?station=BA1TEST)
const station = () => { const value = (new URLSearchParams(location.search).get('station') || '').toUpperCase(); return /^[A-Z0-9][A-Z0-9/]{1,31}$/.test(value) ? value : '' }

// The station name and footer are cached per account for a day (same key as the old pages) so the shell shows
// them at once; feature switches are never taken from the cache.
const owner = () => {
  if (isPublic) return tenant() || (station() ? 'station:' + station() : 'public')
  const value = token(); return /^[a-f0-9]{32}\./.test(value) ? value.slice(0, 32) : 'root'
}
const brandKey = () => `qsl-brand-v1:${apiBase}:${owner()}`
try {
  const cached = JSON.parse(sessionStorage.getItem(brandKey()) || 'null')
  if (cached && Date.now() - cached.at < 86400000 && typeof cached.site_name === 'string') Object.assign(site, { site_name: cached.site_name, footer: cached.footer || {} })
} catch { /* ignore a broken cache */ }

export async function loadSite() {
  const response = isPublic
    ? await fetch(`${apiBase}/site.php${tenant() ? '?tenant=' + tenant() : station() ? '?station=' + encodeURIComponent(station()) : ''}`)
    : await fetch(`${apiBase}/site.php`, { headers: { 'X-Admin-Token': token() } })
  if (!response.ok) return
  const { data } = await response.json()
  Object.assign(site, data)
  siteLoaded.value = true
  try { sessionStorage.setItem(brandKey(), JSON.stringify({ at: Date.now(), site_name: data.site_name, footer: data.footer })) } catch { /* private mode */ }
  ;(window as unknown as { QSL_FEATURES: Site }).QSL_FEATURES = data // read by older pages' scripts and tests
}

// "qsl_theme": auto (follow the system), light or dark — the same setting the old pages use.
export const theme = ref<'light' | 'dark'>(document.documentElement.dataset.theme === 'dark' ? 'dark' : 'light')
export function toggleTheme() {
  theme.value = theme.value === 'dark' ? 'light' : 'dark'
  // switch every colour at once instead of letting hover transitions fade them one by one
  const root = document.documentElement
  root.classList.add('theme-switching')
  root.dataset.theme = theme.value
  requestAnimationFrame(() => requestAnimationFrame(() => root.classList.remove('theme-switching')))
  try { localStorage.setItem('qsl_theme', theme.value); sessionStorage.removeItem('qsl_theme_tab') } catch { /* private mode */ }
}
// No saved choice ("auto"): follow the system setting live. A choice made in another tab applies here too.
const system = matchMedia('(prefers-color-scheme: dark)')
function applySaved() {
  let saved: string | null = null
  try { saved = sessionStorage.getItem('qsl_theme_tab') || localStorage.getItem('qsl_theme') } catch { /* private mode */ }   // ?theme= for this tab wins
  theme.value = saved === 'dark' || (saved !== 'light' && system.matches) ? 'dark' : 'light'
  document.documentElement.dataset.theme = theme.value
}
system.addEventListener('change', applySaved)
window.addEventListener('storage', event => { if (event.key === 'qsl_theme' || event.key === null) applySaved() })

// Signing out ends the session on the server and forgets a saved sign-in. idle: signed out after an hour without
// activity (sign-in not saved); the sign-in page says so. A failed request then still clears this browser.
export async function logout(idle = false) {
  const result = await fetch(`${apiBase}/auth.php?action=logout`, { method: 'POST', headers: { 'X-Admin-Token': token() } }).catch(() => null)
  if (!idle && result && !result.ok && result.status !== 401) throw new Error('退出失败，请重试')
  clearSession()
  if (idle) try { sessionStorage.setItem('qsl_signed_out_idle', '1') } catch { /* private mode */ }
  location.replace('/login')
}
