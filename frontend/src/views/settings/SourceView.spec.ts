import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { setLocale } from '@/composables/useTrans'
import SourceView from './SourceView.vue'

const json = (body: unknown, url: string, status = 200) => {
  const response = new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
  Object.defineProperty(response, 'url', { value: url })
  return response
}

const okSync = { status: 'ok', checked_at: new Date(Date.now() - 3 * 3600_000).toISOString(), error: null, item_count: 12 }
const calendar = (extra: Record<string, unknown> = {}, sync: Record<string, unknown> = okSync) => ({
  calendar: { id: 3, label: 'Work', url_host: 'calendar.google.com', sync, created_at: '2029-11-20T10:00:00+00:00' },
  events: [
    { title: 'Standup', start: '2030-01-07T09:00:00+00:00', end: '2030-01-07T09:15:00+00:00', all_day: false },
    { title: 'Holiday', start: '2030-01-08T00:00:00+00:00', end: null, all_day: true },
  ],
  upcoming_count: 12,
  url_tail: '…/basic.ics',
  used_by: [{ id: 4, title: 'Morning brief' }],
  ...extra,
})
const feed = (extra: Record<string, unknown> = {}) => ({
  feed: { id: 9, label: 'Le Monde', url: 'https://lemonde.fr/rss/une.xml', sync: { ...okSync, item_count: 20 }, created_at: '2029-11-20T10:00:00+00:00' },
  entries: Array.from({ length: 7 }, (_, i) => ({ title: `Entry ${i + 1}`, link: 'https://lemonde.fr/x', published: new Date(Date.now() - i * 3600_000).toISOString() })),
  used_by: [],
  ...extra,
})

async function setup(path: string, body: unknown) {
  const calls: string[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      calls.push(`${request.method} ${new URL(request.url).pathname}`)
      return Promise.resolve(json(body, request.url))
    }),
  )
  const page = { template: '<i />' }
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/settings/customize', name: 'customize', component: page },
      { path: '/settings/calendars/:id', name: 'calendar', component: SourceView },
      { path: '/settings/calendars/:id/edit', name: 'calendar-edit', component: page },
      { path: '/settings/feeds/:id', name: 'feed', component: SourceView },
      { path: '/settings/feeds/:id/edit', name: 'feed-edit', component: page },
      { path: '/scheduled-tasks/:id', name: 'scheduled-task', component: page },
    ],
  })
  await router.push(path)
  const wrapper = mount(SourceView, { global: { plugins: [router], stubs: { PageHeader: true } } })
  await flushPromises()
  return { wrapper, calls }
}

describe('SourceView', () => {
  beforeAll(() => setLocale('en'))
  beforeEach(() => setActivePinia(createPinia()))
  afterEach(() => vi.unstubAllGlobals())

  it('shows an up-to-date calendar: its week, its secret link tail and the tasks using it', async () => {
    const { wrapper } = await setup('/settings/calendars/3', calendar())
    const text = wrapper.text()
    expect(text).toContain('Work')
    expect(text).toContain('calendar.google.com')
    expect(text).toContain('Up to date')
    expect(text).toContain('Synced 3 hours ago')
    expect(text).toContain('This week · 2')
    expect(text).toContain('Standup')
    expect(text).toContain('All day')
    expect(wrapper.find('code').text()).toBe('…/basic.ics')
    expect(text).toContain('Secret address: it is never shown in full.')
    expect(wrapper.find('a[href="/scheduled-tasks/4"]').text()).toBe('Morning brief')
    expect(text).toContain('Read-only')
    expect(text).toContain('Upcoming events')
  })

  it('hides the link tail when the API has none, and the "used by" panel when nothing reads the source', async () => {
    const { wrapper } = await setup('/settings/calendars/3', calendar({ url_tail: null, used_by: [] }))
    expect(wrapper.find('code').exists()).toBe(false)
    expect(wrapper.text()).toContain('Secret address')
    expect(wrapper.text()).not.toContain('Used by')
  })

  it('shows an unreachable calendar with the reason, an empty box and a way to replace the link', async () => {
    const failing = { status: 'error', checked_at: new Date(Date.now() - 3600_000).toISOString(), error: 'HTTP 404', item_count: null }
    const { wrapper } = await setup('/settings/calendars/3', calendar({ events: [] }, failing))
    const text = wrapper.text()
    expect(text).toContain('Unreachable')
    expect(text).toContain('Last tried 1 hour ago — the link returns an error 404.')
    expect(text).toContain('Ada cannot read anything from this calendar right now.')
    expect(text).not.toContain('Refresh')
    expect(wrapper.find('a[href="/settings/calendars/3/edit"]').exists()).toBe(true)
  })

  it('shows a feed with its full URL and only its five latest entries', async () => {
    const { wrapper } = await setup('/settings/feeds/9', feed())
    expect(wrapper.find('code').text()).toBe('https://lemonde.fr/rss/une.xml')
    expect(wrapper.text()).toContain('Entries read')
    expect(wrapper.text()).toContain('Entry 5')
    expect(wrapper.text()).not.toContain('Entry 6')
    expect(wrapper.text()).not.toContain('Secret address')
  })

  it('refreshes through the API and shows the answer', async () => {
    const { wrapper, calls } = await setup('/settings/calendars/3', calendar())
    await wrapper.findAll('button').find((b) => b.text().includes('Refresh'))!.trigger('click')
    await flushPromises()
    expect(calls).toContain('POST /api/web/calendars/3/refresh')
  })

  it('refreshes a feed through its own route', async () => {
    const { wrapper, calls } = await setup('/settings/feeds/9', feed())
    await wrapper.findAll('button').find((b) => b.text().includes('Refresh'))!.trigger('click')
    await flushPromises()
    expect(calls).toContain('POST /api/web/feeds/9/refresh')
  })
})
