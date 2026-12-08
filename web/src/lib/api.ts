// API client for the PHP backend. Same rules as the old pages: admin token from sessionStorage, account sign-in on
// 401 (or a token prompt for token-mode installs), server errors translated for display.
import { t } from './i18n'
import { clearSession, storedToken } from './session'

export const apiBase = (window.QSL_CONFIG?.apiBase || '/api').replace(/\/$/, '')
// this tab's sign-in, or a saved one (cookie, see lib/session.ts)
export const token = () => window.QSL_CONFIG?.adminToken || storedToken()

// `message` is translated into the language shown when the error happened; `source` keeps the server's own text, for
// parts of a page that stay in one language whatever is chosen.
export class ApiError extends Error {
  constructor(message: string, public status: number, public source: string = message) { super(message) }
}
/** The server's own text of an error (untranslated), or the message of any other error. */
export const errorSource = (error: unknown) => (error instanceof ApiError ? error.source : (error as Error).message)

async function signInRedirect(): Promise<boolean> {
  const site = await fetch(`${apiBase}/site.php`).then(r => r.json()).catch(() => ({}))
  if (site?.data?.account_login) {
    clearSession()   // an expired or revoked sign-in, saved or not
    sessionStorage.setItem('qsl_login_return', location.pathname.replace(/^\//, '') + location.search)
    location.assign('/login')
    return false
  }
  const entered = window.prompt(t('请输入管理员 Token'))
  if (!entered) return false
  sessionStorage.setItem('qsl_admin_token', entered.trim())
  return true
}

/**
 * Admin pages check the sign-in before anything is shown; false means "do not show the page".
 * - A sign-in the server accepts: shown. If the server is having trouble (not a 401), also shown: the page belongs
 *   to this signed-in user and reports the error itself.
 * - No sign-in, or one the server no longer accepts: the sign-in page opens (and returns here afterwards). Only an
 *   install the server confirms has no account login (token-only) is shown, so the page can ask for the token.
 *   If the server cannot say, the sign-in page opens rather than the admin pages.
 */
export async function requireSignIn(): Promise<boolean> {
  const value = token()
  if (value) {
    try {
      const response = await fetch(`${apiBase}/site.php?session=1`, { headers: { 'X-Admin-Token': value } })
      if (response.status !== 401) return true
    } catch { return true }
  }
  const site = await fetch(`${apiBase}/site.php`).then(r => (r.ok ? r.json() : null)).catch(() => null)
  if (site?.data && site.data.account_login === false) return true
  clearSession()
  sessionStorage.setItem('qsl_login_return', location.pathname.replace(/^\//, '') + location.search)
  location.replace('/login')
  return false
}

export async function api<T = unknown>(path: string, options: RequestInit = {}, retried = false): Promise<T> {
  const isForm = options.body instanceof FormData
  const response = await fetch(`${apiBase}${path}`, {
    ...options,
    headers: { ...(isForm ? {} : { 'Content-Type': 'application/json' }), 'X-Admin-Token': token(), ...(options.headers || {}) },
  })
  const payload = await response.json().catch(() => ({} as { error?: string; data?: T }))
  if (response.status === 401 && !retried && (await signInRedirect())) return api<T>(path, options, true)
  if (!response.ok) { const source = payload.error || '请求失败'; throw new ApiError(t(source), response.status, source) }
  return payload.data as T
}

export async function blob(path: string): Promise<Blob> {
  const response = await fetch(`${apiBase}${path}`, { headers: { 'X-Admin-Token': token() } })
  if (!response.ok) throw new ApiError(t('图片读取失败，请重新登录或刷新。'), response.status, '图片读取失败，请重新登录或刷新。')
  return response.blob()
}
