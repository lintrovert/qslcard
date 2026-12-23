// This site's log (backend qso-log.php): status, adding / editing / deleting QSOs, statistics and export rows,
// ADIF import / export and the received-cards CSV. The list itself is /api/logbook.php.
import { reactive } from 'vue'
import { api, apiBase, token, ApiError } from './api'
import { t } from './i18n'
import type { Station } from './stations'

export interface LogStatus { total?: number; stations_used?: number; latest?: string | null; stations?: Station[]; bands?: string[] }
export interface ImportReport { parsed: number; new: number; duplicates: number; invalid: number; committed: boolean; problems: { record: number; call?: string; reason: string }[]; matches?: { record: number; call: string; qso_time: string; kind: string }[] }

export const log = reactive({ status: null as LogStatus | null, visible: false })

// qso-log.php answers 401/403 for accounts without log access: the tools then stay hidden (no sign-in redirect).
async function request<T>(body?: unknown, query = ''): Promise<T> {
  const options: RequestInit = body instanceof FormData ? { method: 'POST', body } : body ? { method: 'POST', body: JSON.stringify(body) } : {}
  return api<T>('/qso-log.php' + query, { ...options, cache: 'no-store' }, true)
}

export async function loadLog() {
  try { log.status = await request<LogStatus>(); log.visible = true }
  catch (error) { const status = (error as ApiError).status; if (status !== 401 && status !== 403) log.visible = true }
}

// ---- LogBook: add / edit / delete ----
export interface QsoFields {
  station_id: number; call: string; time_on: string; band: string; freq_hz: number | null; freq_rx_hz: number | null; mode: string; submode: string
  rst_sent: string; rst_rcvd: string; gridsquare: string; tx_pwr: string; dxcc: number | null; name: string; qth: string; comment: string; notes: string
  extra: Record<string, string>   // further ADIF fields (backend LOGBOOK_EXTRA)
}
export interface Entity { adif: number; name: string }
export interface QsoEdit { id: number; links: { card_id?: number; plan_id?: number; images?: number }; fields: QsoFields; stations: Station[]; bands: string[]; entities: Entity[] }
export interface EditResult { state: 'saved' | 'unchanged' | 'deleted'; id: number }
export const loadQso = (id: number) => request<QsoEdit>(undefined, '?edit=' + id)
export const loadEntities = () => request<{ entities: Entity[] }>(undefined, '?entities=1')
async function change(body: Record<string, unknown>) {
  const data = await request<LogStatus & { result: EditResult }>(body)
  const { result, ...status } = data
  log.status = { ...log.status, ...status }
  return result
}
export const saveQso = (id: number | null, qso: Record<string, unknown>) => change(id ? { action: 'update', id, qso } : { action: 'create', qso })
export const deleteQso = (id: number) => change({ action: 'delete', id })

// ---- LogBook: statistics and export rows (same filters as the log list) ----
export interface Count { key: string; count: number }
export interface LogStats {
  totals: { qsos: number; calls: number; first: string | null; last: string | null; paper_sent: number; paper_rcvd: number; eqsl_rcvd: number; lotw_rcvd: number; confirmed: number; dxcc_worked: number; dxcc_confirmed: number }
  bands: Count[]; modes: Count[]; years: Count[]; months: Count[]; hours: Count[]; continents: Count[]
  dxcc: { adif: number; name: string; prefix: string; count: number; confirmed: number }[]
}
export interface ExportRow {
  id: number; station_id: number; station_call: string; call: string; time_on: string; band: string; mode: string; freq_hz: number | null; rst_sent: string; rst_rcvd: string
  gridsquare: string; name: string; qth: string; country: string; dxcc: string; tx_pwr: string; comment: string; qsl_sent: string; qsl_rcvd: string; qsl_rcvd_date: string
  eqsl_rcvd: string; lotw_rcvd: string
}
export interface LogFilter { keyword?: string; since?: string; until?: string; station?: string }
export function filterQuery(filter: LogFilter) {
  const query = new URLSearchParams()
  if (filter.keyword) query.set('keyword', filter.keyword)
  if (filter.since) query.set('qso_since', filter.since)
  if (filter.until) query.set('qso_until', filter.until)
  if (filter.station) query.set('station_id', filter.station)
  return query
}
export const loadStats = (filter: LogFilter) => request<LogStats>(undefined, '?stats=1&' + filterQuery(filter))
// every matching row (newest first, at most `max`), fetched 5000 at a time
export async function loadRows(filter: LogFilter, max: number, progress?: (done: number, total: number) => void): Promise<{ rows: ExportRow[]; all: number }> {
  const rows: ExportRow[] = []
  let all = 0
  for (let offset = 0; offset < max;) {
    const query = filterQuery(filter); query.set('rows', '1'); query.set('offset', String(offset)); query.set('limit', String(Math.min(5000, max - offset)))
    const page = await request<{ rows: ExportRow[]; total: number; all: number; has_more: boolean }>(undefined, '?' + query)
    rows.push(...page.rows); all = page.all; offset += page.rows.length
    progress?.(rows.length, Math.min(page.total, max))
    if (!page.has_more || !page.rows.length) break
  }
  return { rows, all }
}

export async function upload(field: 'adif' | 'csv', file: File, data: Record<string, unknown>) {
  const form = new FormData(); form.append(field, file); form.append('data', JSON.stringify(data))
  const result = await request<LogStatus & { report: ImportReport }>(form)
  if (data.commit) { const { report: _report, ...status } = result; log.status = { ...log.status, ...status } }
  return result.report
}

export async function exportAdif(query: URLSearchParams) {
  const response = await fetch(`${apiBase}/qso-log.php?${query}`, { headers: { 'X-Admin-Token': token() } })
  if (!response.ok) { const r = await response.json().catch(() => ({})); throw new Error(t(r.error || '导出失败')) }
  const url = URL.createObjectURL(await response.blob()), a = document.createElement('a')
  a.href = url; a.download = (response.headers.get('Content-Disposition') || '').match(/filename="([^"]+)"/)?.[1] || 'qsl-log.adi'
  document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 1000)
}

export function downloadText(name: string, text: string, type = 'text/csv') {
  const url = URL.createObjectURL(new Blob([text], { type })), a = document.createElement('a')
  a.href = url; a.download = name; document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 1000)
}
