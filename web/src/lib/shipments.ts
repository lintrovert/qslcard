// Card shipping page: data, mail-notice state and actions shared by the list and the print window.
// Rules follow the old public/shipments.js, shipment-mail.js and shipment-export.js.
import { reactive } from 'vue'
import { api } from './api'
import { t } from './i18n'

export interface Plan {
  id: number; revision: number; approval: string; replied: boolean; scheduled: boolean; origin?: string
  recipient_name: string; address: string; email: string; planned_date: string | null; sync_status?: string; sync_error?: string; notes?: string
  address_source?: string; notice_language?: string; received?: boolean; qso_id?: number | null; qso_time?: string; band?: string; mode?: string
  created_at?: string; dispatched_date?: string | null; bundle_of?: number | null; bundle_cards?: 'one' | 'each'
}
// the other QSOs mailed in a request's envelope (request details): listed on its row, their cards (if any) with it
export interface BundleQso { plan_id: number; qso_id: number; qso_time: string; band: string; mode: string; origin: string; card_id: number | null; record_no: string; sync_status: string; sync_error: string }
export interface Bundle { cards: 'one' | 'each'; qsos: BundleQso[]; labels: ShipmentCard[] }
export interface ShipmentCard {
  id: number | string; record_no: string; call_sign: string; public_token?: string | null; tenant_id?: string | null
  created_at?: string | null; sent_date?: string | null; received_date?: string | null; status?: string; flow_status?: string
  incoming_card_received?: number | string | boolean; incoming_received_at?: string | null; incoming_grid?: string | null
  address?: string | null; return_address?: string | null; visitor_message?: string | null; qso_id?: number | string | null
  postal_code?: string; postcode?: string; plan?: Plan | null; bundle?: Bundle
  kind?: string; kind_fixed?: boolean   // what it mails (lib/kinds.ts); fixed: it belongs to a QSO
  notification_email?: string | null; notification_status?: string | null; notification_error?: string | null
  notification_stale?: boolean | number | null; notification_unavailable?: boolean
  notification_sent_at?: string | null; notification_attempted_at?: string | null; notification_attempts?: number | null
  notification_can_send?: boolean; notification_can_retry?: boolean
}
export interface MailRow { id: number | string; status: string; last_error?: string; stale?: boolean; sent_at?: string | null; attempted_at?: string | null; attempts?: number; can_send?: boolean; can_retry?: boolean; can_skip?: boolean }

export const flow = (card: ShipmentCard) => card.flow_status || card.status || ''
export const flowNames: Record<string, string> = { review: '待审核', pending: '待寄出', declined: '未同意', sent: '旅途中', received: '送达' }
export const flowName = (card: ShipmentCard) => t(flowNames[flow(card)] || flow(card))
export const printable = (card: ShipmentCard) => flow(card) !== 'declined'

// ---- mail notice ----
const mailLabels: Record<string, string> = { none: '无寄卡通知', draft: '尚未触发', pending: '待发送', sending: '发送中', sent: '已提交发信服务', failed: '发送失败', unknown: '发送结果待核查', skipped: '不发送', scheduled: '已排定，到时发送' }
export function describe(card: ShipmentCard): string {
  if (!card.notification_email) return '未填写通知邮箱'
  if (card.notification_unavailable) return '无法读取通知状态，请刷新核查'
  if (card.notification_status === 'sending' && Boolean(Number(card.notification_stale))) return '发送超时，结果待核查'
  return mailLabels[card.notification_status || 'none'] || '状态未知，请刷新核查'
}
export function mailAction(card: ShipmentCard, enabled = true): { label: string; action: string; confirm: boolean } | null {
  if (!enabled || card.notification_unavailable || !card.notification_email || (card.plan && (card.plan.approval !== 'approved' || (!card.plan.replied && !card.plan.scheduled)))) return null
  const status = card.notification_status, stale = Boolean(Number(card.notification_stale))
  if (['draft', 'pending', 'skipped', 'scheduled'].includes(status || '') && card.notification_can_send === false) return null
  if (['failed', 'unknown', 'sending'].includes(status || '') && card.notification_can_retry === false) return null
  if (status === 'sending' && !stale) return null
  if (status === 'failed') return { label: '重试邮件', action: 'retry', confirm: false }
  if (status === 'unknown' || (status === 'sending' && stale)) return { label: '核查后重试', action: 'retry', confirm: true }
  if (status === 'pending') return { label: '继续发送', action: 'dispatch', confirm: false }
  if (status === 'draft' || status === 'skipped' || status === 'scheduled') return { label: '发送邮件', action: 'send', confirm: false }
  return null
}
/**
 * One card's "不发送": printing never mails it (it can still be sent by hand), and back. Only for saved cards (requests
 * get one when they are printed or sent), only before anything was sent.
 */
