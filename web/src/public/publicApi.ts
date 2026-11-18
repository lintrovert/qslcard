// Calls from visitor pages: never send the admin token or cookies, add the station from ?tenant=, and keep the
// server's error text untranslated (pages translate it when shown, so it follows a later language switch).
import { apiBase } from '@/lib/api'

export class PublicError extends Error {
  constructor(public source: string, public status: number, public payload: Record<string, unknown>, public headers: Headers) { super(source) }
}

export const tenantId = () => { const value = new URLSearchParams(location.search).get('tenant') || ''; return /^[a-f0-9]{32}$/.test(value) ? value : '' }
// ?station=BA1TEST: the station by call sign (the server finds whose it is), used when there is no ?tenant=
export const stationParam = () => { const value = (new URLSearchParams(location.search).get('station') || '').toUpperCase(); return /^[A-Z0-9][A-Z0-9/]{1,31}$/.test(value) ? value : '' }

export async function publicApi<T = unknown>(file: string, options: RequestInit & { query?: Record<string, string>; tenant?: boolean; fallback?: string } = {}): Promise<T> {
  const { query = {}, tenant = false, fallback = '请求失败', ...init } = options
  const params = new URLSearchParams(query)
  if (tenant && tenantId()) params.set('tenant', tenantId())
  else if (tenant && stationParam()) params.set('station', stationParam())
  const search = params.toString()
  const isForm = init.body instanceof FormData
  const response = await fetch(`${apiBase}/${file}${search ? '?' + search : ''}`, {
    credentials: 'omit', ...init,
    headers: { ...(isForm || !init.body ? {} : { 'Content-Type': 'application/json' }), ...(init.headers || {}) },
  })
  const payload = await response.json().catch(() => ({})) as Record<string, unknown>
  if (!response.ok) throw new PublicError(typeof payload.error === 'string' && payload.error ? payload.error : fallback, response.status, payload, response.headers)
  return payload.data as T
}
