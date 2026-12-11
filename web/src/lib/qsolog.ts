// The site's local copy of the Wavelog log (backend qso-log.php): status, pull (read-only from Wavelog, automatic
// when stale), push (the only way local QSOs reach Wavelog, explicit click only), pending/offline-change lists,
// ADIF import/export and the received-cards CSV. Same rules as the old public/qso-log.js.
import { reactive } from 'vue'
import { api, apiBase, token, ApiError } from './api'
import { t } from './i18n'

export interface LogStatus {
  configured: boolean; stations?: number[]; total?: number; stale?: boolean
  counts?: { synced?: number; pending_push?: number; push_failed?: number; remote_deleted?: number }
  receipt_pending?: number; receipt_discarded?: number; edit_pending?: number; edit_discarded?: number; bands?: string[]
  last_run?: { status: string; finished_at?: string; error?: string } | null
}
export interface ImportReport { parsed: number; new: number; duplicates: number; invalid: number; committed: boolean; problems: { record: number; call?: string; reason: string }[]; offline?: boolean; replay_deferred?: boolean; replay?: { applied?: number; discarded?: number } | null; matches?: { record: number; call: string; qso_time: string; kind: string }[] }

type Text = (() => string) | null
export const log = reactive({
  status: null as LogStatus | null, visible: false, busy: false,
  note: null as Text,           // appended to the status line (last pull result or an error)
  pushNote: null as Text,
  pendingOpen: false, receiptsOpen: false,
  pending: null as null | { items: { id: number; call_sign: string; time_on: string; band: string; mode: string; sync_state: string; sync_error?: string }[] } | string,
  receipts: null as null | { pending: ReceiptChange[]; discarded: ReceiptChange[] } | string,
  editsOpen: false,
  edits: null as null | { items: QueuedEdit[] } | string,
})
export interface QueuedEdit { id: number; kind: 'create' | 'update' | 'delete'; ref: string; call_sign: string; qso_time: string; state: 'pending' | 'discarded'; reason: string; created_at: string }
export interface ReceiptChange { id: number; call_sign: string; qso_time: string; kind: string; received: boolean; received_date?: string; reason?: string }

export const pendingCount = () => (log.status?.counts?.pending_push || 0) + (log.status?.counts?.push_failed || 0)
export function statusLine(): string {
  const data = log.status
  if (!data) return ''
  const run = data.last_run, c = data.counts || {}
  const parts = [t('本地日志 {0} 条', [data.total ?? 0])]
  if (c.remote_deleted) parts.push(t('{0} 条已在 Wavelog 删除', [c.remote_deleted]))
  if (!run || !run.finished_at) parts.push(t('尚未拉取'))
  else parts.push(run.status === 'ok' ? t('上次拉取 {0}', [new Date(run.finished_at).toLocaleString()]) : t('上次拉取失败：{0}', [t(run.error || '')]))
  if (run && run.status === 'running') parts.push(t('正在拉取'))
  if (data.receipt_pending) parts.push(t('{0} 条收卡修改等待写回 Wavelog', [data.receipt_pending]))
  if (data.edit_pending) parts.push(t('{0} 条 QSO 修改等待写回 Wavelog', [data.edit_pending]))
  return parts.join(' · ')
}

// qso-log.php answers 401/403 for accounts without log access: the bar then stays hidden (no sign-in redirect).
async function request<T>(body?: unknown, query = ''): Promise<T> {
  const options: RequestInit = body instanceof FormData ? { method: 'POST', body } : body ? { method: 'POST', body: JSON.stringify(body) } : {}
  return api<T>('/qso-log.php' + query, { ...options, cache: 'no-store' }, true)
}

let autoTried = false
export async function loadLog() {
  try {
    const data = await request<LogStatus>()
    if (!data?.configured) return
    log.status = data; log.visible = true
    // Accounts get a catch-up pull (read-only) when the page is opened and the copy is stale.
    if (data.stale && !autoTried) { autoTried = true; void pull(true) }
  } catch (error) {
    const status = (error as ApiError).status
    if (status !== 401 && status !== 403) { log.visible = true; const message = (error as Error).message; log.note = () => message }
  }
}
async function refreshStatus() { try { log.status = await request<LogStatus>() } catch { /* keep the last status */ } }

export async function pull(auto: boolean) {
  if (log.busy) return
  log.busy = true; log.note = () => t('正在从 Wavelog 拉取日志')
  try {
    const data = await request<LogStatus & { result: { inserted: number; updated: number; receipts?: { applied?: number; discarded?: number } } }>({ action: 'pull' })
    log.status = data
    const r = data.result.receipts || {}, result = data.result
    log.note = () => [auto ? '' : t('拉取新增 {0}、更新 {1}', [result.inserted, result.updated]),
      r.applied || r.discarded ? t('离线收卡修改写回 {0}、以 Wavelog 为准放弃 {1}', [r.applied || 0, r.discarded || 0]) : ''].filter(Boolean).join(' · ')
    if (log.pendingOpen) void loadPending()
    if (log.receiptsOpen) void loadReceipts()
  } catch (error) {
    const message = (error as Error).message
    if ((error as ApiError).status !== 409) await refreshStatus()
    log.note = () => t(message)
  } finally { log.busy = false }
}

