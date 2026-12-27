import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { ApiError } from '@/api/client'
import { installErrorReporting } from './errorReporting'
import { flush, resetLog } from './log'

const fetchMock = vi.fn()
const captured = vi.fn()

// errors go to the SDK (a lazy chunk, replaced here), warnings to the API's log
vi.mock('./sentry', () => ({ capture: (entry: unknown) => captured(entry) }))

interface Reported {
  level: string
  message: string
  context: Record<string, string>
  route?: string
  breadcrumbs: string[]
}

async function sent(): Promise<Reported[]> {
  await vi.dynamicImportSettled()
  flush()
  const sdk = captured.mock.calls.map(([entry]) => {
    const e = entry as { text: string; context: Record<string, string>; route?: string; breadcrumbs: Array<{ text: string }> }
    return { level: 'error', message: e.text, context: e.context, route: e.route, breadcrumbs: e.breadcrumbs.map((c) => c.text) }
  })
  const relayed = fetchMock.mock.calls.flatMap(([, init]) => (JSON.parse((init as RequestInit).body as string) as { entries: Reported[] }).entries)
  return [...sdk, ...relayed]
}

function rejection(reason: unknown): Event {
  return Object.assign(new Event('unhandledrejection'), { reason })
}

const Empty = defineComponent({ render: () => h('div') })
const Broken = defineComponent({
  name: 'BrokenWidget',
  setup() {
    throw new Error('render failed')
  },
})

async function install(root = Empty) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', name: 'new', component: Empty }, { path: '/memory', name: 'memory', component: Empty }] })
  const app = createApp(root).use(router)
  installErrorReporting(app, router)
  await router.push('/')
  await router.isReady()
  return { app, router }
}

beforeEach(() => {
  resetLog()
  captured.mockReset()
  fetchMock.mockReset().mockResolvedValue(new Response(null, { status: 204 }))
  vi.stubGlobal('fetch', fetchMock)
  vi.spyOn(console, 'warn').mockImplementation(() => undefined)
  vi.spyOn(console, 'error').mockImplementation(() => undefined)
})
afterEach(() => {
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

describe('error reporting', () => {
  it('reports an error thrown while rendering a component, with its name and route', async () => {
    const { app } = await install(Broken)
    app.mount(document.createElement('div'))

    const [entry] = await sent()
    expect(entry).toMatchObject({ level: 'error', route: 'new' })
    expect(entry.context.source).toBe('vue')
    expect(entry.message).toContain('Vue error')
    expect(entry.message).toContain('render failed')
    expect(entry.context.component).toBe('BrokenWidget')
  })

  it('reports an uncaught window error, but not the browser\'s own noise', async () => {
    await install()

    window.dispatchEvent(new ErrorEvent('error', { message: 'x is not a function', error: new TypeError('x is not a function') }))
    window.dispatchEvent(new ErrorEvent('error', { message: 'ResizeObserver loop completed with undelivered notifications.' }))
    window.dispatchEvent(new ErrorEvent('error', { message: 'Script error.' }))

    expect((await sent()).map((e) => e.message)).toEqual(['Uncaught error: TypeError: x is not a function'])
  })

  it('reports an unhandled rejection as an error', async () => {
    await install()

    window.dispatchEvent(rejection(new Error('nobody caught me')))

    expect((await sent())[0]).toMatchObject({ level: 'error', message: 'Unhandled promise rejection: Error: nobody caught me' })
  })

  it('leaves a 5xx to the api middleware, and warns about an unhandled 4xx', async () => {
    await install()

    window.dispatchEvent(rejection(new ApiError(500, { code: 'server_error' })))
    window.dispatchEvent(rejection(new ApiError(409, { code: 'turn_in_progress' })))

    const entries = await sent()
    expect(entries).toHaveLength(1)
    expect(entries[0]).toMatchObject({ level: 'warning', message: 'Unhandled API error', context: { status: '409', code: 'turn_in_progress' } })
  })

  it('does not call a lost network a bug: the api middleware has reported the call', async () => {
    await install()

    for (const message of ['Failed to fetch', 'Load failed', 'NetworkError when attempting to fetch resource.']) {
      window.dispatchEvent(rejection(new TypeError(message)))
    }
    expect(await sent()).toEqual([])

    window.dispatchEvent(rejection(new Error('later')))
    expect((await sent())[0].breadcrumbs).toContain('a request failed for want of a network and nothing caught it')
  })

  it('names a stale deploy instead of calling it a bug', async () => {
    await install()

    window.dispatchEvent(rejection(new TypeError('Failed to fetch dynamically imported module: /app/Memory-abc.js')))

    expect((await sent())[0]).toMatchObject({ level: 'warning' })
    expect((await sent())[0].message).toContain('older than the deploy')
  })

  it('keeps the route trail for the next report', async () => {
    const { router } = await install()
    await router.push('/memory')

    window.dispatchEvent(rejection(new Error('later')))

    expect((await sent())[0].breadcrumbs).toContain('route memory')
  })

  it('treats an API answer thrown inside a component like one nobody caught', async () => {
    const { app } = await install()

    app.config.errorHandler?.(new ApiError(401, { title: 'Unauthorized' }), null, 'setup function')
    app.config.errorHandler?.(new ApiError(500, { code: 'server_error' }), null, 'setup function')
    app.config.errorHandler?.(new ApiError(404, { code: 'not_found' }), null, 'setup function')

    const entries = await sent()
    expect(entries).toHaveLength(1)
    expect(entries[0]).toMatchObject({ level: 'warning', message: 'Unhandled API error', context: { status: '404', code: 'not_found' } })
  })

  it('says nothing of a session that ended', async () => {
    await install()

    window.dispatchEvent(rejection(new ApiError(401, { title: 'Unauthorized' })))

    expect(await sent()).toEqual([])
  })
})
