// 最终用户协议 and the authorization of third-party services (backend lib/agreement.php): the texts, what this account has
// agreed to (site.php), and the question asked before a third-party service is used. Raise AGREEMENT_VERSION here and in
// lib/agreement.php when a text changes: every account is then asked again.
import { computed, ref } from 'vue'
import { api } from './api'
import { language } from './i18n'
import { site } from './site'

export const AGREEMENT_VERSION = '2026-12-23'
export interface Agreement { version: string; terms: boolean; terms_at: string | null; third_party: 'agreed' | 'declined' | 'none'; third_party_at: string | null }

export const agreementIntro = '使用本站前，请阅读并确认以下内容。如各语言版本不一致，以中文版为准。'
export const agreementSections: { title: string; text: string }[] = [
  { title: '适用范围', text: '本协议由你与本站运营者订立，适用于登录后的管理页面及你通过本站公开的页面。本站不面向位于美国或欧盟的用户提供服务，位于上述地区的用户请勿注册或使用。' },
  { title: '账号', text: '请使用本人的呼号和邮箱，妥善保管密码，并对账号下的操作负责。如发现异常登录，请立即修改密码并联系运营者。' },
  { title: '你的内容', text: '日志、卡片图片和地址等内容的权利仍归你或原权利人所有。你授权本站为提供功能保存、处理和备份上述内容，并按你的设置公开其中部分内容。' },
  { title: '他人的资料', text: '卡片和申请可能包含对方的姓名、地址和邮箱，仅可用于通联确认和卡片寄送，不得公开或提供给无关人员；对方要求更正或删除时，应及时处理。' },
  { title: '本站保存的资料', text: '本站保存账号资料、登录和操作记录、你录入或上传的内容，以及访客提交的申请。密码仅保存不可还原的校验值，接口密钥加密保存。' },
  { title: '第三方服务', text: '卡片识别、物流查询、地图和邮件发送等功能可能由第三方提供，其服务器可能位于境外，并适用第三方的条款、隐私政策和收费标准。“第三方接口”中的服务需另行授权，授权可随时撤回。' },
  { title: '自动识别', text: '卡片内容由第三方模型识别，结果可能有误，请核对后保存。授权后，点击“识别”即发送照片，不再逐次询问。' },
  { title: '禁止行为', text: '不得上传违法内容、冒用他人呼号或伪造通联，不得攻击、扫描或批量抓取本站，也不得绕过权限限制。' },
  { title: '责任范围', text: '本站按现状提供，不保证服务不中断或无错误，请自行备份重要数据。在法律允许的范围内，运营者不对间接损失承担责任。' },
  { title: '更新与终止', text: '协议更新后，本站将在你下次使用时请你重新确认。你可随时停止使用并要求删除账号；违反本协议的账号可能被限制或停用。' },
  { title: '适用法律', text: '本协议适用本站运营者所在地的法律。发生争议时，双方应先行协商；协商不成的，由运营者所在地有管辖权的法院处理。' },
]
export const thirdPartyIntro = '使用“第三方接口”中的服务时，本站将向你选择的服务商发送下列资料：'
export const thirdPartyItems = [
  '拍照录卡：卡片照片（可能包含卡面上的姓名和地址）和你的本台呼号，发送给你选择的识别服务。',
  '物流自动查询：快递公司和单号，发送给你选择的查询服务。',
]
export const thirdPartyNote = '服务商的服务器可能位于境外，并按其自身条款处理资料；由此产生的费用由你承担。'

// null: the site did not say (nothing is asked then; the server decides)
export const agreement = computed<Agreement | null>(() => site.agreement || null)
export const agreedOn = (at: string | null | undefined) => (at || '').slice(0, 10)

async function answer(body: Record<string, unknown>) {
  site.agreement = await api<Agreement>('/agreement.php', { method: 'POST', body: JSON.stringify({ version: AGREEMENT_VERSION, language: language.value, ...body }) })
}
export const acceptTerms = (thirdParty: boolean) => answer({ action: 'accept', third_party: thirdParty })
export const answerThirdParty = (agreed: boolean) => answer({ action: 'third_party', agreed })

// what the dialog in the shell (AgreementDialog.vue) shows besides the first question: 'third' = the authorization alone, 'view' = the text
export const agreementOpen = ref<'' | 'third' | 'view'>('')
let settle: ((agreed: boolean) => void) | null = null
export function settleThirdParty(agreed: boolean) { const done = settle; settle = null; agreementOpen.value = ''; done?.(agreed) }

/** Asks for the authorization when this account has not given it; true = go on. */
export function ensureThirdParty(): Promise<boolean> {
  if (!agreement.value || agreement.value.third_party === 'agreed') return Promise.resolve(true)
  settle?.(false)
  agreementOpen.value = 'third'
  return new Promise(resolve => { settle = resolve })
}
export const NOT_AUTHORIZED = '未授权第三方服务，操作已取消。'
