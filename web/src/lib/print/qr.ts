// QR code for the visitor confirmation page, as an SVG element for printing (rules as the old public/qr.js).
import qrcode from 'qrcode-generator'
import { t } from '../i18n'

const ns = 'http://www.w3.org/2000/svg'
export interface QrCard { public_token?: string | null; tenant_id?: string | null }

export function url(card: QrCard): string {
  const value = new URL(window.QSL_CONFIG?.publicPage || 'confirm', location.href)
  if (!['http:', 'https:'].includes(value.protocol) || value.username || value.password) throw new Error(t('签收地址必须是有效的 HTTP(S) 地址。'))
  if (!/^[a-f0-9]{32}$/i.test(card.public_token || '')) throw new Error(t('卡片缺少有效的签收凭据。'))
  value.hash = ''
  value.searchParams.set('token', card.public_token!)
  if (card.tenant_id) value.searchParams.set('tenant', card.tenant_id)
  return value.href
}

export function create(value: string): { svg: SVGSVGElement; modules: number } {
  const code = qrcode(0, 'M')
  try { code.addData(value, 'Byte'); code.make() } catch { throw new Error(t('签收地址过长，无法生成二维码。')) }
  const count = code.getModuleCount(), modules = count + 8
  const svg = document.createElementNS(ns, 'svg')
  svg.setAttribute('viewBox', `0 0 ${modules} ${modules}`)
  svg.setAttribute('role', 'img'); svg.setAttribute('aria-label', t('扫码签收二维码'))
  svg.setAttribute('shape-rendering', 'crispEdges'); svg.dataset.modules = String(modules)
  const background = document.createElementNS(ns, 'rect')
  background.setAttribute('width', String(modules)); background.setAttribute('height', String(modules)); background.setAttribute('fill', '#fff')
  svg.append(background)
  let d = ''
  for (let y = 0; y < count; y++) for (let x = 0; x < count; x++) if (code.isDark(y, x)) d += `M${x + 4} ${y + 4}h1v1h-1z`
  const path = document.createElementNS(ns, 'path'); path.setAttribute('d', d); path.setAttribute('fill', '#000'); svg.append(path)
  return { svg, modules }
}

export const isLocal = (card: QrCard) => ['127.0.0.1', 'localhost', '[::1]'].includes(new URL(url(card)).hostname)
