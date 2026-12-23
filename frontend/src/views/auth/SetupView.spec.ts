import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import SetupView from './SetupView.vue'

const bodies: unknown[] = []
let required = true

async function render(path: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/setup', name: 'setup', component: SetupView },
      { path: '/login', name: 'login', component: { template: '<i />' } },
    ],
  })
  await router.push(path)
  const wrapper = mount(SetupView, { global: { plugins: [router], stubs: { Icon: true, ThemeToggle: true } } })
  await flushPromises()
  return { wrapper, router }
}

describe('SetupView', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    bodies.length = 0
    required = true
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        const request = input instanceof Request ? input : new Request(String(input), init)
        if (request.method === 'POST') bodies.push(await request.clone().json())
        const response =
          request.method === 'POST' ? new Response(null, { status: 201 }) : new Response(JSON.stringify({ required }), { headers: { 'Content-Type': 'application/json' } })
        Object.defineProperty(response, 'url', { value: request.url })
        return response
      }),
    )
  })
  afterEach(() => vi.unstubAllGlobals())

  it('sends the token of the address, drops it from the URL, then goes to the login page', async () => {
    const { wrapper, router } = await render('/setup#token=abc')
    expect(router.currentRoute.value.hash).toBe('')

    await wrapper.find('#email').setValue('boss@example.com')
    await wrapper.find('#password').setValue('correct horse')
    await wrapper.find('#confirmation').setValue('correct horse')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(bodies).toEqual([{ token: 'abc', email: 'boss@example.com', password: 'correct horse', first_name: '', last_name: '' }])
    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('login'))
  })

  it('says where to find the address when there is no token', async () => {
    const { wrapper } = await render('/setup')

    expect(wrapper.find('[data-no-token]').exists()).toBe(true)
    expect(wrapper.find('form').exists()).toBe(false)
  })

  it('has nothing to offer once an account exists', async () => {
    required = false
    const { router } = await render('/setup#token=abc')

    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('login'))
  })
})
