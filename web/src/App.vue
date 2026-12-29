<script setup lang="ts">
// Admin shell: sidebar navigation (drawer on phones), top bar with language, theme and sign-out, footer.
import { computed, onBeforeUnmount, onMounted, ref, watchEffect } from 'vue'
import { RouterLink, START_LOCATION, useRoute, useRouter } from 'vue-router'
import { Toaster, toast } from 'vue-sonner'
import { ChevronDown, LogOut, Menu, RotateCw, X } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { loadSite, logout, site, siteLoaded, siteName, systemAdmin, theme } from '@/lib/site'
import { navSections, type NavEntry } from '@/lib/nav'
import { watchSession } from '@/lib/session'
import { standalone } from '@/lib/home-screen'
import Button from '@/components/ui/Button.vue'
import LanguageMenu from '@/components/LanguageMenu.vue'
import ThemeToggle from '@/components/ThemeToggle.vue'
import SiteFooter from '@/components/SiteFooter.vue'
import AgreementDialog from '@/components/AgreementDialog.vue'

const logo = '/assets/qsl-logo.svg' // served by the site, not part of the build
const route = useRoute()
const navOpen = ref(false)
const pageTitle = computed(() => t(String(route.meta.title || '')))
watchEffect(() => { document.title = `${siteName.value} · ${pageTitle.value}` })
// moving to another page (or address) closes the phone menu; the first page settling in after load does not,
// since the menu can already have been opened while that page was still loading
const stopClosingMenu = useRouter().afterEach((to, from, failure) => { if (!failure && from !== START_LOCATION) navOpen.value = false })
onBeforeUnmount(stopClosingMenu)
// Escape closes the phone menu and returns focus to its button
function onKey(event: KeyboardEvent) {
  if (event.key !== 'Escape' || !navOpen.value) return
  navOpen.value = false
  document.getElementById('navigationToggle')?.focus()
}
onMounted(() => document.addEventListener('keydown', onKey))
onBeforeUnmount(() => document.removeEventListener('keydown', onKey))

// Optional features appear only once the site confirms them (never by default when the settings cannot be read).
const visible = (feature?: string) => !feature || (siteLoaded.value && site[`${feature}_available` as 'log_available'] !== false)
const shown = (entry: NavEntry) => visible(entry.feature) && (!entry.admin || systemAdmin.value)
// sections with something to show, each with its title
// a group (the maps) keeps the entries it may show, and is left out when none is left
const withChildren = (entry: NavEntry): NavEntry => (entry.children ? { ...entry, children: entry.children.filter(shown) } : entry)
const sections = computed(() => navSections.map(section => ({ ...section, entries: section.entries.map(withChildren).filter(entry => (entry.children ? entry.children.length > 0 : shown(entry))) }))
  .filter(section => section.entries.length))
