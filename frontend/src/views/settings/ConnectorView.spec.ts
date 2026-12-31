import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { setLocale } from '@/composables/useTrans'
import { useToastStore } from '@/stores/toasts'
import ConnectorView from './ConnectorView.vue'

const json = (body: unknown, url: string, status = 200) => {
  const response = new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
  Object.defineProperty(response, 'url', { value: url })
  return response
}

const tool = (name: string, read_only: boolean, permission: string) => ({ name, title: null, description: `${name} tool`, read_only, permission })
const detail = (over: Record<string, unknown> = {}, connection = 'connected') => ({
  connector: {
    id: 3,
    label: 'Cookbook',
    slug: 'cookbook',
    url_host: 'cookbook.example.test',
    auth_mode: 'oauth_now',
    privacy: 'private',
    allow_terminal: false,
    connection,
    header_names: ['X-Api-Key'],
    sync: { status: 'ok', checked_at: new Date(Date.now() - 3600_000).toISOString(), error: null, item_count: 3 },
    created_at: '2029-11-20T10:00:00+00:00',
  },
  instructions: null,
  tools: [tool('get_recipe', true, 'allow'), tool('search_recipes', true, 'allow'), tool('add_meal', false, 'ask_user')],
  read_only_default: 'allow',
  write_default: 'ask_user',
  ...over,
})

async function setup(path: string, body: unknown, answer?: (request: Request) => Response | null) {
  const sent: { method: string; path: string; body: unknown }[] = []
  const assign = vi.fn()
  vi.stubGlobal('location', { ...window.location, assign })
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      if (request.method !== 'GET') sent.push({ method: request.method, path: new URL(request.url).pathname, body: await request.clone().json().catch(() => null) })
      return answer?.(request) ?? json(body, request.url)
    }),
  )
  const page = { template: '<i />' }
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/settings/customize', name: 'customize', component: page },
      { path: '/settings/connectors/:id', name: 'connector', component: ConnectorView },
      { path: '/settings/connectors/:id/edit', name: 'connector-edit', component: page },
    ],
  })
  await router.push(path)
  const wrapper = mount(ConnectorView, { global: { plugins: [router], stubs: { PageHeader: true } } })
  await flushPromises()
  return { wrapper, router, sent, assign }
}

