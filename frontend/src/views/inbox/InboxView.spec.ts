import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import Icon from '@/components/ui/Icon.vue'
import { mercure } from '@/composables/useMercure'
import { useInboxStore } from '@/stores/inbox'
import { useToastStore } from '@/stores/toasts'
import InboxView from './InboxView.vue'

const row = (id: number, over: Record<string, unknown> = {}) => ({
  id,
  kind: 'task_result',
  title: `Notification ${id}`,
  body: 'Short body',
  url: '/chat/abc#message-7',
  importance: 'medium',
  read: false,
  created_at: '2026-12-09T08:00:00+00:00',
  conversation_uuid: null,
  ...over,
})

let calls: Array<{ method: string; path: string; query: string }>
let pages: Array<{ notifications: unknown[]; has_more: boolean; unread: number }>
let failing: string | null
// a mounted view listens to the shared Mercure connection until it is unmounted
let mounted: Array<{ unmount: () => void }> = []

function stubFetch(): void {
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      const url = new URL(request.url)
      calls.push({ method: request.method, path: url.pathname, query: url.search })
      const fails = failing === `${request.method} ${url.pathname}`
      const payload = fails ? { detail: 'Nope' } : request.method === 'GET' ? (pages.shift() ?? { notifications: [], has_more: false, unread: 0 }) : null
      const response = new Response(payload === null ? null : JSON.stringify(payload), { status: fails ? 500 : payload === null ? 204 : 200, headers: { 'Content-Type': fails ? 'application/problem+json' : 'application/json' } })
      Object.defineProperty(response, 'url', { value: request.url })
      return response
    }),
  )
}

async function setup(path = '/notifications') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/notifications', name: 'notifications', component: InboxView },
      { path: '/chat/:uuid', name: 'chat', component: { template: '<i />' } },
    ],
  })
  await router.push(path)
  const wrapper = mount(InboxView, { global: { plugins: [router], stubs: { PageHeader: true } }, attachTo: document.body })
  mounted.push(wrapper)
  await flushPromises()
  return { wrapper, router }
}

const titles = (wrapper: Awaited<ReturnType<typeof setup>>['wrapper']) => wrapper.findAll('li > button').map((b) => b.text())

