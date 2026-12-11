import { onBeforeUnmount, onMounted, watch, type Ref } from 'vue'
import { mercure } from './useMercure'
import { isConversationEvent } from '@/lib/events'

const DEBOUNCE_MS = 1000

/**
 * Marks a conversation read while it is open and visible.
 *
 * A frame is only worth a read mark if the tab was visible *when it arrived* (a frame seen while
 * visible has been seen); `turn_complete` flushes at once, since a debounced flush could land after
 * the next write. The send survives pagehide through sendBeacon.
 */
export function useReadMark(uuid: Ref<string | null>) {
  let timer: ReturnType<typeof setTimeout> | undefined
  let pending = false

  const url = () => `/api/web/conversations/${uuid.value}/read`

  function flush(): void {
    clearTimeout(timer)
    if (!pending || !uuid.value) return
    pending = false
    // an empty body, so it needs no content type (a bare URLSearchParams would go out as text/plain)
    if ('sendBeacon' in navigator && document.visibilityState === 'hidden') {
      if (navigator.sendBeacon(url())) return
      pending = true
      return
    }
    void fetch(url(), { method: 'POST', keepalive: true }).catch(() => {
      pending = true
    })
  }

  function schedule(immediate = false): void {
    if (document.visibilityState !== 'visible' || !uuid.value) return
    pending = true
    clearTimeout(timer)
    if (immediate) flush()
    else timer = setTimeout(flush, DEBOUNCE_MS)
  }

  const onVisibility = () => (document.visibilityState === 'hidden' ? flush() : schedule(false))

  let unsubscribe: (() => void) | undefined
  onMounted(() => {
    unsubscribe = mercure.subscribe((event) => {
      if (isConversationEvent(event)) schedule(event.type === 'turn_complete')
    })
    document.addEventListener('visibilitychange', onVisibility)
    window.addEventListener('pagehide', flush)
    schedule(false)
  })
  watch(uuid, () => schedule(false))
  onBeforeUnmount(() => {
    unsubscribe?.()
    document.removeEventListener('visibilitychange', onVisibility)
    window.removeEventListener('pagehide', flush)
    flush()
  })

  return { flush, schedule }
}
