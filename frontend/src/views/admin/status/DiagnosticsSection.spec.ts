import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useToastStore } from '@/stores/toasts'
import DiagnosticsSection from './DiagnosticsSection.vue'

const calls: string[] = []

describe('DiagnosticsSection', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    calls.length = 0
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        const request = input instanceof Request ? input : new Request(String(input), init)
        calls.push(`${request.method} ${new URL(request.url).pathname}`)
        const body =
          request.method === 'GET'
            ? { findings: [{ id: 'mailer', level: 'warning', label: 'No e-mail is sent' }], models: ['small'], push_subscriptions: 0 }
            : { ok: false, error_class: 'TransportException', duration_ms: 3 }
        const response = new Response(JSON.stringify(body), { headers: { 'Content-Type': 'application/json' } })
        Object.defineProperty(response, 'url', { value: request.url })
        return response
      }),
    )
  })
  afterEach(() => vi.unstubAllGlobals())

  it('lists the findings and reports a failed try', async () => {
    const wrapper = mount(DiagnosticsSection, { global: { stubs: { Icon: true } } })
    await flushPromises()
    expect(wrapper.find('[data-finding="mailer"]').text()).toContain('No e-mail is sent')

    await wrapper.find('[data-try="model:small"]').trigger('click')
    await flushPromises()

    expect(calls).toContain('POST /api/web/admin/diagnostics/models/small')
    expect(JSON.stringify(useToastStore().$state)).toContain('admin.diagnostics.failed')
  })
})
