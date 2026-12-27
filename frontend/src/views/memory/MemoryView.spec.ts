import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import Breadcrumb from '@/components/ui/Breadcrumb.vue'
import { mercure } from '@/composables/useMercure'
import { setLocale } from '@/composables/useTrans'
import { useToastStore } from '@/stores/toasts'
import MemoryView from './MemoryView.vue'

let empty = false
let learnedToday = false
const memory = () => ({
  themes: empty ? [] : [
    { id: 1, name: 'Work', summary: null, updated_at: null, catch_all: false, facts: [{ id: 10, content: 'Builds Symfony apps', privacy: 'public' }, { id: 11, content: 'Hates meetings', privacy: 'private' }] },
    { id: 2, name: 'Family', summary: null, updated_at: null, catch_all: false, facts: [{ id: 20, content: 'Has a daughter', privacy: 'public', learned_at: learnedToday ? new Date().toISOString() : null }] },
  ],
  inbox_count: 0,
  memory_privacy: 'private',
})

let calls: Array<{ method: string; path: string; body: unknown }>
let interviewReply: { status: number; body: unknown }

function stubFetch(): void {
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      const path = new URL(request.url).pathname
      const body = request.method === 'GET' ? null : await request.clone().json().catch(() => null)
      calls.push({ method: request.method, path, body })
      let status = 200
      let payload: unknown = {}
      if (path === '/api/web/memory') payload = memory()
      else if (path === '/api/web/memory/interview') ({ status, body: payload } = interviewReply)
      else if (request.method === 'POST' && path.endsWith('/facts')) {
        status = 201
        payload = { id: 99, content: (body as { content: string }).content, privacy: (body as { privacy: string }).privacy }
      }
      const response = new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': 'application/json' } })
      Object.defineProperty(response, 'url', { value: request.url })
      return response
    }),
  )
}

function stubViewport(desktop: boolean): void {
  vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('min-width') ? desktop : false, addEventListener: () => undefined, removeEventListener: () => undefined }))
}

async function setup(path = '/memory', desktop = true, stubs: Record<string, boolean> = { PageHeader: true }, settle = true) {
  stubViewport(desktop)
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/memory', name: 'memory', component: MemoryView }, { path: '/chat/:uuid', name: 'chat', component: { template: '<i />' } }] })
  await router.push(path)
  const wrapper = mount(MemoryView, { global: { plugins: [router], stubs }, attachTo: document.body })
  if (settle) await flushPromises()
  return { wrapper, router }
}

