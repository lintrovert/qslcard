<script setup lang="ts">
// 用户设置: this account's own settings, in tabs remembered in the address (#tab-account … #tab-data): 账号与安全 (with the
// stations and the return address), 个性化, 控件, 地图, 第三方接口 (every outside service with a key: card reading and
// tracking), 邮件 (mailbox, receipt alerts and all mail templates), 数据 and a
// member's 邀请码. Parts of a tab have addresses of their own (sections below), which open their tab and scroll to them.
// Site-wide matters (accounts and permissions, the mail server, backups) are in 系统设置 (/system); old #tab-platform links
// go there, or to the invite codes for a member.
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { AppWindow, Cable, Database, FileText, Mail, Map as MapIcon, Palette, ShieldCheck, Ticket } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { site, siteLoaded, systemAdmin } from '@/lib/site'
import AccountTab from '@/components/settings/AccountTab.vue'
import AgreementCard from '@/components/settings/AgreementCard.vue'
import CardScanCard from '@/components/settings/CardScanCard.vue'
import DataTab from '@/components/settings/DataTab.vue'
import ReturnAddressCard from '@/components/settings/ReturnAddressCard.vue'
import SettingsTabs from '@/components/settings/SettingsTabs.vue'
import StationsCard from '@/components/settings/StationsCard.vue'
import MailTab from '@/components/settings/MailTab.vue'
import MapsTab from '@/components/settings/MapsTab.vue'
import SiteTab from '@/components/settings/SiteTab.vue'
import PlatformTab from '@/components/settings/PlatformTab.vue'
import ThirdPartyCard from '@/components/settings/ThirdPartyCard.vue'
import TrackingCard from '@/components/settings/TrackingCard.vue'
import WidgetsTab from '@/components/settings/WidgetsTab.vue'
import NotificationsPage from '@/pages/NotificationsPage.vue'

interface Tab { id: string; label: string; icon: unknown; member?: boolean }
const allTabs: Tab[] = [
  { id: 'tab-account', label: '账号与安全', icon: ShieldCheck },
  { id: 'tab-site', label: '个性化', icon: Palette },
  { id: 'tab-widgets', label: '控件', icon: AppWindow },
  { id: 'tab-maps', label: '地图', icon: MapIcon },
  { id: 'tab-services', label: '第三方接口', icon: Cable },
  { id: 'tab-mail', label: '邮件', icon: Mail },
  { id: 'tab-data', label: '数据', icon: Database },
  { id: 'tab-invites', label: '邀请码', icon: Ticket, member: true },
]
// parts of a tab with an address of their own (some were tabs before) => the tab they are in
const sections: Record<string, string> = {
  'tab-stations': 'tab-account', 'tab-address': 'tab-account', 'tab-shipping': 'tab-services', 'tab-templates': 'tab-mail',
}
// a member's invite codes; the system administrator manages invites in 系统设置
const member = computed(() => siteLoaded.value && !!site.tenant_id)
const tabs = computed(() => allTabs.filter(tab => !tab.member || member.value))
const route = useRoute(), router = useRouter()
const pick = (hash: string) => (allTabs.some(tab => '#' + tab.id === hash) ? hash.slice(1) : sections[hash.slice(1)] ?? allTabs[0]!.id)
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
// an address naming a part of a tab scrolls to it, and stays there while the cards above it load (until the person scrolls,
// types or clicks, or a few seconds have passed)
let release = () => {}
function reveal() {
  release()
  const id = route.hash.slice(1), part = sections[id] ? document.getElementById(id) : null, panel = part?.closest('[role=tabpanel]')
  if (!part || !panel) return
  const go = () => part.scrollIntoView({ block: 'start' }), sizes = new ResizeObserver(go), events = ['wheel', 'touchstart', 'keydown', 'pointerdown']
  const timer = window.setTimeout(() => release(), 4000)
  release = () => { sizes.disconnect(); window.clearTimeout(timer); events.forEach(name => window.removeEventListener(name, release)); release = () => {} }
  events.forEach(name => window.addEventListener(name, release, { passive: true })); sizes.observe(panel); go()
}
watch([() => route.hash, siteLoaded], () => { void nextTick(reveal) }, { immediate: true, flush: 'post' })
onBeforeUnmount(() => release())
function show(id: string) { active.value = id; void router.replace({ hash: '#' + id }) }
</script>

<template>
  <div :class="['mx-auto grid gap-5', active === 'tab-mail' ? 'max-w-6xl' : 'max-w-4xl']">
    <SettingsTabs :tabs="tabs" :active="active" :label="t('用户设置')" @select="show" />
    <section v-show="active === 'tab-account'" id="tab-account" role="tabpanel" aria-labelledby="tab-account-button">
      <AccountTab v-if="visited.has('tab-account')">
        <div id="tab-stations" class="scroll-mt-(--below-header)"><StationsCard /></div>
        <div id="tab-address" class="scroll-mt-(--below-header)"><ReturnAddressCard /></div>
        <AgreementCard />
      </AccountTab>
    </section>
    <section v-show="active === 'tab-site'" id="tab-site" role="tabpanel" aria-labelledby="tab-site-button"><SiteTab v-if="visited.has('tab-site')" /></section>
    <section v-show="active === 'tab-widgets'" id="tab-widgets" role="tabpanel" aria-labelledby="tab-widgets-button"><WidgetsTab v-if="visited.has('tab-widgets')" :active="active === 'tab-widgets'" /></section>
    <section v-show="active === 'tab-maps'" id="tab-maps" role="tabpanel" aria-labelledby="tab-maps-button"><MapsTab v-if="visited.has('tab-maps')" :active="active === 'tab-maps'" /></section>
    <section v-show="active === 'tab-services'" id="tab-services" role="tabpanel" aria-labelledby="tab-services-button">
      <div v-if="visited.has('tab-services')" class="grid gap-5">
        <ThirdPartyCard />
        <CardScanCard :active="active === 'tab-services'" />
        <TrackingCard />
      </div>
    </section>
    <section v-show="active === 'tab-mail'" id="tab-mail" role="tabpanel" aria-labelledby="tab-mail-button">
      <div v-if="visited.has('tab-mail')" class="grid gap-5">
        <MailTab />
        <div id="tab-templates" class="grid scroll-mt-(--below-header) gap-4 border-t pt-6">
          <h2 class="flex items-center gap-2 text-base font-semibold"><FileText class="size-4.5 text-muted-foreground" aria-hidden="true" />{{ t('邮件模板') }}</h2>
          <NotificationsPage />
        </div>
      </div>
    </section>
    <section v-show="active === 'tab-data'" id="tab-data" role="tabpanel" aria-labelledby="tab-data-button"><DataTab v-if="visited.has('tab-data')" /></section>
    <section v-if="member" v-show="active === 'tab-invites'" id="tab-invites" role="tabpanel" aria-labelledby="tab-invites-button"><PlatformTab :active="active === 'tab-invites'" section="invites" /></section>
  </div>
</template>
