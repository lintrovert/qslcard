// Translations: Chinese source text is the key (same dictionary and rules as public/i18n.js, so old and new pages
// agree). t() is reactive: templates re-render when the language changes.
// Each language's dictionary is its own small file, loaded only when that language is shown (Chinese needs none).
// The entry files await `i18nReady` before mounting, and setLanguage switches only once the new dictionary is in,
// so the page never shows a half-translated state.
import { nextTick, ref, shallowRef } from 'vue'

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
  const previous = catalog.value, previousLanguage = language.value
  catalog.value = entries
  language.value = code
  document.documentElement.lang = code === 'zh' ? 'zh-Hans' : code
  if (previousLanguage === code) return
  await nextTick()
  relabelStale(previous, previousLanguage)
}

// Messages kept as plain text (an error or notice translated when it appeared, then stored in a page's state) do not
// re-render with the language. After a switch, any text still showing a whole entry in the previous language is
// replaced with the same entry in the new one. Form fields, editable areas, code and styles are left alone, and so
// is anything inside translate="no" (text that is meant to stay as written, whatever the language).
const skipped = new Set(['SCRIPT', 'STYLE', 'TEXTAREA', 'INPUT', 'SELECT', 'OPTION', 'CODE', 'PRE'])
const fixed = (el: Element) => el.getAttribute('translate') === 'no'
function relabelStale(previous: Dictionary, previousLanguage: Language) {
  const sourceOf = new Map<string, string>()
  if (previousLanguage === 'zh') { for (const source of Object.keys(catalog.value)) sourceOf.set(source, source) }
  else for (const [source, text] of Object.entries(previous)) if (!sourceOf.has(text)) sourceOf.set(text, source)
  if (!sourceOf.size) return
  const replace = (value: string): string | null => {
    const text = value.trim()
    const source = text && sourceOf.get(text)
    if (!source) return null
    const next = t(source)
    return next === text ? null : value.replace(text, () => next)
  }
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, {
    acceptNode: node => {
      for (let el = node.parentElement; el; el = el.parentElement) {
        if (skipped.has(el.tagName) || el.isContentEditable || fixed(el)) return NodeFilter.FILTER_REJECT
      }
      return NodeFilter.FILTER_ACCEPT
    },
  })
  const nodes: Text[] = []
  for (let node = walker.nextNode(); node; node = walker.nextNode()) nodes.push(node as Text)
  for (const node of nodes) { const next = replace(node.nodeValue || ''); if (next !== null) node.nodeValue = next }
  for (const el of document.body.querySelectorAll<HTMLElement>('[title],[aria-label],[placeholder]')) {
    if (el.closest('[translate="no"]')) continue
    for (const name of ['title', 'aria-label', 'placeholder']) {
      const value = el.getAttribute(name); if (!value) continue
      const next = replace(value); if (next !== null) el.setAttribute(name, next)
    }
  }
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
