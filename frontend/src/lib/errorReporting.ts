import type { App } from 'vue'
import { isNavigationFailure, NavigationFailureType, type Router } from 'vue-router'
import { ApiError } from '@/api/client'
import { crumb, log, setLogLocation, startLogFlush } from '@/lib/log'

// a stale deploy: the page still asks for a chunk the new build no longer ships
const STALE_CHUNK = /Failed to fetch dynamically imported module|Importing a module script failed|error loading dynamically imported module/i

// what fetch() rejects with when the network is gone, in Chromium, WebKit and Firefox
const NETWORK_FAILURE = /^(Failed to fetch|Load failed|NetworkError when attempting to fetch resource\.?)$/

// the browser's own noise: harmless, and no frame of ours to fix
const IGNORED = /ResizeObserver loop|^Script error\.?$/

function onWindowError(event: ErrorEvent): void {
  if (IGNORED.test(event.message)) return
  // a failed <img>/<script> load fires on its element and carries no error object
  if (event.error === undefined && event.message === '') return
  log.error('Uncaught error', { source: 'window', file: event.filename ? event.filename.split('/').pop() : undefined, line: event.lineno }, event.error ?? event.message)
}

// an answer of the API nobody caught is never a crash: a 5xx was already reported by the API middleware, with
// its route, and a 401 is the session ending, which the client is already acting on
function onApiError(error: ApiError): void {
  if (error.status < 500 && error.status !== 401) log.warn('Unhandled API error', { status: error.status, code: error.code })
}

function onRejection(event: PromiseRejectionEvent): void {
  const reason: unknown = event.reason
  if (reason instanceof ApiError) {
    onApiError(reason)
    return
  }
  if (reason instanceof Error && STALE_CHUNK.test(reason.message)) {
    log.warn('A lazy chunk failed to load; the SPA is probably older than the deploy', {}, reason)
    return
  }
  // the API middleware already said which call could not reach the server
  if (reason instanceof TypeError && NETWORK_FAILURE.test(reason.message)) {
    crumb('a request failed for want of a network and nothing caught it')
    return
  }
  log.error('Unhandled promise rejection', { source: 'promise' }, reason)
}

/** Wires the global handlers once, at start: Vue, the window, the router and the page lifecycle. */
export function installErrorReporting(app: App, router: Router): void {
  setLogLocation(() => {
    const { name, path } = router.currentRoute.value
    return { route: typeof name === 'string' ? name : undefined, path }
  })

  app.config.errorHandler = (error, instance, info) => {
    // thrown from a component's own async hook, it comes here instead of the rejection handler
    if (error instanceof ApiError) {
      onApiError(error)
      return
    }
    log.error('Vue error', { source: 'vue', info, component: instance?.$options.name }, error)
  }
  window.addEventListener('error', onWindowError)
  window.addEventListener('unhandledrejection', onRejection)
  // vite fires this when the preload of a dynamic import fails (same cause as above, seen earlier)
  window.addEventListener('vite:preloadError', (event) => {
    log.warn('A lazy chunk failed to preload; the SPA is probably older than the deploy', {}, (event as Event & { payload?: unknown }).payload)
  })

  router.onError((error, to) => {
    log.error('Navigation failed', { source: 'router', to: to.path }, error)
  })
  router.afterEach((to, _from, failure) => {
    // a duplicate (the link of the current page) or a navigation superseded by another is not a failure; a guard saying no is
    if (isNavigationFailure(failure, NavigationFailureType.aborted)) crumb(`navigation to ${to.path} was aborted`)
    else if (!failure) crumb(`route ${String(to.name ?? to.path)}`)
  })

  startLogFlush()
}
