import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { confirmState } from '@/composables/useConfirm'
import { routes } from '@/router'
import { useAuthStore } from '@/stores/auth'
import { useToastStore } from '@/stores/toasts'
import { useTiersStore } from '@/stores/tiers'

const report = (tiers: unknown[] = [{ name: 'fast' }]) => ({ error: null, tiers, memory_model: 'mistral-small-latest', warnings: [], known_channels: ['telegram', 'slack'], known_tools: ['image_generate', 'notify_user', 'web_fetch'] })

// what the API hands out: no secret, and the paths of those that are stored
const stored = () => ({
  revision: 4,
  document: {
    platforms: { mistral: { base_url: 'https://api.mistral.ai' }, local: { base_url: 'http://ollama:11434' } },
    models: { small: { platform: 'mistral', model: 'mistral-small-latest', privacy: 'public', reasoning: { off: { label: 'Off', options: {} } }, future_key: 1 } },
    agents: { fast: { model: 'small', label: 'Fast', default: true }, deep: { model: 'small', label: 'Deep', surfaces: ['web'] } },
    channels: { telegram: {} },
    advanced: { max_tool_calls: 12, memory: { model: 'small', keep_recent: 8 }, device: { call_timeout: 30 }, future: { key: 1 } },
  },
  secrets: ['platforms.mistral.api_key', 'channels.telegram.bot_token'],
  report: report(),
})

// what the server knows of each type of provider before anything is configured
const catalog = () => ({
  types: [
    { type: 'generic', label: 'OpenAI-compatible', base_url: null, accepts_base_url: true, serves_media: true, models: [] },
    {
      type: 'anthropic',
      label: 'Anthropic',
      base_url: 'https://api.anthropic.com',
      accepts_base_url: true,
      serves_media: false,
      models: [{ model: 'claude-opus-5-5', vision: true, tool_disclosure: 'static', reasoning: { light: { label: 'Light', options: { output_config: { effort: 'low' } }, internal: true } } }],
    },
    { type: 'openai', label: 'OpenAI', base_url: 'https://api.openai.com', accepts_base_url: false, serves_media: true, models: [] },
  ],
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
      } else if (path.endsWith('/provider-catalog')) payload = catalog()
      else if (path.endsWith('/test')) payload = { ok: true, status: 200, duration_ms: 42, models: 3 }
      const response = new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': status === 200 ? 'application/json' : 'application/problem+json' } })
      Object.defineProperty(response, 'url', { value: request.url })
      return response
    }),
  )
}

