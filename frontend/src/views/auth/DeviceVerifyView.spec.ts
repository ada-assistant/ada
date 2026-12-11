import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import DeviceVerifyView from './DeviceVerifyView.vue'

function stubReauthRequired(): void {
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      const response = new Response(JSON.stringify({ status: 403, code: 'reauth_required' }), { status: 403, headers: { 'Content-Type': 'application/problem+json' } })
      Object.defineProperty(response, 'url', { value: request.url })
      return response
    }),
  )
}

describe('DeviceVerifyView', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    stubReauthRequired()
  })
  afterEach(() => vi.unstubAllGlobals())

  it('sends a stale login through the login form and comes back with the typed code', async () => {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/devices/verify', name: 'device-verify', component: DeviceVerifyView },
        { path: '/login', name: 'login', component: { template: '<i />' } },
      ],
    })
    await router.push('/devices/verify')
    const wrapper = mount(DeviceVerifyView, { global: { plugins: [router], stubs: { PageHeader: true } } })

    await wrapper.find('#userCode').setValue('WDJB-MJHT')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    const route = router.currentRoute.value
    expect(route.name).toBe('login')
    expect(route.query.reauth).toBe('1')
    expect(route.query.redirect).toBe('/devices/verify?user_code=WDJB-MJHT')
  })
})
