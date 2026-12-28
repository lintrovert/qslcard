// Text printed on QR labels, above the address on address labels and on the envelope's QR caption: in the recipient's language, not the language of the
// page doing the printing. "auto" follows the same rule as the card e-mails: the language the requester chose when the
// card comes from a request, otherwise Chinese for Chinese call signs (B…, VR2…, XX9…) and English for everyone else.
import { language, type Language } from '../i18n'

export type PrintLanguage = 'auto' | Language
export const printLanguages: PrintLanguage[] = ['auto', 'zh', 'en', 'ja', 'fr', 'ru']
const codes: Language[] = ['zh', 'en', 'ja', 'fr', 'ru']

type Key = 'to' | 'cardId' | 'created' | 'scan' | 'scanThanks' | 'calibration'
const texts: Record<Language, Record<Key, string>> = {
  zh: { to: '请寄：', cardId: '卡片 ID', created: '生成时间', scan: '收到请扫码签收', scanThanks: '收到请扫码签收\n谢谢，73！', calibration: '仅供打印校准\n非签收凭据' },
  en: { to: 'TO / ', cardId: 'Card ID', created: 'Created at', scan: 'Scan on receipt', scanThanks: 'Scan on receipt\nThank you, 73!', calibration: 'Calibration only\nNot a receipt code' },
  ja: { to: 'TO / ', cardId: 'カードID', created: '作成日時', scan: '受領後にスキャンしてください', scanThanks: '受領後にスキャン\nTNX, 73!', calibration: '印刷調整専用\n受取確認には使えません' },
  fr: { to: 'TO / ', cardId: 'ID de carte', created: 'Date de création', scan: 'Scannez à réception', scanThanks: 'Scannez à réception\nMerci, 73 !', calibration: 'Calibrage uniquement\nSans confirmation' },
  ru: { to: 'TO / ', cardId: 'ID карточки', created: 'Время создания', scan: 'Сканируйте при получении', scanThanks: 'Сканируйте при получении\nСпасибо, 73!', calibration: 'Только калибровка\nНе для подтверждения' },
}

export interface PrintLanguageCard { call_sign?: string; plan?: { address_source?: string | null; notice_language?: string | null } | null }

/** Same rule as notification_language() on the server, plus the requester's own choice. */
export function recipientLanguage(card: PrintLanguageCard): Language {
  const chosen = card.plan?.address_source === 'request' ? String(card.plan.notice_language || '') : ''
  if ((codes as string[]).includes(chosen)) return chosen as Language
  const chinese = String(card.call_sign || '').trim().toUpperCase().split('/').some(part => /^(?:B[A-Z]*[0-9][A-Z0-9]*|VR2[A-Z0-9]*|XX9[A-Z0-9]*)$/.test(part))
  return chinese ? 'zh' : 'en'
}

/** Language for one card: a fixed choice, or the recipient's; calibration labels follow the page's own language. */
export function labelLanguage(card: PrintLanguageCard, choice: PrintLanguage = 'auto', test = false): Language {
  if (choice !== 'auto') return choice
  return test ? language.value : recipientLanguage(card)
}

export function printText(lang: Language, key: Key): string { return (texts[lang] || texts.en)[key] }

export function savedPrintLanguage(): PrintLanguage {
  try { const value = localStorage.getItem('qsl_label_language') || ''; if ((printLanguages as string[]).includes(value)) return value as PrintLanguage } catch { /* private mode */ }
  return 'auto'
}
export function savePrintLanguage(value: PrintLanguage) { try { localStorage.setItem('qsl_label_language', value) } catch { /* private mode */ } }