async function setup(section: string) {
  vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('1280px'), addEventListener: vi.fn(), removeEventListener: vi.fn() }))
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

  it('asks a provider with its own API for its key alone', async () => {
    const { wrapper } = await setup('platforms')
    await flushPromises()
    await wrapper.findAll('button').find((b) => b.text() === 'admin.platforms.add')!.trigger('click')

    await wrapper.find('#platforms-name').setValue('claude')
    await wrapper.find('#type-claude').setValue('anthropic')
    // its own address is the default: the field is there for a proxy, and asks for nothing
    expect(wrapper.find('#base_url-claude').attributes('required')).toBeUndefined()
    expect(wrapper.find('#base_url-claude').attributes('placeholder')).toBe('https://api.anthropic.com')
    await wrapper.find('#api_key-claude').setValue('sk-ant')
    await wrapper.find('[data-testid="entry-form-new"]').trigger('submit')
    await flushPromises()
    expect(saves()[0].body.value.claude).toEqual({ type: 'anthropic', api_key: 'sk-ant' })

    // OpenAI's bridge knows one address: none is asked, and one typed before is not sent
    await wrapper.findAll('button').find((b) => b.text() === 'admin.platforms.add')!.trigger('click')
    await wrapper.find('#platforms-name').setValue('gpt')
    await wrapper.find('#base_url-gpt').setValue('https://typed.example')
    await wrapper.find('#type-gpt').setValue('openai')
    expect(wrapper.find('#base_url-gpt').exists()).toBe(false)
    await wrapper.find('#api_key-gpt').setValue('sk-openai')
    await wrapper.find('[data-testid="entry-form-new"]').trigger('submit')
    await flushPromises()
    expect(saves()[1].body.value.gpt).toEqual({ type: 'openai', api_key: 'sk-openai' })
  })

  it('offers each provider the settings of its own API, and sends none picked under another type', async () => {
    const { wrapper } = await setup('platforms')
    await flushPromises()
    await wrapper.findAll('button').find((b) => b.text() === 'admin.platforms.add')!.trigger('click')

    await wrapper.find('#platforms-name').setValue('claude')
    await wrapper.find('#type-claude').setValue('openai')
    expect(wrapper.find('#cache_retention-claude').exists()).toBe(false)
    await wrapper.find('#region-claude').setValue('EU')

    // Anthropic has no region, and keeps its cache five minutes unless told otherwise
    await wrapper.find('#type-claude').setValue('anthropic')
    expect(wrapper.find('#region-claude').exists()).toBe(false)
    await wrapper.find('#cache_retention-claude').setValue('long')
    await wrapper.find('#api_key-claude').setValue('sk-ant')
    await wrapper.find('[data-testid="entry-form-new"]').trigger('submit')
    await flushPromises()
    expect(saves()[0].body.value.claude).toEqual({ type: 'anthropic', cache_retention: 'long', api_key: 'sk-ant' })

    await wrapper.findAll('button').find((b) => b.text() === 'admin.platforms.add')!.trigger('click')
    await wrapper.find('#platforms-name').setValue('gpt')
    await wrapper.find('#type-gpt').setValue('openai')
    await wrapper.find('#region-gpt').setValue('EU')
    await wrapper.find('#api_key-gpt').setValue('sk-openai')
    await wrapper.find('[data-testid="entry-form-new"]').trigger('submit')
    await flushPromises()
    expect(saves()[1].body.value.gpt).toEqual({ type: 'openai', region: 'EU', api_key: 'sk-openai' })
  })

  it('suggests the known models of a provider and fills in what is known of the one picked', async () => {
    config.document.platforms = { ...config.document.platforms, claude: { type: 'anthropic' } } as never
    const { wrapper } = await setup('models')
    await flushPromises()
    await wrapper.findAll('button').find((b) => b.text() === 'admin.models.add')!.trigger('click')
    await wrapper.find('#models-name').setValue('opus')

    // an OpenAI-compatible server knows no model in advance
    expect(wrapper.findAll('#model-known-opus option')).toHaveLength(0)
    await wrapper.find('#platform-opus').setValue('claude')
    expect(wrapper.findAll('#model-known-opus option').map((o) => o.attributes('value'))).toEqual(['claude-opus-5-5'])
    // no image, audio or video model on a provider that serves none
    expect(wrapper.findAll('#output-opus option').map((o) => o.attributes('value'))).toEqual(['text'])

    await wrapper.find('#model-opus').setValue('claude-opus-5-5')
    await wrapper.find('#model-opus').trigger('change')
    await wrapper.find('[data-testid="entry-form-new"]').trigger('submit')
    await flushPromises()
    expect(saves()[0].body.value.opus).toEqual({
      platform: 'claude',
      model: 'claude-opus-5-5',
      privacy: 'public',
      modalities: { input: ['text', 'image'] },
      tool_disclosure: 'static',
      reasoning: { light: { label: 'Light', internal: true, options: { output_config: { effort: 'low' } } } },
    })

    // a model released since is typed by its name, and saved as it is
    await wrapper.findAll('button').find((b) => b.text() === 'admin.models.add')!.trigger('click')
    await wrapper.find('#models-name').setValue('next')
    await wrapper.find('#platform-next').setValue('claude')
    await wrapper.find('#model-next').setValue('claude-opus-9')
    await wrapper.find('#model-next').trigger('change')
    await wrapper.find('[data-testid="entry-form-new"]').trigger('submit')
    await flushPromises()
    expect(saves()[1].body.value.next).toEqual({ platform: 'claude', model: 'claude-opus-9', privacy: 'public' })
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

  it('puts the form where the list was, and hands the focus back on the way out', async () => {
    const { wrapper } = await setup('platforms')
    await press(wrapper, 'common.edit')
    expect(wrapper.find('[data-add]').exists()).toBe(false)
    expect(wrapper.findAll('button[aria-label="common.delete"]')).toHaveLength(0)
    expect(document.activeElement).toBe(wrapper.find('#type-mistral').element)

    await wrapper.findAll('button').find((b) => b.text() === 'common.cancel')!.trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="entry-form-mistral"]').exists()).toBe(false)
    expect(document.activeElement).toBe(wrapper.find('[data-edit="mistral"]').element)

    await press(wrapper, 'common.edit')
    await wrapper.find('[data-testid="entry-form-mistral"]').trigger('submit')
    await flushPromises()
    expect(document.activeElement).toBe(wrapper.find('[data-edit="mistral"]').element)

    await wrapper.find('[data-add]').trigger('click')
    await wrapper.findAll('button').find((b) => b.text() === 'common.cancel')!.trigger('click')
    await flushPromises()
    expect(document.activeElement).toBe(wrapper.find('[data-add]').element)
  })

  it('says why an entry could not be removed', async () => {
    saveStatus = 422
    const { wrapper } = await setup('platforms')
    await press(wrapper, 'common.delete')
    await flushPromises()
    confirmState.resolve?.(true)
    await flushPromises()

    expect(useToastStore().items.map((item) => item.message)).toContain('model "small" references unknown platform "mistral".')
  })

  it('tests a saved provider by its name', async () => {
    const { wrapper } = await setup('platforms')
    await wrapper.findAll('button').find((b) => b.text() === 'admin.platforms.test.action')!.trigger('click')
    await flushPromises()

    expect(calls.some((c) => c.method === 'POST' && c.path === '/api/web/admin/config/platforms/mistral/test')).toBe(true)
  })

  it('edits the reasoning levels of a model in its own form', async () => {
    const { wrapper } = await setup('models')
    await press(wrapper, 'common.edit')
    await wrapper.findAll('button').find((b) => b.text() === 'admin.models.reasoning.add')!.trigger('click')
    await wrapper.find('#reasoning-small-mode-1-name').setValue('deep')
    await wrapper.find('#reasoning-small-mode-1-label').setValue('Deep')
    await wrapper.find('#reasoning-small-mode-1-options').setValue('{"reasoning_effort": "high"}')
    await wrapper.find('#reasoning-small-mode-0-default').setValue(true)
    // one default at most: choosing another takes it from the first
    await wrapper.find('#reasoning-small-mode-1-default').setValue(true)
    await wrapper.find('[data-testid="reasoning-reasoning-small"]').findAll('button').find((b) => b.attributes('aria-label') === 'admin.config.move_up' && !b.element.disabled)!.trigger('click')
    await wrapper.find('[data-testid="entry-form-small"]').trigger('submit')
    await flushPromises()

    const { reasoning } = saves()[0].body.value.small as { reasoning: Record<string, unknown> }
    expect(Object.keys(reasoning)).toEqual(['deep', 'off'])
    expect(reasoning).toEqual({ deep: { label: 'Deep', default: true, options: { reasoning_effort: 'high' } }, off: { label: 'Off', options: {} } })

    await press(wrapper, 'common.edit')
    await wrapper.find('#reasoning-small-mode-1-name').setValue('deep')
    await wrapper.find('[data-testid="entry-form-small"]').trigger('submit')
    await flushPromises()
    expect(saves()).toHaveLength(1)
    expect(wrapper.text()).toContain('admin.models.reasoning.duplicate')

    // a model that generates media has no level left
    await wrapper.find('#output-small').setValue('image')
    expect(wrapper.find('[data-testid="reasoning-reasoning-small"]').exists()).toBe(false)
    await wrapper.find('[data-testid="entry-form-small"]').trigger('submit')
    await flushPromises()
    expect(saves()[1].body.value.small).not.toHaveProperty('reasoning')
  })

  it('edits every setting of a model with a field', async () => {
    const { wrapper } = await setup('models')
    await press(wrapper, 'common.edit')
    // nothing chosen: the profile decides, and no key is written
    expect(wrapper.find('[data-testid="exclude-tools-small"]').exists()).toBe(false)

    await wrapper.find('#profile-small').setValue('small')
    await wrapper.find('#context-budget-small').setValue('0')
    await wrapper.find('#inline-memory-small').setValue('no')
    await wrapper.find('#compact-prompt-small').setValue('yes')
    await wrapper.find('#tool-disclosure-small').setValue('static')
    await wrapper.find('#own-exclusions-small').setValue(true)
    const boxes = wrapper.find('[data-testid="exclude-tools-small"]').findAll<HTMLInputElement>('input')
    expect(boxes.map((box) => box.element.value)).toEqual(['image_generate', 'notify_user', 'web_fetch'])
    await boxes[1].setValue(true)
    await wrapper.find('[data-testid="entry-form-small"]').trigger('submit')
    await flushPromises()
    expect(saves()[0].body.value.small).toMatchObject({ profile: 'small', context_budget_tokens: 0, inline_memory: false, compact_prompt: true, tool_disclosure: 'static', exclude_tools: ['notify_user'] })

    // a model that generates media has its own fields, and none of a chat model's
    await press(wrapper, 'common.edit')
    await wrapper.find('#output-small').setValue('image')
    await wrapper.find('#path-small').setValue('/v1/images')
    await wrapper.find('#quota-cost-small').setValue('2000')
    await wrapper.find('#quota-multiplier-small').setValue('1.5')
    await wrapper.find('[data-testid="entry-form-small"]').trigger('submit')
    await flushPromises()
    expect(saves()[1].body.value.small).toEqual({ platform: 'mistral', model: 'mistral-small-latest', privacy: 'public', modalities: { output: ['image'] }, path: '/v1/images', quota_cost: 2000, quota_multiplier: 1.5, future_key: 1 })
  })

  it('declares a transcription model by what it reads, and reads it back as one', async () => {
    const { wrapper } = await setup('models')
    await press(wrapper, 'common.edit')

    await wrapper.find('#output-small').setValue('transcription')
    expect(wrapper.find('#path-small').attributes('placeholder')).toBe('/v1/audio/transcriptions')
    await wrapper.find('#quota-cost-small').setValue('500')
    await wrapper.find('[data-testid="entry-form-small"]').trigger('submit')
    await flushPromises()

    expect(saves()[0].body.value.small).toEqual({ platform: 'mistral', model: 'mistral-small-latest', privacy: 'public', modalities: { input: ['audio'] }, quota_cost: 500, future_key: 1 })

    await press(wrapper, 'common.edit')
    expect(wrapper.find<HTMLSelectElement>('#output-small').element.value).toBe('transcription')
  })

  it('keeps the keys of a model no field edits', async () => {
    const { wrapper } = await setup('models')
    await press(wrapper, 'common.edit')
    expect(wrapper.find<HTMLInputElement>('#reasoning-small-mode-0-name').element.value).toBe('off')

    await wrapper.find('#privacy-small').setValue('private')
    await wrapper.find('#options-small').setValue('{"temperature": 0.2}')
    await wrapper.find('[data-testid="entry-form-small"]').trigger('submit')
    await flushPromises()
    expect(saves()[0].body.value.small).toEqual({ platform: 'mistral', model: 'mistral-small-latest', privacy: 'private', options: { temperature: 0.2 }, reasoning: { off: { label: 'Off', options: {} } }, future_key: 1 })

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

  it('edits every advanced setting with a field and leaves an unknown key where it was', async () => {
    const { wrapper } = await setup('advanced')
    expect(wrapper.find<HTMLInputElement>('#max_tool_calls').element.value).toBe('12')
    expect(wrapper.find<HTMLInputElement>('#memory_keep_recent').element.value).toBe('8')
    expect(wrapper.find<HTMLInputElement>('#device_call_timeout').element.value).toBe('30')
    expect(wrapper.find('textarea#advanced_more').exists()).toBe(false)

    await wrapper.find('#max_tool_calls').setValue('')
    await wrapper.find('#device_call_timeout').setValue('')
    await wrapper.find('#backup_schedule').setValue('0 2 * * *')
    await wrapper.find('#subagent_max_delegations').setValue('2')
    await wrapper.find('#streaming_flush_interval').setValue('0.2')
    await wrapper.find('#memory_dream_enabled').setValue(true)
    await wrapper.find('#memory_dream_every_days').setValue('14')
    await wrapper.find('#memory_options').setValue('{"temperature": 0.2}')
    await wrapper.find('#audit_retention_days').setValue('90')
    await wrapper.find('#audit_store_ip').setValue(false)
    await wrapper.find('#voice_max_seconds').setValue('60')
    await wrapper.find('#voice_read_aloud').setValue(true)
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    // an emptied group is not written as {}
    expect(saves()[0].body.value).toEqual({
      streaming_flush_interval: 0.2,
      memory: { keep_recent: 8, model: 'small', options: { temperature: 0.2 }, dream: { enabled: true, every_days: 14 } },
      subagent: { max_delegations: 2 },
      backup: { schedule: '0 2 * * *' },
      audit: { retention_days: 90, store_ip: false },
      voice: { max_seconds: 60, read_aloud: true },
      future: { key: 1 },
    })

    await wrapper.find('#memory_options').setValue('{nope')
    await wrapper.find('form').trigger('submit')
    await flushPromises()
    expect(saves()).toHaveLength(1)
    expect(wrapper.text()).toContain('admin.config.invalid_json')
  })

  it('says so when no tier is configured yet, and sends an unknown page back to the list', async () => {
    config = { ...stored(), report: report([]) }
    const { wrapper, router } = await setup('platforms')
    expect(wrapper.text()).toContain('admin.config.no_tier')

    await router.push('/admin/nope')
    await vi.waitFor(() => expect(router.currentRoute.value.params.section).toBe('users'))
  })
})
