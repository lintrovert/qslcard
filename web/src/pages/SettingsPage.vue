<script setup lang="ts">
// 用户设置: this account's own settings, in tabs remembered in the address (#tab-account … #tab-data, same anchors as
// the old page; #tab-widgets: the boxes other sites can frame; #tab-templates: the mail templates, which used to be the
// /notifications page; #tab-invites: a member's invite codes). Site-wide matters (accounts and permissions, the mail
// server, backups) are in 系统设置 (/system); old #tab-platform links go there, or to the invite codes for a member.
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { AppWindow, Database, FileText, Mail, Map as MapIcon, Palette, RadioTower, ShieldCheck, Ticket, Truck } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { site, siteLoaded, systemAdmin } from '@/lib/site'
import AccountTab from '@/components/settings/AccountTab.vue'
import DataTab from '@/components/settings/DataTab.vue'
import StationsCard from '@/components/settings/StationsCard.vue'
import MailTab from '@/components/settings/MailTab.vue'
import ShippingTab from '@/components/settings/ShippingTab.vue'
import MapsTab from '@/components/settings/MapsTab.vue'
import SiteTab from '@/components/settings/SiteTab.vue'
import PlatformTab from '@/components/settings/PlatformTab.vue'
import WidgetsTab from '@/components/settings/WidgetsTab.vue'
import NotificationsPage from '@/pages/NotificationsPage.vue'

interface Tab { id: string; label: string; icon: unknown; member?: boolean }
const allTabs: Tab[] = [
  { id: 'tab-account', label: '账号与安全', icon: ShieldCheck },
  { id: 'tab-stations', label: '台站', icon: RadioTower },
  { id: 'tab-site', label: '个性化', icon: Palette },
  { id: 'tab-widgets', label: '控件', icon: AppWindow },
  { id: 'tab-shipping', label: '寄送', icon: Truck },
  { id: 'tab-maps', label: '地图', icon: MapIcon },
  { id: 'tab-mail', label: '邮件', icon: Mail },
  { id: 'tab-templates', label: '邮件模板', icon: FileText },
  { id: 'tab-data', label: '数据', icon: Database },
  { id: 'tab-invites', label: '邀请码', icon: Ticket, member: true },
]
// a member's invite codes; the system administrator manages invites in 系统设置
const member = computed(() => siteLoaded.value && !!site.tenant_id)
const tabs = computed(() => allTabs.filter(tab => !tab.member || member.value))
const route = useRoute(), router = useRouter()
const pick = (hash: string) => (allTabs.some(tab => '#' + tab.id === hash) ? hash.slice(1) : allTabs[0].id)
const active = ref(pick(route.hash))
// the old account-platform tab: 系统设置 for the system administrator, the invite codes for a member
function forwardPlatform() {
  if (route.hash === '#tab-invites' && siteLoaded.value && !member.value) { void router.replace({ hash: '#tab-account' }); return }
  if (route.hash !== '#tab-platform' || !siteLoaded.value) return
  if (systemAdmin.value) void router.replace({ path: '/system', hash: '#tab-users' }); else void router.replace({ hash: '#tab-invites' })
}
watch([() => route.hash, siteLoaded], () => { active.value = pick(route.hash); forwardPlatform() }, { immediate: true })
// each tab is built (and reads its data) the first time it is shown and kept afterwards, so drafts survive tab
// switches and opening one tab (a link to #tab-templates, say) does not load all the others
const visited = reactive(new Set<string>())
watch(active, id => visited.add(id), { immediate: true })
// keep the chosen tab in view when the bar has to scroll (a link straight to #tab-platform, say)
const reveal = () => nextTick(() => document.getElementById(active.value + '-button')?.scrollIntoView({ block: 'nearest', inline: 'nearest' }))
watch(active, reveal); onMounted(reveal)
function show(id: string) { active.value = id; void router.replace({ hash: '#' + id }) }
function onKey(event: KeyboardEvent) {
  const list = tabs.value, index = list.findIndex(tab => tab.id === active.value)
  const next = event.key === 'ArrowRight' ? index + 1 : event.key === 'ArrowLeft' ? index - 1 : null
  if (next === null) return
  event.preventDefault()
  const tab = list[(next + list.length) % list.length]
  show(tab.id); document.getElementById(tab.id + '-button')?.focus()
}
</script>

<template>
  <div :class="['mx-auto grid gap-5', active === 'tab-templates' ? 'max-w-6xl' : 'max-w-4xl']">
    <div class="@container">
    <div role="tablist" :aria-label="t('用户设置')" class="ui-tabs relative flex gap-1 overflow-x-auto rounded-xl border bg-card p-1 shadow-xs" @keydown="onKey">
      <button
        v-for="tab in tabs" :id="tab.id + '-button'" :key="tab.id" type="button" role="tab" :aria-selected="active === tab.id" :aria-controls="tab.id" :tabindex="active === tab.id ? 0 : -1"
        class="ui-tab inline-flex flex-1 shrink-0 items-center justify-center gap-2 rounded-lg px-3 py-2 text-sm font-medium whitespace-nowrap text-muted-foreground transition-colors hover:text-foreground aria-selected:bg-primary aria-selected:text-primary-foreground aria-selected:shadow-sm"
        :title="active === tab.id ? undefined : t(tab.label)" @click="show(tab.id)"
      >
        <component :is="tab.icon" class="size-4" aria-hidden="true" /><span :class="active !== tab.id && '@max-3xl:sr-only'">{{ t(tab.label) }}</span>
      </button>
    </div>
    </div>
    <section v-show="active === 'tab-account'" id="tab-account" role="tabpanel" aria-labelledby="tab-account-button"><AccountTab v-if="visited.has('tab-account')" /></section>
    <section v-show="active === 'tab-stations'" id="tab-stations" role="tabpanel" aria-labelledby="tab-stations-button"><StationsCard v-if="visited.has('tab-stations')" /></section>
    <section v-show="active === 'tab-site'" id="tab-site" role="tabpanel" aria-labelledby="tab-site-button"><SiteTab v-if="visited.has('tab-site')" /></section>
    <section v-show="active === 'tab-widgets'" id="tab-widgets" role="tabpanel" aria-labelledby="tab-widgets-button"><WidgetsTab v-if="visited.has('tab-widgets')" :active="active === 'tab-widgets'" /></section>
    <section v-show="active === 'tab-shipping'" id="tab-shipping" role="tabpanel" aria-labelledby="tab-shipping-button"><ShippingTab v-if="visited.has('tab-shipping')" :active="active === 'tab-shipping'" /></section>
    <section v-show="active === 'tab-maps'" id="tab-maps" role="tabpanel" aria-labelledby="tab-maps-button"><MapsTab v-if="visited.has('tab-maps')" :active="active === 'tab-maps'" /></section>
    <section v-show="active === 'tab-mail'" id="tab-mail" role="tabpanel" aria-labelledby="tab-mail-button"><MailTab v-if="visited.has('tab-mail')" /></section>
    <section v-show="active === 'tab-templates'" id="tab-templates" role="tabpanel" aria-labelledby="tab-templates-button"><NotificationsPage v-if="visited.has('tab-templates')" /></section>
    <section v-show="active === 'tab-data'" id="tab-data" role="tabpanel" aria-labelledby="tab-data-button"><DataTab v-if="visited.has('tab-data')" /></section>
    <section v-if="member" v-show="active === 'tab-invites'" id="tab-invites" role="tabpanel" aria-labelledby="tab-invites-button"><PlatformTab :active="active === 'tab-invites'" section="invites" /></section>
  </div>
</template>
