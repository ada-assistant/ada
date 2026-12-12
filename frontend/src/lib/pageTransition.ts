import { nextTick } from 'vue'
import type { RouteLocationNormalized, Router } from 'vue-router'
import { useShell } from '@/composables/useShell'

// A slide between two levels of one branch, drawn by the View Transitions API on `#main-content` alone
// (never the root: iOS samples the status bar rows and rejects an animated element there).
// Only a navigation the app announced animates: the system back gesture already animates itself.
export type Direction = 'forward' | 'back'
type Intent = 'back' | 'none' | null

const GUARD_MS = 1000

let intent: Intent = null
let popping = false

// the next navigation goes up, whichever way the router ends up doing it (a push or a history back)
export function announceBack(): void {
  intent = 'back'
}

// the next navigation was already shown by the finger or the system: do not play it twice
export function announceSilent(): void {
  intent = 'none'
}

export function direction(to: Pick<RouteLocationNormalized, 'name' | 'meta'>, from: Pick<RouteLocationNormalized, 'name' | 'meta'>, wanted: Intent, pop: boolean): Direction | null {
  if (wanted === 'none') return null
  if (wanted === 'back') return 'back'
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
    if (way === null || !animable()) return
    return new Promise<void>((started) => {
      const html = document.documentElement
      html.dataset.nav = way
      // the router must not touch the DOM before the old state is captured: it resumes once the callback runs
      const transition = document.startViewTransition(() => {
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
      void transition.finished.finally(() => delete html.dataset.nav)
      setTimeout(started, GUARD_MS)
    })
  })

  router.afterEach(async () => {
    intent = null
    popping = false
    await nextTick()
    settle()
  })
  router.onError(settle)
}
