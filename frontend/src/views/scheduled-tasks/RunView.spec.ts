import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { mercure } from '@/composables/useMercure'
import { setLocale } from '@/composables/useTrans'
import RunView from './RunView.vue'

vi.mock('@/composables/useConfirm', () => ({ confirm: vi.fn(async () => true) }))

const run = (extra: Record<string, unknown> = {}) => ({ id: 5, conversation_id: 9, status: 'success', started_at: '2030-01-01T07:30:00+00:00', finished_at: '2030-01-01T07:30:04+00:00', duration_ms: 4200, error_message: null, excerpt: null, conversation_uuid: 'chan-1', trigger: 'webhook', ...extra })
const message = (extra: Record<string, unknown> = {}) => ({ id: 88, role: 'assistant', content: 'The **answer**', error: false, has_reasoning: false, created_at: '2030-01-01T07:30:04+00:00', sources: [], model: 'fast', reasoning_mode: null, steps: [], duration_ms: 4200, attachments: [], author_name: null, ...extra })
const detail = (extra: Record<string, unknown> = {}) => ({ run: run(), steps: [], task_id: 4, task_title: 'Morning brief', message: message(), output: 'The answer', trigger_payload: null, previous_id: 4, next_id: 6, ...extra })

const json = (body: unknown, url: string, status = 200) => {
  const response = new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
  Object.defineProperty(response, 'url', { value: url })
  return response
}

async function setup(answer: Record<string, unknown>, path = '/scheduled-tasks/4/runs/5') {
  const calls: string[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const request = input instanceof Request ? input : new Request(String(input), init)
      const pathname = new URL(request.url, 'http://localhost').pathname
      calls.push(`${request.method} ${pathname}`)
      if (pathname === '/api/web/tiers') return Promise.resolve(json({ tiers: [{ name: 'fast', label: 'Fast', description: '', is_default: true, privacy: 'public', reasoning: null }] }, request.url))
      if (request.method === 'POST') return Promise.resolve(json({}, request.url, 202))
      if (pathname.startsWith('/api/web/conversations/')) return Promise.resolve(json({ id: 9, uuid: 'chan-1', messages: [], pending_approvals: [], running_turn: null, awaiting_reply: true, context_tokens: null }, request.url))
      return Promise.resolve(json(answer, request.url))
    }),
  )
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/scheduled-tasks', name: 'scheduled-tasks', component: { template: '<i />' } },
      { path: '/scheduled-tasks/:id', name: 'scheduled-task', component: { template: '<i />' } },
      { path: '/scheduled-tasks/:id/edit', component: { template: '<i />' } },
      { path: '/scheduled-tasks/:id/runs/:runId', name: 'scheduled-task-run', component: RunView },
      { path: '/chat/:uuid', component: { template: '<i />' } },
    ],
  })
  await router.push(path)
  const wrapper = mount(RunView, { global: { plugins: [router], stubs: { PageHeader: { template: '<div><slot name="actions" /></div>' } } } })
  await flushPromises()
  return { wrapper, calls, router }
}

