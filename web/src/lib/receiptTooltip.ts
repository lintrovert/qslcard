// One floating explanation for the receipt marks in the log table (✓ × —): shown on hover, focus or tap, kept
// open while the pointer is over it, closed by Escape, outside taps, resizing or scrolling. Positioned to stay
// inside the viewport.
import { t } from './i18n'

export interface ReceiptProblem { code: string; message: string; debug: string }
let tip: HTMLDivElement | null = null, target: HTMLElement | null = null, timer: ReturnType<typeof setTimeout> | undefined

export function hide() {
  clearTimeout(timer)
  target?.removeAttribute('aria-describedby'); target = null
  if (tip) tip.hidden = true
}
export function delayHide() { clearTimeout(timer); timer = setTimeout(hide, 160) }
export function show(mark: HTMLElement, text: string) {
  if (!tip) return
  hide()
  target = mark; tip.textContent = text; tip.hidden = false
  mark.setAttribute('aria-describedby', tip.id)
  const rect = mark.getBoundingClientRect(), box = tip.getBoundingClientRect()
  const left = Math.max(8, Math.min(rect.left + rect.width / 2 - box.width / 2, innerWidth - box.width - 8))
  const top = rect.bottom + box.height + 16 <= innerHeight ? rect.bottom + 8 : Math.max(8, rect.top - box.height - 8)
  tip.style.left = `${left}px`; tip.style.top = `${top}px`
}

const onScroll = () => { if (target && document.activeElement === target) target.dispatchEvent(new Event('focus')); else hide() }
const onKey = (event: KeyboardEvent) => { if (event.key === 'Escape') hide() }
const onPointer = (event: PointerEvent) => { if (!(event.target as HTMLElement).closest?.('.receipt-mark, .receipt-tooltip')) hide() }
export function mount() {
  tip = document.createElement('div')
  tip.id = 'receiptTooltip'; tip.className = 'receipt-tooltip'; tip.setAttribute('role', 'tooltip'); tip.hidden = true
  tip.addEventListener('mouseenter', () => clearTimeout(timer)); tip.addEventListener('mouseleave', delayHide)
  document.body.append(tip)
  window.addEventListener('resize', hide); window.addEventListener('scroll', onScroll, true)
  document.addEventListener('keydown', onKey); document.addEventListener('pointerdown', onPointer)
}
export function unmount() {
  hide(); tip?.remove(); tip = null
  window.removeEventListener('resize', hide); window.removeEventListener('scroll', onScroll, true)
  document.removeEventListener('keydown', onKey); document.removeEventListener('pointerdown', onPointer)
}

// What a mark means; unknown values carry the server's code and debugging hint.
export function describe(key: string, label: string, value: unknown, problem?: ReceiptProblem) {
  if (typeof value !== 'boolean') return problem
    ? t(label) + t('：') + t(problem.message) + ` [${problem.code}]\n${problem.debug}`
    : t('{0}：服务端未返回此栏的状态及诊断原因。 [STATUS_NOT_RETURNED]\nDebug：刷新页面；检查前后端版本是否一致，以及浏览器 Network 中 logbook.php 的 receipt_indicators 返回值。', [t(label)])
  const paper = key.startsWith('paper'), kind = paper ? 'QSL卡' : 'eQSL卡'
  // a visitor's approved proof, or a picture uploaded on the receipt page
  if (key === 'eqsl_image') return value
    ? t('{0}：本站已保存该 QSO 的 eQSL 图片，可在“收卡与图片”或“eQSL卡申请凭证”中查看；不代表已收妥。', [t(label)])
    : t('{0}：本站尚无该 QSO 的 eQSL 图片，可在“收卡与图片”中上传。', [t(label)])
  if (key.endsWith('_image')) return value
    ? t('{0}：本站已保存该 QSO 的图片，可在“收卡与图片”中查看；不代表已收妥。', [t(label)])
    : t('{0}：本站尚无该 QSO 的QSL卡图片，可在“收卡与图片”中上传。', [t(label)])
  return value
    ? t(paper ? '{0}：日志已标记{1}收妥。图片状态独立显示；不代表eQSL卡也已收妥。' : '{0}：日志已标记{1}收妥。图片状态独立显示；不代表QSL卡也已收妥。', [t(label), t(kind)])
    : !paper ? t('{0}：日志尚未标记eQSL卡收妥。在本行“收卡与图片”中上传 eQSL 图片后自动标记，也可手动更新。', [t(label)])
    : t('{0}：日志尚未标记{1}收妥。如已收到并核验，可在本行“收卡与图片”中更新；上传图片不会自动标记收妥。', [t(label), t(kind)])
}
