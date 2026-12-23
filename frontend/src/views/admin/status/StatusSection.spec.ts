import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import StatusSection from './StatusSection.vue'

const status = {
  ok: false,
  version: '1.2.3',
  checks: [{ name: 'worker.chat', label: 'Worker for chat', ok: false, detail: 'no worker consumes chat' }],
  processes: [{ kind: 'worker', host: 'h1', serves: 'background', alive: true, beat_seconds_ago: 8, busy_for_seconds: null }],
  queues: [{ name: 'chat', messages: 2 }],
  jobs: [],
  late_tasks: 0,
}
const message = (id: string, replayable: boolean) => ({
  id,
  message: replayable ? 'SendEmailMessage' : 'UserMessage',
  transport: replayable ? 'background' : 'chat',
  failed_at: '2026-12-22T10:00:00+00:00',
  attempts: 1,
  error_class: 'RuntimeException',
  replayable,
  conversation_id: replayable ? null : 7,
  task_id: null,
  owner_id: null,
})

const calls: string[] = []

async function mountSection() {
  const wrapper = mount(StatusSection, { global: { stubs: { Icon: true } } })
  await flushPromises()
  return wrapper
}

describe('StatusSection', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    calls.length = 0
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        const request = input instanceof Request ? input : new Request(String(input), init)
        const path = new URL(request.url).pathname
        calls.push(`${request.method} ${path}`)
        const response =
          request.method === 'GET'
            ? new Response(JSON.stringify(path.endsWith('/status') ? status : { messages: [message('1', true), message('2', false)], total: 2 }), { headers: { 'Content-Type': 'application/json' } })
            : new Response(null, { status: 204 })
        Object.defineProperty(response, 'url', { value: request.url })
        return response
      }),
    )
  })
  afterEach(() => vi.unstubAllGlobals())

  it('shows what runs and what does not', async () => {
    const wrapper = await mountSection()

    expect(wrapper.text()).toContain('Worker for chat')
    expect(wrapper.text()).toContain('no worker consumes chat')
    expect(wrapper.text()).toContain('h1')
  })

  it('offers to send again only what may be', async () => {
    const wrapper = await mountSection()

    // the buttons are siblings of the element the attribute lands on: the line holds both
    const line = (id: string) => wrapper.findAll('li').find((li) => li.find(`[data-failed="${id}"]`).exists())!
    expect(line('1').find('[data-retry]').exists()).toBe(true)
    expect(line('2').find('[data-retry]').exists()).toBe(false)
    expect(line('2').find('[data-delete]').exists()).toBe(true)

    await line('1').find('[data-retry]').trigger('click')
    await flushPromises()

    expect(calls).toContain('POST /api/web/admin/failed-messages/1/retry')
    expect(calls.filter((c) => c === 'GET /api/web/admin/failed-messages')).toHaveLength(2)
  })
})
