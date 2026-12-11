import { onBeforeUnmount, ref } from 'vue'

/** Follows a CSS media query; `fallback` is the answer where matchMedia does not exist. */
export function useMediaQuery(query: string, fallback = true) {
  const list = typeof matchMedia === 'function' ? matchMedia(query) : null
  const matches = ref(list ? list.matches : fallback)
  const update = (e: MediaQueryListEvent) => (matches.value = e.matches)
  list?.addEventListener('change', update)
  onBeforeUnmount(() => list?.removeEventListener('change', update))
  return matches
}
