// Envelope printing: recipient / sender / postal code / QR blocks positioned in millimetres, per-card text edits,
// overlap and boundary checks, drag and arrow-key positioning in the preview. Same rules and saved layout
// (localStorage "qsl_envelope_layout") as the old public/envelope.js. Personal text is never saved.
import { reactive } from 'vue'
import { t } from '../i18n'
import * as qr from './qr'
import { labelLanguage, printText, type PrintLanguage, type PrintLanguageCard } from './text'

export const presets: Record<string, string> = { '176x125': '3号 / B6', '220x110': '5号 / DL', '230x120': 'ZL', '229x162': 'C5', '324x229': 'C4', '162x114': 'C6' }
export type BlockKey = 'recipient' | 'sender' | 'postal' | 'qr'
export const blockNames: Record<BlockKey, string> = { recipient: '收件地址', sender: '寄件地址', postal: '邮编', qr: '二维码' }
export interface Block { x: number; y: number; width: number; font: number; line: number }
export interface Layout {
  width: number; height: number; offsetX: number; offsetY: number; postalMode: 'text' | 'fixed' | 'manual'; pitch: number
  sender: boolean; postal: boolean; blocks: Record<BlockKey, Block>; chars: ({ x: number; y: number } | null)[]
}
export interface EnvelopeCard extends PrintLanguageCard { id: number | string; call_sign?: string; record_no?: string; address?: string | null; return_address?: string | null; postal_code?: string; postcode?: string; created_at?: string | null; public_token?: string | null; tenant_id?: string | null }

const defaults = (): Layout => ({
  width: 220, height: 110, offsetX: 0, offsetY: 0, postalMode: 'fixed', pitch: 7, sender: false, postal: false,
  blocks: { recipient: { x: 55, y: 36, width: 151, font: 14, line: 1.6 }, sender: { x: 110, y: 77, width: 98, font: 10, line: 1.5 }, postal: { x: 22, y: 10, width: 170, font: 18, line: 1.5 }, qr: { x: 8, y: 60, width: 32, font: 7, line: 1.4 } },
  chars: [],
})

export function validate(l: Layout) {
  const num = (v: unknown, min: number, max: number) => typeof v === 'number' && Number.isFinite(v) && v >= min && v <= max
  if (!num(l.width, 90, 500) || !num(l.height, 60, 400) || ![l.width, l.height].every(v => Math.abs(v * 10 - Math.round(v * 10)) < 0.00001)) throw Error(t('信封尺寸须为 90–500 × 60–400 mm，精确到 0.1 mm。'))
  if (!num(l.offsetX, -20, 20) || !num(l.offsetY, -20, 20)) throw Error(t('打印偏移须在 -20 到 20 mm 之间。'))
  if (typeof l.sender !== 'boolean' || typeof l.postal !== 'boolean') throw Error(t('信封打印开关无效。'))
  if (!['text', 'fixed', 'manual'].includes(l.postalMode) || !num(l.pitch, 2, 20)) throw Error(t('邮编间距须为 2–20 mm。'))
  for (const k of ['recipient', 'sender', 'postal', 'qr'] as BlockKey[]) {
    const b = l.blocks?.[k]
    if (!b || !num(b.x, -500, 500) || !num(b.y, -400, 400) || !num(b.width, 5, 500) || !num(b.font, 6, 48) || !num(b.line, 1, 3)) throw Error(t('请填写有效的位置、文本宽度、字号（6–48 pt）及行距（1–3）。'))
  }
  if (!Array.isArray(l.chars) || l.chars.length > 20 || l.chars.some(p => p !== null && (!num(p.x, -500, 500) || !num(p.y, -400, 400)))) throw Error(t('邮编手工布局无效。'))
}
function layoutData(layout: Layout): Layout {
  const { width, height, offsetX, offsetY, postalMode, pitch, sender, postal } = layout
  const blocks = Object.fromEntries((['recipient', 'sender', 'postal', 'qr'] as BlockKey[]).map(key => {
    const { x, y, width, font, line } = layout.blocks[key]; return [key, { x, y, width, font, line }]
  })) as Record<BlockKey, Block>
  const chars = Array.from(layout.chars, p => (p ? { x: p.x, y: p.y } : null))
  return { width, height, offsetX, offsetY, postalMode, pitch, sender, postal, blocks, chars }
}
function saved(): Layout {
  try {
    const value = JSON.parse(localStorage.getItem('qsl_envelope_layout') || 'null')
    if (value) {
      const candidate = { ...defaults(), ...value, blocks: { ...defaults().blocks, ...value.blocks } }
      if (!value.blocks?.qr) candidate.blocks.qr.y = candidate.height - 50
      validate(candidate)
      return layoutData(candidate)
    }
  } catch { /* ignore a broken saved layout */ }
  return defaults()
}

