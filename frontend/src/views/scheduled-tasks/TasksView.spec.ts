import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import ResourceCard from '@/components/ui/ResourceCard.vue'
import { useTaskRunsStore } from '@/stores/taskRuns'
import TasksView from './TasksView.vue'

const task = (id: number, title: string, active: boolean, extra: Record<string, unknown> = {}) => ({
  id,
  title,
  description: `About ${title}`,
  active,
  trigger: 'schedule',
  frequency: 'daily',
  time: '08:00',
  schedule_label: `Label of ${title}`,
  next_run_at: active ? `2030-01-0${id}T08:00:00+00:00` : null,
  latest_run: null,
  running_run_id: null,
  ...extra,
})
const tasks = [task(1, 'Daily briefing', true), task(2, 'Tech watch', true), task(3, 'Weekly review', false)]
const upcoming = { occurrences: [{ task_id: 1, title: 'Daily briefing', timezone: 'Europe/Paris', at: '2030-01-01T08:00:00+00:00' }], event_tasks: [{ task_id: 5, title: 'Feed watch', trigger: 'feed', schedule_label: 'On a new article' }] }

async function setup(path = '/scheduled-tasks', data: unknown[] = tasks) {
  const calls: string[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      const pathname = new URL(request.url).pathname
      calls.push(pathname)
      const body = pathname.endsWith('/upcoming') ? upcoming : { tasks: data, presets: [] }
      const response = new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })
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
  return { wrapper, router, calls }
}

type Wrapper = Awaited<ReturnType<typeof setup>>['wrapper']
const titles = (wrapper: Wrapper) => wrapper.findAll('[data-resource-card] p a').map((a) => a.text())
const choose = async (wrapper: Wrapper, label: string) => {
  await wrapper.findAll('[role="menuitem"]').find((item) => item.text().includes(label))!.trigger('click')
  await flushPromises()
}

