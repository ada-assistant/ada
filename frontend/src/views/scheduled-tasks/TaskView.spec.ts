import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { setLocale } from '@/composables/useTrans'
import { answerReauth, reauthState } from '@/lib/reauth'
import { useTaskRunsStore } from '@/stores/taskRuns'
import TaskView from './TaskView.vue'

vi.mock('@/composables/useConfirm', () => ({ confirm: vi.fn(async () => true) }))

const task = (extra: Record<string, unknown> = {}) => ({
  id: 4,
  title: 'Morning brief',
  description: 'Daily digest',
  prompt: 'Summarise my day',
  model: 'fast',
  reasoning: null,
  frequency: 'daily',
  once_at: null,
  time: '07:30',
  weekdays: [],
  interval_hours: null,
  minute: null,
  day_of_month: null,
  timezone: 'Europe/Paris',
  ends_on: null,
  schedule_label: 'Every day at 07:30',
  notify: 'always',
  remember: false,
  active: true,
  next_run_at: '2030-01-02T07:30:00+00:00',
  last_run_at: null,
  conversation_uuid: 'task-chat',
  created_at: '2029-11-20T10:00:00+00:00',
  trigger: 'schedule',
  feed_id: null,
  calendar_id: null,
  minutes_before: null,
  keywords: [],
  has_webhook_token: false,
  latest_run: null,
  ...extra,
})
const runs = [
  { id: 2, status: 'success', started_at: '2030-01-01T07:30:00+00:00', duration_ms: 4200, conversation_uuid: 'run-1', excerpt: 'All quiet today', trigger: 'schedule' },
  { id: 1, status: 'failure', started_at: '2029-12-31T07:30:00+00:00', duration_ms: 900, error_message: 'Calendar unreachable', conversation_uuid: null, trigger: 'schedule' },
]
const latest = { run: runs[0], task_id: 4, task_title: 'Morning brief', message: null, output: 'The **day** looks calm', trigger_payload: null, previous_id: 1, next_id: null }

const json = (body: unknown, url: string, status = 200) => {
  const response = new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
  Object.defineProperty(response, 'url', { value: url })
  return response
}

async function setup(taskData: ReturnType<typeof task>, detail: Record<string, unknown> = {}, webhook: () => Response | null = () => null, history: { runs: unknown[]; has_more: boolean }[] = [{ runs, has_more: false }]) {
  const calls: string[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      calls.push(`${request.method} ${new URL(request.url).pathname}`)
      if (request.url.includes('/api/web/tiers')) return Promise.resolve(json({ tiers: [{ name: 'fast', label: 'Fast', description: '', is_default: true, privacy: 'public', reasoning: null }] }, request.url))
      if (request.url.endsWith('/webhook-token')) {
        const answer = webhook()
        if (answer) {
          Object.defineProperty(answer, 'url', { value: request.url })
          return Promise.resolve(answer)
        }
      }
      if (request.method === 'POST') return Promise.resolve(json(taskData, request.url))
      if (request.url.includes('/runs')) {
        const url = new URL(request.url)
        const page = history[url.searchParams.has('before') ? 1 : 0] ?? { runs: [], has_more: false }
        const rows = url.searchParams.get('status') === 'failure' ? page.runs.filter((r) => (r as { status: string }).status === 'failure') : page.runs
        return Promise.resolve(json({ runs: rows, has_more: page.has_more }, request.url))
      }
      return Promise.resolve(json({ task: taskData, latest_result: latest, stats: { run_count: 2, success_count: 1 }, ...detail }, request.url))
    }),
  )
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/scheduled-tasks', name: 'scheduled-tasks', component: { template: '<i />' } },
      { path: '/scheduled-tasks/new', name: 'scheduled-task-new', component: { template: '<i />' } },
      { path: '/scheduled-tasks/:id', name: 'scheduled-task', component: TaskView },
      { path: '/scheduled-tasks/:id/edit', component: { template: '<i />' } },
      { path: '/scheduled-tasks/:id/runs/:runId', name: 'scheduled-task-run', component: { template: '<i />' } },
      { path: '/chat/:uuid', component: { template: '<i />' } },
      { path: '/settings/calendars/:id', name: 'calendar', component: { template: '<i />' } },
      { path: '/settings/feeds/:id', name: 'feed', component: { template: '<i />' } },
      { path: '/login', name: 'login', component: { template: '<i />' } },
    ],
  })
  await router.push('/scheduled-tasks/4')
  const wrapper = mount(TaskView, { global: { plugins: [router], stubs: { PageHeader: true } } })
  await flushPromises()
  return { wrapper, calls, router }
}

