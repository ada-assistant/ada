import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { confirmState } from '@/composables/useConfirm'
import { useSidebarStore } from '@/stores/sidebar'
import { useToastStore } from '@/stores/toasts'
import ConversationsView from './ConversationsView.vue'

const row = (id: number, over: Record<string, unknown> = {}) => ({
  id,
  uuid: `u${id}`,
  title: `Conversation ${id}`,
  title_pending: false,
  favorite: false,
  unread: false,
  scheduled: false,
  project_id: null,
  last_activity_at: '2030-01-01T10:00:00+00:00',
  responding: false,
  surface: 'web',
  archived: false,
  ...over,
})

const json = (body: unknown, url: string) => {
  const response = new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })
  Object.defineProperty(response, 'url', { value: url })
  return response
}

async function setup(path = '/conversations', pages: Record<string, unknown[]> = { active: [row(1), row(2), row(3, { scheduled: true })], archived: [row(9, { archived: true })] }) {
  const calls: { method: string; path: string; query: URLSearchParams; body: unknown }[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      const url = new URL(request.url)
      calls.push({ method: request.method, path: url.pathname, query: url.searchParams, body: request.method === 'POST' ? await request.clone().json() : null })
      if (url.pathname.endsWith('/bulk')) return json({ done: (calls.at(-1)!.body as { uuids: string[] }).uuids, skipped: [] }, request.url)
      if (url.pathname.endsWith('/all')) {
        const items = (url.searchParams.get('archived') === 'true' ? pages.archived : pages.active).filter((c) => (c as { title: string }).title.toLowerCase().includes(url.searchParams.get('q') ?? ''))
        return json({ items, has_more: false, total: items.length }, request.url)
      }
      if (url.pathname.endsWith('/projects')) return json({ projects: [{ id: 5, name: 'Garden', description: null, conversation_count: 0, last_activity_at: null }] }, request.url)
      return json({ favorites: [], recents: [], has_more: false, unread_total: 0 }, request.url)
    }),
  )
  const page = { template: '<i />' }
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/conversations', name: 'conversations', component: ConversationsView },
      { path: '/', name: 'new', component: page },
      { path: '/chat/:uuid', name: 'chat', component: page },
      { path: '/projects/new', name: 'project-new', component: page },
    ],
  })
  await router.push(path)
  await useSidebarStore().load()
  calls.length = 0
  const wrapper = mount(ConversationsView, { global: { plugins: [router], stubs: { PageHeader: true, ConversationMenu: true, RenameDialog: true } } })
  await flushPromises()
  const rowBoxes = () => wrapper.findAll('li input[type="checkbox"]')
  const bulk = (name: string) => wrapper.find(`[data-bulk="${name}"]`)
  return { wrapper, router, calls, rowBoxes, bulk }
}

