// Visitor entry: sign-in, sign-up, password reset, card request, receipt confirmation and the public gallery.
// No admin sidebar, no admin token; the pages are small and loaded on demand.
import { createApp } from 'vue'
import '../styles.css'
import PublicApp from './PublicApp.vue'
import { router } from './router'
import { i18nReady, language, t } from '@/lib/i18n'

// Same read-only helper the old pages exposed, for scripts and tests that check the page language.
;(window as unknown as { QslI18n: unknown }).QslI18n = { t, get language() { return language.value } }

i18nReady.then(() => createApp(PublicApp).use(router).mount('#app'))