describe('TasksView', () => {
  beforeEach(() => setActivePinia(createPinia()))
  afterEach(() => vi.unstubAllGlobals())

  it('lists every task, with one labelled way to add one', async () => {
    const { wrapper } = await setup()
    expect(titles(wrapper)).toEqual(['Daily briefing', 'Tech watch', 'Weekly review'])
    const add = wrapper.findAll('a[href="/scheduled-tasks/new"]')
    expect(add).toHaveLength(1)
    expect(add[0].text()).toContain('scheduled_task.new')
  })

  it('each card says what it does and when, not that it is active', async () => {
    const { wrapper } = await setup()
    const [daily, , paused] = wrapper.findAll('[data-resource-card]')
    expect(daily.text()).toContain('About Daily briefing')
    expect(daily.text()).toContain('Label of Daily briefing')
    expect(daily.find('time').exists()).toBe(true)
    expect(daily.text()).not.toContain('scheduled_task.status.active')
    expect(paused.find('[data-paused]').exists()).toBe(true)
    expect(paused.find('time').exists()).toBe(false)
  })

  it('wears the trigger as its icon', async () => {
    const { wrapper } = await setup('/scheduled-tasks', [task(1, 'A feed', true, { trigger: 'feed' }), task(2, 'A clock', true), task(3, 'A call', true, { trigger: 'webhook' })])
    expect(wrapper.findAllComponents(ResourceCard).map((card) => card.props('icon'))).toEqual(['lucide:rss', 'lucide:clock', 'lucide:webhook'])
  })

  it('flags a card whose last run failed, and only that one', async () => {
    const failed = task(1, 'Broken', true, { latest_run: { id: 9, status: 'failure', started_at: '2030-01-01T07:00:00+00:00' } })
    const { wrapper } = await setup('/scheduled-tasks', [failed, task(2, 'Fine', true, { latest_run: { id: 10, status: 'success', started_at: '2030-01-01T07:00:00+00:00' } })])
    const [broken, fine] = wrapper.findAll('[data-resource-card]')
    expect(broken.classes()).toContain('ring-danger-line')
    expect(fine.classes()).not.toContain('ring-danger-line')
  })

  it('shows a task as running from what the list says and from the events, and reloads when it ends', async () => {
    const { wrapper, calls } = await setup('/scheduled-tasks', [task(1, 'Busy', true, { running_run_id: 7 }), task(2, 'Idle', true)])
    const store = useTaskRunsStore()
    const badge = (index: number) => wrapper.findAll('[data-resource-card]')[index].text()
    expect(store.running.get(1)?.runId).toBe(7)
    expect(badge(0)).toContain('scheduled_task.status.running')
    expect(badge(1)).not.toContain('scheduled_task.status.running')

    store.apply({ type: 'task_run', task_id: 2, run_id: 8, status: 'running', conversation_id: 3 })
    await flushPromises()
    expect(badge(1)).toContain('scheduled_task.status.running')

    const before = calls.length
    store.apply({ type: 'task_run', task_id: 2, run_id: 8, status: 'success', conversation_id: 3 })
    await flushPromises()
    expect(store.running.has(2)).toBe(false)
    expect(calls.length).toBeGreaterThan(before)
  })

  it('filters by status from a menu and keeps the choice in the URL', async () => {
    const { wrapper, router } = await setup()
    await choose(wrapper, 'scheduled_task.filter.inactive')
    expect(router.currentRoute.value.query.status).toBe('inactive')
    expect(titles(wrapper)).toEqual(['Weekly review'])
  })

  it('opens on the status the URL names', async () => {
    const { wrapper } = await setup('/scheduled-tasks?status=active')
    expect(titles(wrapper)).toEqual(['Daily briefing', 'Tech watch'])
  })

  it('sorts by next run by default, with the paused ones last, and by name on request', async () => {
    const list = [task(3, 'Zulu', true), task(1, 'Alpha', false), task(2, 'Mike', true)]
    const { wrapper, router } = await setup('/scheduled-tasks', list)
    expect(titles(wrapper)).toEqual(['Mike', 'Zulu', 'Alpha'])

    await choose(wrapper, 'scheduled_task.sort.name')
    expect(router.currentRoute.value.query.sort).toBe('name')
    expect(titles(wrapper)).toEqual(['Alpha', 'Mike', 'Zulu'])
  })

  it('sorts by last run, newest first, never-run last', async () => {
    const run = (at: string) => ({ id: 1, status: 'success', started_at: at })
    const list = [task(1, 'Old', true, { latest_run: run('2030-01-01T00:00:00+00:00') }), task(2, 'Never', true), task(3, 'New', true, { latest_run: run('2030-02-01T00:00:00+00:00') })]
    const { wrapper } = await setup('/scheduled-tasks?sort=recent', list)
    expect(titles(wrapper)).toEqual(['New', 'Old', 'Never'])
  })

  it('searches within the current status', async () => {
    const { wrapper } = await setup('/scheduled-tasks?status=active')
    await wrapper.find('[data-search-open]').trigger('click')
    await wrapper.find('input[type="search"]').setValue('watch')
    expect(titles(wrapper)).toEqual(['Tech watch'])
    await wrapper.find('input[type="search"]').setValue('review')
    expect(wrapper.text()).toContain('common.search_empty')
  })

  it('switches to the upcoming view, kept in the URL, which lists the days and the event tasks', async () => {
    const { wrapper, router, calls } = await setup()
    await wrapper.findAll('[role="tab"]').find((tab) => tab.text() === 'scheduled_task.view.upcoming')!.trigger('click')
    await flushPromises()

    expect(router.currentRoute.value.query.view).toBe('upcoming')
    expect(calls).toContain('/api/web/scheduled-tasks/upcoming')
    expect(wrapper.find('[data-upcoming-line]').text()).toContain('Daily briefing')
    expect(wrapper.find('[data-upcoming-events]').text()).toContain('Feed watch')
    expect(wrapper.find('[data-resource-card]').exists()).toBe(false)
    expect(wrapper.find('[data-search-open]').exists()).toBe(false)
  })

  it('with no task at all, leaves the tabs and the search out and offers to create one', async () => {
    const { wrapper } = await setup('/scheduled-tasks', [])
    expect(wrapper.text()).toContain('scheduled_task.empty.title')
    // the header's action stays the one way to start from a blank task
    expect(wrapper.findAll('a[href="/scheduled-tasks/new"]')).toHaveLength(1)
    expect(wrapper.find('[role="tab"]').exists()).toBe(false)
    expect(wrapper.find('[data-search-open]').exists()).toBe(false)
  })
})