// printLanguage: the QR caption's language ("auto" = the recipient's, see text.ts)
export function createEnvelope(changed: () => void, printLanguage: () => PrintLanguage = () => 'auto') {
  const state = reactive({
    layout: saved(), content: 'both' as 'both' | 'address' | 'qr', selected: 'recipient' as BlockKey,
    copies: '1', custom: false, card: null as EnvelopeCard | null, owner: '',
    edits: new Map<string, Partial<Record<BlockKey, string>>>(),
  })
  state.custom = !presets[`${state.layout.width}x${state.layout.height}`]
  const key = (item: EnvelopeCard) => String(item.id)

  function arrange() {
    const l = state.layout
    l.blocks.recipient = { x: Math.round(l.width * 0.25), y: Math.round(l.height * 0.33), width: Math.round(l.width * 0.69), font: 14, line: 1.6 }
    l.blocks.sender = { x: Math.round(l.width * 0.5), y: Math.round(l.height * 0.7), width: Math.round(l.width * 0.44), font: 10, line: 1.5 }
    l.blocks.postal = { x: 22, y: 10, width: l.width - 44, font: 18, line: 1.5 }; l.chars = []
    l.blocks.qr = { x: 8, y: l.height - 50, width: 32, font: 7, line: 1.4 }
  }
  function setPreset(value: string) {
    state.custom = value === 'custom'
    if (!state.custom) { [state.layout.width, state.layout.height] = value.split('x').map(Number); arrange() }
    changed()
  }
  function reset() { const { width, height } = state.layout; state.layout = defaults(); state.layout.width = width; state.layout.height = height; arrange(); changed() }
  function setContent(value: typeof state.content) {
    state.content = value
    if (value === 'qr') state.selected = 'qr'
    else if (value === 'address' && state.selected === 'qr') state.selected = 'recipient'
    changed()
  }
  function textFor(item: EnvelopeCard, block: BlockKey): string {
    const edit = state.edits.get(key(item))?.[block]
    if (edit !== undefined) return edit
    if (block === 'recipient') return `${item.call_sign || ''}\n${item.address || ''}`.trim()
    if (block === 'sender') return String(item.return_address || '').trim() || state.owner
    return String(item.postal_code || item.postcode || '')
  }
  function editText(value: string) {
    if (!state.card) return
    const edit = { ...(state.edits.get(key(state.card)) || {}) }; edit[state.selected] = value
    state.edits.set(key(state.card), edit); changed()
  }
  function settings() {
    validate(state.layout)
    const copies = Number(state.copies)
    if (!Number.isInteger(copies) || copies < 1 || copies > 20) throw Error(t('每封份数须为 1–20。'))
    return { ...state.layout, copies }
  }

  function create(item: EnvelopeCard, container: HTMLElement): { page: HTMLElement; error: string } {
    const layout = state.layout
    const page = document.createElement('section'); page.className = 'qsl-print-label qsl-envelope'; page.dataset.cardId = String(item.id)
    page.style.width = `${layout.width}mm`; page.style.height = `${layout.height}mm`; container.append(page)
    const problems: string[] = []
    if (state.content !== 'qr' && !String(item.address || '').trim() && !state.edits.get(key(item))?.recipient?.trim()) problems.push(t('缺少收件地址'))
    for (const block of ['recipient', 'sender', 'postal'] as BlockKey[]) {
      if (state.content === 'qr') break
      if ((block === 'sender' && !layout.sender) || (block === 'postal' && !layout.postal)) continue
      const text = textFor(item, block).replace(/\r\n?/g, '\n').trim(), b = layout.blocks[block]
      if (!text) problems.push(t({ recipient: '缺少收件地址', sender: '缺少寄件地址', postal: '缺少邮编' }[block as 'recipient']))
      if (text.length > 10000 || (block === 'postal' && text.length > 20)) problems.push(t('打印内容过长'))
      const el = document.createElement('div'); el.className = 'envelope-block'; el.dataset.block = block
      el.style.cssText = `left:${b.x + layout.offsetX}mm;top:${b.y + layout.offsetY}mm;width:${b.width}mm;font-size:${b.font}pt;line-height:${b.line}`
      if (block === 'postal' && layout.postalMode !== 'text') {
        el.style.height = `${b.font * b.line * 25.4 / 72}mm`;
        [...text].forEach((char, i) => {
          const digit = document.createElement('span'); digit.textContent = char; digit.dataset.char = String(i)
          const pos = (layout.postalMode === 'manual' && layout.chars[i]) || { x: i * layout.pitch, y: 0 }
          digit.style.cssText = `position:absolute;left:${pos.x}mm;top:${pos.y}mm;width:${layout.pitch}mm;text-align:center;white-space:pre`
          el.append(digit)
        })
      } else el.textContent = text
      page.append(el)
    }
    if (state.content !== 'address') {
      if (!/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/.test(String(item.created_at || ''))) problems.push(t('卡片生成时间缺失或格式不正确，无法打印二维码'))
      const b = layout.blocks.qr, el = document.createElement('div'); el.className = 'envelope-block envelope-qr'; el.dataset.block = 'qr'
      el.style.cssText = `left:${b.x + layout.offsetX}mm;top:${b.y + layout.offsetY}mm;width:${b.width}mm;font-size:${b.font}pt;line-height:${b.line}`
      try {
        const link = qr.url(item), { svg, modules } = qr.create(link)
        if (b.width < 20 || b.width > 80 || b.width / modules < 0.4) problems.push(t('二维码过小或尺寸无效，请使用 20–80 mm 边长并保证每模块至少 0.4 mm'))
        svg.style.width = svg.style.height = `${b.width}mm`; svg.style.display = 'block'; el.append(svg); page.dataset.url = link
      } catch (error) { problems.push((error as Error).message) }
      const caption = document.createElement('div'); caption.className = 'envelope-qr-caption'
      caption.textContent = `${item.record_no || ''}\n${item.created_at || ''}\n` + printText(labelLanguage(item, printLanguage()), 'scan')
      el.append(caption); page.append(el)
    }
    const bounds = page.getBoundingClientRect()
    const occupied: DOMRect[] = []
    const qrBlock = page.querySelector('.envelope-qr')
    if (qrBlock) occupied.push(qrBlock.getBoundingClientRect())
    for (const el of page.children) {
      const range = document.createRange(); range.selectNodeContents(el)
      if ([...range.getClientRects(), el.getBoundingClientRect()].some(r => r.width && r.height && (r.left < bounds.left - 0.25 || r.right > bounds.right + 0.25 || r.top < bounds.top - 0.25 || r.bottom > bounds.bottom + 0.25))) problems.push(t('内容或偏移超出信封边界'))
      if (el === qrBlock) continue
      const rects: DOMRect[] = []
      const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT)
      while (walker.nextNode()) {
        const r = document.createRange(); r.selectNodeContents(walker.currentNode)
        const current = [...r.getClientRects()].filter(x => x.width && x.height)
        if (current.some(a => [...occupied, ...rects].some(b => a.left < b.right - 0.25 && a.right > b.left + 0.25 && a.top < b.bottom - 0.25 && a.bottom > b.top + 0.25))) problems.push(t('地址、邮编或二维码重叠，请调整位置'))
        rects.push(...current)
      }
      occupied.push(...rects)
    }
    const error = problems.length ? `${item.record_no}：${[...new Set(problems)].join(t('；'))}。` : ''
    return { page, error }
  }

  // Preview interaction: click/drag a block (or a single postal digit in manual mode), arrow keys nudge 0.1 mm (Shift 1 mm).
  function bindPreview(page: HTMLElement) {
    for (const el of page.querySelectorAll<HTMLElement>('.envelope-block')) {
      const block = el.dataset.block as BlockKey
      el.classList.toggle('envelope-selected', block === state.selected)
      el.tabIndex = 0; el.setAttribute('role', 'button'); el.setAttribute('aria-label', t('移动{0}', [t(blockNames[block])]))
      el.onkeydown = e => {
        if (!['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(e.key)) return
        e.preventDefault(); state.selected = block
        const b = state.layout.blocks[block], step = e.shiftKey ? 1 : 0.1
        b.x = Math.round((b.x + (e.key === 'ArrowRight' ? step : e.key === 'ArrowLeft' ? -step : 0)) * 10) / 10
        b.y = Math.round((b.y + (e.key === 'ArrowDown' ? step : e.key === 'ArrowUp' ? -step : 0)) * 10) / 10
        changed()
        document.querySelector<HTMLElement>(`#labelPreview [data-block="${block}"]`)?.focus({ preventScroll: true })
      }
      el.onpointerdown = e => {
        if (e.button !== 0 || !e.isPrimary) return
        e.preventDefault(); state.selected = block
        page.querySelectorAll('.envelope-block').forEach(n => n.classList.toggle('envelope-selected', n === el))
        const layout = state.layout
        const scale = page.getBoundingClientRect().width / layout.width, sx = e.clientX, sy = e.clientY
        const char = block === 'postal' && layout.postalMode === 'manual' ? (e.target as HTMLElement).closest<HTMLElement>('[data-char]') : null
        const i = char ? Number(char.dataset.char) : -1
        const position = i < 0 ? layout.blocks[block] : (layout.chars[i] || { x: i * layout.pitch, y: 0 })
        const start = { x: position.x, y: position.y }, target = char || el
        let next = { ...start }
        el.setPointerCapture(e.pointerId)
        el.onpointermove = ev => {
          if (ev.pointerId !== e.pointerId) return
          next = { x: Math.round((start.x + (ev.clientX - sx) / scale) * 10) / 10, y: Math.round((start.y + (ev.clientY - sy) / scale) * 10) / 10 }
          target.style.transform = `translate(${next.x - start.x}mm,${next.y - start.y}mm)`
        }
        const finish = (ev: PointerEvent) => {
          if (ev.pointerId !== e.pointerId) return
          el.onpointermove = null; el.onpointerup = null; el.onpointercancel = null; el.onlostpointercapture = null
          if (el.hasPointerCapture(ev.pointerId)) el.releasePointerCapture(ev.pointerId)
          if (ev.type === 'pointerup') {
            if (i < 0) Object.assign(layout.blocks[block], next)
            else { while (layout.chars.length < i) layout.chars.push(null); layout.chars[i] = next }
          }
          changed()
        }
        el.onpointerup = finish; el.onpointercancel = finish; el.onlostpointercapture = finish
      }
    }
  }

  return {
    state, settings, create, bindPreview, setPreset, reset, setContent, textFor, editText,
    show(item: EnvelopeCard | null, defaultAddress: string) { state.card = item; state.owner = defaultAddress },
    hasQr: () => state.content !== 'address',
    needsOwner: (items: EnvelopeCard[]) => state.content !== 'qr' && state.layout.sender && items.some(item => !String(item.return_address || '').trim() && state.edits.get(key(item))?.sender === undefined),
    save() { localStorage.setItem('qsl_envelope_layout', JSON.stringify(layoutData(state.layout))) },
    clear() { state.edits.clear(); state.card = null; state.owner = ''; state.content = 'both'; state.selected = 'recipient'; state.copies = '1' },
  }
}
export type Envelope = ReturnType<typeof createEnvelope>
