import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useToastStore } from '@/stores/toasts'
import CustomizeView from './CustomizeView.vue'

const ok = { status: 'ok', checked_at: '2030-01-01T10:00:00+00:00', error: null, item_count: 12 }
const calendars = [
  { id: 1, label: 'Work', url_host: 'calendar.google.com', sync: ok },
  { id: 2, label: 'Home', url_host: 'icloud.com', sync: { status: 'error', checked_at: '2030-01-01T09:00:00+00:00', error: 'HTTP 404', item_count: null } },
]
const connectors = [
  { id: 3, label: 'Cookbook', url_host: 'cookbook.example.test', connection: 'connected', sync: ok },
  { id: 4, label: 'Nuxt', url_host: 'ui.nuxt.com', connection: 'disconnected', sync: { status: 'unknown', checked_at: null, error: null, item_count: null } },
]
const feeds = [{ id: 7, label: 'Le Monde', url: 'https://lemonde.fr/rss/une.xml', sync: { status: 'unknown', checked_at: null, error: null, item_count: null } }]

const json = (body: unknown, url: string) => {
  const response = new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })
  Object.defineProperty(response, 'url', { value: url })
  return response
}

async function setup(path: string, data: { calendars: unknown[]; feeds: unknown[]; connectors?: unknown[] } = { calendars, feeds, connectors }) {
  const calls: string[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      const pathname = new URL(request.url).pathname
      calls.push(`${request.method} ${pathname}`)
      if (request.method === 'POST') return Promise.resolve(json({}, request.url))
      if (pathname.endsWith('/connectors')) return Promise.resolve(json({ connectors: data.connectors ?? [] }, request.url))
      return Promise.resolve(json(pathname.endsWith('/feeds') ? { feeds: data.feeds } : { calendars: data.calendars }, request.url))
    }),
  )
  const page = { template: '<i />' }
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/settings/customize', name: 'customize', component: CustomizeView },
      { path: '/settings/calendars/new', name: 'calendar-new', component: page },
      { path: '/settings/calendars/:id', name: 'calendar', component: page },
      { path: '/settings/feeds/:id', name: 'feed', component: page },
      { path: '/settings/calendars/:id/edit', name: 'calendar-edit', component: page },
      { path: '/settings/feeds/new', name: 'feed-new', component: page },
      { path: '/settings/connectors/new', name: 'connector-new', component: page },
      { path: '/settings/connectors/:id', name: 'connector', component: page },
      { path: '/settings/connectors/:id/edit', name: 'connector-edit', component: page },
      { path: '/settings/feeds/:id/edit', name: 'feed-edit', component: page },
    ],
  })
  await router.push(path)
  const wrapper = mount(CustomizeView, { global: { plugins: [router], stubs: { PageHeader: true } } })
  await flushPromises()
  return { wrapper, router, calls }
}

