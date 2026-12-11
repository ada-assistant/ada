import { onBeforeUnmount, onMounted, type Ref } from 'vue'
import { useShell } from './useShell'

// feeds the page header (scroll edge): one write per frame, reset when the scroller goes away
export function useScrollEdge(el: Ref<HTMLElement | null>): void {
  const shell = useShell()
  let frame = 0
  const read = (): void => {
    frame = 0
    shell.scrollTop.value = el.value?.scrollTop ?? 0
  }
  const onScroll = (): void => {
    if (!frame) frame = requestAnimationFrame(read)
  }
  onMounted(() => {
    shell.scrollTop.value = 0
    el.value?.addEventListener('scroll', onScroll, { passive: true })
  })
  onBeforeUnmount(() => {
    el.value?.removeEventListener('scroll', onScroll)
    if (frame) cancelAnimationFrame(frame)
    shell.scrollTop.value = 0
  })
}
