import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import UsageSection from './UsageSection.vue'

const paths: string[] = []

describe('profile: usage', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    paths.length = 0
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        const request = input instanceof Request ? input : new Request(String(input))
        const path = new URL(request.url).pathname
        paths.push(path)
        const line = { key: 'fast', label: 'Fast', model: 'small', input_tokens: 10, output_tokens: 2, cached_input_tokens: 0, weighted_input_tokens: 10, weighted_output_tokens: 2, units: 1, cost: null }
        const body = path.endsWith('/history')
          ? { months: [{ month: '2026-11', rows: [line], total: line }], currency: 'EUR' }
          : { input_used: 1, input_quota: 10, output_used: 1, output_quota: 10, is_exhausted: false, reset_date: '2027-01-01T00:00:00Z' }
        const response = new Response(JSON.stringify(body), { headers: { 'Content-Type': 'application/json' } })
        Object.defineProperty(response, 'url', { value: request.url })
        return response
      }),
    )
  })
  afterEach(() => vi.unstubAllGlobals())

  it('asks for the previous months only once they are opened', async () => {
    const wrapper = mount(UsageSection, { global: { stubs: { Icon: true } } })
    await flushPromises()
    expect(paths).toEqual(['/api/web/me/usage'])

    await wrapper.find('[data-history]').trigger('click')
    await flushPromises()

    expect(paths).toContain('/api/web/me/usage/history')
    expect(wrapper.text()).toContain('November 2026')
    expect(wrapper.text()).toContain('Fast · small')
  })
})