export function skipAction(card: ShipmentCard): { label: string; action: 'skip' | 'unskip' } | null {
  if (!card.notification_email || card.notification_unavailable || !(Number(card.id) > 0)) return null
  if (card.notification_status === 'skipped') return { label: '恢复发送', action: 'unskip' }
  if (['draft', 'pending', 'scheduled'].includes(card.notification_status || '')) return { label: '不发送', action: 'skip' }
  return null
}
export const mailState = (card: ShipmentCard) => (card.notification_status === 'sending' && Boolean(Number(card.notification_stale)) ? 'unknown' : card.notification_status || 'none')

// ---- page state ----
type Text = (() => string) | null
export const store = reactive({
  cards: [] as ShipmentCard[], loading: true, loadError: '', requestsAllowed: false, mailEnabled: true, syncNote: '',
  message: null as Text, // page status line
  selected: new Set<number | string>(),
  // print window
  dialogOpen: false, labels: [] as ShipmentCard[], test: false, printing: false,
  notificationBusy: false, mailBusy: new Set<number | string>(), mailPanelUsed: false, mailPolling: false,
  mailError: null as Text, notice: null as Text,
})
// set by the print window: whether the current output carries the QR code
export const hooks = { printsQr: () => true, afterLoad: () => {} }

const post = <T>(path: string, body: unknown, signal?: AbortSignal) => api<T>(path, { method: 'POST', body: JSON.stringify(body), signal })

let generation = 0
// The list is this site's own data; the page also reloads by itself when it changes in the background.
export async function load(): Promise<boolean> {
  const mine = ++generation
  store.loading = true; store.loadError = ''
  try {
    const data = await api<ShipmentCard[] | { cards: ShipmentCard[]; requests_allowed?: boolean; mail_enabled?: boolean }>('/shipments.php', { cache: 'no-store' })
    const cards = Array.isArray(data) ? data : data?.cards
    if (!Array.isArray(cards)) throw new Error(t('寄送列表响应无效，请刷新。'))
    if (mine !== generation) return false
    store.cards = cards
    if (Array.isArray(data)) { store.requestsAllowed = false; store.syncNote = '' }
    else {
      store.requestsAllowed = !!data.requests_allowed
      if (typeof data.mail_enabled === 'boolean') store.mailEnabled = data.mail_enabled
      store.syncNote = (!data.mail_enabled ? '寄卡通知未启用，请检查邮件模板开关和邮件配置。' : '')
    }
    hooks.afterLoad()
    return true
  } catch (error) {
    if (mine !== generation) return false
    store.cards = []; store.selected.clear(); store.loadError = t((error as Error).message)
    return false
  } finally {
    if (mine === generation) {
      store.loading = false
      if (store.dialogOpen && store.mailPanelUsed && !store.notificationBusy && !store.mailBusy.size) void refreshMailStatus()
    }
  }
}

