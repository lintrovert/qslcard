// Shipping records: types and helpers shared by the records page and its editor.
import { reactive } from 'vue'
import qrcode from 'qrcode-generator'
import { api, blob } from './api'
import { t } from './i18n'

export interface Card {
  id: number; record_no: string; call_sign: string; status: 'sent' | 'received' | 'pending'
  sent_date: string | null; received_date: string | null; address: string; return_address: string | null
  incoming_card_received: number | string | boolean; incoming_received_at: string | null; incoming_grid: string | null
  visitor_message: string | null; public_token: string; tenant_id?: string | null
  qso_id: number | string | null; reply_plan_id?: number | string | null; kind?: string; card_kind?: string
  tracking_carrier?: string | null; tracking_no?: string | null; tracking_status?: string | null
  notification_status?: string | null; notification_email?: string | null; notification_error?: string | null; notification_sent_at?: string | null
}

export interface TrackingDraft { carrier: string; tracking_no: string; custom_url: string; status: string; note: string }
export interface NoticeDraft { email: string; request_id: string }
export interface QsoPrefill { id: number | string; call: string; qso_date: string; gridsquare?: string }

export const statusLabel = (status: string) => (status === 'received' ? t('已收到') : status === 'pending' ? t('待寄') : t('已寄出'))
export const receivedIncoming = (card: Card | null | undefined) => Number(card?.incoming_card_received) === 1

// ---- QR code for the visitor confirmation page (rules as public/qr.js) ----
export function confirmUrl(card: Card): string {
  const value = new URL(window.QSL_CONFIG?.publicPage || '/confirm', location.href)
  if (!['http:', 'https:'].includes(value.protocol) || value.username || value.password) throw new Error(t('签收地址必须是有效的 HTTP(S) 地址。'))
  if (!/^[a-f0-9]{32}$/i.test(card.public_token || '')) throw new Error(t('卡片缺少有效的签收凭据。'))
  value.hash = ''
  value.searchParams.set('token', card.public_token)
  if (card.tenant_id) value.searchParams.set('tenant', card.tenant_id)
  return value.href
}
export function qrDataUrl(value: string): string {
  const code = qrcode(0, 'M')
  try { code.addData(value, 'Byte'); code.make() } catch { throw new Error(t('签收地址过长，无法生成二维码。')) }
  const count = code.getModuleCount(), size = count + 8
  let path = ''
  for (let y = 0; y < count; y++) for (let x = 0; x < count; x++) if (code.isDark(y, x)) path += `M${x + 4} ${y + 4}h1v1h-1z`
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${size} ${size}" shape-rendering="crispEdges"><rect width="${size}" height="${size}" fill="#fff"/><path d="${path}" fill="#000"/></svg>`
  return 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg)
}

// ---- tracking (rules mirror backend/lib/tracking.php and public/tracking.js) ----
export const trackingStatuses: Record<string, string> = { in_transit: '运输中', delivered: '已投递', returned: '已退回', exception: '异常' }
const carrierNames: Record<string, string> = {
  cn_letter: '中国邮政平信', chinapost: '中国邮政（挂号/小包）', ems: 'EMS', sf: '顺丰速运', hkpost: '香港邮政', jd: '京东物流',
  yto: '圆通速递', zto: '中通快递', sto: '申通快递', yunda: '韵达快递', dhl: 'DHL', fedex: 'FedEx', ups: 'UPS', other: '其他',
}
const rules: [RegExp, string][] = [
  [/^(7000|7120)[0-9]*$/, 'cn_letter'], [/^R[A-Z][0-9]{9}CN$/, 'chinapost'], [/^[LUC][A-Z][0-9]{9}CN$/, 'chinapost'],
  [/^E[A-Z][0-9]{9}CN$/, 'ems'], [/^[A-Z]{2}[0-9]{9}HK$/, 'hkpost'], [/^SF[0-9A-Z]{6,}$/, 'sf'],
  [/^JD[A-Z]?[0-9A-Z]{6,}$/, 'jd'], [/^YT[0-9]{10,15}$/, 'yto'], [/^1Z[0-9A-Z]{16}$/, 'ups'],
]
export function detectCarrier(number: string): string | null {
  const n = number.replace(/\s+/g, '').toUpperCase()
  if (!n) return null
  return rules.find(([re]) => re.test(n))?.[1] ?? null
}
export const tracking = reactive({ carriers: [] as { code: string; name: string }[], auto: false, defaultCarrier: 'cn_letter', available: false })
export const carrierName = (code: string) => t(tracking.carriers.find(c => c.code === code)?.name || carrierNames[code] || code)
export function trackingLabel(card: Card) {
  if (!card.tracking_carrier) return ''
  return carrierName(card.tracking_carrier) + (card.tracking_no ? ' ' + card.tracking_no : '') + ' · ' + t(trackingStatuses[card.tracking_status || ''] || '')
}
let trackingTask: Promise<void> | null = null
export function loadTracking() {
  trackingTask ||= api<{ carriers?: { code: string; name: string }[]; auto?: boolean; default?: string }>('/tracking.php')
    .then(data => { tracking.carriers = data.carriers || []; tracking.auto = !!data.auto; tracking.defaultCarrier = data.default || 'cn_letter'; tracking.available = true })
    .catch(() => { /* tracking unavailable: the record form works without it */ })
  return trackingTask
}

