// Signing in with a bound Google or Microsoft account (backend/lib/login-oauth.php). The login page keeps a random
// secret for this tab in sessionStorage and sends the server only its hash; the provider's return brings a one-time
// ticket in the address fragment, which works only together with that secret (api/auth.php?action=oauth).
import { t } from '@/lib/i18n'
import type { OAuthProvider } from '@/lib/mail-providers'

export const loginOAuthNames: Record<OAuthProvider, string> = { google: 'Google', microsoft: 'Microsoft' }
export interface LoginOAuthBinding { provider: OAuthProvider; email: string; created_at: string; last_used_at: string | null }
export interface LoginOAuthInfo { providers: OAuthProvider[]; bindings?: LoginOAuthBinding[] }

const SECRET = 'qsl_login_oauth_browser'

/** A new secret for this tab (32 random bytes, URL-safe base64): what the server remembers is its hash. */
export function newBrowserSecret(): string {
  const bytes = crypto.getRandomValues(new Uint8Array(32))
  const secret = btoa(String.fromCharCode(...bytes)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
  sessionStorage.setItem(SECRET, secret)
  return secret
}
/** This tab's secret, once: a ticket can be exchanged a single time. */
export function takeBrowserSecret(): string {
  const secret = sessionStorage.getItem(SECRET) || ''
  sessionStorage.removeItem(SECRET)
  return secret
}

/** The ticket the provider's return left in the address (#oauth-ticket=…); the address is cleaned at once. */
export function takeLoginTicket(): string {
  const match = /^#oauth-ticket=([A-Za-z0-9_-]{43})$/.exec(location.hash)
  if (location.hash.startsWith('#oauth-ticket=')) history.replaceState(history.state, '', location.pathname + location.search)
  return match ? match[1] : ''
}

export type LoginOAuthResult = 'unbound' | 'denied' | 'expired' | 'failed'
/** A sign-in that came back without a ticket (?oauth=…&provider=…); the address is cleaned up. */
export function takeLoginOAuthResult(): { result: LoginOAuthResult; provider: OAuthProvider | null } | null {
  const params = new URLSearchParams(location.search)
  const result = params.get('oauth'), provider = params.get('provider')
  if (result === null) return null
  params.delete('oauth'); params.delete('provider')
  history.replaceState(history.state, '', location.pathname + (params.toString() ? '?' + params : '') + location.hash)
  if (!['unbound', 'denied', 'expired', 'failed'].includes(result)) return null
  return { result: result as LoginOAuthResult, provider: provider === 'google' || provider === 'microsoft' ? provider : null }
}

export function loginOAuthResultText(result: LoginOAuthResult, provider: OAuthProvider | null): string {
  if (result === 'unbound') return provider === 'microsoft'
    ? t('该 Microsoft 账号尚未绑定本站账号。请先使用账号和密码登录，再在“用户设置 → 账号与安全”中绑定。')
    : t('该 Google 账号尚未绑定本站账号。请先使用账号和密码登录，再在“用户设置 → 账号与安全”中绑定。')
  if (result === 'denied') return t('已取消登录。')
  if (result === 'expired') return t('登录已超时或已使用，请重新登录。')
  return t('登录未完成，请稍后重试，或使用账号和密码登录。')
}

export type BindResult = 'bound' | 'taken' | 'denied' | 'expired' | 'failed'
/** The line 账号与安全 shows after coming back from binding. */
export function bindResultText(result: BindResult, provider: OAuthProvider | null): { text: string; error: boolean } {
  const google = provider !== 'microsoft'
  if (result === 'bound') return { text: google ? t('已绑定 Google 账号，可在登录页使用该账号登录。') : t('已绑定 Microsoft 账号，可在登录页使用该账号登录。'), error: false }
  if (result === 'taken') return { text: google ? t('该 Google 账号已绑定本站的其他账号。') : t('该 Microsoft 账号已绑定本站的其他账号。'), error: true }
  if (result === 'denied') return { text: t('已取消绑定。'), error: true }
  if (result === 'expired') return { text: t('绑定已超时或已使用，请重新绑定。'), error: true }
  return { text: t('绑定未完成，请稍后重试；如多次失败，请检查 OAuth 应用设置。'), error: true }
}