export async function push() {
  const count = pendingCount()
  if (log.busy || !count) return
  if (!confirm(t('将 {0} 条本站 QSO 写入 Wavelog。已在 Wavelog 存在的会直接关联，不会重复写入。继续吗？', [count]))) return
  log.busy = true; log.pushNote = () => t('正在推送至 Wavelog')
  try {
    const data = await request<LogStatus & { result: { push?: { created?: number; linked?: number; failed?: number } } }>({ action: 'push' })
    log.status = data
    const p = data.result.push || {}
    log.pushNote = () => t('推送完成：新增 {0}、关联已有 {1}、失败 {2}', [p.created || 0, p.linked || 0, p.failed || 0]) + (p.failed ? ' · ' + t('失败原因见「待推送」列表') : '')
    if (log.pendingOpen || p.failed) { log.pendingOpen = true; void loadPending() }
  } catch (error) { await refreshStatus(); const message = (error as Error).message; log.pushNote = () => message }
  finally { log.busy = false }
}

export async function loadPending() {
  log.pending = null
  try { log.pending = await request('', '?pending=1') } catch (error) { log.pending = (error as Error).message }
}
export async function loadEdits() {
  log.edits = null
  try { log.edits = await request('', '?edits=1') } catch (error) { log.edits = (error as Error).message }
}

// ---- LogBook: add / edit / delete (written to Wavelog; queued while it cannot be reached) ----
export interface QsoFields {
  station_id: number; call: string; time_on: string; band: string; freq_hz: number | null; freq_rx_hz: number | null; mode: string; submode: string
  rst_sent: string; rst_rcvd: string; gridsquare: string; tx_pwr: string; name: string; qth: string; comment: string; notes: string
}
export interface QsoEdit {
  ref: string; origin: 'wavelog' | 'local'; live: boolean; queued: boolean; sync_state: string; sync_error: string
  links: { card_id?: number; plan_id?: number; images?: number }; fields: QsoFields; stations: number[]; bands: string[]
}
export interface EditResult { state: 'saved' | 'queued' | 'unchanged' | 'failed' | 'deleted'; ref: string; error?: string }
export const loadQso = (ref: string) => request<QsoEdit>(undefined, '?edit=' + encodeURIComponent(ref))
async function change(body: Record<string, unknown>) {
  const data = await request<LogStatus & { result: EditResult }>(body)
  const { result, ...status } = data
  log.status = { ...log.status, ...status } as LogStatus
  if (log.editsOpen) void loadEdits()
  return result
}
export const saveQso = (ref: string | null, qso: Record<string, unknown>) => change(ref ? { action: 'update', ref, qso } : { action: 'create', qso })
export const deleteQso = (ref: string) => change({ action: 'delete', ref })

// ---- LogBook: statistics and export rows (same filters as the log list) ----
export interface Count { key: string; count: number }
export interface LogStats {
  totals: { qsos: number; calls: number; first: string | null; last: string | null; paper_sent: number; paper_rcvd: number; eqsl_rcvd: number; lotw_rcvd: number; confirmed: number; local_only: number; dxcc_worked: number; dxcc_confirmed: number }
  bands: Count[]; modes: Count[]; years: Count[]; months: Count[]; hours: Count[]; continents: Count[]
  dxcc: { adif: number; name: string; prefix: string; count: number; confirmed: number }[]
}
export interface ExportRow {
  ref: string; station_id: number; station_call: string; call: string; time_on: string; band: string; mode: string; freq_hz: number | null; rst_sent: string; rst_rcvd: string
  gridsquare: string; name: string; qth: string; country: string; dxcc: string; tx_pwr: string; comment: string; qsl_sent: string; qsl_rcvd: string; qsl_rcvd_date: string
  eqsl_rcvd: string; lotw_rcvd: string; pending: boolean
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

export async function loadReceipts() {
  log.receipts = null
  try { log.receipts = await request('', '?receipts=1') } catch (error) { log.receipts = (error as Error).message }
}

export async function upload(field: 'adif' | 'csv', file: File, data: Record<string, unknown>) {
  const form = new FormData(); form.append(field, file); form.append('data', JSON.stringify(data))
  const result = await request<LogStatus & { report: ImportReport }>(form)
  if (data.commit) log.status = { ...log.status, ...result } as LogStatus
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
