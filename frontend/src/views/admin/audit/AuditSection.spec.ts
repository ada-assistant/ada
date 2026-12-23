import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { components } from '@/api/schema'
import AuditSection from './AuditSection.vue'

type AuditEvent = components['schemas']['AuditEventResource']

const event = (id: number, extra: Partial<AuditEvent> = {}): AuditEvent => ({
  id,
  occurred_at: '2026-12-22T10:00:00+00:00',
  action: 'login.succeeded',
  label: 'Signed in',
  success: true,
  actor: 'ada@example.test',
  subject: null,
  target: null,
  origin: 'web',
  ip: '203.0.113.9',
  browser: 'Firefox · macOS',
  details: [{ key: 'method', label: 'Method', value: 'Password' }],
  ...extra,
})

const queries: URLSearchParams[] = []

async function mountSection(path = '/admin/audit') {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/admin/audit', component: { template: '<i />' } }] })
  await router.push(path)
  const wrapper = mount(AuditSection, { global: { plugins: [router], stubs: { Icon: true } } })
  await flushPromises()
  return { wrapper, router }
}

describe('AuditSection', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    queries.length = 0
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        const request = input instanceof Request ? input : new Request(String(input), init)
        const query = new URL(request.url).searchParams
        queries.push(query)
        const body = query.has('before') ? { events: [event(1)], has_more: false } : { events: [event(2, { success: false, label: 'Sign-in refused' })], has_more: true }
        const response = new Response(JSON.stringify(body), { headers: { 'Content-Type': 'application/json' } })
        Object.defineProperty(response, 'url', { value: request.url })
        return response
      }),
    )
  })
  afterEach(() => vi.unstubAllGlobals())

  it('reads the filters of the URL, and exports what is on screen', async () => {
    const { wrapper } = await mountSection('/admin/audit?outcome=failure&family=login&user=ada&from=2026-12-01')

    expect(Object.fromEntries(queries[0])).toEqual({ outcome: 'failure', family: 'login', user: 'ada', from: '2026-12-01' })
    expect(wrapper.find('[data-export]').attributes('href')).toBe('/api/web/admin/audit/export?outcome=failure&family=login&user=ada&from=2026-12-01')
  })

  it('reads the list again when a filter changes', async () => {
    const { wrapper, router } = await mountSection()

    await wrapper.find('#audit_family').setValue('device')
    await flushPromises()

    expect(router.currentRoute.value.query).toEqual({ family: 'device' })
    expect(queries.at(-1)?.get('family')).toBe('device')
  })

  it('shows what a line holds when it is opened, and marks a failure', async () => {
    const { wrapper } = await mountSection()

    expect(wrapper.text()).toContain('audit.failure')
    expect(wrapper.find('[data-audit-details]').exists()).toBe(false)
    await wrapper.find('li button').trigger('click')

    const details = wrapper.find('[data-audit-details]').text()
    expect(details).toContain('203.0.113.9')
    expect(details).toContain('Password')
  })

  it('adds the next page under the first, from the last line shown', async () => {
    const { wrapper } = await mountSection()

    await wrapper.find('[data-more]').trigger('click')
    await flushPromises()

    expect(queries.at(-1)?.get('before')).toBe('2')
    expect(wrapper.findAll('li button')).toHaveLength(2)
    expect(wrapper.find('[data-more]').exists()).toBe(false)
  })
})
