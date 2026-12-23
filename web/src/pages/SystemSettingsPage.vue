<script setup lang="ts">
// 系统设置 (system administrator only): 账户管理 (accounts, member permissions and quotas, and the Google / Microsoft OAuth
// apps that signing in with a bound account and mailbox sign-in share), 站点功能 (site-wide
// switches with their defaults), 注册与邀请, 系统功能 (default image quota, the site-wide footer), 发信服务器 (site-wide SMTP), 数据备份 (encrypted whole-site backups), the
// platform 操作记录 and 诊断 (state of the server, files, database and background work). The chosen tab is remembered in the address (#tab-users …). The four platform tabs share one
// PlatformTab, so drafts survive switching between them. Members get a short notice; every API checks again.
import { computed, reactive, ref, watch } from 'vue'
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
import SettingsTabs from '@/components/settings/SettingsTabs.vue'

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
function show(id: string) { active.value = id as TabId; void router.replace({ hash: '#' + id }) }
const bar = tabs.map(tab => ({ id: tab.id, label: tab.label, icon: tab.icon, panel: 'platform' in tab ? 'systemPlatformPanel' : tab.id }))
</script>

<template>
  <div class="mx-auto grid max-w-4xl gap-5">
    <p v-if="siteLoaded && !systemAdmin" id="systemAdminOnly" role="status" class="rounded-xl border bg-card px-4 py-6 text-center text-sm text-muted-foreground">
      {{ t('仅系统管理员可以查看系统设置。') }}
    </p>
    <template v-else>
      <SettingsTabs :tabs="bar" :active="active" :label="t('系统设置')" @select="show" />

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
