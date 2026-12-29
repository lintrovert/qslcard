// Where the admin sign-in lives in the browser.
// - Always in sessionStorage (this tab), sent as the X-Admin-Token header; the server never reads cookies, so the
//   cookie below adds no cross-site request risk.
// - "Save sign-in" chosen at login: also a 30-day cookie (renewed while the site is used), so the sign-in survives
//   closing the browser until the user signs out. The server keeps such a session for 30 days after its last use.
// - Opened from a phone's Home Screen: the saved sign-in is also kept in localStorage, because iOS drops cookies written
//   by a page after seven days. The app's storage is its own, apart from the browser's.
// - Not saved: no cookie; the page signs out after an hour without mouse / keyboard / touch activity (the server also
//   ends the session an hour after its last request).
const KEY = 'qsl_admin_token', MODE = 'qsl_session_mode', ACTIVE = 'qsl_last_activity', COOKIE = 'qsl_session'
export const REMEMBER_DAYS = 30, IDLE_MINUTES = 60
const TOKEN = /^(?:[a-f0-9]{32}\.)?[a-f0-9]{64}$/

function readCookie(): string {
  const match = document.cookie.split('; ').find(part => part.startsWith(COOKIE + '='))
  const value = match ? decodeURIComponent(match.slice(COOKIE.length + 1)) : ''
  return TOKEN.test(value) ? value : ''
}
function writeCookie(value: string, days: number) {
  const secure = location.protocol === 'https:' ? '; Secure' : ''
  document.cookie = `${COOKIE}=${encodeURIComponent(value)}; Max-Age=${Math.round(days * 86400)}; Path=/; SameSite=Strict${secure}`
}
const safe = <T>(read: () => T, fallback: T): T => { try { return read() } catch { return fallback } }
const app = document.documentElement.hasAttribute('data-app')   // see theme-boot.js
function readSaved(): string {
  const kept = app ? safe(() => JSON.parse(localStorage.getItem(COOKIE) || 'null') as { value?: unknown; until?: unknown } | null, null) : null
  return kept && typeof kept.value === 'string' && TOKEN.test(kept.value) && Number(kept.until) > Date.now() ? kept.value : readCookie()
}
function writeSaved(value: string, days: number) {
  writeCookie(value, days)
  if (app) safe(() => { if (value) localStorage.setItem(COOKIE, JSON.stringify({ value, until: Date.now() + days * 86400000 })); else localStorage.removeItem(COOKIE) }, undefined)
}

/** The token for this tab; a saved sign-in is picked up by new tabs and after restarting the browser. */
export function storedToken(): string {
  const tab = safe(() => sessionStorage.getItem(KEY) || '', '')
  if (tab) return tab
  const saved = readSaved()
  if (saved) safe(() => { sessionStorage.setItem(KEY, saved); sessionStorage.setItem(MODE, 'remember') }, undefined)
  return saved
}

export function saveSession(value: string, remember: boolean) {
  safe(() => { sessionStorage.setItem(KEY, value); sessionStorage.setItem(MODE, remember ? 'remember' : 'idle'); sessionStorage.setItem(ACTIVE, String(Date.now())) }, undefined)
  if (remember) writeSaved(value, REMEMBER_DAYS); else writeSaved('', 0)
}

export function clearSession() {
  safe(() => { sessionStorage.removeItem(KEY); sessionStorage.removeItem(MODE); sessionStorage.removeItem(ACTIVE) }, undefined)
  writeSaved('', 0)
}

export const remembered = () => safe(() => sessionStorage.getItem(MODE) === 'remember', false) || (!!readSaved() && readSaved() === storedToken())

/**
 * Admin pages: renews a saved sign-in, and for an unsaved one signs out after an hour without activity.
 * `onIdle` performs the sign-out (it is given the reason to show on the sign-in page).
 */
export function watchSession(onIdle: () => void) {
  const value = storedToken()
  if (!value) return () => {}
  if (remembered()) { writeSaved(value, REMEMBER_DAYS); return () => {} }
  const mark = () => safe(() => sessionStorage.setItem(ACTIVE, String(Date.now())), undefined)
  if (!safe(() => sessionStorage.getItem(ACTIVE), null)) mark()
  let last = 0
  const activity = () => { const now = Date.now(); if (now - last > 5000) { last = now; mark() } }
  const events = ['pointerdown', 'keydown', 'wheel', 'touchstart', 'scroll'] as const
  for (const name of events) window.addEventListener(name, activity, { passive: true, capture: true })
  const check = () => {
    const at = Number(safe(() => sessionStorage.getItem(ACTIVE), '0'))
    if (at && Date.now() - at > IDLE_MINUTES * 60000) { stop(); onIdle() }
  }
  const timer = setInterval(check, 30000)
  document.addEventListener('visibilitychange', check)
  function stop() {
    clearInterval(timer); document.removeEventListener('visibilitychange', check)
    for (const name of events) window.removeEventListener(name, activity, { capture: true })
  }
  check()
  return stop
}