describe('ConversationsView', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
    setActivePinia(createPinia())
  })
  afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
  })

  it('lists every active conversation with its total, each one a link to the chat', async () => {
    const { wrapper, calls } = await setup()
    expect(wrapper.text()).toContain('Conversation 1')
    expect(wrapper.text()).toContain('Conversation 3')
    expect(wrapper.text()).not.toContain('Conversation 9')
    expect(wrapper.find('a[href="/chat/u2"]').exists()).toBe(true)
    expect(calls[0].query.get('archived')).toBe('false')
  })

  it('reads the tab from the URL and switches it there', async () => {
    const { wrapper, router } = await setup('/conversations?tab=archived')
    expect(wrapper.text()).toContain('Conversation 9')
    expect(wrapper.text()).not.toContain('Conversation 1')

    await wrapper.findAll('[role="tab"]')[0].trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.tab).toBeUndefined()
    expect(wrapper.text()).toContain('Conversation 1')
  })

  it('searches on the server once typing pauses', async () => {
    const { wrapper, calls } = await setup()
    await wrapper.find('[data-search-open]').trigger('click')
    await wrapper.find('input[type="search"]').setValue('conversation 2')
    expect(calls).toHaveLength(1)
    vi.advanceTimersByTime(200)
    await flushPromises()
    expect(calls.at(-1)!.query.get('q')).toBe('conversation 2')
    expect(wrapper.text()).not.toContain('Conversation 1')
    expect(wrapper.text()).toContain('Conversation 2')
  })

  it('shows the actions with the first selection and archives what is ticked', async () => {
    const { wrapper, calls, rowBoxes, bulk } = await setup()
    expect(bulk('archive').exists()).toBe(false)
    await wrapper.find('[data-bulk-start]').trigger('click')

    await rowBoxes()[0].setValue(true)
    await rowBoxes()[1].setValue(true)
    expect(wrapper.text()).toContain('conversation.bulk.selected')

    await bulk('archive').trigger('click')
    await flushPromises()
    const post = calls.find((c) => c.method === 'POST')!
    expect(post.body).toEqual({ action: 'archive', uuids: ['u1', 'u2'], project_id: null })
    expect(useToastStore().items.map((toast) => toast.message)).toContain('conversation.bulk.done.archive')
    expect(bulk('archive').exists()).toBe(false)
    // the list and the sidebar are read again
    expect(calls.filter((c) => c.path.endsWith('/all'))).toHaveLength(2)
    expect(calls.some((c) => c.path === '/api/web/conversations')).toBe(true)
  })

  it('shows no checkbox until a selection is started, and cancelling puts them away', async () => {
    const { wrapper, rowBoxes } = await setup()
    expect(rowBoxes()).toHaveLength(0)
    expect(wrapper.find('[data-select-all]').exists()).toBe(false)
    // an icon tool of the header's row, not a row of its own above the list
    expect(wrapper.find('[role="toolbar"]').exists()).toBe(false)
    expect(wrapper.find('[data-bulk-start]').attributes('aria-label')).toBe('conversation.bulk.start')

    await wrapper.find('[data-bulk-start]').trigger('click')
    expect(rowBoxes()).toHaveLength(3)
    await rowBoxes()[0].setValue(true)

    await wrapper.find('[data-bulk-cancel]').trigger('click')
    expect(rowBoxes()).toHaveLength(0)
    expect(wrapper.find('[data-bulk-start]').exists()).toBe(true)
  })

  it('ticks a row when it is tapped while selecting, instead of opening it', async () => {
    const { wrapper, router, rowBoxes } = await setup()
    await wrapper.find('[data-bulk-start]').trigger('click')

    await wrapper.find('li a').trigger('click')
    await flushPromises()

    expect((rowBoxes()[0].element as HTMLInputElement).checked).toBe(true)
    expect(router.currentRoute.value.name).toBe('conversations')
  })

  it('selects every row at once and unarchives from the archived tab', async () => {
    const { wrapper, calls, bulk } = await setup('/conversations?tab=archived')
    await wrapper.find('[data-bulk-start]').trigger('click')
    await wrapper.find('[data-select-all]').setValue(true)
    await bulk('archive').trigger('click')
    await flushPromises()
    expect(calls.find((c) => c.method === 'POST')!.body).toEqual({ action: 'unarchive', uuids: ['u9'], project_id: null })
  })

  it('deletes only once confirmed', async () => {
    const { wrapper, calls, bulk } = await setup()
    await wrapper.find('[data-bulk-start]').trigger('click')
    await wrapper.find('[data-select-all]').setValue(true)

    await bulk('delete').trigger('click')
    await flushPromises()
    expect(confirmState.message).toBe('conversation.bulk.delete_confirm')
    confirmState.resolve?.(false)
    await flushPromises()
    expect(calls.some((c) => c.method === 'POST')).toBe(false)

    await bulk('delete').trigger('click')
    await flushPromises()
    confirmState.resolve?.(true)
    await flushPromises()
    expect(calls.find((c) => c.method === 'POST')!.body).toEqual({ action: 'delete', uuids: ['u1', 'u2', 'u3'], project_id: null })
  })

  it('moves the selection to a project, unless only scheduled channels are ticked', async () => {
    const { wrapper, calls, rowBoxes, bulk } = await setup()
    await wrapper.find('[data-bulk-start]').trigger('click')
    await rowBoxes()[2].setValue(true)
    expect(bulk('move').exists()).toBe(false)

    await rowBoxes()[0].setValue(true)
    await bulk('move').trigger('click')
    await wrapper.findAll('button').find((b) => b.text().includes('Garden'))!.trigger('click')
    await flushPromises()
    expect(calls.find((c) => c.method === 'POST')!.body).toEqual({ action: 'move', uuids: ['u3', 'u1'], project_id: 5 })
  })

  it('says so when there is nothing, and when the search finds nothing', async () => {
    const { wrapper } = await setup('/conversations?tab=archived', { active: [], archived: [] })
    expect(wrapper.text()).toContain('conversation.listing.empty_archived')

    await wrapper.find('[data-search-open]').trigger('click')
    await wrapper.find('input[type="search"]').setValue('zzz')
    vi.advanceTimersByTime(200)
    await flushPromises()
    expect(wrapper.text()).toContain('common.search_empty')
  })
})
