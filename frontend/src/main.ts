import { createPinia } from 'pinia'
import { createApp } from 'vue'
import { setUnauthenticatedHandler } from '@/api/client'
import { installDownloads } from '@/lib/downloads'
import { installErrorReporting } from '@/lib/errorReporting'
import { installHaptics } from '@/lib/haptics'
import { useSwUpdate } from '@/composables/useSwUpdate'
import { setLocale } from '@/composables/useTrans'
import { loadIcons } from '@/lib/icons'
import { installPageScroll } from '@/lib/pageScroll'
import { installPageTransition } from '@/lib/pageTransition'
import { log, setLogSession } from '@/lib/log'
import { useAuthStore } from '@/stores/auth'
import { useThemeStore } from '@/stores/theme'
import App from './App.vue'
import { router } from './router'
import './styles/app.css'

const pinia = createPinia()
const app = createApp(App).use(pinia).use(router)

installErrorReporting(app, router)
installPageScroll(router)
installPageTransition(router)

const auth = useAuthStore(pinia)
setLogSession(() => auth.session !== null)
setUnauthenticatedHandler(() => {
  auth.clear()
  void router.push({ name: 'login', query: { redirect: router.currentRoute.value.fullPath } })
})

useThemeStore(pinia).init()
loadIcons()
installHaptics()
installDownloads()

// the browser's language until /me says otherwise, so signed-out pages are translated too
void setLocale(null)
  // a catalogue that did not load still leaves a usable app (keys instead of words), unlike a blank page
  .catch((error: unknown) => log.error('The locale catalogue could not be loaded; starting without it', {}, error))
  .then(() => {
    app.mount('#app')
    useSwUpdate()
  })
