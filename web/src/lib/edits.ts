// Settings forms keep the saved values beside what is typed, so one changed item can be saved on its own (NearSave)
// while everything else typed on the page stays as it is, and the form's own save button still sends it all.
import { shallowRef, toRaw } from 'vue'

type Bag = Record<string, unknown>
const isBag = (value: unknown): value is Bag => typeof value === 'object' && value !== null && !Array.isArray(value)
const clone = <T,>(value: T): T => (value === undefined ? value : JSON.parse(JSON.stringify(toRaw(value))) as T)
const read = (from: unknown, path: string) => path.split('.').reduce<unknown>((value, key) => (isBag(value) ? value[key] : undefined), from)
function write(to: Bag, path: string, value: unknown) {
  const keys = path.split('.'), last = keys.pop()!
  const parent = keys.reduce((bag, key) => (isBag(bag[key]) ? bag[key] : (bag[key] = {})) as Bag, to)
  parent[last] = value
}
// a number field gives a number or a text for the same value, so plain values are compared as text
const same = (a: unknown, b: unknown) => (typeof a === 'object' || typeof b === 'object' ? JSON.stringify(a) === JSON.stringify(b) : String(a ?? '') === String(b ?? ''))
const leaves = (value: Bag, prefix = ''): string[] => Object.entries(value).flatMap(([key, item]) => (isBag(item) ? leaves(item, prefix + key + '.') : [prefix + key]))

/** Checks the fields inside an element as the browser does before a form is sent, and points at the first wrong one. */
export const valid = (root?: HTMLElement | null) => [...(root?.querySelectorAll<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>('input, select, textarea') || [])].every(field => field.reportValidity())

/** `form`: the reactive values the fields are bound to; `keys`: those that are settings (all by default). Items are named by key, inner ones by path ("notices.zh"). */
export function useEdits<T extends object, K extends keyof T & string>(form: T, keys: readonly K[] = Object.keys(form) as K[]) {
  type Values = Pick<T, K>
  const saved = shallowRef<Values | null>(null)
  const typed = () => clone(Object.fromEntries(keys.map(key => [key, form[key]])) as Values)
  /** Whether any of these items differs from what is saved. */
  const dirty = (...items: string[]) => !!saved.value && items.some(item => !same(read(form, item), read(saved.value, item)))
  /** What to send: everything as typed, or the saved values with only these items as typed. */
  function values(items?: string[]): Values {
    if (!items || !saved.value) return typed()
    const next = clone(saved.value)
    for (const item of items) write(next as Bag, item, clone(read(form, item)))
    return next
  }
  /** Takes over the saved values. After saving some items only, the other changed ones keep what was typed. */
  function take(next: Values, items?: string[]) {
    const kept = items && saved.value ? leaves(typed() as Bag).filter(path => dirty(path) && !items.some(item => path === item || path.startsWith(item + '.'))).map(path => [path, clone(read(form, path))] as const) : []
    for (const key of keys) form[key] = clone(next[key])
    for (const [path, value] of kept) write(form as Bag, path, value)
    saved.value = clone(next)
  }
  return { saved, dirty, values, take }
}
