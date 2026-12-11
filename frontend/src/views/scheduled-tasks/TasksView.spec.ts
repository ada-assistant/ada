import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import TasksView from './TasksView.vue'

const task = (id: number, title: string, active: boolean) => ({ id, title, description: `About ${title}`, active, trigger: 'schedule', frequency: 'daily', time: '08:00', next_run_at: active ? '2030-01-01T08:00:00+00:00' : null, latest_run: null })
const tasks = [task(1, 'Daily briefing', true), task(2, 'Tech watch', true), task(3, 'Weekly review', false)]

async function setup(path = '/scheduled-tasks', data: unknown[] = tasks) {
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      const response = new Response(JSON.stringify({ tasks: data, presets: [] }), { status: 200, headers: { 'Content-Type': 'application/json' } })
      Object.defineProperty(response, 'url', { value: request.url })
      return Promise.resolve(response)
    }),
  )
  const page = { template: '<i />' }
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/scheduled-tasks', name: 'scheduled-tasks', component: TasksView },
      { path: '/scheduled-tasks/new', name: 'scheduled-task-new', component: page },
      { path: '/scheduled-tasks/:id', name: 'scheduled-task', component: page },
      { path: '/scheduled-tasks/:id/edit', name: 'scheduled-task-edit', component: page },
    ],
  })
  await router.push(path)
  const wrapper = mount(TasksView, { global: { plugins: [router], stubs: { PageHeader: true } }, attachTo: document.body })
  await flushPromises()
  return { wrapper, router }
}

const titles = (wrapper: Awaited<ReturnType<typeof setup>>['wrapper']) => wrapper.findAll('[data-resource-card] p a').map((a) => a.text())

describe('TasksView', () => {
  beforeEach(() => setActivePinia(createPinia()))
  afterEach(() => vi.unstubAllGlobals())

  it('lists every task, with one labelled way to add one', async () => {
    const { wrapper } = await setup()
    expect(titles(wrapper)).toEqual(['Daily briefing', 'Tech watch', 'Weekly review'])
    const add = wrapper.findAll('a[href="/scheduled-tasks/new"]')
    expect(add).toHaveLength(1)
    expect(add[0].text()).toBe('scheduled_task.new')
  })

  it('filters by status from a tab and keeps the choice in the URL', async () => {
    const { wrapper, router } = await setup()
    const tabs = wrapper.findAll('[role="tab"]')
    expect(tabs.map((tab) => tab.attributes('aria-selected'))).toEqual(['true', 'false', 'false'])

    await tabs[2].trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.status).toBe('inactive')
    expect(titles(wrapper)).toEqual(['Weekly review'])
  })

  it('opens on the status the URL names', async () => {
    const { wrapper } = await setup('/scheduled-tasks?status=active')
    expect(titles(wrapper)).toEqual(['Daily briefing', 'Tech watch'])
    expect(wrapper.findAll('[role="tab"]')[1].attributes('aria-selected')).toBe('true')
  })

  it('searches within the current status', async () => {
    const { wrapper } = await setup('/scheduled-tasks?status=active')
    await wrapper.find('[data-search-open]').trigger('click')
    await wrapper.find('input[type="search"]').setValue('watch')
    expect(titles(wrapper)).toEqual(['Tech watch'])
    await wrapper.find('input[type="search"]').setValue('review')
    expect(wrapper.text()).toContain('common.search_empty')
  })

  it('with no task at all, leaves the tabs and the search out and offers to create one', async () => {
    const { wrapper } = await setup('/scheduled-tasks', [])
    expect(wrapper.text()).toContain('scheduled_task.empty.title')
    expect(wrapper.find('[role="tab"]').exists()).toBe(false)
    expect(wrapper.find('[data-search-open]').exists()).toBe(false)
  })
})