const current = (href: string, also: string[] = []) => route.path === href || also.includes(location.pathname)
const linkClass = 'relative flex items-center gap-3 rounded-md px-3 py-2 text-sm text-muted-foreground transition-colors hover:bg-accent/60 hover:text-foreground aria-[current=page]:bg-primary/8 aria-[current=page]:font-medium aria-[current=page]:text-primary aria-[current=page]:before:absolute aria-[current=page]:before:inset-y-2 aria-[current=page]:before:left-0 aria-[current=page]:before:w-0.5 aria-[current=page]:before:rounded-full aria-[current=page]:before:bg-primary'
// groups start open; closing one is remembered on this device
const groupKey = (entry: NavEntry) => entry.href.replace(/^#/, '')
const groupCurrent = (entry: NavEntry) => !!entry.children?.some(child => current(child.href, child.also))
const closedGroups = ref<string[]>((() => { try { const v = JSON.parse(localStorage.getItem('qsl_nav_closed') || '[]'); return Array.isArray(v) ? v.filter(x => typeof x === 'string') : [] } catch { return [] } })())
const groupOpen = (entry: NavEntry) => !closedGroups.value.includes(groupKey(entry))
function toggleGroup(entry: NavEntry) {
  const key = groupKey(entry)
  closedGroups.value = groupOpen(entry) ? [...closedGroups.value, key] : closedGroups.value.filter(k => k !== key)
  try { localStorage.setItem('qsl_nav_closed', JSON.stringify(closedGroups.value)) } catch { /* private mode: not remembered */ }
}
const requestHref = computed(() => (site.tenant_id ? `/request?tenant=${encodeURIComponent(site.tenant_id)}` : '/request'))

const reload = () => location.reload()
const signingOut = ref(false)
async function signOut() {
  signingOut.value = true
  try { await logout() } catch (error) { toast.error(t((error as Error).message)); signingOut.value = false }
}
// account sign-in sites only (not token installs): a sign-in that was not saved ends after an hour without activity;
// a saved one keeps its 30-day cookie fresh
let stopWatch = () => {}
onMounted(() => {
  loadSite().then(() => {
    if (site.account_login && !window.QSL_CONFIG?.adminToken) stopWatch = watchSession(() => { void logout(true) })
  }).catch(() => {})
})
onBeforeUnmount(() => stopWatch())
</script>

<template>
  <div class="min-h-dvh lg:grid lg:grid-cols-[15.5rem_1fr]">
    <!-- sidebar -->
    <div v-if="navOpen" class="fixed inset-0 z-40 bg-black/40 lg:hidden" @click="navOpen = false" />
    <nav
      id="siteNavigation"
      :aria-label="t('主导航')"
      :class="['fixed inset-y-0 left-0 z-40 flex w-[calc(16rem+var(--safe-left))] flex-col border-r bg-sidebar pt-(--safe-top) pb-(--safe-bottom) pl-(--safe-left) transition-transform max-lg:shadow-xl lg:sticky lg:top-0 lg:h-dvh lg:w-auto lg:pl-0 lg:translate-x-0', navOpen ? 'translate-x-0' : '-translate-x-full max-lg:invisible']"
    >
      <a href="/" class="flex h-16 items-center gap-2.5 px-5 font-semibold" :title="t('返回主页')">
        <img :src="logo" alt="" width="30" height="30" class="rounded-md">
        <span class="truncate" data-site-name>{{ siteName }}</span>
      </a>
      <div class="flex-1 space-y-5 overflow-y-auto px-3 pt-2 pb-4">
        <div v-for="section in sections" :key="section.key" class="space-y-0.5" role="group" :aria-labelledby="section.title ? `navSection-${section.key}` : undefined" :aria-label="section.title ? undefined : t(section.entries[0].label)" :data-nav-section="section.key">
          <p v-if="section.title" :id="`navSection-${section.key}`" class="px-3 pb-1 text-[11px] font-medium tracking-wide text-muted-foreground/75 uppercase">{{ t(section.title) }}</p>
          <template v-for="entry in section.entries" :key="entry.href">
            <div v-if="entry.children" :data-nav-group="groupKey(entry)">
              <button
                :id="`navGroup-${groupKey(entry)}`" type="button" :aria-expanded="groupOpen(entry)" :aria-controls="`navGroupItems-${groupKey(entry)}`"
                :data-current="groupCurrent(entry) ? '' : undefined" :class="[linkClass, 'w-full data-[current]:text-foreground']" @click="toggleGroup(entry)"
              >
                <component :is="entry.icon" class="size-4.5 shrink-0" aria-hidden="true" />
                <span class="min-w-0 flex-1 text-left leading-snug [overflow-wrap:anywhere]">{{ t(entry.label) }}</span>
                <ChevronDown :class="['size-4 shrink-0 transition-transform', groupOpen(entry) && 'rotate-180']" aria-hidden="true" />
              </button>
              <div v-show="groupOpen(entry)" :id="`navGroupItems-${groupKey(entry)}`" role="group" :aria-labelledby="`navGroup-${groupKey(entry)}`" class="mt-0.5 ml-5 space-y-0.5 border-l pl-2">
                <template v-for="child in entry.children" :key="child.href">
                  <component
                    :is="child.spa ? RouterLink : 'a'"
                    v-bind="child.spa ? { to: child.href } : { href: child.href === '/request' ? requestHref : child.href }"
                    :aria-current="current(child.href, child.also) ? 'page' : undefined"
                    :class="linkClass"
                    @click="navOpen = false"
                  >
                    <component :is="child.icon" class="size-4.5 shrink-0" aria-hidden="true" />
                    <span class="min-w-0 leading-snug [overflow-wrap:anywhere]">{{ t(child.label) }}</span>
                  </component>
                </template>
              </div>
            </div>
            <component
              v-else
              :is="entry.spa ? RouterLink : 'a'"
              v-bind="entry.spa ? { to: entry.href } : { href: entry.href === '/request' ? requestHref : entry.href }"
              :aria-current="current(entry.href, entry.also) ? 'page' : undefined"
              :class="linkClass"
              @click="navOpen = false"
            >
              <component :is="entry.icon" class="size-4.5 shrink-0" aria-hidden="true" />
              <span class="min-w-0 leading-snug [overflow-wrap:anywhere]">{{ t(entry.label) }}</span>
            </component>
          </template>
        </div>
      </div>
    </nav>

    <div class="flex min-w-0 flex-col">
      <header class="sticky top-0 z-30 flex h-(--header) items-center gap-2 max-sm:in-data-app:gap-0.5 border-b bg-background/85 px-4 pt-(--safe-top) backdrop-blur sm:px-6">
        <Button id="navigationToggle" variant="ghost" size="icon" class="-ml-2 lg:hidden" :aria-label="t('主导航')" :title="t('主导航')" aria-controls="siteNavigation" :aria-expanded="String(navOpen)" @click="navOpen = !navOpen">
          <X v-if="navOpen" /><Menu v-else />
        </Button>
        <a href="/" :class="['shrink-0 lg:hidden', standalone && 'max-sm:hidden']" :title="t('返回主页')"><img :src="logo" alt="" width="28" height="28" class="rounded-md"></a>
        <h1 class="min-w-0 flex-1 truncate text-lg font-semibold">{{ pageTitle }}</h1>
        <!-- opened from the Home Screen there is no browser button to reload with -->
        <Button v-if="standalone" id="appReload" variant="ghost" size="icon" :aria-label="t('刷新')" :title="t('刷新')" @click="reload"><RotateCw /></Button>
        <LanguageMenu />
        <ThemeToggle />
        <Button v-if="site.account_login" variant="ghost" size="sm" :disabled="signingOut" @click="signOut">
          <LogOut /><span class="max-sm:sr-only">{{ t('退出登录') }}</span>
        </Button>
      </header>

      <main class="flex-1 px-4 py-6 sm:px-6 lg:px-8"><RouterView /></main>

      <SiteFooter />
    </div>
    <AgreementDialog />
    <Toaster position="top-center" :theme="theme" rich-colors close-button />
  </div>
</template>
