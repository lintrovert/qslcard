<script setup lang="ts">
// 系统设置 → 站点功能 (system administrator): one switch per feature for the whole site — this site and every member
// — each with its default and "恢复默认", plus "全部恢复默认". A change is saved at once (api/site-features.php, in the
// platform log) and the site's other settings pages see it straight away (their notes read site.site_features).
import { computed, onMounted, ref } from 'vue'
import { RotateCcw, ToggleRight } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { site } from '@/lib/site'
import { siteFeatureGroups, siteFeatureLabels, type SiteFeature } from '@/lib/site-features'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'
import StatusLine from './StatusLine.vue'

interface Row { key: SiteFeature; enabled: boolean; default: boolean }
const rows = ref<Partial<Record<SiteFeature, Row>>>({})
const busy = ref(false), loaded = ref(false), status = ref(''), failed = ref(false)

function apply(list: Row[]) {
  rows.value = Object.fromEntries(list.map(row => [row.key, row]))
  site.site_features = Object.fromEntries(list.map(row => [row.key, row.enabled]))
  loaded.value = true
}
async function load() {
  try { apply((await api<{ features: Row[] }>('/site-features.php', { cache: 'no-store' })).features); failed.value = false; status.value = '' }
  catch (error) { failed.value = true; status.value = (error as Error).message }
}
async function send(body: Record<string, unknown>, done: string) {
  if (busy.value) return
  busy.value = true; failed.value = false; status.value = t('正在保存')
  try {
    const data = await api<{ features: Row[]; changed: string[] }>('/site-features.php', { method: 'POST', body: JSON.stringify(body) })
    apply(data.features); status.value = data.changed.length ? done : t('已是默认设置。')
  } catch (error) {
    const message = (error as Error).message
    await load(); failed.value = true; status.value = message   // show what the server holds, then why it failed
  } finally { busy.value = false }
}
const label = (key: SiteFeature) => t(siteFeatureLabels[key] || key)
const set = (key: SiteFeature, enabled: boolean) => send({ action: 'set', key, enabled }, t(enabled ? '已开启“{0}”。' : '已关闭“{0}”。', [label(key)]))
const reset = (key: SiteFeature) => send({ action: 'reset', key }, t('“{0}”已恢复默认。', [label(key)]))
function resetAll() { if (confirm(t('把所有站点功能恢复为默认设置？'))) void send({ action: 'reset', key: 'all' }, t('所有站点功能已恢复默认。')) }
const changed = (key: SiteFeature) => !!rows.value[key] && rows.value[key]!.enabled !== rows.value[key]!.default
const changedCount = computed(() => Object.values(rows.value).filter(row => row && row.enabled !== row.default).length)
onMounted(load)
</script>

<template>
  <section id="siteFeatures" class="grid gap-5" :aria-busy="busy || !loaded || undefined">
    <div class="flex flex-wrap items-center gap-x-4 gap-y-3 rounded-xl border bg-card px-5 py-4 shadow-xs">
      <ToggleRight class="size-4.5 shrink-0 text-muted-foreground" aria-hidden="true" />
      <div class="min-w-0 flex-1 basis-60">
        <h2 class="text-sm font-semibold">{{ t('站点功能') }}</h2>
        <p class="mt-0.5 text-xs leading-relaxed text-muted-foreground">{{ t('这些开关对整个站点生效，包括系统管理员自己的站点和所有成员。功能关闭后，各账号自己的设置也打不开它；改动立即生效。') }}</p>
      </div>
      <Button id="siteFeaturesResetAll" variant="outline" :disabled="busy || !loaded || !changedCount" @click="resetAll"><RotateCcw />{{ t('全部恢复默认') }}</Button>
    </div>
    <StatusLine id="siteFeaturesStatus" :text="status" :error="failed" />

    <section v-for="group in siteFeatureGroups" :key="group.title" class="overflow-hidden rounded-xl border bg-card shadow-xs">
      <h3 class="border-b bg-muted/30 px-5 py-2.5 text-xs font-semibold text-muted-foreground">{{ t(group.title) }}</h3>
      <ul class="divide-y">
        <li v-for="item in group.items" :id="'siteFeature_' + item.key" :key="item.key" class="grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 gap-y-2 px-5 py-4" :data-enabled="rows[item.key] ? String(rows[item.key]!.enabled) : undefined">
          <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
              <label :for="'siteFeatureSwitch_' + item.key" class="text-sm font-medium">{{ t(item.label) }}</label>
              <Badge v-if="changed(item.key)" tone="warning">{{ t('已改动') }}</Badge>
            </div>
            <p :id="'siteFeatureText_' + item.key" class="mt-1 text-xs leading-relaxed text-muted-foreground">{{ t(item.text) }}</p>
          </div>
          <div class="flex items-center gap-2 self-start pt-0.5">
            <span class="text-xs text-muted-foreground" aria-hidden="true">{{ rows[item.key] ? t(rows[item.key]!.enabled ? '开' : '关') : '' }}</span>
            <Switch
              :id="'siteFeatureSwitch_' + item.key" :model-value="!!rows[item.key]?.enabled" :disabled="busy || !rows[item.key]" :aria-describedby="'siteFeatureText_' + item.key"
              @update:model-value="(value: boolean) => set(item.key, value)"
            />
          </div>
          <div class="col-span-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
            <span>{{ rows[item.key] ? t(rows[item.key]!.default ? '默认开启' : '默认关闭') : '' }}</span>
            <Button :id="'siteFeatureReset_' + item.key" variant="ghost" size="sm" class="-my-1 h-7 px-2 text-xs" :disabled="busy || !changed(item.key)" @click="reset(item.key)"><RotateCcw />{{ t('恢复默认') }}</Button>
          </div>
        </li>
      </ul>
    </section>
  </section>
</template>
