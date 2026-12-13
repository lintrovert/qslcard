// Keeps this site in step with Wavelog while a signed-in page is open: right away, then about once a minute while the
// tab is visible, api/sync.php writes this site's changes to Wavelog and pulls what changed there. Pages always show
// this site's own data; when a sync changed something they reload it (onSynced), without the user doing anything.
import { reactive } from 'vue'
import { api } from './api'

export const syncState = reactive({ running: false, error: '', syncedAt: '' as string })
const EVENT = 'qsl-synced'
const EVERY = 60000
let known: number | null = null, timer = 0, started = false

/** Runs one sync (force: the page asked for it now). Resolves to whether this site's data changed. */
export async function syncNow(force = false): Promise<boolean> {
  if (syncState.running) return false
  syncState.running = true
  try {
    const data = await api<{ enabled: boolean; changed: boolean; version: number; error: string; synced_at?: string | null }>('/sync.php', { method: 'POST', body: JSON.stringify({ force }), cache: 'no-store' })
    if (!data?.enabled) { stopSync(); return false }
    syncState.error = data.error || ''; if (data.synced_at) syncState.syncedAt = data.synced_at
    const changed = data.changed || (known !== null && data.version !== known)
    known = data.version
    if (changed) window.dispatchEvent(new Event(EVENT))
    return changed
  } catch { return false }
  finally { syncState.running = false }
}

function tick() { if (!document.hidden) void syncNow() }

/** Started once by the signed-in shell (accounts with Wavelog only). */
export function startSync() {
  if (started) return
  started = true
  void syncNow()
  timer = window.setInterval(tick, EVERY)
  document.addEventListener('visibilitychange', onVisible)
}
function onVisible() { if (!document.hidden && started) void syncNow() }
export function stopSync() {
  started = false; window.clearInterval(timer)
  document.removeEventListener('visibilitychange', onVisible)
}

/** Calls fn after each sync that changed this site's data; returns the function that stops listening. */
export function onSynced(fn: () => void): () => void {
  window.addEventListener(EVENT, fn)
  return () => window.removeEventListener(EVENT, fn)
}
