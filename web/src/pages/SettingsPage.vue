<script setup lang="ts">
// Settings, in eight tabs remembered in the address (#tab-account … #tab-data, same anchors as the old page,
// #tab-widgets: the boxes other sites can frame, and #tab-platform: the account platform, which used to be its own
// page — /platform now opens this tab).
import { nextTick, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { AppWindow, Database, Globe, Mail, Map as MapIcon, ShieldCheck, Truck, Users } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import AccountTab from '@/components/settings/AccountTab.vue'
import DataTab from '@/components/settings/DataTab.vue'
import MailTab from '@/components/settings/MailTab.vue'
import ShippingTab from '@/components/settings/ShippingTab.vue'
import MapsTab from '@/components/settings/MapsTab.vue'
import SiteTab from '@/components/settings/SiteTab.vue'
import PlatformTab from '@/components/settings/PlatformTab.vue'
import WidgetsTab from '@/components/settings/WidgetsTab.vue'

const tabs = [
  { id: 'tab-account', label: '账号与安全', icon: ShieldCheck },
  { id: 'tab-site', label: '站点', icon: Globe },
  { id: 'tab-widgets', label: '控件', icon: AppWindow },
  { id: 'tab-shipping', label: '寄送', icon: Truck },
  { id: 'tab-maps', label: '地图', icon: MapIcon },
  { id: 'tab-mail', label: '邮件', icon: Mail },
  { id: 'tab-data', label: '数据', icon: Database },
  { id: 'tab-platform', label: '账号平台', icon: Users },
]
const route = useRoute(), router = useRouter()
const pick = (hash: string) => (tabs.some(tab => '#' + tab.id === hash) ? hash.slice(1) : tabs[0].id)
const active = ref(pick(route.hash))
watch(() => route.hash, hash => { active.value = pick(hash) })
// keep the chosen tab in view when the bar has to scroll (a link straight to #tab-platform, say)
const reveal = () => nextTick(() => document.getElementById(active.value + '-button')?.scrollIntoView({ block: 'nearest', inline: 'nearest' }))
watch(active, reveal); onMounted(reveal)
function show(id: string) { active.value = id; void router.replace({ hash: '#' + id }) }
function onKey(event: KeyboardEvent) {
  const index = tabs.findIndex(tab => tab.id === active.value)
  const next = event.key === 'ArrowRight' ? index + 1 : event.key === 'ArrowLeft' ? index - 1 : null
  if (next === null) return
  event.preventDefault()
  const tab = tabs[(next + tabs.length) % tabs.length]
  show(tab.id); document.getElementById(tab.id + '-button')?.focus()
}
</script>

<template>
  <div class="mx-auto grid max-w-4xl gap-5">
    <div class="@container">
    <div role="tablist" :aria-label="t('设置')" class="ui-tabs relative flex gap-1 overflow-x-auto rounded-xl border bg-card p-1 shadow-xs" @keydown="onKey">
      <button
        v-for="tab in tabs" :id="tab.id + '-button'" :key="tab.id" type="button" role="tab" :aria-selected="active === tab.id" :aria-controls="tab.id" :tabindex="active === tab.id ? 0 : -1"
        class="ui-tab inline-flex flex-1 shrink-0 items-center justify-center gap-2 rounded-lg px-3 py-2 text-sm font-medium whitespace-nowrap text-muted-foreground transition-colors hover:text-foreground aria-selected:bg-primary aria-selected:text-primary-foreground aria-selected:shadow-sm"
        :title="active === tab.id ? undefined : t(tab.label)" @click="show(tab.id)"
      >
        <component :is="tab.icon" class="size-4" aria-hidden="true" /><span :class="active !== tab.id && '@max-3xl:sr-only'">{{ t(tab.label) }}</span>
      </button>
    </div>
    </div>
    <section v-show="active === 'tab-account'" id="tab-account" role="tabpanel" aria-labelledby="tab-account-button"><AccountTab /></section>
    <section v-show="active === 'tab-site'" id="tab-site" role="tabpanel" aria-labelledby="tab-site-button"><SiteTab /></section>
    <section v-show="active === 'tab-widgets'" id="tab-widgets" role="tabpanel" aria-labelledby="tab-widgets-button"><WidgetsTab :active="active === 'tab-widgets'" /></section>
    <section v-show="active === 'tab-shipping'" id="tab-shipping" role="tabpanel" aria-labelledby="tab-shipping-button"><ShippingTab :active="active === 'tab-shipping'" /></section>
    <section v-show="active === 'tab-maps'" id="tab-maps" role="tabpanel" aria-labelledby="tab-maps-button"><MapsTab :active="active === 'tab-maps'" /></section>
    <section v-show="active === 'tab-mail'" id="tab-mail" role="tabpanel" aria-labelledby="tab-mail-button"><MailTab /></section>
    <section v-show="active === 'tab-data'" id="tab-data" role="tabpanel" aria-labelledby="tab-data-button"><DataTab /></section>
    <section v-show="active === 'tab-platform'" id="tab-platform" role="tabpanel" aria-labelledby="tab-platform-button"><PlatformTab :active="active === 'tab-platform'" /></section>
  </div>
</template>
