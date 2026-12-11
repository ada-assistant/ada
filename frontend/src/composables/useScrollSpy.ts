import { onBeforeUnmount, onMounted, ref, type Ref } from 'vue'

/**
 * Tracks which section of a scrolling container is current: the last one whose top is within
 * `offset` px below the overlay header (the container's scroll-padding-top), or the last one once
 * the bottom is reached.
 */
export function useScrollSpy(container: Readonly<Ref<HTMLElement | null>>, ids: readonly string[], offset = 140) {
  const current = ref(ids[0] ?? '')
  let frame = 0

  // the page header overlays the container's top edge, which reserves it as scroll-padding-top
  const headerOffset = (el: HTMLElement): number => Number.parseFloat(getComputedStyle(el).scrollPaddingTop) || 0

  function update(): void {
    const el = container.value
    if (!el) return
    const top = el.getBoundingClientRect().top + headerOffset(el)
    let found = ids[0] ?? ''
    for (const id of ids) {
      const section = el.querySelector(`#${id}`)
      if (section && section.getBoundingClientRect().top - top < offset) found = id
    }
    if (el.scrollTop + el.clientHeight >= el.scrollHeight - 1 && el.scrollTop > 0) found = ids[ids.length - 1] ?? found
    current.value = found
  }

  const onScroll = () => {
    cancelAnimationFrame(frame)
    frame = requestAnimationFrame(update)
  }

  /** Smooth-scrolls a section just below the top edge. */
  function scrollTo(id: string, behavior: ScrollBehavior = 'smooth'): void {
    const el = container.value
    const section = el?.querySelector(`#${id}`)
    if (!el || !section) return
    const delta = section.getBoundingClientRect().top - el.getBoundingClientRect().top
    el.scrollTo({ top: el.scrollTop + delta - headerOffset(el) - 20, behavior })
    current.value = id
  }

  onMounted(() => {
    container.value?.addEventListener('scroll', onScroll, { passive: true })
    update()
  })
  onBeforeUnmount(() => {
    cancelAnimationFrame(frame)
    container.value?.removeEventListener('scroll', onScroll)
  })

  return { current, scrollTo, update }
}
