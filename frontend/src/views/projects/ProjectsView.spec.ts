import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import ProjectsView from './ProjectsView.vue'

const projects = [
  { id: 1, name: 'Zebra', description: 'Stripes', conversation_count: 2, last_activity_at: '2030-01-03T10:00:00+00:00' },
  { id: 2, name: 'Apple', description: 'Fruit', conversation_count: 0, last_activity_at: '2030-01-01T10:00:00+00:00' },
  { id: 3, name: 'Mango', description: 'Fruit too', conversation_count: 5, last_activity_at: '2030-01-02T10:00:00+00:00' },
]

async function setup(path = '/projects') {
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      const response = new Response(JSON.stringify({ projects }), { status: 200, headers: { 'Content-Type': 'application/json' } })
      Object.defineProperty(response, 'url', { value: request.url })
      return Promise.resolve(response)
    }),
  )
  const page = { template: '<i />' }
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/projects', name: 'projects', component: ProjectsView },
      { path: '/projects/new', name: 'project-new', component: page },
      { path: '/projects/:id', name: 'project', component: page },
      { path: '/projects/:id/edit', name: 'project-edit', component: page },
    ],
  })
  await router.push(path)
  const wrapper = mount(ProjectsView, { global: { plugins: [router], stubs: { PageHeader: true } }, attachTo: document.body })
  await flushPromises()
  return { wrapper, router }
}

const names = (wrapper: Awaited<ReturnType<typeof setup>>['wrapper']) => wrapper.findAll('[data-resource-card] p a').map((a) => a.text())

describe('ProjectsView', () => {
  beforeEach(() => setActivePinia(createPinia()))
  afterEach(() => vi.unstubAllGlobals())

  it('lists the most recently active project first, with one labelled way to add one', async () => {
    const { wrapper } = await setup()
    expect(names(wrapper)).toEqual(['Zebra', 'Mango', 'Apple'])
    const add = wrapper.findAll('a[href="/projects/new"]')
    expect(add).toHaveLength(1)
    expect(add[0].text()).toBe('project.new')
  })

  it('sorts by name from the sort menu and keeps the order in the URL', async () => {
    const { wrapper, router } = await setup()
    const sort = wrapper.findAll('[role="menuitem"]').find((item) => item.text() === 'project.sort.name')!
    await sort.trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.sort).toBe('name')
    expect(names(wrapper)).toEqual(['Apple', 'Mango', 'Zebra'])
  })

  it('opens in the order the URL names', async () => {
    const { wrapper } = await setup('/projects?sort=name')
    expect(names(wrapper)).toEqual(['Apple', 'Mango', 'Zebra'])
  })

  it('searches names and descriptions', async () => {
    const { wrapper } = await setup()
    await wrapper.find('[data-search-open]').trigger('click')
    await wrapper.find('input[type="search"]').setValue('fruit')
    expect(names(wrapper)).toEqual(['Mango', 'Apple'])
  })
})
