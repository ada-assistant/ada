import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import ArtifactPanel from './ArtifactPanel.vue'

const confirmed = vi.fn()
vi.mock('@/composables/useConfirm', () => ({ confirm: () => confirmed() }))
vi.mock('@/composables/useTrans', () => ({ trans: (key: string) => key, useTrans: () => ({ locale: { value: 'en' }, t: (key: string, params?: Record<string, unknown>) => (params ? `${key} ${JSON.stringify(params)}` : key) }) }))

// what each editor would hand back on save, set by the test
let typed = ''
const editor = (name: string, method: 'markdown' | 'value') =>
  defineComponent({
    name,
    props: { content: String, slides: Boolean, type: String },
    emits: ['change'],
    setup(_, { expose }) {
      expose({ [method]: () => typed })
      return () => h('div', { 'data-editor': name })
    },
  })
vi.mock('./RichEditor.vue', () => ({ default: editor('RichEditor', 'markdown') }))
vi.mock('./CodeEditor.vue', () => ({ default: editor('CodeEditor', 'value') }))

const ID = '019b2f6e-1d2c-7abc-8def-0123456789ab'
const artifact = (over: Record<string, unknown> = {}) => ({ id: ID, type: 'document', title: 'Plan', privacy: 'private', version: 2, current_version: 2, author: 'assistant', content: '# Plan', size: 6, conversation_id: null, created_at: '2030-01-01T10:00:00+00:00', updated_at: '2030-01-02T10:00:00+00:00', ...over })

async function setup(first: Record<string, unknown> = {}, props: Record<string, unknown> = {}, conflict = false) {
  const calls: { method: string; path: string; search: string; body: unknown }[] = []
  let current = artifact(first)
  vi.stubGlobal(
    'fetch',
    vi.fn(async (input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      const url = new URL(request.url)
      const body = request.method === 'GET' || request.method === 'DELETE' ? null : await request.clone().json()
      calls.push({ method: request.method, path: url.pathname, search: url.search, body })
      // the assistant wrote version 3 while the editor was open
      if (conflict && request.method === 'PATCH' && (body as { base_version: unknown }).base_version !== null) {
        const refused = new Response(JSON.stringify({ code: 'artifact_conflict', detail: 'changed' }), { status: 409, headers: { 'Content-Type': 'application/problem+json' } })
        Object.defineProperty(refused, 'url', { value: request.url })
        return refused
      }
      let payload: unknown = current
      if (url.pathname.endsWith('/versions')) payload = { versions: [{ number: 2, author: 'assistant', size: 6, created_at: '2030-01-02T10:00:00+00:00' }, { number: 1, author: 'user', size: 4, created_at: '2030-01-01T10:00:00+00:00' }] }
      else if (request.method === 'PATCH') payload = current = { ...current, ...Object.fromEntries(Object.entries(body as Record<string, unknown>).filter(([, v]) => v !== null)), version: current.version + ((body as { content: unknown }).content === null ? 0 : 1), current_version: current.current_version + ((body as { content: unknown }).content === null ? 0 : 1) }
      else if (request.method === 'POST') payload = current = { ...current, version: 3, current_version: 3 }
      else if (url.searchParams.get('version') === '1') payload = { ...current, version: 1, content: '# Old' }
      const response = new Response(request.method === 'DELETE' ? null : JSON.stringify(payload), { status: request.method === 'DELETE' ? 204 : 200, headers: { 'Content-Type': 'application/json' } })
      Object.defineProperty(response, 'url', { value: request.url })
      return response
    }),
  )
  const wrapper = mount(ArtifactPanel, { props: { id: ID, closable: true, ...props }, global: { stubs: { Icon: true, ArtifactView: true, RenameDialog: true }, plugins: [createPinia()] }, attachTo: document.body })
  await flushPromises()
  return { wrapper, calls }
}

const click = async (w: Awaited<ReturnType<typeof setup>>['wrapper'], label: string) => {
  await w.find(`[aria-label="${label}"]`).trigger('click')
  await flushPromises()
}
const menuItem = (w: Awaited<ReturnType<typeof setup>>['wrapper'], text: string) => w.findAll('[role="menuitem"], [role="menuitemradio"]').find((item) => item.text().includes(text))

