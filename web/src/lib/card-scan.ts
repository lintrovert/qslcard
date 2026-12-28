// 拍照录卡 (backend card-scan.php): the settings, what was read from a card, and how each logged QSO agrees with it.
import { api } from './api'

export type Provider = 'qwen' | 'mimo'
export type ScanMode = 'fast' | 'careful' | 'pro'
export interface ScanSettings {
  enabled: boolean; provider: Provider; mode: ScanMode; workspace: string; monthly_limit: number
  providers: Record<Provider, { key: boolean; models: Record<ScanMode, string> }>   // key: whether one is saved
  usage: { month: string; scans: number; prompt_tokens: number; completion_tokens: number }; updated_at: string | null
}
// configured: the site has its reading instructions (backend/config.php)
export interface ScanState { ready: boolean; configured: boolean; site_enabled: boolean; settings: ScanSettings }
export const NOT_CONFIGURED = '尚未配置识别说明，无法使用拍照录卡。请由系统管理员在 backend/config.php 中填写。'
// swapped: the date with day and month exchanged, when the card does not tell which is which
export interface ScanQso { date: string; swapped: string; time: string; band: string; mode: string; rst: string }
export interface ScanMatch {
  qso_id: number; call_sign: string; time_on: string; band: string; mode: string; freq_hz: number | null; freq_rx_hz: number | null
  gridsquare: string; station_callsign: string; received: boolean; received_date: string | null; has_image: boolean
  entry: number | null; checks: { call: string; date: string; time: string; band: string; mode: string }; suggested: boolean
}
// one per photo sent. side '': not told; box: roughly where the card is (left, top, right, bottom, 0–1); turn: quarter
// turns to the right that make its text upright
export interface ScanPhoto { side: 'picture' | 'data' | 'both' | ''; box: [number, number, number, number] | null; turn?: number }
export interface ScanResult { card: { call: string; grid: string; qsos: ScanQso[] }; photos: ScanPhoto[]; matches: ScanMatch[]; usage: { scans: number; limit: number } }

export const SCAN_PHOTOS = 2        // front and back
export const SCAN_PHOTO_MB = 30     // as picked; the page scales them down before they are sent
// where an account gets its key (official pages)
export const keyPages: Record<Provider, string> = { qwen: 'https://help.aliyun.com/zh/model-studio/get-api-key', mimo: 'https://platform.xiaomimimo.com/' }

export const loadScan = () => api<ScanState>('/card-scan.php', { cache: 'no-store' })
export const saveScan = (settings: Record<string, unknown>) => api<ScanState>('/card-scan.php', { method: 'PUT', body: JSON.stringify(settings) })
export const testScan = (settings: Record<string, unknown>) => api<{ ok: boolean; ms: number }>('/card-scan.php', { method: 'POST', body: JSON.stringify({ action: 'test', ...settings }) })
export function readCard(photos: Blob[]) {
  const form = new FormData()
  photos.forEach((photo, index) => form.append('images[]', photo, `card-${index + 1}.jpg`))
  return api<ScanResult>('/card-scan.php', { method: 'POST', body: form })
}
export const matchCard = (call: string, qsos: Record<string, unknown>[]) => api<{ matches: ScanMatch[] }>('/card-scan.php', { method: 'POST', body: JSON.stringify({ action: 'match', call, qsos }) })

type Tone = 'success' | 'warning' | 'danger' | 'neutral'
const notes: Record<string, Record<string, [string, Tone]>> = {
  call: { exact: ['呼号一致', 'success'], variant: ['呼号前后缀不同', 'warning'], similar: ['呼号相似，请核对', 'danger'] },
  date: { same: ['日期一致', 'success'], near: ['日期差一天', 'warning'], swapped: ['日月可能写反', 'warning'], differ: ['日期不同', 'danger'] },
  time: { same: ['时间一致', 'success'], near: ['时间接近', 'warning'], offset: ['时间相差整小时，可能为当地时间', 'warning'], differ: ['时间不同', 'danger'] },
  band: { same: ['波段一致', 'success'], differ: ['波段不同', 'danger'] },
  mode: { same: ['模式一致', 'success'], differ: ['模式不同', 'danger'] },
}
/** What to show for one logged QSO: a short note per field; fields the card does not give are left out. */
export const checkNotes = (match: ScanMatch) => Object.entries(match.checks).flatMap(([field, result]) => {
  const note = notes[field]?.[result]
  return note ? [{ field, text: note[0], tone: note[1] }] : []
})
