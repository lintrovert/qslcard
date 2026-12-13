// Mailbox presets for 系统设置 → 发信服务器 and 用户设置 → 邮件 (the server has the same list in
// backend/lib/mail-providers.php). A preset fixes the SMTP server, port and encryption; 'auth' lists how the provider
// lets a program sign in: its password / authorization code, or OAuth with the system administrator's Google or
// Microsoft app (sign-in runs through /api/mail-oauth.php and comes back with ?mail_oauth=…&mailbox=…).
import { ref } from 'vue'
import { api } from '@/lib/api'
import { router } from '@/router'
import { t } from '@/lib/i18n'

export type MailProvider = 'qq' | '163' | '126' | 'gmail' | 'outlook' | 'office365' | 'aliyun' | 'exmail' | 'custom'
export type MailAuth = 'password' | 'oauth'
export type OAuthProvider = 'google' | 'microsoft'
export interface MailPreset {
  name: string; host: string; port: number; encryption: 'ssl' | 'tls'; auth: MailAuth[]; oauth?: OAuthProvider
  secret: string; how: string; link?: string; caution?: string; oauthHow?: string
}

// SMTP settings and sign-in notes from each provider's own help pages
export const mailPresets: Record<MailProvider, MailPreset> = {
  qq: { name: 'QQ 邮箱', host: 'smtp.qq.com', port: 465, encryption: 'ssl', auth: ['password'], secret: '授权码', link: 'https://help.mail.qq.com/detail/106/985',
    how: '在 QQ 邮箱网页版【设置】-【账号与安全】-【安全设置】中开启 POP3/IMAP/SMTP 服务，再点击“生成授权码”。授权码是 16 位，不是 QQ 密码；修改 QQ 密码后需要重新生成。' },
  163: { name: '网易 163 邮箱', host: 'smtp.163.com', port: 465, encryption: 'ssl', auth: ['password'], secret: '授权码', link: 'https://help.mail.163.com/',
    how: '在 163 邮箱网页版【设置】-【POP3/SMTP/IMAP】中开启 SMTP 服务，再“新增授权密码”。授权码只显示一次，不是邮箱登录密码。' },
  126: { name: '网易 126 邮箱', host: 'smtp.126.com', port: 465, encryption: 'ssl', auth: ['password'], secret: '授权码', link: 'https://help.mail.163.com/',
    how: '在 126 邮箱网页版【设置】-【POP3/SMTP/IMAP】中开启 SMTP 服务，再“新增授权密码”。授权码只显示一次，不是邮箱登录密码。' },
  gmail: { name: 'Gmail', host: 'smtp.gmail.com', port: 465, encryption: 'ssl', auth: ['oauth', 'password'], oauth: 'google', secret: '应用专用密码', link: 'https://support.google.com/accounts/answer/185833',
    how: 'Google 账号需先开启两步验证，然后在“应用专用密码”页面生成 16 位密码填在这里，不是 Google 账号密码。',
    oauthHow: '用 Google 账号授权后，本站只获得发信权限，不保存你的 Google 密码；可以随时在这里解除，或在 Google 账号的“第三方应用和服务”中撤销。' },
  outlook: { name: 'Outlook / Hotmail', host: 'smtp-mail.outlook.com', port: 587, encryption: 'tls', auth: ['oauth'], oauth: 'microsoft', secret: '密码', link: 'https://support.microsoft.com/office/d088b986-291d-42b8-9564-9c414e2aa040',
    how: '', oauthHow: 'Outlook.com、Hotmail 和 Live 邮箱已不再接受用密码发信，请用 Microsoft 账号授权。本站只获得发信权限，不保存你的密码。' },
  office365: { name: 'Microsoft 365（工作或学校账号）', host: 'smtp.office365.com', port: 587, encryption: 'tls', auth: ['oauth', 'password'], oauth: 'microsoft', secret: '密码',
    link: 'https://learn.microsoft.com/exchange/clients-and-mobile-in-exchange-online/authenticated-client-smtp-submission',
    how: '账号为完整的邮箱地址，密码为账号密码。组织管理员需要为这个邮箱开启“经过身份验证的 SMTP”。',
    caution: '微软正在停用 Microsoft 365 的密码发信（从 2026 年 12 月起默认关闭），建议改用 Microsoft 账号授权。',
    oauthHow: '用工作或学校的 Microsoft 账号授权。组织管理员需要为这个邮箱开启“经过身份验证的 SMTP”，部分组织还需要管理员同意本站的应用。' },
  aliyun: { name: '阿里邮箱（企业）', host: 'smtp.qiye.aliyun.com', port: 465, encryption: 'ssl', auth: ['password'], secret: '密码', link: 'https://help.aliyun.com/document_detail/36576.htm',
    how: '账号为完整的邮箱地址，密码为邮箱登录密码；开启了“三方客户端安全密码”的邮箱，请填写生成的安全密码。' },
  exmail: { name: '腾讯企业邮箱', host: 'smtp.exmail.qq.com', port: 465, encryption: 'ssl', auth: ['password'], secret: '密码', link: 'https://open.work.weixin.qq.com/help2/pc/19886',
    how: '账号为完整的邮箱地址，密码为企业邮箱密码；开启了安全登录的邮箱，请在网页版【设置】-【邮箱绑定】中生成客户端专用密码。企业管理员需要先允许成员使用 SMTP。' },
  custom: { name: '其他邮箱', host: '', port: 465, encryption: 'ssl', auth: ['password'], secret: '密码或授权码',
    how: '填写邮箱服务商提供的 SMTP 服务器、端口和加密方式；很多邮箱需要先在网页版设置中开启 SMTP 服务，并使用授权码代替登录密码。' },
}
export const mailProviderOrder: MailProvider[] = ['qq', '163', '126', 'gmail', 'outlook', 'office365', 'aliyun', 'exmail', 'custom']
export const oauthNames: Record<OAuthProvider, string> = { google: 'Google', microsoft: 'Microsoft' }

