import { createApp } from 'vue'
import 'vue-sonner/style.css'
import './styles.css'
import App from './App.vue'
import { router } from './router'
import { i18nReady } from './lib/i18n'
import { requireSignIn } from './lib/api'

// Nothing of the admin pages is visible until the sign-in is confirmed (styles.css hides #app while
// <html data-signin="checking">); without a valid sign-in the sign-in page opens instead and the page stays hidden.
document.documentElement.dataset.signin = 'checking'
requireSignIn().then(signedIn => { if (signedIn) delete document.documentElement.dataset.signin })
// Mount once the shown language's dictionary is in (Chinese needs none), so text never flashes untranslated.
i18nReady.then(() => createApp(App).use(router).mount('#app'))