describe('ConnectorView', () => {
  beforeAll(() => setLocale('en'))
  beforeEach(() => setActivePinia(createPinia()))
  afterEach(() => vi.unstubAllGlobals())

  it('shows the server, how it is signed in to, and its tools in two groups', async () => {
    const { wrapper } = await setup('/settings/connectors/3', detail())
    const text = wrapper.text()
    expect(text).toContain('Cookbook')
    expect(text).toContain('cookbook.example.test')
    expect(text).toContain('Connected')
    expect(text).toContain('Read-only tools')
    expect(text).toContain('Write and delete tools')
    expect(text).toContain('Sent with every request: X-Api-Key')
    expect(wrapper.findAll('section li')).toHaveLength(3)
  })

  it('asks to sign in before showing any tool, and does so from the bar', async () => {
    const { wrapper, sent, assign } = await setup('/settings/connectors/3', detail({ tools: [] }, 'disconnected'), (request) =>
      request.method === 'POST' ? json({ authorization_url: 'https://auth.example.test/authorize' }, request.url) : null,
    )
    expect(wrapper.text()).toContain('Sign-in needed')
    expect(wrapper.text()).toContain('Sign in to this server to see its tools')
    expect(wrapper.find('section li').exists()).toBe(false)

    await wrapper.findAll('button').find((b) => b.text() === 'Sign in')!.trigger('click')
    await flushPromises()

    expect(sent).toEqual([{ method: 'POST', path: '/api/web/connectors/3/authorize', body: { return_to: '/settings/connectors/3' } }])
    expect(assign).toHaveBeenCalledWith('https://auth.example.test/authorize')
  })

  it('saves a tool permission at once, and shows what the server answers', async () => {
    const { wrapper, sent } = await setup('/settings/connectors/3', detail(), (request) =>
      request.method === 'PUT' ? json(detail({ tools: [tool('get_recipe', true, 'allow'), tool('search_recipes', true, 'allow'), tool('add_meal', false, 'deny')], write_default: 'ask_user' }), request.url) : null,
    )

    await wrapper.findAll('section')[1].find('[role="radio"][aria-label="Blocked"]').trigger('click')
    await flushPromises()

    expect(sent).toEqual([{ method: 'PUT', path: '/api/web/connectors/3/permissions', body: { tools: { add_meal: 'deny' }, read_only_default: null, write_default: null } }])
    const radios = wrapper.findAll('section')[1].findAll('[role="radio"]')
    expect(radios.map((r) => r.attributes('aria-checked'))).toEqual(['false', 'false', 'true'])
  })

  it('opens the connector to the terminal with its switch, off by default', async () => {
    const opened = { ...detail().connector, allow_terminal: true }
    const { wrapper, sent } = await setup('/settings/connectors/3', detail(), (request) => (request.method === 'PATCH' ? json(opened, request.url) : null))
    const toggle = wrapper.find<HTMLInputElement>('#connector-terminal')
    expect(toggle.element.checked).toBe(false)

    await toggle.setValue(true)
    await flushPromises()

    expect(sent).toEqual([{ method: 'PATCH', path: '/api/web/connectors/3/settings', body: { allow_terminal: true } }])
    expect(wrapper.find<HTMLInputElement>('#connector-terminal').element.checked).toBe(true)
  })

  it('leaves the connector closed to the terminal when the server refuses', async () => {
    const { wrapper } = await setup('/settings/connectors/3', detail(), (request) => (request.method === 'PATCH' ? json({ detail: 'Nope' }, request.url, 500) : null))

    await wrapper.find('#connector-terminal').setValue(true)
    await flushPromises()

    expect(wrapper.find<HTMLInputElement>('#connector-terminal').element.checked).toBe(false)
  })

  it('applies a group choice to every tool of the group and to its default', async () => {
    const { wrapper, sent } = await setup('/settings/connectors/3', detail(), (request) => (request.method === 'PUT' ? json(detail(), request.url) : null))

    await wrapper.findAll('select')[0].setValue('deny')
    await flushPromises()

    expect(sent[0].body).toEqual({ tools: { get_recipe: 'deny', search_recipes: 'deny' }, read_only_default: 'deny', write_default: null })
  })

  it('puts the previous permission back and says so when the server refuses', async () => {
    const { wrapper } = await setup('/settings/connectors/3', detail(), (request) => (request.method === 'PUT' ? json({ detail: 'Nope' }, request.url, 500) : null))

    await wrapper.findAll('section')[1].find('[role="radio"][aria-label="Blocked"]').trigger('click')
    await flushPromises()

    const radios = wrapper.findAll('section')[1].findAll('[role="radio"]')
    expect(radios.map((r) => r.attributes('aria-checked'))).toEqual(['false', 'true', 'false'])
    expect(useToastStore().items.map((t) => t.message)).toEqual(['Nope'])
  })

  it('welcomes a connector back from the server\'s sign-in page, then drops the flag from the URL', async () => {
    const { router } = await setup('/settings/connectors/3?connected=1', detail())
    expect(useToastStore().items.map((t) => t.message)).toEqual(['Connector signed in'])
    await flushPromises()
    expect(router.currentRoute.value.query).toEqual({})
  })

  it('reports a sign-in that failed on its way back', async () => {
    await setup('/settings/connectors/3?oauth_error=oauth_invalid_state', detail({}, 'disconnected'))
    expect(useToastStore().items.map((t) => t.message)).toEqual(['The sign-in expired: try again.'])
  })

  it('explains a server that could not be read, whose last tools are still listed', async () => {
    const base = detail()
    const failed = { ...base, connector: { ...base.connector, sync: { status: 'error', checked_at: new Date(Date.now() - 3600_000).toISOString(), error: 'auth_required', item_count: 3 } } }
    const { wrapper } = await setup('/settings/connectors/3', failed)
    expect(wrapper.text()).toContain('the server requires you to sign in')
    expect(wrapper.findAll('section li')).toHaveLength(3)
  })
})
