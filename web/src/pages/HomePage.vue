<script setup lang="ts">
// Home: a framed banner (the site name, today's date and UTC time; a greeting with the account's call sign in large type;
// a short amateur-radio line; the main shortcuts) with
// under the greeting: a short amateur-radio line, a different one picked on each visit
const mottos = [
  '每一张 QSL 卡，都是一次通联的回忆。',
  'CQ CQ CQ——频率的另一端，总有人在聆听。',
  '73，愿电波把友谊带到远方。',
  '电离层从不说话，却把世界连在了一起。',
  '一根天线，一台电台，就能与世界相遇。',
  '耐心守候，DX 总会从噪声里浮现。',
  '卡片寄出的那一刻，通联才算真正完成。',
  '太阳黑子起起落落，热爱从不停歇。',
  '收到一张远方的卡片，是业余无线电最朴素的快乐。',
  '先聆听，再呼叫。',
  '无论 QRP 还是大功率，每一次通联都值得珍藏。',
  '好的信号报告，是给对方最好的问候。',
]
const motto = mottos[Math.floor(Math.random() * mottos.length)]

// the card shipping stages along its bottom; below it what came in (received QSL, the local log, eQSL proofs waiting)
// and the latest business actions. Everything comes from one small request (api/home.php reads only this site's
// database). The last answer is kept for the browser tab, so coming back shows it at once while fresh numbers load.
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { ChevronRight, ExternalLink, History, Image, Inbox, Plus, Radio, RefreshCw, UserCog } from 'lucide-vue-next'
import { api, token } from '@/lib/api'
import { language, t } from '@/lib/i18n'
import { site, siteName } from '@/lib/site'
import { onSynced } from '@/lib/sync'
import Button from '@/components/ui/Button.vue'

interface Recent { id: string; action: string; label: string; call_sign: string; count: number | null; created_at: string }
interface Home {
  shipments: Record<'review' | 'pending' | 'sent' | 'received' | 'declined', number> | null
  received: { cards: number; qsos: number }; eqsl_waiting: number | null
  log: { qsos: number; synced_at: string | null } | null
  wavelog: boolean; requests: boolean; recent: Recent[]
  user?: { name: string; callsign: string }
}

const owner = () => { const value = token(); return /^[a-f0-9]{32}\./.test(value) ? value.slice(0, 32) : 'root' }
const cacheKey = () => 'qsl-home-v1:' + owner()
const valid = (value: unknown): value is Home => !!value && typeof value === 'object' && !!(value as Home).received && Array.isArray((value as Home).recent)
const cached = (): Home | null => { try { const value = JSON.parse(sessionStorage.getItem(cacheKey()) || 'null'); return valid(value) ? value : null } catch { return null } }
const data = ref<Home | null>(cached()), loading = ref(false), error = ref(''), loadedAt = ref<Date | null>(null)

async function load() {
  if (loading.value) return
  loading.value = true; error.value = ''
  try {
    const result = await api<Home>('/home.php', { cache: 'no-store' })
    if (!valid(result)) throw new Error(t('首页数据暂时无法读取。'))
    data.value = result; loadedAt.value = new Date()
    try { sessionStorage.setItem(cacheKey(), JSON.stringify(data.value)) } catch { /* private mode */ }
  } catch (err) { error.value = (err as Error).message }
  finally { loading.value = false }
}

// the banner's clock: local date and greeting, UTC time (what the log uses), redrawn every 20 seconds
const now = ref(new Date())
let timer = 0
onMounted(() => { void load(); timer = window.setInterval(() => { now.value = new Date() }, 20000) })
// a Wavelog sync brought new requests or QSOs: the counts follow without a click
const stopSynced = onSynced(() => { void load() })
onBeforeUnmount(() => { window.clearInterval(timer); stopSynced() })
const locale = () => (language.value === 'zh' ? 'zh-CN' : language.value)
// greeted by call sign (the user name when the account has none)
const who = computed(() => data.value?.user?.callsign || data.value?.user?.name || '')
const greeting = computed(() => {
  const hour = now.value.getHours(), part = hour >= 5 && hour < 11 ? '早上好' : hour >= 11 && hour < 18 ? '下午好' : '晚上好'
  if (!who.value) return t(part)
  return part === '早上好' ? t('早上好，{0}', [who.value]) : part === '下午好' ? t('下午好，{0}', [who.value]) : t('晚上好，{0}', [who.value])
})
const today = computed(() => new Intl.DateTimeFormat(locale(), { month: 'long', day: 'numeric', weekday: 'long' }).format(now.value))
const utc = computed(() => now.value.toISOString().slice(11, 16))