export function applyMailRows(rows: MailRow[]) {
  for (const row of rows) for (const card of [...store.cards, ...store.labels]) if (Number(card.id) === Number(row.id)) {
    card.notification_status = row.status; card.notification_unavailable = false
    if (Object.hasOwn(row, 'last_error')) card.notification_error = row.last_error || ''
    if (Object.hasOwn(row, 'stale')) card.notification_stale = row.stale
    if (Object.hasOwn(row, 'sent_at')) card.notification_sent_at = row.sent_at
    if (Object.hasOwn(row, 'attempted_at')) card.notification_attempted_at = row.attempted_at
    if (Object.hasOwn(row, 'attempts')) card.notification_attempts = row.attempts
    if (Object.hasOwn(row, 'can_send')) card.notification_can_send = row.can_send
    if (Object.hasOwn(row, 'can_retry')) card.notification_can_retry = row.can_retry
  }
}

// ---- mail status in the print window: read-only polling (2/4/8/10/10 s) while a notice is queued or sending ----
let mailTimer: ReturnType<typeof setTimeout> | undefined, mailController: AbortController | undefined
let watchVersion = 0, readVersion = 0, polls = 0
export const mailWatchVersion = () => watchVersion
export function stopMailWatch() { clearTimeout(mailTimer); watchVersion++; readVersion++; mailController?.abort(); polls = 0; store.mailPolling = false }
export function resetPolls() { polls = 0 }
const panelActive = () => store.dialogOpen && !store.test && hooks.printsQr()
export async function refreshMailStatus() {
  clearTimeout(mailTimer)
  const watch = watchVersion, read = ++readVersion
  const ids = store.labels.filter(card => Number(card.id) > 0).map(card => card.id)
  if (!panelActive() || !ids.length) return
  mailController?.abort(); const controller = mailController = new AbortController()
  store.mailPolling = true
  let timedOut = false
  const timeout = setTimeout(() => { timedOut = true; controller.abort() }, 15000)
  try {
    const data = await api<{ enabled: boolean; rows: MailRow[] }>('/notifications.php?action=status&card_ids=' + ids.join(','), { signal: controller.signal, cache: 'no-store' }, true)
    if (watch !== watchVersion || read !== readVersion || !panelActive()) return
    if (!Array.isArray(data?.rows)) throw Error(t('邮件状态响应无效'))
    store.mailEnabled = data.enabled; applyMailRows(data.rows)
    for (const card of store.labels) if (!data.rows.some(row => Number(row.id) === Number(card.id))) card.notification_unavailable = true
    store.mailError = data.enabled ? null : () => t('寄卡通知未启用，请检查邮件设置及权限。')
    if (data.rows.some(row => ['pending', 'sending'].includes(row.status) && !row.stale) && polls < 5) {
      const delay = [2000, 4000, 8000, 10000, 10000][polls++]
      mailTimer = setTimeout(() => { if (!document.hidden) void refreshMailStatus() }, delay)
    }
  } catch (error) {
    if (((error as Error).name === 'AbortError' && !timedOut) || watch !== watchVersion || read !== readVersion) return
    for (const card of [...store.cards, ...store.labels]) if (ids.includes(card.id)) card.notification_unavailable = true
    const reason = timedOut ? t('读取超时') : (error as Error).message
    store.mailError = () => t('状态刷新失败：{0}；未自动重试发信。', [reason])
  } finally {
    clearTimeout(timeout)
    if (watch === watchVersion && read === readVersion) store.mailPolling = false
  }
}
document.addEventListener('visibilitychange', () => {
  if (document.hidden) { clearTimeout(mailTimer); mailController?.abort() }
  else if (store.dialogOpen && store.mailPanelUsed && polls < 5 && store.labels.some(card => ['pending', 'sending'].includes(card.notification_status || ''))) void refreshMailStatus()
})
window.addEventListener('pagehide', stopMailWatch)

