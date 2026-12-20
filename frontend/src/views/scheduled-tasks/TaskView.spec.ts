import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { setLocale } from '@/composables/useTrans'
import { answerReauth, reauthState } from '@/lib/reauth'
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
  { id: 1, status: 'success', started_at: '2030-01-01T07:30:00+00:00', duration_ms: 4200, conversation_uuid: 'run-1' },
  { id: 2, status: 'failure', started_at: '2029-12-31T07:30:00+00:00', duration_ms: 900, error_message: 'Calendar unreachable', conversation_uuid: null },
]

const json = (body: unknown, url: string, status = 200) => {
  const response = new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
  Object.defineProperty(response, 'url', { value: url })
  return response
}

async function setup(taskData: ReturnType<typeof task>, detail: Record<string, unknown> = {}, webhook: () => Response | null = () => null) {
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
      return Promise.resolve(json({ task: taskData, runs, ...detail }, request.url))
    }),
  )
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/scheduled-tasks', name: 'scheduled-tasks', component: { template: '<i />' } },
      { path: '/scheduled-tasks/new', name: 'scheduled-task-new', component: { template: '<i />' } },
      { path: '/scheduled-tasks/:id', name: 'scheduled-task', component: TaskView },
      { path: '/scheduled-tasks/:id/edit', component: { template: '<i />' } },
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

  it('shows the instructions, the run history and the model', async () => {
    const { wrapper } = await setup(task())
    expect(wrapper.text()).toContain('Summarise my day')
    expect(wrapper.text()).toContain('Calendar unreachable')
    expect(wrapper.text()).toContain('Fast')
    expect(wrapper.findAll('a').map((a) => a.attributes('href'))).toEqual(expect.arrayContaining(['/chat/run-1', '/chat/task-chat']))
    // a run without a conversation has nothing to open
    expect(wrapper.findAll('a[href^="/chat/"]')).toHaveLength(2)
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
      { schedule_label: 'On a new article', upcoming_run_at: [], trigger_source: { type: 'feed', id: 12, label: 'Symfony Blog', status: 'ok' }, runs: [{ id: 1, status: 'success', started_at: '2030-01-01T07:30:00+00:00', trigger: 'feed' }, { id: 2, status: 'success', started_at: '2029-12-31T07:30:00+00:00', trigger: 'manual' }] },
    )
    expect(wrapper.find('[data-trigger-status]').text()).toBe('On a new article')
    expect(wrapper.text()).not.toContain('Next run')
    expect(wrapper.text()).toContain('Keywords: symfony')
    expect(wrapper.find('a[href="/settings/feeds/12"]').text()).toContain('Symfony Blog')
    expect(wrapper.findAll('[data-run-trigger]').map((node) => node.text())).toEqual(['New article', 'Manual'])
    expect(wrapper.find('[data-webhook-generate]').exists()).toBe(false)
  })

  it('a clock task only tells a manual run apart', async () => {
    const { wrapper } = await setup(task(), { runs: [{ id: 1, status: 'success', started_at: '2030-01-01T07:30:00+00:00', trigger: 'schedule' }, { id: 2, status: 'success', started_at: '2029-12-31T07:30:00+00:00', trigger: 'manual' }] })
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

