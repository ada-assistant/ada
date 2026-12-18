import { nextTick } from 'vue'
import type { RouteLocationRaw, Router } from 'vue-router'
import { announceBack, announceSwipe } from '@/lib/pageTransition'

// the page scrolls inside `PageBody`, not the window: vue-router's `scrollBehavior` never applies.
// A push or a replace starts at the top, a back/forward returns to where that history entry was left.
const HOLD_MS = 2000

const positions = new Map<number, number>()
let scroller: HTMLElement | null = null
let target: number | null = null
let observer: ResizeObserver | undefined
let timer: ReturnType<typeof setTimeout> | undefined
let popping = false
let keeping = false

// vue-router stamps every history entry with its position
const entry = (): number => (history.state?.position as number | undefined) ?? 0

// the next navigation changes the URL without changing the page (a state kept in the query): leave the scroll alone
export function keepScroll(): void {
  keeping = true
}

const interrupt = (): void => release()
let listened: HTMLElement | null = null

function unwatch(): void {
  observer?.disconnect()
  observer = undefined
  clearTimeout(timer)
  for (const event of ['wheel', 'touchstart', 'keydown'] as const) listened?.removeEventListener(event, interrupt)
  listened = null
}

function release(): void {
  unwatch()
  target = null
}

// the content above the target loads after the first paint (a skeleton, then the data) and the scroller itself
// may be replaced: keep aligning until the position is reached, the reader takes over, or time is up
function apply(): void {
  if (target === null || !scroller) return
  scroller.scrollTop = target
  if (target === 0 || scroller.scrollTop >= target - 1) {
    release()
    return
  }
  if (observer || typeof ResizeObserver === 'undefined') return
  listened = scroller
  observer = new ResizeObserver(apply)
  if (scroller.firstElementChild) observer.observe(scroller.firstElementChild)
  timer = setTimeout(release, HOLD_MS)
  for (const event of ['wheel', 'touchstart', 'keydown'] as const) scroller.addEventListener(event, interrupt, { passive: true })
}

// called by `PageBody`: the last one mounted is the page's scroller; returns what to call on unmount
export function registerScroller(el: HTMLElement): () => void {
  scroller = el
  const onScroll = (): void => {
    // while a restore is pending the browser clamps the position to a content still too short: not the reader's
    if (target === null) positions.set(entry(), el.scrollTop)
  }
  el.addEventListener('scroll', onScroll, { passive: true })
  if (target !== null) {
    unwatch()
    apply()
  }
  return () => {
    el.removeEventListener('scroll', onScroll)
    if (scroller === el) scroller = null
  }
}

export function installPageScroll(router: Router): void {
  router.options.history.listen((_to, _from, info) => {
    popping = info.type === 'pop'
  })
  router.afterEach(async (to, _from, failure) => {
    const pop = popping
    const keep = keeping
    popping = false
    keeping = false
    if (failure || to.hash !== '' || keep) return
    const here = entry()
    if (!pop) {
      for (const position of [...positions.keys()]) {
        if (history.state?.replaced ? position === here : position >= here) positions.delete(position)
      }
    }
    release()
    target = pop ? (positions.get(here) ?? 0) : 0
    // the new page renders on the next tick: applying now would scroll the one that is leaving
    await nextTick()
    apply()
    // no scroller to drive (the chat keeps its own): do not leave the target waiting for a later page
    if (target !== null && !observer) timer = setTimeout(release, HOLD_MS)
  })
}

// the way up of a page: when the previous entry is that very page, go back to it (it keeps its scroll)
// `swipe` is how far the finger already carried the page (px): the slide goes on from there
export function goUp(router: Router, to: RouteLocationRaw, { swipe }: { swipe?: number } = {}): Promise<unknown> {
  if (swipe === undefined) announceBack()
  else announceSwipe(swipe)
  if (history.state?.back === router.resolve(to).fullPath) return Promise.resolve(router.back())
  return router.push(to)
}