describe('TaskView', () => {
  beforeEach(() => setActivePinia(createPinia()))
  afterEach(() => vi.unstubAllGlobals())

  it('opens on the latest result, then the history, with the instructions folded away', async () => {
    const { wrapper } = await setup(task())
    const text = wrapper.text()
    expect(text.indexOf('The day looks calm')).toBeGreaterThan(-1)
    expect(text.indexOf('scheduled_task.latest_result')).toBeLessThan(text.indexOf('scheduled_task.history'))
    expect(wrapper.find('[data-latest-result] a[data-read-more]').attributes('href')).toBe('/scheduled-tasks/4/runs/2')
    expect(wrapper.find('details[data-instructions]').attributes('open')).toBeUndefined()
    expect(wrapper.find('details[data-instructions]').text()).toContain('Summarise my day')
    expect(wrapper.text()).toContain('Fast')
  })

  it('lists every run as a link to its page, with the first lines of its answer or its error', async () => {
    const { wrapper } = await setup(task())
    const rows = wrapper.findAll('[data-run-row]')
    expect(rows.map((row) => row.attributes('href'))).toEqual(['/scheduled-tasks/4/runs/2', '/scheduled-tasks/4/runs/1'])
    expect(rows[0].text()).toContain('All quiet today')
    expect(rows[1].text()).toContain('Calendar unreachable')
    expect(wrapper.find('a[href="/chat/task-chat"]').exists()).toBe(true)
  })

  it('shows more runs on demand, and keeps the filter in the address', async () => {
    const older = { id: 0, status: 'success', started_at: '2029-12-30T07:30:00+00:00', duration_ms: 100, trigger: 'schedule', excerpt: 'Long ago' }
    const { wrapper, router } = await setup(task(), {}, () => null, [{ runs, has_more: true }, { runs: [older], has_more: false }])
    expect(wrapper.findAll('[data-run-row]')).toHaveLength(2)

    await wrapper.find('[data-show-more]').trigger('click')
    await flushPromises()
    expect(wrapper.findAll('[data-run-row]')).toHaveLength(3)
    expect(wrapper.find('[data-show-more]').exists()).toBe(false)

    await wrapper.findAll('[role="tab"]').find((tab) => tab.text() === 'scheduled_task.runs_filter.failure')!.trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query.runs).toBe('failure')
    expect(wrapper.findAll('[data-run-row]')).toHaveLength(1)
  })

  it('spaces the history filter from the list, whichever form of the tabs shows', async () => {
    const { wrapper } = await setup(task())
    const filter = wrapper.find('[data-history-filter]')

    expect(filter.classes()).toContain('mb-3')
    expect(filter.find('[role="tablist"]').exists()).toBe(true)
  })

  it('says how many runs had nothing to report since the last result', async () => {
    const { wrapper } = await setup(task(), { stats: { run_count: 5, success_count: 5, silent_streak: 3, silent_since: '2029-12-30T07:30:00+00:00' } })
    expect(wrapper.find('[data-silent-streak]').text()).toContain('scheduled_task.silent_streak')
    expect((await setup(task(), { stats: { run_count: 5, success_count: 5, silent_streak: 0, silent_since: null } })).wrapper.find('[data-silent-streak]').exists()).toBe(false)
  })

  it('shows what the task remembers as text, and clears it after a confirmation', async () => {
    const { wrapper, calls } = await setup(task({ remember: true }), { note: { content: '<b>last price</b>: 449', updated_at: '2030-01-01T07:30:00+00:00' } })
    const note = wrapper.find('[data-note]')
    expect(note.text()).toBe('<b>last price</b>: 449')
    expect(note.find('b').exists()).toBe(false)

    await wrapper.find('[data-note-clear]').trigger('click')
    await flushPromises()
    expect(calls).toContain('DELETE /api/web/scheduled-tasks/4/note')
  })

  it('has no memory panel for a task that does not remember', async () => {
    const { wrapper } = await setup(task({ remember: false }), { note: null })
    expect(wrapper.find('[data-note]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('scheduled_task.memory_heading')
  })

  it('says a run is going, disables the button, offers to follow it, and reloads when it ends', async () => {
    const { wrapper, calls } = await setup(task({ running_run_id: 7 }), { latest_result: null })
    const run = wrapper.find('[data-run-now]')
    expect(run.attributes('disabled')).toBeDefined()
    expect(run.text()).toContain('scheduled_task.running')
    expect(wrapper.find('[data-run-follow]').attributes('href')).toBe('/scheduled-tasks/4/runs/7')

    const before = calls.length
    useTaskRunsStore().apply({ type: 'task_run', task_id: 4, run_id: 7, status: 'success', conversation_id: 1 })
    await flushPromises()
    expect(calls.length).toBeGreaterThan(before)
  })

  it('lets the person ask about the latest result, and not about a failed one', async () => {
    expect((await setup(task())).wrapper.find('[data-latest-result] [data-run-question]').exists()).toBe(true)
    const failed = { ...latest, run: { ...runs[1] }, message: null, output: null }
    expect((await setup(task(), { latest_result: failed })).wrapper.find('[data-run-question]').exists()).toBe(false)
  })

  it('a task with no run going keeps its run button', async () => {
    const { wrapper } = await setup(task())
    expect(wrapper.find('[data-run-now]').attributes('disabled')).toBeUndefined()
    expect(wrapper.find('[data-run-follow]').exists()).toBe(false)
  })

  it('opens the instructions of a task that has never run, with a way to run it', async () => {
    const { wrapper } = await setup(task(), { latest_result: null }, () => null, [{ runs: [], has_more: false }])
    expect(wrapper.find('details[data-instructions]').attributes('open')).toBeDefined()
    expect(wrapper.find('[data-latest-result]').text()).toContain('scheduled_task.run_now')
  })

  it('lists the next runs of an active task and says a paused one is paused', async () => {
    const active = await setup(task(), { upcoming_run_at: ['2030-01-02T07:30:00+00:00'] })
    expect(active.wrapper.text()).toContain('scheduled_task.upcoming')

    const paused = await setup(task({ active: false, next_run_at: null }))
    expect(paused.wrapper.text()).toContain('scheduled_task.paused')
    expect(paused.wrapper.text()).toContain('scheduled_task.no_run')
  })

  it('toggles and runs through the API', async () => {
    const { wrapper, calls } = await setup(task())
    await wrapper.find('button[data-haptic]').trigger('click')
    await flushPromises()
    expect(calls).toContain('POST /api/web/scheduled-tasks/4/toggle')

    await wrapper.findAll('button').find((b) => b.text().includes('scheduled_task.run_now'))!.trigger('click')
    await flushPromises()
    expect(calls).toContain('POST /api/web/scheduled-tasks/4/run')
  })
})

describe('TaskView server details', () => {
  beforeAll(() => setLocale('en'))
  beforeEach(() => setActivePinia(createPinia()))
  afterEach(() => vi.unstubAllGlobals())

  it('shows the success rate, the creation date and the schedule the server worded', async () => {
    const { wrapper } = await setup(task(), { stats: { run_count: 24, success_count: 23 }, schedule_label: 'Every day at 07:30', upcoming_run_at: ['2030-01-02T07:30:00+00:00'] })
    expect(wrapper.text()).toContain('Success rate')
    expect(wrapper.text()).toContain('23 out of 24')
    expect(wrapper.text()).toContain('Created on')
    expect(wrapper.text()).toContain('Every day at 07:30')
  })

  it('leaves the success rate out of a task that never ran', async () => {
    const { wrapper } = await setup(task(), { stats: { run_count: 0, success_count: 0 } })
    expect(wrapper.text()).not.toContain('Success rate')
  })

  it('links the sources a task read to their page and flags one in error', async () => {
    const { wrapper } = await setup(task(), {
      sources_read: [
        { type: 'calendar', id: 3, label: 'Work', status: 'ok' },
        { type: 'feed', id: 9, label: 'Le Monde', status: 'error' },
      ],
    })
    expect(wrapper.text()).toContain('Sources read')
    expect(wrapper.find('a[href="/settings/calendars/3"]').text()).toContain('Work')
    expect(wrapper.find('a[href="/settings/feeds/9"]').text()).toContain('Le Monde')
    expect(wrapper.text()).toContain('Error')
  })

  it('hides the sources panel when the task read none', async () => {
    const { wrapper } = await setup(task(), { sources_read: [] })
    expect(wrapper.text()).not.toContain('Sources read')
  })
})

describe('TaskView triggers', () => {
  beforeAll(() => setLocale('en'))
  beforeEach(() => setActivePinia(createPinia()))
  afterEach(() => vi.unstubAllGlobals())

  const problem = (status: number, code: string) => new Response(JSON.stringify({ status, code, title: code, detail: '' }), { status, headers: { 'Content-Type': 'application/problem+json' } })

  it('a feed task shows what it watches instead of a next run, and what started each run', async () => {
    const { wrapper } = await setup(
      task({ trigger: 'feed', feed_id: 12, keywords: ['symfony'], next_run_at: null }),
      { schedule_label: 'On a new article', upcoming_run_at: [], trigger_source: { type: 'feed', id: 12, label: 'Symfony Blog', status: 'ok' }, },
      () => null,
      [{ runs: [{ id: 2, status: 'success', started_at: '2030-01-01T07:30:00+00:00', trigger: 'feed' }, { id: 1, status: 'success', started_at: '2029-12-31T07:30:00+00:00', trigger: 'manual' }], has_more: false }],
    )
    expect(wrapper.find('[data-trigger-status]').text()).toBe('On a new article')
    expect(wrapper.text()).not.toContain('Next run')
    expect(wrapper.text()).toContain('Keywords: symfony')
    expect(wrapper.find('a[href="/settings/feeds/12"]').text()).toContain('Symfony Blog')
    expect(wrapper.findAll('[data-run-trigger]').map((node) => node.text())).toEqual(['New article', 'Manual'])
    expect(wrapper.find('[data-webhook-generate]').exists()).toBe(false)
  })

  it('a clock task only tells a manual run apart', async () => {
    const { wrapper } = await setup(task(), {}, () => null, [{ runs: [{ id: 2, status: 'success', started_at: '2030-01-01T07:30:00+00:00', trigger: 'schedule' }, { id: 1, status: 'success', started_at: '2029-12-31T07:30:00+00:00', trigger: 'manual' }], has_more: false }])
    expect(wrapper.findAll('[data-run-trigger]').map((node) => node.text())).toEqual(['Manual'])
  })

  it('the webhook URL is shown once it is generated, and is gone with the page', async () => {
    const hooked = task({ trigger: 'webhook', next_run_at: null })
    const { wrapper, calls } = await setup(hooked, { schedule_label: 'On a webhook call' }, () => new Response(JSON.stringify({ url: 'https://ada.test/webhooks/tasks/s3cret' }), { status: 200, headers: { 'Content-Type': 'application/json' } }))
    expect(wrapper.text()).toContain('No URL yet')
    expect(wrapper.find('[data-webhook-url]').exists()).toBe(false)

    await wrapper.find('[data-webhook-generate]').trigger('click')
    await flushPromises()

    expect(calls).toContain('POST /api/web/scheduled-tasks/4/webhook-token')
    expect(wrapper.find('[data-webhook-url]').text()).toBe('https://ada.test/webhooks/tasks/s3cret')
    expect(wrapper.text()).toContain('it will not be shown again')
    expect(wrapper.find('button[title="Copy the URL"]').exists()).toBe(true)

    const again = await setup(task({ trigger: 'webhook', next_run_at: null, has_webhook_token: true }), { schedule_label: 'On a webhook call' })
    expect(again.wrapper.find('[data-webhook-url]').exists()).toBe(false)
    expect(again.wrapper.text()).toContain('A URL exists')
    expect(again.wrapper.find('[data-webhook-generate]').text()).toBe('Replace the URL')
  })

  it('replacing the URL with an old sign-in asks to confirm the identity in a dialog, on the same page', async () => {
    const { wrapper, router } = await setup(task({ trigger: 'webhook', next_run_at: null, has_webhook_token: true }), {}, () => problem(403, 'reauth_required'))
    const before = router.currentRoute.value.fullPath

    await wrapper.find('[data-webhook-generate]').trigger('click')
    await flushPromises()
    expect(reauthState.open).toBe(true)
    answerReauth(false)
    await flushPromises()

    expect(router.currentRoute.value.fullPath).toBe(before)
    expect(wrapper.find('[data-webhook-url]').exists()).toBe(false)
  })
})