// Send / continue / retry one card's notice. ask: from the list, where the address is not in view, the first sending is
// asked about; an uncertain result always needs explicit consent.
export async function sendNotice(card: ShipmentCard, ask = true) {
  const choice = mailAction(card, store.mailEnabled), key = card.id
  if (!choice || store.mailBusy.size || store.notificationBusy || store.printing) return
  if ((ask || choice.confirm) && !confirm(choice.confirm ? t('发送结果不确定。请先核查收件箱及邮件服务日志；确认再次发送可能产生重复邮件，是否继续？') : t('向 {0} 发送寄卡通知？', [card.notification_email]))) return
  let feedback: Text = null
  store.mailBusy.add(key)
  try {
    if (Number(card.id) < 0 && card.plan) card = (await post<ShipmentCard[]>('/shipments.php', { action: 'prepare', plans: [{ id: card.plan.id, revision: card.plan.revision }] }))[0]
    const result = await post<MailRow>('/notifications.php', { card_id: card.id, action: choice.action, confirm_unknown: choice.confirm })
    applyMailRows([{ ...result, id: card.id }])
    await load()
    const email = card.notification_email
    feedback = result.status === 'sent' ? () => t('寄卡通知已提交发信服务，尚不能确认收件箱送达。') : () => (result.last_error ? t(result.last_error) : t(describe({ notification_email: email, notification_status: result.status } as ShipmentCard)))
    if (store.dialogOpen) { store.mailPanelUsed = true; await refreshMailStatus() }
  } catch (error) {
    const message = (error as Error).message
    feedback = () => t('邮件操作未完成：{0} 请先刷新状态，勿连续重发。', [message])
    if (store.dialogOpen) { store.mailPanelUsed = true; store.mailError = feedback; await refreshMailStatus() } else await load()
  } finally { store.mailBusy.delete(key); store.message = feedback }
}

export async function setSkip(card: ShipmentCard) {
  const choice = skipAction(card), key = card.id
  if (!choice || store.mailBusy.size || store.notificationBusy || store.printing) return
  let feedback: Text = null
  store.mailBusy.add(key)
  try {
    const result = await post<MailRow>('/notifications.php', { card_id: card.id, action: choice.action })
    applyMailRows([{ ...result, id: card.id }])
    await load()   // the row's badge shows the new state; no status sentence
  } catch (error) {
    const message = (error as Error).message
    feedback = () => t('邮件操作未完成：{0} 请先刷新状态，勿连续重发。', [message])
    await load()
  } finally { store.mailBusy.delete(key); store.message = feedback }
}

export async function refreshCardMail(card: ShipmentCard) {
  let feedback: Text = null
  try {
    const data = await api<{ enabled: boolean; rows: MailRow[] }>('/notifications.php?action=status&card_ids=' + card.id, { cache: 'no-store' }, true)
    if (!Array.isArray(data?.rows)) throw Error(t('邮件状态响应无效'))
    store.mailEnabled = data.enabled; applyMailRows(data.rows)
    if (!data.rows.some(row => Number(row.id) === Number(card.id))) card.notification_unavailable = true
    feedback = () => card.call_sign + t('：') + t(describe(card))
  } catch (error) {
    card.notification_unavailable = true
    const message = (error as Error).message
    feedback = () => t('状态刷新失败：{0}；未自动重试发信。', [message])
  } finally { store.message = feedback }
}

// After printing: queue notices for the printed QR labels, then dispatch each queued one.
export async function notifyPrint(cards: ShipmentCard[]) {
  if (store.notificationBusy || !cards.length) return
  const version = watchVersion
  store.notificationBusy = true; store.mailPanelUsed = true; store.notice = () => t('正在安排寄卡通知')
  try {
    const queued = await post<MailRow[]>('/notifications.php', { action: 'print', card_ids: cards.map(card => card.id) })
    let submitted = 0, unresolved = 0, later = 0
    for (const item of queued) {
      applyMailRows([item])
      if (item.status === 'sent') { submitted++; continue }
      if (item.status === 'scheduled') { later++; continue }   // a delay is set in Mail templates
      if (['failed', 'unknown', 'sending'].includes(item.status)) { unresolved++; continue }
      if (item.status !== 'pending') continue
      const result = await post<MailRow>('/notifications.php', { action: 'dispatch', card_id: item.id })
      for (const card of [...store.cards, ...store.labels]) if (Number(card.id) === Number(item.id)) { card.notification_status = result.status; card.notification_error = result.last_error }
      if (result.status === 'sent') submitted++; else unresolved++
    }
    if (version === watchVersion) store.notice = () => t('通知已提交 {0} 条', [submitted]) + (later ? t('，{0} 条已排定稍后发送', [later]) : '') + (unresolved ? t('，{0} 条需在寄送记录中核查', [unresolved]) : '')
  } catch (error) {
    const message = (error as Error).message
    if (version === watchVersion) store.mailError = () => t('邮件操作未完成：{0}；请刷新状态后决定是否重试。', [message])
  } finally {
    store.notificationBusy = false
    if (version === watchVersion && store.dialogOpen) await refreshMailStatus()
  }
}

