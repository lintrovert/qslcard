<script setup lang="ts">
// 系统设置 (system administrator only): 账户管理 (accounts, member permissions and quotas, and the Google / Microsoft OAuth
// apps that signing in with a bound account and mailbox sign-in share), 站点功能 (site-wide
// switches with their defaults), 注册与邀请, 系统功能 (default image quota, the site-wide footer), 发信服务器 (site-wide SMTP), 数据备份 (encrypted whole-site backups), the
// platform 操作记录 and 诊断 (state of the server, files, database and background work). The chosen tab is remembered in the address (#tab-users …). The four platform tabs share one
// PlatformTab, so drafts survive switching between them. Members get a short notice; every API checks again.
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Archive, ClipboardList, Server, SlidersHorizontal, Stethoscope, Ticket, ToggleRight, Users } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { siteLoaded, systemAdmin } from '@/lib/site'
import PlatformTab, { type PlatformSection } from '@/components/settings/PlatformTab.vue'
import MailServerCard from '@/components/settings/MailServerCard.vue'
import MailOAuthAppsCard from '@/components/settings/MailOAuthAppsCard.vue'
import BackupCard from '@/components/settings/BackupCard.vue'
import FooterCard from '@/components/settings/FooterCard.vue'
import SiteFeaturesCard from '@/components/settings/SiteFeaturesCard.vue'
import DiagnosticsTab from '@/components/settings/DiagnosticsTab.vue'

const tabs = [
  { id: 'tab-users', label: '账户管理', icon: Users, platform: 'users' },
  { id: 'tab-site-features', label: '站点功能', icon: ToggleRight },
  { id: 'tab-registration', label: '注册与邀请', icon: Ticket, platform: 'registration' },
  { id: 'tab-features', label: '系统功能', icon: SlidersHorizontal, platform: 'features' },
  { id: 'tab-mail', label: '发信服务器', icon: Server },
  { id: 'tab-backup', label: '数据备份', icon: Archive },
  { id: 'tab-audit', label: '操作记录', icon: ClipboardList, platform: 'audit' },
  { id: 'tab-diagnostics', label: '诊断', icon: Stethoscope },
] as const
type TabId = (typeof tabs)[number]['id']
const route = useRoute(), router = useRouter()
const pick = (hash: string): TabId => (tabs.find(tab => '#' + tab.id === hash)?.id ?? tabs[0].id)
const active = ref<TabId>(pick(route.hash))
watch(() => route.hash, hash => { active.value = pick(hash) })
// the site features, OAuth apps, mail server, backup and diagnostics cards are built (and read) the first time their tab is shown, then kept
const visited = reactive(new Set<string>())
watch(active, id => visited.add(id), { immediate: true })
const current = computed(() => tabs.find(tab => tab.id === active.value)!)
const platformSection = computed(() => ('platform' in current.value ? current.value.platform : null) as PlatformSection | null)
const reveal = () => nextTick(() => document.getElementById(active.value + '-button')?.scrollIntoView({ block: 'nearest', inline: 'nearest' }))
watch(active, reveal); onMounted(reveal)
function show(id: TabId) { active.value = id; void router.replace({ hash: '#' + id }) }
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
    <p v-if="siteLoaded && !systemAdmin" id="systemAdminOnly" role="status" class="rounded-xl border bg-card px-4 py-6 text-center text-sm text-muted-foreground">
      {{ t('仅系统管理员可以查看系统设置。') }}
    </p>
    <template v-else>
      <div class="@container">
        <div role="tablist" :aria-label="t('系统设置')" class="ui-tabs relative flex gap-1 overflow-x-auto rounded-xl border bg-card p-1 shadow-xs" @keydown="onKey">
          <button
            v-for="tab in tabs" :id="tab.id + '-button'" :key="tab.id" type="button" role="tab" :aria-selected="active === tab.id" :aria-controls="'platform' in tab ? 'systemPlatformPanel' : tab.id" :tabindex="active === tab.id ? 0 : -1"
            class="ui-tab inline-flex flex-1 shrink-0 items-center justify-center gap-2 rounded-lg px-3 py-2 text-sm font-medium whitespace-nowrap text-muted-foreground transition-colors hover:text-foreground aria-selected:bg-primary aria-selected:text-primary-foreground aria-selected:shadow-sm"
            :title="active === tab.id ? undefined : t(tab.label)" @click="show(tab.id)"
          >
            <component :is="tab.icon" class="size-4" aria-hidden="true" /><span :class="active !== tab.id && '@max-3xl:sr-only'">{{ t(tab.label) }}</span>
          </button>
        </div>
      </div>

      <section v-show="platformSection" id="systemPlatformPanel" role="tabpanel" :aria-labelledby="active + '-button'">
        <PlatformTab :active="!!platformSection" :section="platformSection || 'users'" />
        <div v-if="visited.has('tab-users')" v-show="active === 'tab-users'" class="mt-5 empty:hidden"><MailOAuthAppsCard /></div>
        <div v-if="visited.has('tab-features')" v-show="active === 'tab-features'" class="mt-5"><FooterCard /></div>
      </section>
      <section v-show="active === 'tab-site-features'" id="tab-site-features" role="tabpanel" aria-labelledby="tab-site-features-button"><SiteFeaturesCard v-if="visited.has('tab-site-features')" /></section>
      <section v-show="active === 'tab-mail'" id="tab-mail" role="tabpanel" aria-labelledby="tab-mail-button"><MailServerCard v-if="visited.has('tab-mail')" /></section>
      <section v-show="active === 'tab-backup'" id="tab-backup" role="tabpanel" aria-labelledby="tab-backup-button"><BackupCard v-if="visited.has('tab-backup')" /></section>
      <section v-show="active === 'tab-diagnostics'" id="tab-diagnostics" role="tabpanel" aria-labelledby="tab-diagnostics-button"><DiagnosticsTab v-if="visited.has('tab-diagnostics')" /></section>
    </template>
  </div>
</template>
