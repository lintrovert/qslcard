// Thermal labels: QR label (QR + call sign, card ID, generation time) and address labels (recipient / return).
// The QR label's own words are in the recipient's language (text.ts), the page's language only for error messages.
// Layout is measured in a hidden host so text never overflows and QR modules align to whole printer dots.
import { t } from '../i18n'
import * as qr from './qr'
import { labelLanguage, printText, recipientLanguage, type PrintLanguage, type PrintLanguageCard } from './text'

const mm = 96 / 25.4
export interface LabelSettings { width: number; height: number; dpi: number; offsetX: number; offsetY: number }
export interface LabelCard extends PrintLanguageCard { id: number | string; call_sign?: string; record_no?: string; created_at?: string | null; address?: string | null; public_token?: string | null; tenant_id?: string | null }

export function settings(width: unknown, height: unknown, dpi: unknown, offsetX: unknown = 0, offsetY: unknown = 0): LabelSettings {
  const values = [width, height, dpi].map(Number)
  if (values.some(value => !Number.isFinite(value)) || values[0] < 20 || values[0] > 150 || values[1] < 20 || values[1] > 200 || ![203, 300].includes(values[2])) throw new Error(t('标签宽度须为 20–150 mm，高度须为 20–200 mm。'))
  if (values.slice(0, 2).some(value => Math.abs(value * 10 - Math.round(value * 10)) > 0.001)) throw new Error(t('标签尺寸最多保留一位小数。'))
  const offsets = [offsetX, offsetY].map(v => (v === '' || v === null ? NaN : Number(v)))
  if (offsets.some(value => !Number.isFinite(value) || Math.abs(value) > 20 || Math.abs(value * 10 - Math.round(value * 10)) > 0.001)) throw new Error(t('打印偏移须为 -20 至 20 mm，最多保留一位小数。'))
  return { width: values[0], height: values[1], dpi: values[2], offsetX: offsets[0], offsetY: offsets[1] }
}

function text(tag: string, value: string, className: string) {
  const node = document.createElement(tag); node.textContent = value; node.className = className; return node
}
const inside = (rect: DOMRect, bounds: DOMRect) => rect.left >= bounds.left - 0.25 && rect.right <= bounds.right + 0.25 && rect.top >= bounds.top - 0.25 && rect.bottom <= bounds.bottom + 0.25
const textRects = (node: Node) => { const range = document.createRange(); range.selectNodeContents(node); return [...range.getClientRects()] }

/**
 * Where to lay a label out (mm): normally inside 2 mm margins, then shifted by exactly the offset (calibration). If the
 * shifted content would leave the label (a printer whose head is off-centre on the roll, e.g. DP30P ~3 mm), again in an
 * area with the offset taken out of it, so the content still lands fully on the label: x0/y0 is where the unshifted
 * layout starts.
 */
function layoutAreas(width: number, height: number, offsetX: number, offsetY: number) {
  const areas = [{ x0: 2, y0: 2, iw: width - 4, ih: height - 4 }]
  if (offsetX || offsetY) areas.push({ x0: 2 + Math.max(0, -offsetX), y0: 2 + Math.max(0, -offsetY), iw: width - 4 - Math.abs(offsetX), ih: height - 4 - Math.abs(offsetY) })
  return areas.filter(area => area.iw > 0 && area.ih > 0)
}

