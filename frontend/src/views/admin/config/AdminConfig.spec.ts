import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { routes } from '@/router'
import { useAuthStore } from '@/stores/auth'
import { useTiersStore } from '@/stores/tiers'

const report = (tiers: unknown[] = [{ name: 'fast' }]) => ({ error: null, tiers, memory_model: 'mistral-small-latest', warnings: [], known_channels: ['telegram', 'slack'] })

// what the API hands out: no secret, and the paths of those that are stored
const stored = () => ({
  revision: 4,
  document: {
    platforms: { mistral: { base_url: 'https://api.mistral.ai' }, local: { base_url: 'http://ollama:11434' } },
    models: { small: { platform: 'mistral', model: 'mistral-small-latest', privacy: 'public', reasoning: { off: { label: 'Off', options: {} } } } },
    agents: { fast: { model: 'small', label: 'Fast', default: true }, deep: { model: 'small', label: 'Deep', surfaces: ['web'] } },
    channels: { telegram: {} },
    advanced: { max_tool_calls: 12, memory: { model: 'small', keep_recent: 8 }, device: { call_timeout: 30 } },
  },
  secrets: ['platforms.mistral.api_key', 'channels.telegram.bot_token'],
  report: report(),
})

let calls: Array<{ method: string; path: string; body: { revision: number; value: Record<string, unknown> } }>
let saveStatus = 200
let config: ReturnType<typeof stored>

function stubFetch(): void {
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      const path = new URL(request.url).pathname
      const body = request.method === 'GET' ? null : await request.clone().json().catch(() => null)
      calls.push({ method: request.method, path, body })
      let status = 200
      let payload: unknown = config
      if (request.method === 'PUT') {
        status = saveStatus
        if (status === 200) config = { ...config, revision: config.revision + 1, document: { ...config.document, [path.split('/').pop() as string]: body.value } }
        payload = status === 200 ? config : { status, code: status === 409 ? 'config_conflict' : 'invalid_config', detail: 'model "small" references unknown platform "mistral".' }
      } else if (path.endsWith('/test')) payload = { ok: true, status: 200, duration_ms: 42, models: 3 }
      const response = new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': status === 200 ? 'application/json' : 'application/problem+json' } })
      Object.defineProperty(response, 'url', { value: request.url })
      return response
    }),
  )
}

async function setup(section: string) {
  vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('1200px'), addEventListener: vi.fn(), removeEventListener: vi.fn() }))
  const admin = routes.filter((r) => r.path.startsWith('/admin'))
  const router = createRouter({ history: createMemoryHistory(), routes: [...admin, { path: '/', name: 'new', component: { template: '<i />' } }] })
  await router.push(`/admin/${section}`)
  await router.isReady()
  const wrapper = mount({ template: '<RouterView />' }, { global: { plugins: [router], stubs: { PageHeader: true } }, attachTo: document.body })
  // the page is an async component, behind the load of the configuration
  await vi.waitFor(() => expect(wrapper.find('.form-section').exists()).toBe(true))
  return { wrapper, router }
}

const saves = () => calls.filter((c) => c.method === 'PUT')
const press = (wrapper: Awaited<ReturnType<typeof setup>>['wrapper'], label: string) => wrapper.find(`button[aria-label="${label}"]`).trigger('click')

