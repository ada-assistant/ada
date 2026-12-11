import { registerSW } from 'virtual:pwa-register'
import { ref } from 'vue'
import { log } from '@/lib/log'

// iOS rarely re-checks the worker on its own: look for a new build when the app comes back after this long
const STALE_AFTER_MS = 60_000

// module-level: the registration happens once in main.ts, the prompt that shows it lives elsewhere in the tree
const available = ref(false)
let activate: () => Promise<void> = async () => undefined

export function useUpdatePrompt() {
  return {
    available,
    reload: () => activate(),
    dismiss: () => {
      available.value = false
    },
  }
}

export function useSwUpdate(): void {
  if (!import.meta.env.PROD) return

  const updateServiceWorker = registerSW({
    immediate: true,
    onRegisterError(error: unknown) {
      log.warn('The service worker could not be registered', {}, error)
    },
    onNeedRefresh() {
      activate = () => updateServiceWorker(true)
      available.value = true
    },
    onRegisteredSW(_url, registration) {
      if (!registration) return
      let hiddenAt = 0
      document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') {
          hiddenAt = Date.now()
        } else if (hiddenAt > 0 && Date.now() - hiddenAt >= STALE_AFTER_MS) {
          void registration.update().catch((error: unknown) => log.info('Checking for a new service worker failed', { error: String(error) }))
        }
      })
    },
  })
}
