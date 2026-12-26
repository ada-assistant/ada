import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import MissedNotificationPrompt from './MissedNotificationPrompt.vue'

const get = vi.fn()
const post = vi.fn()
vi.mock('@/api/client', () => ({
  api: { GET: (...args: unknown[]) => get(...args), POST: (...args: unknown[]) => post(...args) },
  call: (request: Promise<unknown>) => request,
}))

const LEFT_AT = Date.parse('2026-12-20T10:00:00Z')
const TARGET = '/scheduled-tasks/4/runs/12'
const row = (over: Record<string, unknown> = {}) => ({ id: 7, title: 'Morning weather', url: TARGET, created_at: '2026-12-20T11:00:00Z', ...over })

let visibility: DocumentVisibilityState
let wrapper: VueWrapper

async function setup(rows: unknown[] | Error = [row()], at = '/') {
  get.mockImplementation(() => (rows instanceof Error ? Promise.reject(rows) : Promise.resolve({ notifications: rows })))
  const page = { template: '<i />' }
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:path(.*)*', component: page }] })
  await router.push(at)
  wrapper = mount(MissedNotificationPrompt, { global: { plugins: [router], stubs: { Icon: true } } })
  await flushPromises()
  return router
}

async function turn(state: DocumentVisibilityState): Promise<void> {
  visibility = state
  document.dispatchEvent(new Event('visibilitychange'))
  await flushPromises()
}

const offer = () => wrapper.find('[role="status"]')
const button = (name: string) => wrapper.findAll('button').find((b) => b.text() === name || b.attributes('aria-label') === name)!

beforeEach(() => {
  visibility = 'visible'
  vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => visibility)
  localStorage.clear()
  localStorage.setItem('ada:left-at', String(LEFT_AT))
  get.mockReset()
  post.mockReset().mockResolvedValue(undefined)
})
afterEach(() => {
  wrapper.unmount()
  vi.restoreAllMocks()
})

describe('MissedNotificationPrompt', () => {
  it('offers what arrived while the app was away, without going there', async () => {
    const router = await setup()
    expect(offer().text()).toContain('Morning weather')
    expect(router.currentRoute.value.path).toBe('/')
    expect(get).toHaveBeenCalledWith('/api/web/notifications', { params: { query: { unread: true } } })
  })

  it.each([
    ['older than the departure', row({ created_at: '2026-12-20T09:00:00Z' }), '/'],
    ['without a page', row({ url: null }), '/'],
    ['pointing outside the app', row({ url: 'https://evil.test/' }), '/'],
    ['already on screen', row(), TARGET],
  ])('ignores a notification %s', async (_, notification, at) => {
    await setup([notification], at)
    expect(offer().exists()).toBe(false)
  })

  it('asks nothing before the app was ever left', async () => {
    localStorage.clear()
    await setup()
    expect(get).not.toHaveBeenCalled()
    expect(offer().exists()).toBe(false)
  })

  it('opens the page and marks the notification read', async () => {
    const router = await setup()
    await button('inbox.missed.open').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe(TARGET)
    expect(post).toHaveBeenCalledWith('/api/web/notifications/{id}/read', { params: { path: { id: '7' } } })
    expect(offer().exists()).toBe(false)
  })

  it('closes without marking it read', async () => {
    await setup()
    await button('common.close').trigger('click')
    expect(offer().exists()).toBe(false)
    expect(post).not.toHaveBeenCalled()
  })

  it('goes away once the page is reached by another way', async () => {
    const router = await setup()
    await router.push(TARGET)
    await router.push('/')
    expect(offer().exists()).toBe(false)
  })

  it('notes when the app is left and looks again on the way back', async () => {
    await setup([])
    vi.spyOn(Date, 'now').mockReturnValue(LEFT_AT + 1000)
    await turn('hidden')
    expect(localStorage.getItem('ada:left-at')).toBe(String(LEFT_AT + 1000))

    get.mockResolvedValue({ notifications: [row()] })
    await turn('visible')
    expect(offer().exists()).toBe(true)

    await turn('hidden')
    expect(offer().exists()).toBe(false)
  })

  it('drops an answer that lands after the app was left again', async () => {
    let answer: (value: unknown) => void = () => undefined
    await setup([])
    get.mockReturnValue(new Promise((resolve) => (answer = resolve)))
    await turn('visible')
    await turn('hidden')
    answer({ notifications: [row({ created_at: '2999-01-01T00:00:00Z' })] })
    await flushPromises()
    expect(offer().exists()).toBe(false)
  })

  it('stays silent when the inbox cannot be read', async () => {
    await setup(new Error('offline'))
    expect(offer().exists()).toBe(false)
  })
})
