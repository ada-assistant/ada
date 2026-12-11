import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { setLocale } from '@/composables/useTrans'
import ConnectorFormView from './ConnectorFormView.vue'

const json = (body: unknown, url: string, status = 200) => {
  const response = new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
  Object.defineProperty(response, 'url', { value: url })
  return response
}

const stored = {
  connector: { id: 3, label: 'Cookbook', slug: 'cookbook', url_host: 'cookbook.example.test', auth_mode: 'oauth_now', privacy: 'public', connection: 'connected', header_names: ['X-Api-Key'], oauth_client_mode: 'manual', oauth_client_id: 'mine', sync: { status: 'ok' }, created_at: '2029-11-20T10:00:00+00:00' },
  tools: [],
}

interface Options {
  probe?: { auth: string; registration: string | null } | 'fail'
  saved?: Record<string, unknown>
  status?: number
  body?: unknown
}

async function setup(path: string, options: Options = {}) {
  const sent: { method: string; path: string; body: unknown }[] = []
  const assign = vi.fn()
  vi.stubGlobal('location', { ...window.location, origin: 'https://ada.example.test', assign })
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      const pathname = new URL(request.url).pathname
      if (pathname.endsWith('/probe')) {
        sent.push({ method: 'POST', path: pathname, body: await request.clone().json() })
        return options.probe === 'fail' ? json({ detail: 'down' }, request.url, 422) : json(options.probe ?? { auth: 'none', registration: null }, request.url)
      }
      if (pathname.endsWith('/authorize')) {
        sent.push({ method: 'POST', path: pathname, body: await request.clone().json() })
        return json({ authorization_url: 'https://auth.example.test/authorize' }, request.url)
      }
      if (request.method === 'GET') return json(stored, request.url)
      sent.push({ method: request.method, path: pathname, body: await request.clone().json() })
      return json(options.body ?? { id: 3, label: 'Cookbook', connection: 'none', ...options.saved }, request.url, options.status ?? (request.method === 'POST' ? 201 : 200))
    }),
  )
  const page = { template: '<i />' }
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/settings/customize', name: 'customize', component: page },
      { path: '/settings/connectors/new', component: ConnectorFormView },
      { path: '/settings/connectors/:id', name: 'connector', component: page },
      { path: '/settings/connectors/:id/edit', component: ConnectorFormView },
    ],
  })
  await router.push(path)
  const wrapper = mount(ConnectorFormView, { global: { plugins: [router], stubs: { PageHeader: true } } })
  await flushPromises()
  return { wrapper, router, sent, assign }
}

const typeUrl = async (wrapper: Awaited<ReturnType<typeof setup>>['wrapper'], url: string) => {
  await wrapper.find('input#url').setValue(url)
  await vi.advanceTimersByTimeAsync(700)
  await flushPromises()
}
const radio = (wrapper: Awaited<ReturnType<typeof setup>>['wrapper'], name: string, value: string) => wrapper.find<HTMLInputElement>(`input[name="${name}"][value="${value}"]`)