describe('administration: configuration', () => {
  beforeEach(() => {
    calls = []
    saveStatus = 200
    config = stored()
    setActivePinia(createPinia())
    const auth = useAuthStore()
    auth.session = { user: { id: 1, email: 'boss@example.com', is_admin: true }, vapid_public_key: null } as never
    vi.spyOn(auth, 'load').mockResolvedValue(true)
    stubFetch()
    Element.prototype.scrollTo = vi.fn() as never
  })
  afterEach(() => vi.unstubAllGlobals())

  it('never prefills a secret, and sends it empty when it is left alone', async () => {
    const { wrapper } = await setup('platforms')
    expect(wrapper.text()).toContain('https://api.mistral.ai')

    await press(wrapper, 'common.edit')
    const key = wrapper.find<HTMLInputElement>('#api_key-mistral')
    expect(key.element.value).toBe('')
    expect(key.attributes('placeholder')).toBe('admin.config.secret_set')

    await wrapper.find('#base_url-mistral').setValue('https://api.mistral.ai/eu')
    await wrapper.find('[data-testid="entry-form-mistral"]').trigger('submit')
    await flushPromises()

    expect(saves()).toHaveLength(1)
    expect(saves()[0].path).toBe('/api/web/admin/config/platforms')
    // the revision that was read, the other provider untouched, and no key: the server keeps the stored one
    expect(saves()[0].body).toEqual({ revision: 4, value: { mistral: { base_url: 'https://api.mistral.ai/eu', api_key: '' }, local: { base_url: 'http://ollama:11434' } } })
  })

  it('adds an entry under a name, and refuses one already taken', async () => {
    const { wrapper } = await setup('platforms')
    await wrapper.findAll('button').find((b) => b.text() === 'admin.platforms.add')!.trigger('click')

    await wrapper.find('#platforms-name').setValue('mistral')
    await wrapper.find('#base_url-mistral').setValue('https://elsewhere.example')
    await wrapper.find('[data-testid="entry-form-new"]').trigger('submit')
    await flushPromises()
    expect(saves()).toHaveLength(0)
    expect(wrapper.text()).toContain('admin.config.name_taken')

    await wrapper.find('#platforms-name').setValue('scaleway')
    await wrapper.find('#api_key-scaleway').setValue('sk-new')
    await wrapper.find('[data-testid="entry-form-new"]').trigger('submit')
    await flushPromises()
    expect(Object.keys(saves()[0].body.value)).toEqual(['mistral', 'local', 'scaleway'])
    expect(saves()[0].body.value.scaleway).toEqual({ base_url: 'https://elsewhere.example', api_key: 'sk-new' })
  })

  it('shows what the server refuses on the form, and keeps it open', async () => {
    saveStatus = 422
    const { wrapper } = await setup('platforms')
    await press(wrapper, 'common.edit')
    await wrapper.find('[data-testid="entry-form-mistral"]').trigger('submit')
    await flushPromises()

    expect(wrapper.find('[data-testid="entry-form-mistral"]').text()).toContain('references unknown platform')
  })

  it('reads the configuration again when someone else saved in the meantime', async () => {
    saveStatus = 409
    const { wrapper } = await setup('platforms')
    await press(wrapper, 'common.edit')
    const reads = calls.filter((c) => c.method === 'GET' && c.path === '/api/web/admin/config').length
    await wrapper.find('[data-testid="entry-form-mistral"]').trigger('submit')
    await flushPromises()

    expect(calls.filter((c) => c.method === 'GET' && c.path === '/api/web/admin/config')).toHaveLength(reads + 1)
  })

  it('tests a saved provider by its name', async () => {
    const { wrapper } = await setup('platforms')
    await wrapper.findAll('button').find((b) => b.text() === 'admin.platforms.test.action')!.trigger('click')
    await flushPromises()

    expect(calls.some((c) => c.method === 'POST' && c.path === '/api/web/admin/config/platforms/mistral/test')).toBe(true)
  })

  it('keeps the keys of a model no field edits', async () => {
    const { wrapper } = await setup('models')
    await press(wrapper, 'common.edit')
    expect(wrapper.find<HTMLTextAreaElement>('#more-small').element.value).toContain('"reasoning"')

    await wrapper.find('#privacy-small').setValue('private')
    await wrapper.find('#options-small').setValue('{"temperature": 0.2}')
    await wrapper.find('[data-testid="entry-form-small"]').trigger('submit')
    await flushPromises()
    expect(saves()[0].body.value.small).toEqual({ platform: 'mistral', model: 'mistral-small-latest', privacy: 'private', options: { temperature: 0.2 }, reasoning: { off: { label: 'Off', options: {} } } })

    // a saved form closes: open it again
    await press(wrapper, 'common.edit')
    await wrapper.find('#options-small').setValue('{not json')
    await wrapper.find('[data-testid="entry-form-small"]').trigger('submit')
    await flushPromises()
    expect(saves()).toHaveLength(1)
    expect(wrapper.text()).toContain('admin.config.invalid_json')
  })

  it('reorders the tiers, which is the order of the pickers, and lets them be read again', async () => {
    const tiers = useTiersStore()
    tiers.loaded = true
    const { wrapper } = await setup('tiers')
    await wrapper.findAll('button[aria-label="admin.config.move_down"]')[0].trigger('click')
    await flushPromises()

    expect(Object.keys(saves()[0].body.value)).toEqual(['deep', 'fast'])
    expect(saves()[0].body.value.deep).toEqual({ model: 'small', label: 'Deep', surfaces: ['web'] })
    expect(tiers.loaded).toBe(false)
  })

  it('switches a messaging app on with its token, and another off', async () => {
    const { wrapper } = await setup('channels')
    expect(wrapper.find<HTMLInputElement>('#telegram-bot_token').element.value).toBe('')
    expect(wrapper.find('#slack-bot_token').exists()).toBe(false)

    await wrapper.find('#enabled-slack').setValue(true)
    await wrapper.find('#slack-bot_token').setValue('xoxb-1')
    await wrapper.find('#slack-app_token').setValue('xapp-1')
    await wrapper.find('#slack-allowed_channels').setValue('C1, C2')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(saves()[0].body.value).toEqual({
      telegram: { privacy: 'public', bot_token: '' },
      slack: { privacy: 'public', bot_token: 'xoxb-1', app_token: 'xapp-1', allowed_channels: ['C1', 'C2'] },
    })
  })

  it('edits the common limits and leaves every other advanced key where it was', async () => {
    const { wrapper } = await setup('advanced')
    expect(wrapper.find<HTMLInputElement>('#max_tool_calls').element.value).toBe('12')
    const rest = JSON.parse(wrapper.find<HTMLTextAreaElement>('#advanced_more').element.value)
    expect(rest).toEqual({ memory: { keep_recent: 8 }, device: { call_timeout: 30 } })

    await wrapper.find('#max_tool_calls').setValue('')
    await wrapper.find('#backup_schedule').setValue('0 2 * * *')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(saves()[0].body.value).toEqual({ memory: { keep_recent: 8, model: 'small' }, device: { call_timeout: 30 }, backup: { schedule: '0 2 * * *' } })
  })

  it('says so when no tier is configured yet, and sends an unknown page back to the list', async () => {
    config = { ...stored(), report: report([]) }
    const { wrapper, router } = await setup('platforms')
    expect(wrapper.text()).toContain('admin.config.no_tier')

    await router.push('/admin/nope')
    await vi.waitFor(() => expect(router.currentRoute.value.params.section).toBe('users'))
  })
})
