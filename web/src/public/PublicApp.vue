<script setup lang="ts">
// Visitor shell: a slim header (station name, language, theme), the page, the site footer. No admin controls.
import { computed, onMounted, ref, watch, watchEffect } from 'vue'
import { useRoute } from 'vue-router'
import { House, LogIn } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { apiBase, token } from '@/lib/api'
import { loadSite, siteName } from '@/lib/site'
import { tenantId } from './publicApi'
import Button from '@/components/ui/Button.vue'
import LanguageMenu from '@/components/LanguageMenu.vue'
import ThemeToggle from '@/components/ThemeToggle.vue'
import SiteFooter from '@/components/SiteFooter.vue'

const logo = '/assets/qsl-logo.svg' // served by the site, not part of the build
const route = useRoute()
const pageTitle = computed(() => t(String(route.meta.title || '')))
watchEffect(() => { document.title = pageTitle.value ? `${siteName.value} · ${pageTitle.value}` : siteName.value })
onMounted(() => { loadSite().catch(() => {}) })

// Request page only: guests get an administrator sign-in that comes back to this station's form; a signed-in
// member gets a way back to their own pages. The member check is a separate call — the public station data above
// never receives the admin token.
const member = ref<boolean | null>(null)
const onRequest = computed(() => route.name === 'request')
const loginHref = computed(() => '/login?return=' + encodeURIComponent('request' + (tenantId() ? '?tenant=' + tenantId() : '')))
watch(onRequest, async on => {
  if (!on || member.value !== null) return
  const value = token()
  if (!value) { member.value = false; return }
  try {
    const response = await fetch(`${apiBase}/site.php?session=1`, { headers: { 'X-Admin-Token': value }, credentials: 'omit' })
    member.value = response.ok && (await response.json())?.data?.authenticated === true
  } catch { member.value = false }
}, { immediate: true })
</script>

<template>
  <div class="flex min-h-dvh flex-col bg-[radial-gradient(ellipse_at_top,color-mix(in_oklab,var(--primary)_8%,transparent),transparent_60%)]">
    <header class="app-header sticky top-0 z-30 border-b bg-background/80 pt-(--safe-top) backdrop-blur">
      <div class="mx-auto flex h-16 max-w-6xl items-center gap-1 px-4 sm:px-6">
        <a href="/" class="site-home-link mr-auto flex min-w-0 items-center gap-2.5 font-semibold" :title="t('返回主页')">
          <img class="qsl-logo shrink-0 rounded-md" :src="logo" alt="" width="30" height="30">
          <span class="truncate" data-site-name>{{ siteName }}</span>
        </a>
        <template v-if="onRequest && member !== null">
          <Button v-if="member" id="requestAdminBack" as="a" href="/" variant="ghost" size="sm" class="max-sm:size-10 max-sm:px-0" :title="t('返回主页')">
            <House /><span class="max-sm:sr-only">{{ t('返回主页') }}</span>
          </Button>
          <Button v-else id="requestAdminLogin" as="a" :href="loginHref" variant="ghost" size="sm" class="max-sm:size-10 max-sm:px-0" :title="t('用户登录')">
            <LogIn /><span class="max-sm:sr-only">{{ t('用户登录') }}</span>
          </Button>
        </template>
        <!-- the request page has its language choice inside the form -->
        <LanguageMenu v-if="!onRequest" />
        <ThemeToggle />
      </div>
    </header>
    <main class="flex-1 px-4 py-8 sm:px-6 sm:py-12"><RouterView /></main>
    <SiteFooter />
  </div>
</template>
