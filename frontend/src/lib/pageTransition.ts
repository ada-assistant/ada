import { nextTick } from 'vue'
import type { RouteLocationNormalized, Router } from 'vue-router'
import { useShell } from '@/composables/useShell'

// A slide between two levels of one branch, drawn by the View Transitions API on `#main-content` alone
// (never the root: iOS samples the status bar rows and rejects an animated element there).
// Only a navigation the app announced animates. The edge swipe is announced too: the page follows the finger, then the
// transition takes over from where it was let go (a standalone iOS app has no system gesture of its own to show the way back).
export type Direction = 'forward' | 'back'
type Intent = 'back' | 'swipe' | null

const GUARD_MS = 1000

let intent: Intent = null
let swipeOffset = 0
let popping = false

// the next navigation goes up, whichever way the router ends up doing it (a push or a history back)
export function announceBack(): void {
  intent = 'back'
}

// the next navigation goes up, and the page already sits `offset` px to the right under the finger
export function announceSwipe(offset: number): void {
  intent = 'swipe'
  swipeOffset = Math.max(0, Math.round(offset))
}

// the page that followed the finger is put back by the router's own render, or by this when nothing animates
function releaseSwipe(): void {
  const main = document.getElementById('main-content')
  if (!main) return
  main.classList.remove('page-swiping', 'page-settling')
  main.style.transform = ''
}

export function direction(to: Pick<RouteLocationNormalized, 'name' | 'meta'>, from: Pick<RouteLocationNormalized, 'name' | 'meta'>, wanted: Intent, pop: boolean): Direction | null {
  if (wanted === 'back' || wanted === 'swipe') return 'back'
  if (pop || to.name === from.name) return null
  const [next, last] = [to.meta.depth ?? 0, from.meta.depth ?? 0]
  return next === last ? null : next > last ? 'forward' : 'back'
}

function animable(): boolean {
  return (
    typeof document.startViewTransition === 'function' &&
    matchMedia('(pointer: coarse)').matches &&
    !matchMedia('(prefers-reduced-motion: reduce)').matches &&
    document.visibilityState === 'visible' &&
    !useShell().drawerOpen.value &&
    document.querySelector('dialog[open]') === null
  )
}

export function installPageTransition(router: Router): void {
  let rendered: (() => void) | null = null
  const settle = (): void => {
    rendered?.()
    rendered = null
  }

  router.options.history.listen((_to, _from, info) => {
    popping = info.type === 'pop'
  })

  router.beforeResolve((to, from) => {
    const way = direction(to, from, intent, popping)
    if (way === null || !animable()) {
      releaseSwipe()
      return
    }
    const swiped = intent === 'swipe'
    return new Promise<void>((started) => {
      const html = document.documentElement
      html.dataset.nav = swiped ? 'swipe' : way
      if (swiped) html.style.setProperty('--swipe-x', `${swipeOffset}px`)
      // the router must not touch the DOM before the old state is captured: it resumes once the callback runs
      const transition = document.startViewTransition(() => {
        // the old state is captured with the page where the finger left it
        releaseSwipe()
        started()
        return new Promise<void>((resolve) => {
          // a promise nobody resolves would freeze the screen
          const timer = setTimeout(resolve, GUARD_MS)
          rendered = () => {
            clearTimeout(timer)
            resolve()
          }
        })
      })
      void transition.finished.finally(() => {
        delete html.dataset.nav
        html.style.removeProperty('--swipe-x')
      })
      setTimeout(started, GUARD_MS)
    })
  })

  router.afterEach(async () => {
    intent = null
    popping = false
    releaseSwipe()
    await nextTick()
    settle()
  })
  router.onError(settle)
}