// ---- card images (thumbnails cached as object URLs for the page's lifetime) ----
const photos = new Map<string, Promise<string>>()
export function photo(id: number | string, size: 'thumb' | 'full'): Promise<string> {
  const key = `${id}:${size}`
  if (!photos.has(key)) {
    photos.set(key, blob(`/card-images.php?id=${encodeURIComponent(id)}&size=${size}`).then(b => URL.createObjectURL(b)).catch(error => { photos.delete(key); throw error }))
  }
  return photos.get(key)!
}
/** The stored picture itself, to be edited. */
export const photoFile = (id: number | string) => blob(`/card-images.php?id=${encodeURIComponent(id)}&size=full`)
/** Puts an edited picture in the place of a stored one. */
export async function replacePhoto(id: number | string, image: Blob): Promise<{ width: number; height: number }> {
  const form = new FormData(); form.append('image', image, 'qsl.jpg')
  const size = await api<{ width: number; height: number }>(`/card-images.php?id=${encodeURIComponent(id)}`, { method: 'POST', body: form })
  for (const key of [`${id}:thumb`, `${id}:full`]) { photos.get(key)?.then(URL.revokeObjectURL).catch(() => {}); photos.delete(key) }
  return size
}
window.addEventListener('pagehide', () => { for (const task of photos.values()) task.then(URL.revokeObjectURL).catch(() => {}); photos.clear() })

/** ≤ 1.8 MB, whatever quality that takes. */
export async function canvasJpeg(canvas: HTMLCanvasElement): Promise<Blob> {
  let quality = 0.9, result: Blob | null
  do { result = await new Promise<Blob | null>(resolve => canvas.toBlob(resolve, 'image/jpeg', quality)); quality -= 0.1 }
  while (result && result.size > 1800000 && quality > 0.35)
  if (!result || result.size > 1800000) throw new Error(t('图片过大，请降低分辨率后重试。'))
  return result
}

// Uploads are re-encoded as JPEG (max 2400 px, ≤ 1.8 MB) before they leave the browser; what is ready goes as it is.
export const readyImages = new WeakSet<Blob>()
export async function prepareImage(file: File, maxMb = 8): Promise<Blob> {
  if (readyImages.has(file)) return file
  if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > maxMb * 1024 * 1024) throw new Error(t('请选择不超过 {0}MB 的 JPEG、PNG 或 WebP 图片。', [maxMb]))
  const bitmap = await createImageBitmap(file)
  try {
    const ratio = Math.min(1, 2400 / Math.max(bitmap.width, bitmap.height))
    const canvas = document.createElement('canvas')
    canvas.width = Math.max(1, Math.round(bitmap.width * ratio)); canvas.height = Math.max(1, Math.round(bitmap.height * ratio))
    const ctx = canvas.getContext('2d')!
    ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height); ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height)
    return await canvasJpeg(canvas)
  } finally { bitmap.close() }
}

export const today = () => {
  const now = new Date()
  return [now.getFullYear(), String(now.getMonth() + 1).padStart(2, '0'), String(now.getDate()).padStart(2, '0')].join('-')
}