describe('InboxView', () => {
  beforeEach(() => {
    calls = []
    pages = []
    failing = null
    setActivePinia(createPinia())
    stubFetch()
  })
  afterEach(() => {
    mounted.forEach((wrapper) => wrapper.unmount())
    mounted = []
    vi.unstubAllGlobals()
    document.body.innerHTML = ''
  })

  it('marks a security alert with its own icon', async () => {
    pages = [{ notifications: [row(1, { kind: 'security', url: '/profile/security' })], has_more: false, unread: 1 }]
    const { wrapper } = await setup()

    expect(wrapper.findAllComponents(Icon).map((icon) => icon.props('name'))).toContain('lucide:shield-alert')
  })

  it('lists the notifications as text and seeds the counter', async () => {
    pages = [{ notifications: [row(2, { title: '<b>Briefing</b>', body: '<img src=x>' }), row(1, { read: true })], has_more: false, unread: 1 }]
    const { wrapper } = await setup()

    expect(titles(wrapper)).toHaveLength(2)
    expect(wrapper.text()).toContain('<b>Briefing</b>')
    expect(wrapper.text()).toContain('<img src=x>')
    expect(wrapper.find('li b').exists()).toBe(false)
    expect(wrapper.findAll('[data-unread]')).toHaveLength(1)
    expect(useInboxStore().unread).toBe(1)
  })

  it('shows an empty state, with the filter still at hand', async () => {
    const { wrapper } = await setup('/notifications?filter=all')

    expect(wrapper.text()).toContain('inbox.empty.title')
    expect(wrapper.text()).toContain('inbox.filter.unread')
  })

  it('starts on the unread ones, and lets the user ask for all of them', async () => {
    pages = [{ notifications: [], has_more: false, unread: 0 }, { notifications: [row(1, { read: true })], has_more: false, unread: 0 }]
    const { wrapper, router } = await setup()

    expect(calls.at(-1)).toMatchObject({ method: 'GET', path: '/api/web/notifications', query: '?unread=true' })
    expect(wrapper.text()).toContain('inbox.empty.unread')

    await wrapper.findAll('button').find((b) => b.text() === 'inbox.filter.all')!.trigger('click')
    await flushPromises()

    expect(router.currentRoute.value.query.filter).toBe('all')
    expect(calls.at(-1)).toMatchObject({ method: 'GET', path: '/api/web/notifications', query: '' })
    expect(titles(wrapper)).toHaveLength(1)
  })

  it('opens a notification: read at once, then the page it points at', async () => {
    pages = [{ notifications: [row(5)], has_more: false, unread: 1 }]
    const { wrapper, router } = await setup()

    await wrapper.find('li > button').trigger('click')
    expect(useInboxStore().unread).toBe(0)
    expect(wrapper.findAll('[data-unread]')).toHaveLength(0)
    await flushPromises()

    expect(calls).toContainEqual({ method: 'POST', path: '/api/web/notifications/5/read', query: '' })
    expect(router.currentRoute.value.fullPath).toBe('/chat/abc#message-7')
  })

  it.each(['https://evil.example/x', '//evil.example', null])('marks read but stays put when the target is %s', async (url) => {
    pages = [{ notifications: [row(5, { url })], has_more: false, unread: 1 }]
    const { wrapper, router } = await setup()

    await wrapper.find('li > button').trigger('click')
    await flushPromises()

    expect(calls).toContainEqual({ method: 'POST', path: '/api/web/notifications/5/read', query: '' })
    expect(router.currentRoute.value.fullPath).toBe('/notifications')
  })

  it('puts the unread mark back when the server refuses', async () => {
    pages = [{ notifications: [row(5, { url: null })], has_more: false, unread: 1 }]
    failing = 'POST /api/web/notifications/5/read'
    const { wrapper } = await setup()

    await wrapper.find('li > button').trigger('click')
    await flushPromises()

    expect(wrapper.findAll('[data-unread]')).toHaveLength(1)
    expect(useInboxStore().unread).toBe(1)
    expect(useToastStore().items).toHaveLength(1)
  })

  it('marks everything read', async () => {
    pages = [{ notifications: [row(2), row(1)], has_more: false, unread: 2 }]
    const { wrapper } = await setup()

    await wrapper.findAll('button').find((b) => b.text() === 'inbox.read_all')!.trigger('click')
    await flushPromises()

    expect(calls).toContainEqual({ method: 'POST', path: '/api/web/notifications/read-all', query: '' })
    expect(wrapper.findAll('[data-unread]')).toHaveLength(0)
    expect(useInboxStore().unread).toBe(0)
    expect(wrapper.findAll('button').some((b) => b.text() === 'inbox.read_all')).toBe(false)
  })

  it('deletes a notification from its menu', async () => {
    pages = [{ notifications: [row(2), row(1, { read: true })], has_more: false, unread: 1 }]
    const { wrapper } = await setup()

    await wrapper.findAll('button').find((b) => b.text() === 'common.delete')!.trigger('click')
    await flushPromises()

    expect(calls).toContainEqual({ method: 'DELETE', path: '/api/web/notifications/2', query: '' })
    expect(titles(wrapper)).toHaveLength(1)
    expect(useInboxStore().unread).toBe(0)
  })

  it('loads the next page from the last row shown', async () => {
    pages = [{ notifications: [row(9), row(8)], has_more: true, unread: 3 }, { notifications: [row(7)], has_more: false, unread: 3 }]
    const { wrapper } = await setup('/notifications?filter=all')

    await wrapper.findAll('button').find((b) => b.text() === 'inbox.load_more')!.trigger('click')
    await flushPromises()

    expect(calls.at(-1)).toMatchObject({ method: 'GET', query: '?before=8' })
    expect(titles(wrapper)).toHaveLength(3)
    expect(wrapper.text()).not.toContain('inbox.load_more')
  })

  it('reloads when a notification event lands, and stops listening once left', async () => {
    pages = [{ notifications: [row(1)], has_more: false, unread: 1 }, { notifications: [row(2), row(1)], has_more: false, unread: 2 }]
    const { wrapper } = await setup()
    const listeners = (mercure as unknown as { listeners: Set<(event: unknown) => void> }).listeners

    listeners.forEach((listener) => listener({ type: 'notification', unread: 2 }))
    await flushPromises()
    expect(titles(wrapper)).toHaveLength(2)

    const before = calls.length
    mounted.pop()!.unmount()
    listeners.forEach((listener) => listener({ type: 'notification', unread: 3 }))
    await flushPromises()
    expect(calls).toHaveLength(before)
  })
})