describe('ConnectorFormView', () => {
  beforeEach(async () => {
    vi.useFakeTimers()
    setActivePinia(createPinia())
    await setLocale('en')
  })
  afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
  })

  it('proposes signing in now when the server asks for OAuth, and says it detected it', async () => {
    const { wrapper, sent } = await setup('/settings/connectors/new', { probe: { auth: 'oauth', registration: 'dynamic' } })
    await typeUrl(wrapper, 'https://cookbook.example.test/_mcp')

    expect(sent[0]).toEqual({ method: 'POST', path: '/api/web/connectors/probe', body: { url: 'https://cookbook.example.test/_mcp' } })
    expect(radio(wrapper, 'auth_mode', 'oauth_now').element.checked).toBe(true)
    expect(wrapper.text()).toContain('This server asks you to sign in with OAuth.')
    expect(wrapper.text()).toContain('Detected')
    expect(wrapper.text()).toContain('OAuth client')
  })

  it('proposes no sign-in for an open server, with the warning about API keys', async () => {
    const { wrapper } = await setup('/settings/connectors/new', { probe: { auth: 'none', registration: null } })
    await typeUrl(wrapper, 'https://open.example.test/mcp')

    expect(radio(wrapper, 'auth_mode', 'none').element.checked).toBe(true)
    expect(wrapper.text()).toContain('anyone with the server’s address can use it')
    expect(wrapper.text()).not.toContain('Register automatically')
  })

  it('does not overrule the choice the user made', async () => {
    const { wrapper } = await setup('/settings/connectors/new', { probe: { auth: 'oauth', registration: 'dynamic' } })
    await radio(wrapper, 'auth_mode', 'oauth_on_demand').setValue()
    await typeUrl(wrapper, 'https://cookbook.example.test/_mcp')

    expect(radio(wrapper, 'auth_mode', 'oauth_on_demand').element.checked).toBe(true)
  })

  it('asks for a client of its own when the server cannot register one', async () => {
    const { wrapper } = await setup('/settings/connectors/new', { probe: { auth: 'oauth', registration: 'manual' } })
    await typeUrl(wrapper, 'https://cookbook.example.test/_mcp')

    expect(radio(wrapper, 'client_mode', 'manual').element.checked).toBe(true)
    expect(radio(wrapper, 'client_mode', 'dynamic').element.disabled).toBe(true)
    expect(wrapper.find('input#client_id').exists()).toBe(true)
    // the redirect URI to allow is this very instance's
    expect(wrapper.text()).toContain('https://ada.example.test/api/web/connectors/oauth/callback')
    // its own breakable block, so a long address cannot widen the card
    expect(wrapper.find('code.break-all').text()).toBe('https://ada.example.test/api/web/connectors/oauth/callback')
  })

  it('stays quiet about a server it cannot check, and still lets the user choose', async () => {
    const { wrapper } = await setup('/settings/connectors/new', { probe: 'fail' })
    await typeUrl(wrapper, 'https://cookbook.example.test/_mcp')

    expect(wrapper.text()).toContain('This address could not be checked yet')
    expect(wrapper.findAll('input[name="auth_mode"]')).toHaveLength(3)
  })

  it('creates an open connector with its headers and opens its page', async () => {
    const { wrapper, router, sent } = await setup('/settings/connectors/new')
    await wrapper.find('input#label').setValue('Cookbook')
    await typeUrl(wrapper, 'https://cookbook.example.test/_mcp')
    await wrapper.findAll('button').find((b) => b.text() === 'Add a header')!.trigger('click')
    const [name, value] = wrapper.findAll('input').filter((i) => i.attributes('aria-label') === 'Header name' || i.attributes('aria-label') === 'Value')
    await name.setValue('X-Api-Key')
    await value.setValue('s3cret')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(sent.at(-1)).toEqual({
      method: 'POST',
      path: '/api/web/connectors',
      body: { label: 'Cookbook', url: 'https://cookbook.example.test/_mcp', auth_mode: 'none', privacy: 'private', headers: { 'X-Api-Key': 's3cret' }, oauth_client_mode: null, oauth_client_id: null, oauth_client_secret: null },
    })
    expect(router.currentRoute.value.name).toBe('connector')
    expect(router.currentRoute.value.params.id).toBe('3')
  })

  it('goes straight to the sign-in page after creating an OAuth connector', async () => {
    const { wrapper, sent, assign, router } = await setup('/settings/connectors/new', { probe: { auth: 'oauth', registration: 'dynamic' }, saved: { connection: 'disconnected' } })
    await wrapper.find('input#label').setValue('Cookbook')
    await typeUrl(wrapper, 'https://cookbook.example.test/_mcp')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(sent.at(-1)).toEqual({ method: 'POST', path: '/api/web/connectors/3/authorize', body: { return_to: '/settings/connectors/3' } })
    expect(assign).toHaveBeenCalledWith('https://auth.example.test/authorize')
    // the browser is leaving: the SPA does not navigate on its own
    expect(router.currentRoute.value.name).not.toBe('connector')
  })

  it('sends a manual client only when that is the way chosen', async () => {
    const { wrapper, sent } = await setup('/settings/connectors/new', { probe: { auth: 'oauth', registration: 'manual' }, saved: { connection: 'disconnected' } })
    await wrapper.find('input#label').setValue('Cookbook')
    await typeUrl(wrapper, 'https://cookbook.example.test/_mcp')
    await wrapper.find('input#client_id').setValue('my-client')
    await wrapper.find('input#client_secret').setValue('my-secret')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    const body = sent.find((s) => s.path === '/api/web/connectors')!.body
    expect(body).toMatchObject({ auth_mode: 'oauth_now', oauth_client_mode: 'manual', oauth_client_id: 'my-client', oauth_client_secret: 'my-secret' })
  })

  it('loads a connector for editing with the secrets left blank, and keeps them when saved as is', async () => {
    const { wrapper, sent } = await setup('/settings/connectors/3/edit')
    expect((wrapper.find('input#label').element as HTMLInputElement).value).toBe('Cookbook')
    expect((wrapper.find('input#url').element as HTMLInputElement).value).toBe('')
    expect(radio(wrapper, 'auth_mode', 'oauth_now').element.checked).toBe(true)
    expect((wrapper.find('input#client_id').element as HTMLInputElement).value).toBe('mine')
    const header = wrapper.findAll('input').filter((i) => i.attributes('aria-label') === 'Header name')
    expect((header[0].element as HTMLInputElement).value).toBe('X-Api-Key')
    expect(header[0].attributes('disabled')).toBeDefined()

    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(sent.at(-1)).toEqual({
      method: 'PUT',
      path: '/api/web/connectors/3',
      body: { label: 'Cookbook', url: null, auth_mode: 'oauth_now', privacy: 'public', headers: { 'X-Api-Key': '' }, oauth_client_mode: 'manual', oauth_client_id: 'mine', oauth_client_secret: null },
    })
  })

  it('does not re-check the address of a connector being edited until it is changed', async () => {
    const { sent } = await setup('/settings/connectors/3/edit')
    expect(sent.filter((s) => s.path.endsWith('/probe'))).toEqual([])
  })

  it('offers at most four headers', async () => {
    const { wrapper } = await setup('/settings/connectors/new')
    const add = () => wrapper.findAll('button').find((b) => b.text() === 'Add a header')!
    for (let i = 0; i < 4; i++) await add().trigger('click')

    expect(wrapper.findAll('input').filter((i) => i.attributes('aria-label') === 'Header name')).toHaveLength(4)
    expect(add().attributes('disabled')).toBeDefined()
  })

  it('removes a header row', async () => {
    const { wrapper } = await setup('/settings/connectors/new')
    await wrapper.findAll('button').find((b) => b.text() === 'Add a header')!.trigger('click')
    await wrapper.find('button[aria-label="Remove this header"]').trigger('click')

    expect(wrapper.findAll('input').filter((i) => i.attributes('aria-label') === 'Header name')).toHaveLength(0)
  })

  it('shows the server\'s reason next to the field it is about', async () => {
    const violation = { violations: [{ propertyPath: 'url', title: 'Could not read the MCP server: boom' }] }
    const { wrapper, router } = await setup('/settings/connectors/new', { body: violation, status: 422 })
    await wrapper.find('input#label').setValue('Cookbook')
    await typeUrl(wrapper, 'https://cookbook.example.test/_mcp')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(wrapper.text()).toContain('Could not read the MCP server: boom')
    expect(router.currentRoute.value.path).toBe('/settings/connectors/new')
  })
})