// Plans (QSL requests): prepare a shipping record for printing, and the review actions.
export async function prepare(cards: ShipmentCard[], action: 'prepare' | 'print' = 'prepare', qr = true): Promise<ShipmentCard[]> {
  if (!cards.some(card => card.plan)) return cards
  const body: Record<string, unknown> = { action, plans: cards.filter(card => card.plan).map(card => ({ id: card.plan!.id, revision: card.plan!.revision })) }
  if (action === 'print') body.qr = qr
  const prepared = await post<ShipmentCard[]>('/shipments.php', body)
  const mapped = new Map(prepared.map(card => [card.plan?.id, card]))
  return cards.map(card => (card.plan ? mapped.get(card.plan.id) || card : card))
}
export const planAction = (card: ShipmentCard, action: 'approve' | 'decline' | 'sync') => post('/reply-plans.php', { id: card.plan!.id, revision: card.plan!.revision, action })

// ---- any record, with or without a request (shipment-records.php) ----
const target = (card: ShipmentCard) => (card.plan ? { plan: card.plan.id, revision: card.plan.revision } : { card: Number(card.id) })
/** Changes what the record mails; the plan at hand gets its new revision. */
export async function setKind(card: ShipmentCard, kind: string) {
  const { revision } = await post<{ revision: number | null }>('/shipments.php', { action: 'kind', ...target(card), kind })
  if (card.plan && revision) card.plan.revision = revision
}
export const shipRecord = (id: number, date: string) => post('/shipments.php', { action: 'ship', card: id, sent_date: date })
export const deleteRecords = (cards: ShipmentCard[]) => post<{ deleted: number }>('/shipments.php', { action: 'delete', items: cards.map(target) })
export const deleteMessage = (id: number) => post('/shipments.php', { action: 'delete_message', card: id })

/** What the delete window says about these records. A received card belongs to its QSO and stays with it; without a QSO it goes. */
export function deletion(cards: ShipmentCard[]) {
  const one = cards.length === 1 ? cards[0] : null
  const linked = (card: ShipmentCard) => !!(card.kind_fixed || card.qso_id || card.plan?.qso_id)
  const requests = cards.filter(card => card.plan && card.plan.origin !== 'receipt').length
  const envelope = cards.reduce((sum, card) => sum + (card.bundle?.qsos.filter(q => q.origin === 'extra').length || 0), 0)
  const received = cards.filter(card => Number(card.incoming_card_received) === 1 && !linked(card)).length
  const goes = [t('寄送记录：收件地址、物流信息、寄卡通知和访客留言')]
  if (requests) goes.push(one ? t('访客提交的申请') : t('访客提交的申请（{0} 条）', [requests]))
  if (envelope) goes.push(t('同一信封中另外 {0} 个 QSO 的寄送安排', [envelope]))
  if (received) goes.push(one ? t('对方来卡的登记和图片') : t('无 QSO 记录的对方来卡登记和图片（{0} 条）', [received]))
  return {
    title: t('删除寄送记录'), subject: one ? [one.call_sign, one.record_no || (one.plan ? t('申请 #{0}', [one.plan.id]) : '')].filter(Boolean).join(' · ') : t('已选 {0} 条记录', [cards.length]),
    goes, several: !one, stays: cards.some(linked) ? t('日志中的 QSO、已收到的来卡及图片保留；已寄出的卡片在日志中仍标记为已寄卡。') : '',
  }
}

