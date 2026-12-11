import { onBeforeUnmount, onMounted } from 'vue'

/** Installed-app feel: no pinch zoom. touch-action alone does not reach WebKit's gesture events. */
export function useZoomLock() {
  const block = (event: Event) => event.preventDefault()
  const events = ['gesturestart', 'gesturechange', 'gestureend']
  let original: string | null = null

  onMounted(() => {
    if (!matchMedia('(display-mode: standalone)').matches) return
    const meta = document.querySelector<HTMLMetaElement>('meta[name="viewport"]')
    if (meta) {
      original = meta.content
      meta.content = `${meta.content}, maximum-scale=1, user-scalable=no`
    }
    events.forEach((name) => document.addEventListener(name, block, { passive: false }))
  })

  onBeforeUnmount(() => {
    const meta = document.querySelector<HTMLMetaElement>('meta[name="viewport"]')
    if (meta && original !== null) meta.content = original
    events.forEach((name) => document.removeEventListener(name, block))
  })
}