export function create(card: LabelCard, options: Partial<LabelSettings> & { test?: boolean; language?: PrintLanguage }, host: HTMLElement): HTMLElement {
  const { width, height, dpi, offsetX, offsetY } = settings(options.width, options.height, options.dpi, options.offsetX ?? 0, options.offsetY ?? 0)
  const link = options.test ? 'https://example.com/qsl-print-test?token=' + '0'.repeat(32) : qr.url(card)
  const { svg, modules } = qr.create(link)
  const label = document.createElement('section'); label.className = 'qsl-print-label'
  label.style.width = `${width}mm`; label.style.height = `${height}mm`
  const lang = labelLanguage(card, options.language, options.test)
  label.dataset.cardId = String(card.id); label.dataset.url = link; label.dataset.language = lang; label.lang = lang === 'zh' ? 'zh-Hans' : lang
  const box = document.createElement('div'); box.className = 'label-qr'; box.append(svg)
  const info = document.createElement('div'); info.className = 'label-info'
  info.append(text('div', card.call_sign || '', 'label-call'), text('div', printText(lang, 'cardId'), 'label-caption'), text('div', card.record_no || '', 'label-id'))
  const generated = String(card.created_at || '')
  if (!/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/.test(generated)) throw new Error(t('卡片生成时间缺失或格式不正确，无法打印。'))
  const time = text('div', printText(lang, 'created'), 'label-caption')
  time.append(text('div', generated.slice(0, 10), 'label-date'), text('div', generated.slice(11), 'label-time'))
  info.append(time, text('div', printText(lang, options.test ? 'calibration' : 'scanThanks'), 'label-reminder'))
  label.append(box, info); host.append(label)
  const gap = 1.2
  let fitted = false, onLabel = false
  for (const { x0, y0, iw, ih } of layoutAreas(width, height, offsetX, offsetY)) {
    fitted = false; box.style.transform = info.style.transform = ''
    // Try both arrangements, keeping QR modules aligned to whole printer dots.
    for (const horizontal of width >= height ? [true, false] : [false, true]) {
      for (const fraction of [0.6, 0.55, 0.5, 0.45]) {
        const available = Math.min(horizontal ? ih : iw, (horizontal ? iw : ih) * fraction)
        const dots = Math.floor(available * dpi / 25.4 / modules)
        if (dots < 3) continue
        const side = dots * modules * 25.4 / dpi
        const infoWidth = horizontal ? iw - side - gap : iw
        const infoHeight = horizontal ? ih : ih - side - gap
        box.style.cssText = `left:${horizontal ? x0 : x0 + (iw - side) / 2}mm;top:${horizontal ? y0 + (ih - side) / 2 : y0}mm;width:${side}mm;height:${side}mm`
        info.style.left = `${horizontal ? x0 + side + gap : x0}mm`
        info.style.top = `${horizontal ? y0 : y0 + side + gap}mm`
        info.style.width = `${infoWidth}mm`; info.style.height = `${infoHeight}mm`
        for (let font = Math.min(10, Math.max(7, Math.min(width, height) / 4)); font >= 6; font -= 0.25) {
          info.style.fontSize = `${font}pt`
          const bounds = info.getBoundingClientRect()
          if (textRects(info).every(rect => inside(rect, bounds)) && info.scrollHeight <= info.clientHeight && info.scrollWidth <= info.clientWidth && bounds.height <= infoHeight * mm + 1) {
            fitted = true; label.dataset.moduleDots = String(dots); label.dataset.layout = horizontal ? 'horizontal' : 'vertical'; break
          }
        }
        if (fitted) break
      }
      if (fitted) break
    }
    if (!fitted) continue
    box.style.transform = info.style.transform = `translate(${offsetX}mm, ${offsetY}mm)`
    const bounds = label.getBoundingClientRect()
    const content = [box.getBoundingClientRect(), ...textRects(info).filter(rect => rect.width && rect.height)]
    if (content.every(rect => inside(rect, bounds))) { onLabel = true; break }
  }
  if (!fitted && !onLabel) { label.remove(); throw new Error(t('{0}：当前尺寸无法同时容纳可读文字和清晰二维码，请增大标签尺寸或缩短签收页地址。', [card.record_no])) }
  if (!onLabel) { label.remove(); throw new Error(t('{0}：偏移后内容超出标签边界，请减小偏移或增大标签尺寸。', [card.record_no])) }
  label.dataset.offsetX = String(offsetX); label.dataset.offsetY = String(offsetY)
  return label
}

// roomy first (12–8 pt); an address with more lines gets tighter ones without its blank lines, and only then letters below 8 pt, never below 6 like the QR label's
const addressLayouts = [{ from: 12, to: 8, line: 1.5, gap: 1, blank: true }, { from: 10, to: 6, line: 1.2, gap: 0.4, blank: false }]