// ---- request details (request-bundles.php) ----
export interface DetailQso {
  qso_id: number; call_sign: string; time: string; band: string; mode: string; submode: string; freq: string; freq_rx: string; rst_sent: string; rst_rcvd: string; grid: string
  station_id: number; station_callsign: string; qsl_sent: string; qsl_sent_date: string; qsl_rcvd: string; qsl_rcvd_date: string; from_log: boolean
}
export interface RelatedQso extends DetailQso {
  plan: { id: number; origin: string; approval: string; replied: boolean; sync_status: string; sync_error: string } | null
  card: { id: number; record_no: string; status: string } | null
  member: boolean
  block: '' | 'call' | 'sent' | 'bundled' | 'lead' | 'forbidden'   // why it cannot go in this envelope
}
export interface RequestDetails {
  plan: Plan & { call_sign: string; station_id: number; qsl_route?: string; request_mail_at?: string | null }
  qso: DetailQso | null; station_callsign: string; message: string; mailed: string
  card: { id: number; record_no: string; status: string; sent_date: string | null; received_date: string | null; visitor_message: string | null } | null
  related: RelatedQso[]; bundle_cards: 'one' | 'each'
  can_review: boolean; can_delete: boolean; kind?: string
}
export const requestDetails = (planId: number) => api<RequestDetails>('/shipments.php?details=' + planId, { cache: 'no-store' })
export type DetailAction = 'approve' | 'decline' | 'restore' | 'bundle'
export const detailAction = (plan: Plan, action: DetailAction, bundle?: { cards: 'one' | 'each'; qsos: number[] }) =>
  post('/reply-plans.php', { id: plan.id, revision: plan.revision, action, ...(bundle ? { bundle } : {}) })

// ---- CSV export (cells that could start a spreadsheet formula are prefixed with ') ----
const columns: [string, (card: ShipmentCard) => unknown][] = [
  ['卡片 ID', card => card.record_no], ['呼号', card => card.call_sign],
  ['寄送状态', card => (flowNames[flow(card)] ? t(flowNames[flow(card)]) : '')],
  ['寄出日期', card => card.sent_date], ['签收日期', card => card.received_date],
  ['已收到对方来卡', card => (Number(card.incoming_card_received) === 1 ? t('是') : t('否'))],
  ['收卡日期', card => String(card.incoming_received_at || '').slice(0, 10)],
  ['对方网格', card => card.incoming_grid], ['寄送地址', card => card.address],
  ['本条回邮地址', card => card.return_address], ['访客留言', card => card.visitor_message],
  ['生成时间', card => card.created_at], ['QSO 编号', card => card.qso_id],
]
function cell(value: unknown) {
  let text = String(value ?? '')
  if (/^[\s﻿]*[=+\-@]/u.test(text) || /^[\t\r\n]/.test(text)) text = "'" + text
  return '"' + text.replaceAll('"', '""') + '"'
}
export const csv = (cards: ShipmentCard[]) =>
  '﻿' + [columns.map(([title]) => t(title)), ...cards.map(card => columns.map(([, value]) => value(card)))].map(row => row.map(cell).join(',')).join('\r\n') + '\r\n'
export function download(cards: ShipmentCard[]) {
  if (!cards.length) throw new Error(t('暂无可导出的卡片。'))
  const href = URL.createObjectURL(new Blob([csv(cards)], { type: 'text/csv;charset=utf-8' }))
  const link = document.createElement('a'), now = new Date(), pad = (n: number) => String(n).padStart(2, '0')
  link.href = href; link.download = `QSL-${now.getFullYear()}${pad(now.getMonth() + 1)}${pad(now.getDate())}-${cards.length}.csv`
  document.body.append(link); link.click(); link.remove(); setTimeout(() => URL.revokeObjectURL(href), 30000)
}
// Kept on window for the CSV regression test (the old page exposed the same object).
Object.assign(window, { QslShipmentExport: { csv, download } })