export interface MailOAuthAccount { provider: OAuthProvider; email: string; status: 'ok' | 'expired' }
export interface MailOAuthApp { client_id: string; secret_set: boolean }
export interface MailOAuthInfo {
  available: OAuthProvider[]; account: MailOAuthAccount | null
  apps?: Record<OAuthProvider, MailOAuthApp>; redirect_uri?: string   // 系统设置 only
}
/** What 系统设置 → 账户管理 → OAuth 应用 last saved: 发信服务器, if already open, takes the new apps from here. */
export const savedOAuthApps = ref<MailOAuthInfo | null>(null)
export interface MailForm { provider: MailProvider; auth_type: MailAuth; host: string; port: number; encryption: string; auth: boolean; username: string; password: string }

/** A provider's sign-in method when it is picked: OAuth where its app is set up, else the password. */
export function preferredAuth(provider: MailProvider, oauth: MailOAuthInfo | null): MailAuth {
  const preset = mailPresets[provider]
  if (preset.oauth && preset.auth.includes('oauth') && oauth?.available.includes(preset.oauth)) return 'oauth'
  return preset.auth.includes('password') ? 'password' : 'oauth'
}

/** Sends the browser to Google / Microsoft; it comes back to the settings page. */
export async function startMailOAuth(mailbox: MailProvider, target: 'site' | 'own'): Promise<void> {
  const data = await api<{ url: string }>('/mail-oauth.php', { method: 'POST', body: JSON.stringify({ action: 'start', mailbox, target }) }, true)
  window.location.assign(data.url)
}

export const disconnectMailOAuth = (target: 'site' | 'own') =>
  api<{ disconnected: boolean }>('/mail-oauth.php', { method: 'POST', body: JSON.stringify({ action: 'disconnect', target }) }, true)

export interface MailOAuthReturn { result: 'connected' | 'denied' | 'expired' | 'failed'; mailbox: MailProvider | null }
/** The result of a sign-in the browser just came back from (read once; the address is cleaned up). */
export function takeMailOAuthReturn(): MailOAuthReturn | null {
  const route = router.currentRoute.value
  const result = route.query.mail_oauth, mailbox = route.query.mailbox
  if (typeof result !== 'string') return null
  const { mail_oauth: _result, mailbox: _mailbox, ...rest } = route.query
  void router.replace({ query: rest, hash: route.hash })
  if (!['connected', 'denied', 'expired', 'failed'].includes(result)) return null
  return { result: result as MailOAuthReturn['result'], mailbox: typeof mailbox === 'string' && mailbox in mailPresets ? mailbox as MailProvider : null }
}

/** The line shown after coming back from a sign-in. */
export function mailOAuthReturnText(back: MailOAuthReturn, email = ''): { text: string; error: boolean } {
  if (back.result === 'connected') return { text: t('已授权 {0}，保存后生效。', [email]), error: false }
  if (back.result === 'denied') return { text: t('已取消授权。'), error: true }
  if (back.result === 'expired') return { text: t('授权超时或已使用过，请重新授权。'), error: true }
  return { text: t('授权没有完成，请稍后再试；一直失败时请检查 OAuth 应用的设置。'), error: true }
}
