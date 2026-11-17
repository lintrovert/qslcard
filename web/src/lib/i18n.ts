// Translations: Chinese source text is the key (same dictionary and rules as public/i18n.js, so old and new pages
// agree). t() is reactive: templates re-render when the language changes.
// Each language's dictionary is its own small file, loaded only when that language is shown (Chinese needs none).
// The entry files await `i18nReady` before mounting, and setLanguage switches only once the new dictionary is in,
// so the page never shows a half-translated state.
import { ref, shallowRef } from 'vue'

export const languages = [
  { code: 'zh', label: '中文' }, { code: 'en', label: 'English' }, { code: 'ja', label: '日本語' },
  { code: 'fr', label: 'Français' }, { code: 'ru', label: 'Русский' },
] as const
export type Language = (typeof languages)[number]['code']
const supported = languages.map(l => l.code) as string[]
const normalize = (value: string) => String(value || '').toLowerCase().split(/[-_]/)[0]

function initial(): Language {
  try { const saved = localStorage.getItem('qsl_language') || ''; if (supported.includes(saved)) return saved as Language } catch { /* private mode */ }
  const browser = (navigator.languages || [navigator.language]).map(normalize).find(code => supported.includes(code))
  return (browser || 'zh') as Language
}

type Dictionary = Record<string, string>
const loaders: Record<Exclude<Language, 'zh'>, () => Promise<{ default: Dictionary }>> = {
  en: () => import('virtual:qsl-catalog/en'), ja: () => import('virtual:qsl-catalog/ja'),
  fr: () => import('virtual:qsl-catalog/fr'), ru: () => import('virtual:qsl-catalog/ru'),
}
const loaded: Partial<Record<Language, Dictionary>> = { zh: {} }
async function dictionary(code: Language): Promise<Dictionary> {
  if (!loaded[code]) {
    // A failed download leaves the page in Chinese (the source text) rather than broken; the next switch retries.
    try { loaded[code] = (await loaders[code as Exclude<Language, 'zh'>]()).default } catch { return {} }
  }
  return loaded[code]!
}

export const language = ref<Language>(initial())
const catalog = shallowRef<Dictionary>({})
document.documentElement.lang = language.value === 'zh' ? 'zh-Hans' : language.value
export const i18nReady: Promise<void> = dictionary(language.value).then(entries => { catalog.value = entries })

let switching = 0
export async function setLanguage(code: Language) {
  const ticket = ++switching
  try { localStorage.setItem('qsl_language', code) } catch { /* private mode */ }
  const entries = await dictionary(code)
  if (ticket !== switching) return // a later choice won
  catalog.value = entries
  language.value = code
  document.documentElement.lang = code === 'zh' ? 'zh-Hans' : code
}

type Value = string | number | null | undefined
// Server messages like "邮件设置不完整：smtp_host" are a known prefix ending in "：" plus a detail.
function prefixed(source: string): string | null {
  const cut = source.indexOf('：')
  if (language.value === 'zh' || cut < 1 || cut === source.length - 1) return null
  const text = catalog.value[source.slice(0, cut + 1)]
  return text ? text + source.slice(cut + 1) : null
}

/** The Chinese source text with its {0} placeholders filled, never translated (for pages that stay Chinese). */
export function untranslated(source: string, values: Value[] = []): string {
  if (typeof source !== 'string') return source
  return source.replace(/\{(\d+)\}/g, (match, index) => (Number(index) < values.length ? String(values[Number(index)] ?? '') : match))
}

export function t(source: string, values: Value[] = []): string {
  if (typeof source !== 'string') return source
  const lang = language.value
  const text = (lang !== 'zh' && catalog.value[source]) || prefixed(source) || source
  return text.replace(/\{(\d+)\}/g, (match, index) => (Number(index) < values.length ? String(values[Number(index)] ?? '') : match))
}