// the card shipping stages, same names and colours as the tabs there; each opens that tab
const stages = computed(() => ([
  { key: 'review', label: '待审核', dot: 'bg-violet-500' },
  { key: 'pending', label: '待寄出', dot: 'bg-amber-500' },
  { key: 'sent', label: '旅途中', dot: 'bg-sky-500' },
  { key: 'received', label: '送达', dot: 'bg-emerald-500' },
] as const).map(stage => ({ ...stage, count: data.value?.shipments?.[stage.key] })))

const number = (value: number | null | undefined) => (typeof value === 'number' ? value.toLocaleString() : '—')
function ago(iso: string | null | undefined) {
  if (!iso) return ''
  const seconds = (Date.parse(iso) - Date.now()) / 1000
  if (!Number.isFinite(seconds)) return ''
  const format = new Intl.RelativeTimeFormat(locale(), { numeric: 'auto' })
  for (const [unit, size] of [['day', 86400], ['hour', 3600], ['minute', 60]] as const) {
    if (Math.abs(seconds) >= size) return format.format(Math.round(seconds / size), unit)
  }
  return format.format(0, 'minute')
}
const requestHref = computed(() => (site.tenant_id ? `/request?tenant=${encodeURIComponent(site.tenant_id)}` : '/request'))
const focus = 'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring'
const action = `inline-flex h-11 items-center gap-2 rounded-xl px-5 text-sm font-medium transition-colors [&_svg]:size-4 ${focus}`
const outline = 'border bg-card/80 shadow-xs backdrop-blur hover:bg-accent hover:text-accent-foreground'
const more = 'inline-flex items-center gap-0.5 text-sm text-muted-foreground hover:text-foreground'
const tile = `group grid gap-1 rounded-xl border bg-card transition-[border-color,box-shadow,translate] hover:border-primary/40 hover:shadow-md motion-safe:hover:-translate-y-0.5 ${focus}`
</script>

