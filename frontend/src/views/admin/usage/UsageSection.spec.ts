import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import type { UsageRow } from '@/lib/usage'
import UsageSection from './UsageSection.vue'

const row = (key: string, extra: Partial<UsageRow> = {}): UsageRow => ({
  key,
  label: '',
  model: '',
  input_tokens: 1000,
  output_tokens: 100,
  cached_input_tokens: 0,
  weighted_input_tokens: 1000,
  weighted_output_tokens: 100,
  units: 1,
  cost: null,
  ...extra,
})

const queries: URLSearchParams[] = []
let status = 200

async function mountSection(path = '/admin/usage') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/admin/usage', component: { template: '<i />' } },
      { path: '/admin/users/:id', name: 'admin-user', component: { template: '<i />' } },
    ],
  })
  await router.push(path)
  const wrapper = mount(UsageSection, { global: { plugins: [router], stubs: { Icon: true } } })
  await flushPromises()
  return { wrapper, router }
}

describe('administration: usage', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    queries.length = 0
    status = 200
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        const request = input instanceof Request ? input : new Request(String(input))
        queries.push(new URL(request.url).searchParams)
        const rows = [row('7', { label: 'ada@example.test', cost: 1.5 }), row('deleted')]
        const body = status === 200 ? { rows, total: row('total', { cost: 1.5 }), currency: 'EUR', from: '2026-12-01', to: '2026-12-23' } : { code: 'invalid_period', detail: 'A period starts before it ends.', status }
        const response = new Response(JSON.stringify(body), { status, headers: { 'Content-Type': status === 200 ? 'application/json' : 'application/problem+json' } })
        Object.defineProperty(response, 'url', { value: request.url })
        return response
      }),
    )
  })
  afterEach(() => vi.unstubAllGlobals())

  it('lists who consumed what, links an account and names what has none', async () => {
    const { wrapper } = await mountSection()

    const rows = wrapper.findAll('[data-usage-row]')
    expect(rows).toHaveLength(2)
    expect(rows[0].find('a').attributes('href')).toBe('/admin/users/7')
    expect(rows[0].text()).toContain('€1.50')
    expect(rows[1].find('a').exists()).toBe(false)
    expect(rows[1].text()).toContain('usage.account.deleted')
    expect(rows[1].text()).toContain('—')
    expect(queries[0].get('group_by')).toBe('user')
  })

  it('takes the period and the grouping from the address, for the list and the export', async () => {
    const { wrapper } = await mountSection('/admin/usage?from=2026-11-01&group=model')

    expect(queries[0].get('from')).toBe('2026-11-01')
    expect(queries[0].get('group_by')).toBe('model')
    expect(wrapper.find('[data-export]').attributes('href')).toBe('/api/web/admin/usage/export?from=2026-11-01')
  })

  it('shows why a period was refused', async () => {
    status = 422

    const { wrapper } = await mountSection('/admin/usage?from=2027-01-01')

    expect(wrapper.text()).toContain('A period starts before it ends.')
  })
})