describe('CustomizeView', () => {
  beforeEach(() => setActivePinia(createPinia()))
  afterEach(() => vi.unstubAllGlobals())

  it('opens on the calendars, each card showing its host and linking to its detail', async () => {
    const { wrapper } = await setup('/settings/customize')
    expect(wrapper.text()).toContain('Work')
    expect(wrapper.text()).toContain('calendar.google.com')
    expect(wrapper.text()).not.toContain('Le Monde')
    expect(wrapper.find('a[href="/settings/calendars/1"]').exists()).toBe(true)
  })

  it('reads the tab from the URL: ?tab=feeds shows the feeds without their scheme', async () => {
    const { wrapper } = await setup('/settings/customize?tab=feeds')
    expect(wrapper.text()).toContain('Le Monde')
    expect(wrapper.text()).toContain('lemonde.fr/rss/une.xml')
    expect(wrapper.text()).not.toContain('https://lemonde.fr')
    expect(wrapper.find('a[href="/settings/feeds/7"]').exists()).toBe(true)
  })

  it('counts the tabs and switches through the URL', async () => {
    const { wrapper, router } = await setup('/settings/customize')
    const tabs = wrapper.findAll('[role="tab"]')
    expect(tabs.map((b) => b.attributes('aria-selected'))).toEqual(['true', 'false', 'false'])

    await tabs[1].trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.tab).toBe('feeds')
    expect(wrapper.text()).toContain('Le Monde')
  })

  it('filters the current tab with the search field', async () => {
    const { wrapper } = await setup('/settings/customize')
    // one way to add, and it stays while searching
    const addLinks = () => wrapper.findAll('a[href="/settings/calendars/new"]').length
    expect(addLinks()).toBe(1)

    await wrapper.find('[data-search-open]').trigger('click')
    await wrapper.find('input').setValue('icloud')
    expect(wrapper.text()).toContain('Home')
    expect(wrapper.text()).not.toContain('Work')
    expect(addLinks()).toBe(1)
  })

  it('keeps the tabs on an empty tab, with its empty state and no search', async () => {
    const { wrapper } = await setup('/settings/customize?tab=feeds', { calendars, feeds: [], connectors })
    expect(wrapper.text()).toContain('feed.empty.title')
    expect(wrapper.findAll('[role="tab"]')).toHaveLength(3)
    expect(wrapper.find('[data-search-open]').exists()).toBe(false)
  })

  it('shows each source\'s sync state, its item count and when it was checked', async () => {
    const { wrapper } = await setup('/settings/customize')
    const [work, home] = wrapper.findAll('[data-resource-card]')
    expect(work.text()).toContain('source.up_to_date')
    expect(work.text()).toContain('source.items_calendar')
    expect(home.text()).toContain('source.error')
    // an errored source has no count to show
    expect(home.text()).not.toContain('source.items_calendar')
  })

  it('shows a source that was never read as pending, with no count', async () => {
    const { wrapper } = await setup('/settings/customize?tab=feeds')
    expect(wrapper.text()).toContain('source.pending')
    expect(wrapper.text()).not.toContain('source.items_feed')
  })

  it('refreshes a source from its menu and reloads the list', async () => {
    const { wrapper, calls } = await setup('/settings/customize')
    await wrapper.find('button[aria-haspopup]').trigger('click')
    await flushPromises()
    const item = wrapper.findAll('button').find((b) => b.text().includes('source.refresh'))!
    await item.trigger('click')
    await flushPromises()
    expect(calls).toContain('POST /api/web/calendars/1/refresh')
    expect(calls.filter((c) => c === 'GET /api/web/calendars')).toHaveLength(2)
  })

  it('lists the connectors on their tab, each linking to its page', async () => {
    const { wrapper } = await setup('/settings/customize?tab=connectors')
    expect(wrapper.text()).toContain('Cookbook')
    expect(wrapper.text()).toContain('cookbook.example.test')
    expect(wrapper.text()).not.toContain('Work')
    expect(wrapper.find('a[href="/settings/connectors/3"]').exists()).toBe(true)
    expect(wrapper.find('a[href="/settings/connectors/new"]').exists()).toBe(true)
  })

  it('tells a connector that must sign in apart from one that is ready, and counts its tools', async () => {
    const { wrapper } = await setup('/settings/customize?tab=connectors')
    const [cookbook, nuxt] = wrapper.findAll('[data-resource-card]')
    expect(cookbook.text()).toContain('connector.status.ready')
    expect(cookbook.text()).toContain('connector.tools_count')
    expect(nuxt.text()).toContain('connector.status.needs_sign_in')
    expect(nuxt.text()).not.toContain('connector.tools_count')
  })

  it('refreshes a connector through its own endpoint', async () => {
    const { wrapper, calls } = await setup('/settings/customize?tab=connectors')
    await wrapper.find('button[aria-haspopup]').trigger('click')
    await flushPromises()
    await wrapper.findAll('button').find((b) => b.text().includes('connector.refresh'))!.trigger('click')
    await flushPromises()
    expect(calls).toContain('POST /api/web/connectors/3/refresh')
    expect(calls).not.toContain('POST /api/web/calendars/3/refresh')
  })

  it('reports a sign-in that failed on its way back, and drops the error from the URL', async () => {
    const { router } = await setup('/settings/customize?tab=connectors&oauth_error=access_denied')
    expect(useToastStore().items.map((t) => t.message)).toEqual(['connector.oauth.error.access_denied'])
    await flushPromises()
    expect(router.currentRoute.value.query).toEqual({ tab: 'connectors' })
  })

  it('words an unknown sign-in error as a generic failure', async () => {
    await setup('/settings/customize?tab=connectors&oauth_error=%3Cb%3E')
    expect(useToastStore().items.map((t) => t.message)).toEqual(['connector.oauth.error.oauth_failed'])
  })
})