<template>
  <div class="mx-auto grid max-w-6xl gap-8">
    <!-- the banner: framed, with a soft wash of the theme colour, a fading dot grid and radio rings from the corner -->
    <section id="homeHero" class="relative isolate overflow-hidden rounded-2xl border bg-card shadow-sm" aria-labelledby="homeTitle">
      <div class="absolute inset-0 -z-10 bg-linear-to-br from-primary/15 via-primary/5 to-transparent dark:from-primary/20" aria-hidden="true" />
      <div class="home-dots absolute inset-0 -z-10" aria-hidden="true" />
      <svg class="absolute -top-56 -right-56 -z-10 size-[36rem] text-primary sm:-top-44 sm:-right-36" viewBox="-300 -300 600 600" fill="none" aria-hidden="true">
        <circle v-for="(r, i) in [60, 105, 150, 195, 240, 285]" :key="r" :r="r" stroke="currentColor" :stroke-opacity="0.26 - i * 0.035" stroke-width="1.5" />
        <circle r="9" fill="currentColor" fill-opacity="0.35" />
      </svg>

      <div class="grid gap-6 px-5 pt-6 pb-7 sm:px-8 sm:pt-8 sm:pb-9">
        <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
          <p class="text-base">
            <span id="homeSiteName" class="font-semibold text-primary">{{ siteName }}</span>
            <span id="homeClock" class="text-sm text-muted-foreground tabular-nums"> · {{ today }} · UTC {{ utc }}</span>
          </p>
          <div class="flex items-center gap-2">
            <p id="homeStatus" role="status" :class="['text-xs empty:hidden', error ? 'text-destructive' : 'text-muted-foreground']">
              {{ loading && !data ? t('正在读取') : error ? error : '' }}
            </p>
            <span v-if="loadedAt && !error" id="homeUpdated" class="text-xs text-muted-foreground tabular-nums">{{ t('更新于 {0}', [loadedAt.toLocaleTimeString(locale(), { hour: '2-digit', minute: '2-digit' })]) }}</span>
            <Button id="homeRefresh" variant="ghost" size="sm" :disabled="loading" :title="t('刷新')" :aria-label="t('刷新')" @click="load">
              <RefreshCw :class="loading && 'animate-spin'" />
            </Button>
          </div>
        </div>

        <div class="grid gap-3">
          <h2 id="homeTitle" class="text-2xl font-bold tracking-tight [overflow-wrap:anywhere] sm:text-3xl lg:text-4xl">{{ greeting }}</h2>
          <p id="homeMotto" class="max-w-2xl text-base text-muted-foreground sm:text-lg">{{ t(motto) }}</p>
        </div>

        <div id="homeActions" class="flex flex-wrap gap-2" role="group" :aria-label="t('快捷操作')">
          <RouterLink v-if="!data || data.shipments" id="homeNewRecord" :to="{ path: '/shipments', query: { new: '1' } }" :class="[action, 'bg-primary text-primary-foreground shadow-sm hover:bg-primary/90']"><Plus />{{ t('新增记录') }}</RouterLink>
          <a v-if="data?.requests" id="homeRequestPage" :href="requestHref" target="_blank" rel="noopener" :class="[action, outline]"><ExternalLink />{{ t('来卡申请页') }}</a>
          <RouterLink id="homeSettings" to="/account" :class="[action, outline]"><UserCog />{{ t('用户设置') }}</RouterLink>
        </div>
      </div>

      <!-- card shipping by stage, along the bottom of the banner -->
      <section v-if="!data || data.shipments" id="homeShipments" class="grid gap-3 border-t bg-card/75 px-5 pt-4 pb-5 backdrop-blur sm:px-8 sm:pb-6" aria-labelledby="homeShipmentsTitle">
        <div class="flex items-center justify-between gap-3">
          <h2 id="homeShipmentsTitle" class="text-sm font-semibold">{{ t('卡片寄送') }}</h2>
          <RouterLink to="/shipments" :class="more">{{ t('全部') }}<ChevronRight class="size-4" /></RouterLink>
        </div>
        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
          <RouterLink v-for="stage in stages" :key="stage.key" :to="{ path: '/shipments', query: { status: stage.key } }" :data-stage="stage.key" :class="[tile, 'relative overflow-hidden px-4 pt-4 pb-3']">
            <span :class="['absolute inset-x-0 top-0 h-1', stage.dot]" aria-hidden="true" />
            <span class="flex items-center justify-between gap-2 text-sm text-muted-foreground">
              <span class="flex items-center gap-2"><span :class="['size-2 rounded-full', stage.dot]" aria-hidden="true" />{{ t(stage.label) }}</span>
              <ChevronRight class="size-4 opacity-0 transition-opacity group-hover:opacity-100 group-focus-visible:opacity-100" aria-hidden="true" />
            </span>
            <strong class="text-3xl font-semibold tracking-tight tabular-nums">{{ number(stage.count) }}</strong>
          </RouterLink>
        </div>
      </section>
    </section>

    <div class="grid gap-8 lg:grid-cols-5">
      <!-- what came in -->
      <section id="homeOverview" class="grid content-start gap-3 lg:col-span-2" aria-labelledby="homeOverviewTitle">
        <h2 id="homeOverviewTitle" class="text-sm font-semibold">{{ t('概览') }}</h2>
        <div class="grid gap-3 sm:grid-cols-3 lg:grid-cols-1">
          <RouterLink to="/received" data-stat="received" :class="[tile, 'grid-cols-[auto_1fr] items-center gap-x-4 p-4']">
            <span class="grid size-11 place-items-center rounded-xl bg-emerald-500/12 text-emerald-600 dark:text-emerald-400" aria-hidden="true"><Image class="size-5" /></span>
            <span class="grid min-w-0">
              <span class="text-sm text-muted-foreground">{{ t('收到的 QSL') }}</span>
              <strong class="text-2xl font-semibold tracking-tight tabular-nums">{{ number(data ? data.received.cards + data.received.qsos : null) }}</strong>
            </span>
          </RouterLink>
          <RouterLink v-if="data?.log" to="/logbook" data-stat="log" :class="[tile, 'grid-cols-[auto_1fr] items-center gap-x-4 p-4']">
            <span class="grid size-11 place-items-center rounded-xl bg-primary/12 text-primary" aria-hidden="true"><Radio class="size-5" /></span>
            <span class="grid min-w-0">
              <span class="text-sm text-muted-foreground">{{ t('LogBook QSO') }}</span>
              <strong class="text-2xl font-semibold tracking-tight tabular-nums">{{ number(data.log.qsos) }}</strong>
              <span class="text-xs text-muted-foreground">{{ data.log.synced_at ? t('同步于 {0}', [ago(data.log.synced_at)]) : t('尚未同步') }}</span>
            </span>
          </RouterLink>
          <RouterLink v-if="data?.eqsl_waiting !== null && data?.eqsl_waiting !== undefined" to="/eqsl" data-stat="eqsl" :class="[tile, 'grid-cols-[auto_1fr] items-center gap-x-4 p-4']">
            <span class="grid size-11 place-items-center rounded-xl bg-amber-500/12 text-amber-600 dark:text-amber-400" aria-hidden="true"><Inbox class="size-5" /></span>
            <span class="grid min-w-0">
              <span class="text-sm text-muted-foreground">{{ t('eQSL 凭证待确认') }}</span>
              <strong class="text-2xl font-semibold tracking-tight tabular-nums">{{ number(data.eqsl_waiting) }}</strong>
            </span>
          </RouterLink>
        </div>
      </section>

      <!-- latest business actions -->
      <section id="homeRecent" class="grid content-start gap-3 lg:col-span-3" aria-labelledby="homeRecentTitle">
        <div class="flex items-center justify-between gap-3">
          <h2 id="homeRecentTitle" class="flex items-center gap-2 text-sm font-semibold"><History class="size-4 text-muted-foreground" aria-hidden="true" />{{ t('最近操作') }}</h2>
          <RouterLink to="/account#tab-data" :class="more">{{ t('全部记录') }}<ChevronRight class="size-4" /></RouterLink>
        </div>
        <div class="rounded-xl border bg-card shadow-xs">
          <ul v-if="data?.recent.length" class="divide-y">
            <li v-for="item in data.recent" :key="item.id" class="flex items-baseline gap-3 px-4 py-3 text-sm">
              <span class="size-1.5 shrink-0 -translate-y-0.5 rounded-full bg-primary/60" aria-hidden="true" />
              <span class="min-w-0 flex-1 [overflow-wrap:anywhere]">
                <span class="font-medium">{{ t(item.label) }}</span>
                <span v-if="item.call_sign" class="text-muted-foreground"> · {{ item.call_sign }}</span>
                <span v-else-if="item.count" class="text-muted-foreground"> · {{ t('{0} 条', [item.count]) }}</span>
              </span>
              <time :datetime="item.created_at" :title="item.created_at.replace('T', ' ').replace('Z', ' UTC')" class="shrink-0 text-xs text-muted-foreground tabular-nums">{{ ago(item.created_at) }}</time>
            </li>
          </ul>
          <p v-else class="px-4 py-8 text-center text-sm text-muted-foreground">{{ data ? t('暂无业务操作记录。') : t('正在读取') }}</p>
        </div>
      </section>
    </div>
  </div>
</template>

<style scoped>
/* a quiet dot grid that fades in towards the rings in the corner */
.home-dots {
  background-image: radial-gradient(color-mix(in oklab, var(--foreground) 16%, transparent) 1px, transparent 1.6px);
  background-size: 22px 22px;
  mask-image: linear-gradient(110deg, transparent 25%, #000 80%);
}
</style>