describe('MemoryView', () => {
  beforeAll(() => setLocale('en'))
  beforeEach(() => {
    calls = []
    empty = false
    learnedToday = false
    interviewReply = { status: 201, body: { uuid: 'new' } }
    setActivePinia(createPinia())
    stubFetch()
  })
  enableAutoUnmount(afterEach)
  afterEach(() => vi.unstubAllGlobals())

  it('while the memory loads, keeps the real header and the themes heading, and draws the two columns as placeholders', async () => {
    const { wrapper } = await setup('/memory', true, { PageHeader: true }, false)
    expect(wrapper.find('h1').text()).toBe('Memories')
    expect(wrapper.findAll('[role="tab"]').map((tab) => tab.text())).toEqual(['All · …', 'Private · …', 'New · …'])
    expect(wrapper.text()).toContain('Themes')
    expect(wrapper.findAll('[data-skeleton-theme]')).toHaveLength(6)
    expect(wrapper.findAll('[data-skeleton-fact]')).toHaveLength(5)
    await flushPromises()
    expect(wrapper.find('[data-skeleton-theme]').exists()).toBe(false)
    expect(wrapper.find('h2').text()).toBe('Work')
  })

  it('with nothing remembered yet, shows neither an empty themes list nor a count of zero private facts', async () => {
    empty = true
    const { wrapper } = await setup()
    expect(wrapper.find('aside').text()).not.toContain('Themes')
    expect(wrapper.find('[data-interview]').exists()).toBe(true)
    expect(wrapper.text()).not.toContain('0 private fact')
    expect(wrapper.text()).toContain('Memory consolidation')
  })

  it('on a phone the placeholder is the list alone, as the page is', async () => {
    const { wrapper } = await setup('/memory', false, { PageHeader: true }, false)
    expect(wrapper.findAll('[data-skeleton-theme]')).toHaveLength(6)
    expect(wrapper.find('[data-skeleton-fact]').exists()).toBe(false)
  })

  it('selects the first theme on a wide screen and follows ?theme=', async () => {
    const { wrapper } = await setup()
    expect(wrapper.find('h2').text()).toBe('Work')

    const second = await setup('/memory?theme=2')
    expect(second.wrapper.find('h2').text()).toBe('Family')
    expect(second.wrapper.text()).toContain('Has a daughter')
  })

  it('offers one guided interview in place of fixed subjects, and opens the conversation it starts', async () => {
    const { wrapper, router } = await setup()
    const start = wrapper.findAll('aside button').filter((b) => b.text().includes('Get to know me'))
    expect(start).toHaveLength(1)
    expect(wrapper.text()).not.toContain('Pick a subject')

    interviewReply = { status: 201, body: { uuid: 'abc-123' } }
    await start[0]!.trigger('click')
    await flushPromises()

    expect(calls.find((c) => c.path === '/api/web/memory/interview')).toMatchObject({ method: 'POST' })
    expect(router.currentRoute.value.fullPath).toBe('/chat/abc-123')
  })

  it('stays on the page and says why when the interview cannot start', async () => {
    const { wrapper, router } = await setup()
    interviewReply = { status: 500, body: { detail: 'Boom' } }

    await wrapper.findAll('aside button').find((b) => b.text().includes('Get to know me'))!.trigger('click')
    await flushPromises()

    expect(router.currentRoute.value.path).toBe('/memory')
    expect(useToastStore().items.map((item) => item.message)).toContain('Boom')
  })

  it('opens another theme from the list, keeping the choice in the URL', async () => {
    const { wrapper, router } = await setup()
    const family = wrapper.findAll('aside button').find((b) => b.text().includes('Family'))!
    await family.trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.theme).toBe('2')
    expect(wrapper.find('h2').text()).toBe('Family')
  })

  it('shows lock counts, and private counts only under the Private filter', async () => {
    const { wrapper } = await setup()
    const work = () => wrapper.findAll('aside button').find((b) => b.text().includes('Work'))!
    expect(work().text()).toContain('2')
    expect(work().find('[title]').exists()).toBe(true)

    await wrapper.findAll('[role="tab"]').find((b) => b.text().startsWith('Private'))!.trigger('click')
    expect(work().find('[title]').exists()).toBe(false)
    expect(work().text().replace(/\s/g, '')).toBe('Work1')
    expect(wrapper.text()).toContain('Hates meetings')
    expect(wrapper.text()).not.toContain('Builds Symfony apps')
    expect(wrapper.find('input[placeholder^="Add a fact"]').exists()).toBe(false)
  })

  it('counts what is new beside its theme, and keeps only that under the New filter', async () => {
    learnedToday = true
    const { wrapper } = await setup()
    const family = () => wrapper.findAll('aside button').find((b) => b.text().includes('Family'))!
    expect(family().text()).toContain('+1')

    await wrapper.findAll('[role="tab"]').find((b) => b.text() === 'New · 1')!.trigger('click')

    expect(family().text().replace(/\s/g, '')).toBe('Family1')
    expect(wrapper.text()).toContain('No new fact in this theme.')
  })

  it('keeps the chosen audience from one theme to the next', async () => {
    const { wrapper } = await setup()
    const publicModels = () => wrapper.findAll('button[aria-pressed]').find((b) => b.text() === 'Public models')!
    await publicModels().trigger('click')
    await wrapper.findAll('aside button').find((b) => b.text().includes('Family'))!.trigger('click')
    await flushPromises()

    expect(publicModels().attributes('aria-pressed')).toBe('true')
  })

  it('searches every theme at once, with the theme under each fact and no add row', async () => {
    const { wrapper } = await setup()
    await wrapper.find('[data-search-open]').trigger('click')
    await wrapper.find('input[type="search"]').setValue('daughter')
    expect(wrapper.find('h2').text()).toBe('1 result')
    expect(wrapper.text()).toContain('Has a daughter')
    expect(wrapper.text()).toContain('Family')
    expect(wrapper.find('input[placeholder^="Add a fact"]').exists()).toBe(false)

    await wrapper.find('input[type="search"]').setValue('zzz')
    expect(wrapper.text()).toContain('No memory matches.')
  })

  it('adds a fact as private with Enter', async () => {
    const { wrapper } = await setup()
    const input = wrapper.find('input[placeholder^="Add a fact"]')
    await input.setValue('Writes PHP')
    await wrapper.find('form').trigger('submit')
    await flushPromises()
    const post = calls.find((c) => c.method === 'POST' && c.path === '/api/web/memory/themes/1/facts')
    expect(post?.body).toEqual({ content: 'Writes PHP', privacy: 'private' })
    expect(wrapper.text()).toContain('Writes PHP')
  })

  it('flips a fact privacy at once from its badge', async () => {
    const { wrapper } = await setup()
    const badge = wrapper.find('button[title="Public"]')
    await badge.trigger('click')
    expect(wrapper.findAll('button[title="Private"]').length).toBe(2)
    await flushPromises()
    expect(calls.some((c) => c.method === 'PATCH' && c.path === '/api/web/memory/facts/10/privacy')).toBe(true)
  })

  it('on a phone, shows the theme list first, then only the panel under a breadcrumb', async () => {
    const list = await setup('/memory', false)
    expect(list.wrapper.find('aside').exists()).toBe(true)
    expect(list.wrapper.find('h2').exists()).toBe(false)
    expect(list.wrapper.findComponent(Breadcrumb).exists()).toBe(false)

    const detail = await setup('/memory?theme=1', false, {})
    expect(detail.wrapper.find('aside').exists()).toBe(false)
    expect(detail.wrapper.find('h2').text()).toBe('Work')
    expect(detail.wrapper.find('h1').exists()).toBe(false)
    expect(detail.wrapper.findComponent(Breadcrumb).exists()).toBe(true)
  })

  it('on a phone, a search goes straight to the results', async () => {
    const { wrapper } = await setup('/memory', false)
    await wrapper.find('[data-search-open]').trigger('click')
    await wrapper.find('input[type="search"]').setValue('meetings')
    expect(wrapper.find('aside').exists()).toBe(false)
    expect(wrapper.find('h2').text()).toBe('1 result')
  })

  it('reads the notes again when one is written and after a resync, until it is left', async () => {
    let listener: Parameters<typeof mercure.subscribe>[0] = () => undefined
    const unsubscribe = vi.fn()
    vi.spyOn(mercure, 'subscribe').mockImplementation((fn) => {
      listener = fn
      return unsubscribe
    })
    const { wrapper } = await setup()
    const reads = () => calls.filter((c) => c.path === '/api/web/memory').length

    listener({ type: 'notification', unread: 1, badge: 1 })
    expect(reads()).toBe(1)
    listener({ type: 'memory_theme', id: 1 })
    window.dispatchEvent(new CustomEvent('ada:resync'))
    await flushPromises()
    expect(reads()).toBe(3)

    wrapper.unmount()
    window.dispatchEvent(new CustomEvent('ada:resync'))
    expect(unsubscribe).toHaveBeenCalled()
    expect(reads()).toBe(3)
  })
})
