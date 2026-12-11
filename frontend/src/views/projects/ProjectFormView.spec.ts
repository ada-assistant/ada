import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import ProjectFormView from './ProjectFormView.vue'

async function setup(path: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/projects', name: 'projects', component: { template: '<i />' } },
      { path: '/projects/new', component: ProjectFormView },
      { path: '/projects/:id/edit', component: ProjectFormView },
    ],
  })
  await router.push(path)
  const wrapper = mount(ProjectFormView, { global: { plugins: [router], stubs: { PageHeader: true } } })
  return wrapper
}

describe('ProjectFormView', () => {
  beforeEach(() => setActivePinia(createPinia()))
  afterEach(() => vi.unstubAllGlobals())

  it('shows a skeleton instead of an empty form while the project loads, then the filled form', async () => {
    let respond!: (response: Response) => void
    vi.stubGlobal('fetch', vi.fn(() => new Promise<Response>((r) => (respond = r))))
    const wrapper = await setup('/projects/7/edit')

    expect(wrapper.find('form').attributes('aria-busy')).toBe('true')
    expect(wrapper.findAll('.form-section-head')).toHaveLength(3)
    expect(wrapper.find('label[for="name"]').exists()).toBe(true)
    expect(wrapper.findAll('[data-skeleton-control]')).toHaveLength(4)
    expect(wrapper.find('input#name').exists()).toBe(false)

    const response = new Response(JSON.stringify({ project: { id: 7, name: 'Atlas', description: null, context: null, instructions: null } }), {
      status: 200,
      headers: { 'Content-Type': 'application/json' },
    })
    Object.defineProperty(response, 'url', { value: 'https://localhost/api/web/projects/7' })
    respond(response)
    await flushPromises()

    expect(wrapper.find('[data-skeleton-control]').exists()).toBe(false)
    expect(wrapper.find('form').attributes('aria-busy')).toBeUndefined()
    expect((wrapper.find('input#name').element as HTMLInputElement).value).toBe('Atlas')
  })

  it('renders the form straight away when creating, with no request', async () => {
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = await setup('/projects/new')
    expect(wrapper.find('form').exists()).toBe(true)
    expect(wrapper.find('[data-skeleton-control]').exists()).toBe(false)
    expect(fetchMock).not.toHaveBeenCalled()
  })
})
