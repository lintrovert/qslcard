import { createApp } from 'vue'
import 'vue-sonner/style.css'
import './styles.css'
import App from './App.vue'
import { router } from './router'
import { i18nReady } from './lib/i18n'

// Mount once the shown language's dictionary is in (Chinese needs none), so text never flashes untranslated.
i18nReady.then(() => createApp(App).use(router).mount('#app'))