describe('RunView', () => {
  beforeAll(() => setLocale('en'))
  beforeEach(() => setActivePinia(createPinia()))
  afterEach(() => vi.unstubAllGlobals())

  it('draws the bubble the run wrote, as the chat does', async () => {
    const { wrapper } = await setup(detail())
    expect(wrapper.find('[data-run-result]').html()).toContain('<strong>answer</strong>')
  })

  it('falls back on the plain text of a run from before runs pointed at their message', async () => {
    const { wrapper } = await setup(detail({ message: null, output: 'An **old** answer' }))
    expect(wrapper.find('[data-run-result]').html()).toContain('<strong>old</strong>')
  })

  it('shows a failed run without a bubble as an error, and one with an error row as the chat shows it', async () => {
    const bare = await setup(detail({ run: run({ status: 'failure', error_message: 'Quota reached' }), message: null, output: null }))
    expect(bare.wrapper.find('[data-run-result]').text()).toContain('Quota reached')

    const row = await setup(detail({ run: run({ status: 'failure' }), message: message({ error: true, content: 'The agent failed' }) }))
    expect(row.wrapper.find('[data-run-result]').text()).toContain('The agent failed')
  })

  it('a silent run shows its reason and what the turn did, with no bubble', async () => {
    const steps = [{ tool: 'web_fetch', label: 'Fetched a page', icon: 'lucide:globe', detail: 'shop.example', started_at: '2030-01-01T07:30:00+00:00', ended_at: '2030-01-01T07:30:02+00:00', ok: true, media: [], children: [], hosts: [], arguments: [] }]
    const { wrapper } = await setup(detail({ run: run({ status: 'silent' }), message: null, output: 'Price unchanged at 449 €', steps }))
    const silent = wrapper.find('[data-silent]')
    expect(silent.text()).toContain('Price unchanged at 449 €')
    expect(silent.text()).toContain('Fetched a page')
    expect(wrapper.find('[data-retry]').attributes('disabled')).toBeUndefined()
  })

  it('shows what set the run off as text, never as markup or Markdown', async () => {
    const { wrapper } = await setup(detail({ trigger_payload: '<img src=x onerror=alert(1)> **not bold**' }))
    const payload = wrapper.find('[data-trigger-payload]')
    expect(payload.find('pre').text()).toBe('<img src=x onerror=alert(1)> **not bold**')
    expect(payload.find('img').exists()).toBe(false)
    expect(payload.find('strong').exists()).toBe(false)
  })

  it('has no payload block when nothing set the run off', async () => {
    const { wrapper } = await setup(detail())
    expect(wrapper.find('[data-trigger-payload]').exists()).toBe(false)
  })

  it('puts the task edit, the retry and the thread in a labelled menu instead of a bare pencil', async () => {
    const { wrapper } = await setup(detail({ run: { ...detail().run, conversation_uuid: 'chan-1' } }))

    expect(wrapper.find('[aria-label="Edit"]').exists()).toBe(false)
    await wrapper.find('button[aria-label="Run options"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-menu-edit]').attributes('href')).toBe('/scheduled-tasks/4/edit')
    expect(wrapper.find('[data-menu-retry]').exists()).toBe(true)
    expect(wrapper.find('[data-menu-thread]').exists()).toBe(true)
  })

  it('names the neighbouring runs on a pager below the result', async () => {
    const { wrapper } = await setup(detail())
    expect(wrapper.find('[data-previous]').text()).toBe('Previous')
    expect(wrapper.find('[data-next]').text()).toBe('Next')
  })

  it('links to the neighbouring runs only where there is one', async () => {
    const both = await setup(detail())
    expect(both.wrapper.find('[data-previous]').attributes('href')).toBe('/scheduled-tasks/4/runs/4')
    expect(both.wrapper.find('[data-next]').attributes('href')).toBe('/scheduled-tasks/4/runs/6')

    const last = await setup(detail({ next_id: null, previous_id: null }))
    expect(last.wrapper.find('[data-previous]').exists()).toBe(false)
    expect(last.wrapper.find('[data-next]').exists()).toBe(false)
  })

  it('reloads when the address moves to another run', async () => {
    const { wrapper, router, calls } = await setup(detail())
    await router.push('/scheduled-tasks/4/runs/6')
    await flushPromises()
    expect(calls.filter((c) => c === 'GET /api/web/scheduled-tasks/4/runs/6')).toHaveLength(1)
    expect(wrapper.find('[data-run-result]').exists()).toBe(true)
  })

  it('marks the channel read once, when it opens', async () => {
    const { calls } = await setup(detail())
    expect(calls.filter((c) => c === 'POST /api/web/conversations/chan-1/read')).toHaveLength(1)
  })

  it('runs again with what set it off, and says so', async () => {
    const { wrapper, calls } = await setup(detail())
    await wrapper.find('[data-retry]').trigger('click')
    await flushPromises()
    expect(calls).toContain('POST /api/web/scheduled-tasks/4/runs/5/retry')
  })

  it('cannot be run again while it is still running', async () => {
    const { wrapper } = await setup(detail({ run: run({ status: 'running' }), message: null, output: null }))
    expect(wrapper.find('[data-retry]').attributes('disabled')).toBeDefined()
  })

  it('offers a question about a delivered result, which opens a conversation quoting it', async () => {
    const { wrapper } = await setup(detail())
    expect(wrapper.find('[data-run-question]').exists()).toBe(true)
  })

  it('offers none for a run that is going, silent or failed', async () => {
    for (const status of ['running', 'silent', 'failure']) {
      const { wrapper } = await setup(detail({ run: run({ status }), message: null, output: status === 'silent' ? 'quiet' : null }))
      expect(wrapper.find('[data-run-question]').exists()).toBe(false)
    }
  })

  it('opens the bubble in the thread', async () => {
    const { wrapper } = await setup(detail())
    expect(wrapper.find('[data-thread]').attributes('href')).toBe('/chat/chan-1#message-88')
  })

  describe('a run still going', () => {
    const live = () => detail({ run: run({ status: 'running', finished_at: null, duration_ms: null }), message: null, output: null })
    let push: (event: unknown) => void

    beforeEach(() => {
      vi.spyOn(mercure, 'subscribe').mockImplementation((listener) => {
        push = listener as (event: unknown) => void
        return () => undefined
      })
    })

    it('says it is running until the conversation sends something, and cannot be run again', async () => {
      const { wrapper } = await setup(live())
      expect(wrapper.find('[data-running]').exists()).toBe(true)
      expect(wrapper.find('[data-retry]').attributes('disabled')).toBeDefined()
    })

    it('builds the answer as the chat does, from the conversation events', async () => {
      const { wrapper } = await setup(live())
      push({ type: 'assistant_start', conversation_id: 9, stream_id: 's1', content: 'The ', has_reasoning: false })
      push({ type: 'assistant_update', conversation_id: 9, stream_id: 's1', content: 'The **answer** so far', final: false, has_reasoning: false, sources: [] })
      await flushPromises()

      expect(wrapper.find('[data-running]').exists()).toBe(false)
      expect(wrapper.html()).toContain('<strong>answer</strong>')
    })

    it('ignores the events of another conversation, and of a task_run', async () => {
      const { wrapper } = await setup(live())
      push({ type: 'assistant_update', conversation_id: 77, stream_id: 'x', content: 'Not mine', final: false, has_reasoning: false, sources: [] })
      push({ type: 'task_run', task_id: 4, run_id: 5, status: 'running', conversation_id: 9 })
      await flushPromises()
      expect(wrapper.text()).not.toContain('Not mine')
      expect(wrapper.find('[data-running]').exists()).toBe(true)
    })

    it('loads the persisted run when the turn completes', async () => {
      const { calls } = await setup(live())
      const before = calls.filter((c) => c === 'GET /api/web/scheduled-tasks/4/runs/5').length
      push({ type: 'turn_complete', conversation_id: 9 })
      await flushPromises()
      expect(calls.filter((c) => c === 'GET /api/web/scheduled-tasks/4/runs/5').length).toBe(before + 1)
    })
  })
})
