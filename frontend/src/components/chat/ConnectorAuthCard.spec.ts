import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useToastStore } from '@/stores/toasts'
import ConnectorAuthCard from './ConnectorAuthCard.vue'

const json = (body: unknown, url: string, status = 200) => {
  const response = new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
  Object.defineProperty(response, 'url', { value: url })
  return response
}

async function setup(answer: (request: Request) => Response) {
  const sent: { path: string; body: unknown }[] = []
  const assign = vi.fn()
  vi.stubGlobal('location', { ...window.location, assign })
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      sent.push({ path: new URL(request.url).pathname, body: await request.clone().json() })
      return answer(request)
    }),
  )
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/chat/:uuid', component: { template: '<i />' } }] })
  await router.push('/chat/abc')
  const wrapper = mount(ConnectorAuthCard, { props: { auth: { connector_id: 3, label: 'Cookbook' } }, global: { plugins: [router], stubs: { Icon: true } } })
  return { wrapper, sent, assign }
}

describe('ConnectorAuthCard', () => {
  beforeEach(() => setActivePinia(createPinia()))
  afterEach(() => vi.unstubAllGlobals())

  it('names the connector that needs a sign-in', async () => {
    const { wrapper } = await setup((r) => json({}, r.url))
    expect(wrapper.text()).toContain('connector.auth_card.text')
    expect(wrapper.find('button').text()).toBe('connector.connect')
  })

  it('sends the browser to the sign-in page, and asks to come back to this conversation', async () => {
    const { wrapper, sent, assign } = await setup((r) => json({ authorization_url: 'https://auth.example.test/authorize?state=s' }, r.url))

    await wrapper.find('button').trigger('click')
    await flushPromises()

    expect(sent).toEqual([{ path: '/api/web/connectors/3/authorize', body: { return_to: '/chat/abc' } }])
    expect(assign).toHaveBeenCalledWith('https://auth.example.test/authorize?state=s')
  })

  it('words a refusal and lets the user try again', async () => {
    const { wrapper, assign } = await setup((r) => json({ code: 'oauth_registration_unavailable', detail: 'raw' }, r.url, 422))

    await wrapper.find('button').trigger('click')
    await flushPromises()

    expect(assign).not.toHaveBeenCalled()
    expect(useToastStore().items.map((t) => t.message)).toEqual(['connector.oauth.registration_unavailable'])
    expect(wrapper.find('button').attributes('disabled')).toBeUndefined()
  })
})