/** Address label; the card ID below the address can be left out (`cardId: false`). */
export function createAddress(card: LabelCard, options: Partial<LabelSettings> & { kind?: 'return'; returnAddress?: string; cardId?: boolean; language?: PrintLanguage }, host: HTMLElement): HTMLElement {
  const { width, height, offsetX, offsetY } = settings(options.width, options.height, options.dpi, options.offsetX ?? 0, options.offsetY ?? 0)
  const returning = options.kind === 'return'
  const raw = returning ? options.returnAddress : card.address
  const identity = String(card.record_no || card.call_sign || '')
  if (typeof raw !== 'string' || !raw.trim()) throw new Error(t(returning ? '{0}：缺少回邮地址，请先设置户主默认地址或该记录的单独回邮地址。' : '{0}：缺少收件地址，请先补齐寄送记录。', [identity]))
  if (raw.length > 10000) throw new Error(t('{0}：地址过长，请先核对完整地址。', [identity]))
  const label = document.createElement('section'); label.className = 'qsl-print-label qsl-address-label'
  label.style.width = `${width}mm`; label.style.height = `${height}mm`
  label.dataset.cardId = String(card.id); label.dataset.labelKind = returning ? 'return' : 'recipient'
  const content = document.createElement('div'); content.className = 'address-label-content'
  content.style.paddingBlock = '0.1em'   // tight lines are lower than the font's own box: room for the first and last one
  const address = raw.trim().replace(/\r\n?/g, '\n').replace(/\t/g, ' ')
  const body = text('div', address, 'address-label-body')
  content.append(text('div', returning ? 'FROM / 回邮地址' : printText(labelLanguage(card, options.language), 'to') + (card.call_sign || ''), 'address-label-heading'), body)
  if (options.cardId !== false) content.append(text('div', identity, 'address-label-reference'))
  label.append(content); host.append(label)
  const fits = () => {
    const bounds = content.getBoundingClientRect()
    return content.scrollHeight <= content.clientHeight && content.scrollWidth <= content.clientWidth && textRects(content).every(rect => inside(rect, bounds))
  }
  // as with the QR label: shifted by exactly the offset, or, where that would leave the label, laid out again in what the offset leaves
  let fitted = false, onLabel = false
  for (const { x0, y0, iw, ih } of layoutAreas(width, height, offsetX, offsetY)) {
    content.style.transform = ''
    content.style.left = `${x0}mm`; content.style.top = `${y0}mm`; content.style.width = `${iw}mm`; content.style.height = `${ih}mm`
    let here = false
    for (const { from, to, line, gap, blank } of addressLayouts) {
      body.textContent = blank ? address : address.replace(/\n\s*\n/g, '\n')
      content.style.lineHeight = String(line); content.style.gap = `${gap}mm`
      for (let font = from; font >= to && !here; font -= 0.25) {
        content.style.fontSize = `${font}pt`
        if (fits()) { here = true; label.dataset.fontPt = String(font) }
      }
      if (here) break
    }
    if (!here) continue
    fitted = true
    content.style.transform = `translate(${offsetX}mm, ${offsetY}mm)`
    const bounds = label.getBoundingClientRect()
    if (textRects(content).filter(rect => rect.width && rect.height).every(rect => inside(rect, bounds))) { onLabel = true; break }
  }
  if (!fitted) { label.remove(); throw new Error(t(returning ? '{0}：当前尺寸无法容纳完整回邮地址，请增大标签尺寸。' : '{0}：当前尺寸无法容纳完整收件地址，请增大标签尺寸。', [identity])) }
  if (!onLabel) { label.remove(); throw new Error(t('{0}：偏移后地址超出标签边界，请减小偏移或增大标签尺寸。', [identity])) }
  label.dataset.offsetX = String(offsetX); label.dataset.offsetY = String(offsetY)
  return label
}

// Kept on window for the print regression tests (the old pages exposed the same objects).
Object.assign(window, { QslQr: { url: qr.url, create: qr.create }, QslLabel: { settings, create, language: recipientLanguage }, QslAddressLabel: { create: createAddress } })