describe('ArtifactPanel', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    confirmed.mockReset()
    typed = ''
  })
  afterEach(() => {
    vi.unstubAllGlobals()
    document.body.innerHTML = ''
  })

  it('shows the current version of the artifact it is given', async () => {
    const { wrapper } = await setup()

    expect(wrapper.find('h2').text()).toBe('Plan')
    expect(wrapper.findComponent({ name: 'ArtifactView' }).props()).toMatchObject({ id: ID, type: 'document', version: 2, content: '# Plan', mode: 'preview' })
  })

  it('saves what was edited by hand as a new version, and only once something changed', async () => {
    const { wrapper, calls } = await setup()
    await click(wrapper, 'common.edit')
    await flushPromises()
    const save = wrapper.findAll('button').find((b) => b.text() === 'common.save')!
    expect(save.attributes('disabled')).toBeDefined()

    typed = '# Plan, edited'
    wrapper.findComponent({ name: 'RichEditor' }).vm.$emit('change')
    await flushPromises()
    await save.trigger('click')
    await flushPromises()

    expect(calls.at(-1)).toMatchObject({ method: 'PATCH', body: { title: null, content: '# Plan, edited', privacy: null, base_version: 2 } })
    expect(wrapper.findComponent({ name: 'RichEditor' }).exists()).toBe(false)
    expect(wrapper.findComponent({ name: 'ArtifactView' }).props('version')).toBe(3)
  })

  it('writes on top of a version the assistant made meanwhile only once the user agrees', async () => {
    const { wrapper, calls } = await setup({}, {}, true)
    await click(wrapper, 'common.edit')
    await flushPromises()
    typed = '# Mine'
    wrapper.findComponent({ name: 'RichEditor' }).vm.$emit('change')
    await flushPromises()
    const save = wrapper.findAll('button').find((b) => b.text() === 'common.save')!

    confirmed.mockResolvedValue(false)
    await save.trigger('click')
    await flushPromises()
    expect(calls.filter((c) => c.method === 'PATCH')).toHaveLength(1)
    expect(wrapper.findComponent({ name: 'RichEditor' }).exists()).toBe(true)

    confirmed.mockResolvedValue(true)
    await save.trigger('click')
    await flushPromises()
    expect(calls.at(-1)).toMatchObject({ method: 'PATCH', body: { content: '# Mine', base_version: null } })
    expect(wrapper.findComponent({ name: 'RichEditor' }).exists()).toBe(false)
  })

  it('gives a deck to the rich editor without its settings and puts them back on save', async () => {
    const { wrapper, calls } = await setup({ type: 'slides', content: '---\ntheme: dark\n---\n# Kickoff\n---\n## Goals' })
    await click(wrapper, 'common.edit')
    await flushPromises()

    expect(wrapper.findComponent({ name: 'RichEditor' }).props()).toMatchObject({ content: '# Kickoff\n\n---\n\n## Goals', slides: true })

    typed = '# Kickoff\n\n---\n\n## Goals\n\n---\n\n## New'
    wrapper.findComponent({ name: 'RichEditor' }).vm.$emit('change')
    await flushPromises()
    await wrapper.findAll('button').find((b) => b.text() === 'common.save')!.trigger('click')
    await flushPromises()

    expect((calls.at(-1)!.body as { content: string }).content).toBe('---\ntheme: dark\n---\n\n# Kickoff\n\n---\n\n## Goals\n\n---\n\n## New\n')
  })

  it('edits a page as code', async () => {
    const { wrapper } = await setup({ type: 'html', content: '<p>x</p>' })
    await click(wrapper, 'common.edit')
    await flushPromises()

    expect(wrapper.findComponent({ name: 'CodeEditor' }).props()).toMatchObject({ content: '<p>x</p>', type: 'html' })
    expect(wrapper.findComponent({ name: 'RichEditor' }).exists()).toBe(false)
  })

  it('asks before throwing unsaved changes away, and keeps them when refused', async () => {
    const { wrapper } = await setup()
    await click(wrapper, 'common.edit')
    await flushPromises()
    wrapper.findComponent({ name: 'RichEditor' }).vm.$emit('change')
    await flushPromises()

    confirmed.mockResolvedValue(false)
    await click(wrapper, 'artifact.close')
    expect(wrapper.emitted('close')).toBeUndefined()
    expect(wrapper.findComponent({ name: 'RichEditor' }).exists()).toBe(true)

    confirmed.mockResolvedValue(true)
    await click(wrapper, 'artifact.close')
    expect(wrapper.emitted('close')).toHaveLength(1)
  })

  it('reads an earlier version without offering to edit it, and restores it on top', async () => {
    const { wrapper, calls } = await setup()
    await wrapper.findAll('button').find((b) => b.text().includes('artifact.version {"number":2}'))!.trigger('click')
    await flushPromises()
    await menuItem(wrapper, 'artifact.version {"number":1}')!.trigger('click')
    await flushPromises()

    expect(wrapper.findComponent({ name: 'ArtifactView' }).props()).toMatchObject({ version: 1, content: '# Old' })
    expect(wrapper.find('[aria-label="common.edit"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('artifact.old_version {"number":1}')

    await wrapper.findAll('button').find((b) => b.find('.artifact-panel__wide').exists() && b.find('.artifact-panel__wide').text() === 'artifact.restore')!.trigger('click')
    await flushPromises()
    expect(calls.at(-1)).toMatchObject({ method: 'POST', path: `/api/web/artifacts/${ID}/restore`, body: { version: 1 } })
    expect(wrapper.findComponent({ name: 'ArtifactView' }).props('version')).toBe(3)
  })

  it('follows the conversation when it writes a newer version, but never under an edit in progress', async () => {
    const { wrapper, calls } = await setup()
    const loads = () => calls.filter((c) => c.method === 'GET' && c.path === `/api/web/artifacts/${ID}`).length

    await wrapper.setProps({ revision: 3 })
    await flushPromises()
    expect(loads()).toBe(2)

    await click(wrapper, 'common.edit')
    await wrapper.setProps({ revision: 9 })
    await flushPromises()
    expect(loads()).toBe(2)
  })

  it('changes who may read it and the theme of a deck from the menu', async () => {
    const { wrapper, calls } = await setup({ type: 'slides', content: '# Kickoff' })

    await menuItem(wrapper, 'artifact.privacy.make_public')!.trigger('click')
    await flushPromises()
    expect(calls.at(-1)!.body).toEqual({ title: null, content: null, privacy: 'public', base_version: null })

    await menuItem(wrapper, 'slides.theme.brand')!.trigger('click')
    await flushPromises()
    expect((calls.at(-1)!.body as { content: string }).content).toBe('---\ntheme: brand\n---\n\n# Kickoff\n')
  })

  it('switches between the artifact and its source', async () => {
    const { wrapper } = await setup()
    const view = () => wrapper.findComponent({ name: 'ArtifactView' })

    expect(view().props('mode')).toBe('preview')
    expect(wrapper.find('[aria-label="artifact.view.preview"]').attributes('aria-pressed')).toBe('true')
    await click(wrapper, 'artifact.view.source')
    expect(view().props('mode')).toBe('source')
    expect(wrapper.find('[aria-label="artifact.view.source"]').attributes('aria-pressed')).toBe('true')
  })

  it('has no preview to switch to for code', async () => {
    const { wrapper } = await setup({ type: 'code', title: 'backup.sh', content: 'echo ok' })

    expect(wrapper.find('[aria-label="artifact.view.preview"]').exists()).toBe(false)
    expect(wrapper.find('[aria-label="artifact.view.source"]').exists()).toBe(false)
  })

  it('shows an imported document as the text of its file: nothing to edit, no version to pick, and the file as its download', async () => {
    const { wrapper } = await setup({ type: 'upload', title: 'contract.pdf', version: 1, current_version: 1, content: 'Clause one', truncated: true })

    expect(wrapper.find('[aria-label="common.edit"]').exists()).toBe(false)
    expect(wrapper.find('[aria-label="artifact.view.source"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('artifact.version')
    expect(wrapper.text()).toContain('artifact.upload.truncated')
    await click(wrapper, 'artifact.options')
    expect(menuItem(wrapper, 'artifact.download')?.attributes('href')).toBe(`/api/web/artifacts/${ID}/file`)
  })

  it('offers the whole window only where it is docked, and asks for it', async () => {
    const { wrapper } = await setup()
    expect(wrapper.find('[aria-label="artifact.expand"]').exists()).toBe(false)

    await wrapper.setProps({ expandable: true })
    await click(wrapper, 'artifact.expand')
    expect(wrapper.emitted('expand')).toEqual([[true]])

    await wrapper.setProps({ expanded: true })
    await click(wrapper, 'artifact.collapse')
    expect(wrapper.emitted('expand')).toEqual([[true], [false]])
  })

  it('deletes the artifact once confirmed and says so to what shows it', async () => {
    confirmed.mockResolvedValue(true)
    const { wrapper, calls } = await setup()

    await menuItem(wrapper, 'artifact.delete')!.trigger('click')
    await flushPromises()

    expect(calls.at(-1)).toMatchObject({ method: 'DELETE', path: `/api/web/artifacts/${ID}` })
    expect(wrapper.emitted('deleted')).toHaveLength(1)
  })

  it('says the artifact is gone when it cannot be loaded', async () => {
    vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(Object.defineProperty(new Response('{}', { status: 404, headers: { 'Content-Type': 'application/problem+json' } }), 'url', { value: `http://localhost/api/web/artifacts/${ID}` }))))
    const wrapper = mount(ArtifactPanel, { props: { id: ID }, global: { stubs: { Icon: true, ArtifactView: true, RenameDialog: true }, plugins: [createPinia()] } })
    await flushPromises()

    expect(wrapper.text()).toContain('artifact.unavailable')
  })
})
