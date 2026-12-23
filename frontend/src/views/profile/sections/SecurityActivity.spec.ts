import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import SecurityActivity from './SecurityActivity.vue'

const line = {
  id: 7,
  occurred_at: '2026-12-22T10:00:00+00:00',
  action: 'admin.quota_reset',
  label: 'Quota reset',
  success: true,
  actor: 'An administrator',
  subject: 'ada@example.test',
  target: 'ada@example.test',
  origin: 'web',
  ip: null,
  browser: null,
  details: [],
}

describe('SecurityActivity', () => {
  const urls: string[] = []

  beforeEach(() => {
    setActivePinia(createPinia())
    urls.length = 0
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        const request = input instanceof Request ? input : new Request(String(input), init)
        urls.push(new URL(request.url).pathname)
        const response = new Response(JSON.stringify({ events: [line], has_more: false }), { headers: { 'Content-Type': 'application/json' } })
        Object.defineProperty(response, 'url', { value: request.url })
        return response
      }),
    )
  })
  afterEach(() => vi.unstubAllGlobals())

  it('lists the account’s own lines, without an account column', async () => {
    const wrapper = mount(SecurityActivity, { global: { stubs: { Icon: true } } })
    await flushPromises()

    expect(urls).toEqual(['/api/web/me/security-events'])
    expect(wrapper.text()).toContain('Quota reset')
    expect(wrapper.find('li button').text()).not.toContain('ada@example.test')
    await wrapper.find('li button').trigger('click')
    const details = wrapper.find('[data-audit-details]').text()
    expect(details).toContain('An administrator')
    expect(details).not.toContain('audit.field.subject')
    expect(details).not.toContain('audit.field.ip')
    expect(wrapper.find('[data-more]').exists()).toBe(false)
  })
})
