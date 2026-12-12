import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { answerReauth, reauthState } from '@/lib/reauth'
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
  afterEach(() => {
    answerReauth(false)
    vi.unstubAllGlobals()
  })

  it('confirms the identity in a dialog and keeps the typed code and the page', async () => {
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

    expect(reauthState.open).toBe(true)
    expect(fetch).toHaveBeenCalledTimes(1)
    answerReauth(true)
    await flushPromises()

    // replayed once, refused again: the form says so instead of asking forever
    expect(fetch).toHaveBeenCalledTimes(2)
    expect(reauthState.open).toBe(false)
    expect(router.currentRoute.value.name).toBe('device-verify')
    expect((wrapper.find('#userCode').element as HTMLInputElement).value).toBe('WDJB-MJHT')
  })

  it('leaves the form untouched when the dialog is closed', async () => {
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/devices/verify', name: 'device-verify', component: DeviceVerifyView }] })
    await router.push('/devices/verify')
    const wrapper = mount(DeviceVerifyView, { global: { plugins: [router], stubs: { PageHeader: true } } })

    await wrapper.find('#userCode').setValue('WDJB-MJHT')
    await wrapper.find('form').trigger('submit')
    await flushPromises()
    answerReauth(false)
    await flushPromises()

    expect(fetch).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[role=alert]').exists()).toBe(false)
    expect((wrapper.find('#userCode').element as HTMLInputElement).value).toBe('WDJB-MJHT')
  })
})
