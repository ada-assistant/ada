import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import ProjectView from './ProjectView.vue'

const conversations = Array.from({ length: 7 }, (_, i) => ({ id: i + 1, uuid: `u${i}`, title: `Chat ${i}`, favorite: false, scheduled: false, project_id: 3, last_activity_at: null, responding: false, unread: false, title_pending: false }))
const detail = { project: { id: 3, name: 'Atlas', description: null, context: 'ctx', instructions: null, created_at: '2026-10-01T10:00:00+00:00' }, conversations, last_activity_at: null }

const json = (body: unknown, url: string, status = 200) => {
  const response = new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
  Object.defineProperty(response, 'url', { value: url })
  return response
}

async function setup(fetchMock: ReturnType<typeof vi.fn>) {
  vi.stubGlobal('fetch', fetchMock)
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/projects', name: 'projects', component: { template: '<i />' } },
      { path: '/projects/:id', name: 'project', component: ProjectView },
      { path: '/projects/:id/edit', component: { template: '<i />' } },
      { path: '/chat/:uuid', name: 'chat', component: { template: '<i />' } },
    ],
  })
  await router.push('/projects/3')
  const wrapper = mount(ProjectView, { global: { plugins: [router], stubs: { PageHeader: true, ConversationMenu: true } } })
  await flushPromises()
  return { wrapper, router }
}

describe('ProjectView', () => {
  beforeEach(() => setActivePinia(createPinia()))
  afterEach(() => vi.unstubAllGlobals())

  const routes = (extra: Record<string, () => Response> = {}) =>
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input instanceof Request ? input.url : input)
      const method = (input instanceof Request ? input.method : init?.method) ?? 'GET'
      for (const [key, make] of Object.entries(extra)) if (`${method} ${new URL(url, 'https://localhost').pathname}` === key) return Promise.resolve(make())
      if (url.includes('/api/web/tiers')) return Promise.resolve(json({ tiers: [{ name: 'fast', label: 'Fast', description: '', is_default: true, privacy: 'public', reasoning: null }] }, url))
      return Promise.resolve(json(detail, url))
    })

  it('while the project loads, keeps its headings, panels and composer real and skeletons only the data', async () => {
    const { wrapper } = await setup(vi.fn(() => new Promise<Response>(() => undefined)))
    expect(wrapper.text()).toContain('project.conversations')
    expect(wrapper.text()).toContain('project.context')
    expect(wrapper.text()).toContain('project.instructions')
    expect(wrapper.text()).toContain('project.created_at')
    expect(wrapper.findAll('[data-skeleton-row]')).toHaveLength(5)
    expect(wrapper.findAll('[data-skeleton-stat]')).toHaveLength(2)
    expect(wrapper.find('textarea').attributes('placeholder')).toBe('project.composer_placeholder')
    expect(wrapper.find('textarea').attributes('disabled')).toBeDefined()
  })

  it('lists five conversations, then every one on demand', async () => {
    const { wrapper } = await setup(routes())
    expect(wrapper.findAll('li')).toHaveLength(5)
    await wrapper.findAll('button').find((b) => b.text().includes('project.show_more'))!.trigger('click')
    expect(wrapper.findAll('li')).toHaveLength(7)
  })

  it('lists the documents imported into the project, each opening in the library, and offers to add more', async () => {
    const file = { id: 'f-1', kind: 'artifact', type: 'upload', title: 'contract.pdf', size: 2048, updated_at: '2026-10-02T10:00:00+00:00', url: null, version: 1, conversation_id: null }
    const empty = await setup(routes())
    expect(empty.wrapper.find('[data-project-files]').text()).toContain('project.files.empty')

    const withFile = { ...detail, conversations: [], files: [file] }
    const { wrapper } = await setup(vi.fn((input: RequestInfo | URL) => Promise.resolve(json(String(input instanceof Request ? input.url : input).includes('/tiers') ? { tiers: [] } : withFile, 'https://localhost/api/web/projects/3'))))
    const section = wrapper.find('[data-project-files]')

    expect(section.find('a').attributes('href')).toBe('/library/f-1')
    expect(section.text()).toContain('contract.pdf')
    expect(section.find('[data-import-input]').exists()).toBe(true)
  })

  it('starts a conversation in the project from the composer and opens it', async () => {
    const created = { id: 9, uuid: 'new-uuid', title: null, messages: [], pending_approvals: [], awaiting_reply: true, read_only: false, scheduled: false, has_more_messages: false }
    const fetchMock = routes({ 'POST /api/web/conversations': () => json(created, 'https://localhost/api/web/conversations', 201) })
    const { wrapper, router } = await setup(fetchMock)

    await wrapper.find('textarea').setValue('Hello')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    const post = fetchMock.mock.calls.map(([input]) => input).find((r) => r instanceof Request && r.method === 'POST')
    expect(await (post as Request).clone().json()).toMatchObject({ message: 'Hello', project_id: 3 })
    expect(router.currentRoute.value.name).toBe('chat')
    expect(router.currentRoute.value.params.uuid).toBe('new-uuid')
  })

  it('hands the text back when the conversation could not be created', async () => {
    const { wrapper, router } = await setup(routes({ 'POST /api/web/conversations': () => json({ detail: 'Quota exceeded' }, 'https://localhost/api/web/conversations', 429) }))

    await wrapper.find('textarea').setValue('Hello')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect((wrapper.find('textarea').element as HTMLTextAreaElement).value).toBe('Hello')
    expect(router.currentRoute.value.name).toBe('project')
  })
})
