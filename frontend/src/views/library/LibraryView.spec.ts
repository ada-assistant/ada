import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import LibraryView from './LibraryView.vue'

const confirmed = vi.fn()
vi.mock('@/composables/useConfirm', () => ({ confirm: () => confirmed() }))

const A = '019b2f6e-1d2c-7abc-8def-0123456789ab'
const items = [
  { id: A, kind: 'artifact', type: 'html', title: 'Dashboard', size: 2048, updated_at: '2030-01-03T10:00:00+00:00', url: null, version: 3, conversation_id: null },
  { id: 'm-1', kind: 'media', type: 'file', title: 'report.pdf', size: 4096, updated_at: '2030-01-02T10:00:00+00:00', url: '/api/web/media/m-1', version: null, conversation_id: null },
  { id: 'm-2', kind: 'media', type: 'image', title: 'a cat', size: 1024, updated_at: '2030-01-01T10:00:00+00:00', url: '/api/web/media/m-2', version: null, conversation_id: null },
]

async function setup(path = '/library', list = items) {
  const calls: string[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const request = input instanceof Request ? input : new Request(String(input))
      calls.push(`${request.method} ${new URL(request.url).pathname}`)
      const body = request.method === 'DELETE' ? null : JSON.stringify({ items: list, storage_used: 7168, storage_limit: 1024 * 1024 })
      const response = new Response(body, { status: request.method === 'DELETE' ? 204 : 200, headers: { 'Content-Type': 'application/json' } })
      Object.defineProperty(response, 'url', { value: request.url })
      return Promise.resolve(response)
    }),
  )
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/library', name: 'library', component: LibraryView },
      { path: '/library/:uuid', name: 'library-artifact', component: { template: '<i />' } },
    ],
  })
  await router.push(path)
  const wrapper = mount(LibraryView, { global: { plugins: [router], stubs: { PageHeader: true } }, attachTo: document.body })
  await flushPromises()
  return { wrapper, router, calls }
}

const titles = (wrapper: Awaited<ReturnType<typeof setup>>['wrapper']) => wrapper.findAll('[data-resource-card] p a').map((a) => a.text())

describe('LibraryView', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    confirmed.mockReset()
  })
  afterEach(() => vi.unstubAllGlobals())

  it('lists artifacts and generated files together, most recent first, with the space they take', async () => {
    const { wrapper } = await setup()

    expect(titles(wrapper)).toEqual(['Dashboard', 'report.pdf', 'a cat'])
    expect(wrapper.find('[data-storage]').text()).toContain('library.storage')
    expect(wrapper.findComponent({ name: 'Progress' }).props('percent')).toBeCloseTo((7168 / (1024 * 1024)) * 100)
  })

  it('opens an artifact on its page, an image beside the app, and downloads a file', async () => {
    const { wrapper } = await setup()
    const links = wrapper.findAll('[data-resource-card] p a')

    expect(links[0].attributes('href')).toBe(`/library/${A}`)
    expect(links[1].attributes()).toMatchObject({ href: '/api/web/media/m-1', download: 'report.pdf' })
    expect(links[2].attributes()).toMatchObject({ href: '/api/web/media/m-2', target: '_blank' })
    expect(links[2].attributes('download')).toBeUndefined()
  })

  it('narrows to one kind from the URL, a visual being an image as much as a drawing', async () => {
    expect(titles((await setup('/library?view=visual')).wrapper)).toEqual(['a cat'])
    expect(titles((await setup('/library?view=file')).wrapper)).toEqual(['report.pdf'])
    expect(titles((await setup('/library?view=html')).wrapper)).toEqual(['Dashboard'])
  })

  it('lists the imported documents apart, downloads their file and offers to import more', async () => {
    const upload = { id: A, kind: 'artifact', type: 'upload', title: 'contract.pdf', size: 12, updated_at: '2030-01-04T10:00:00+00:00', url: null, version: 1, conversation_id: null }
    const { wrapper } = await setup('/library?view=imported', [upload, ...items])

    expect(titles(wrapper)).toEqual(['contract.pdf'])
    expect(wrapper.find('[data-import-input]').exists()).toBe(true)
    await wrapper.find('[data-resource-card] button').trigger('click')
    expect(document.body.querySelector(`a[href="/api/web/artifacts/${A}/file"]`)).not.toBeNull()
  })

  it('lists code with the files', async () => {
    const code = { id: A, kind: 'artifact', type: 'code', title: 'backup.sh', size: 12, updated_at: '2030-01-04T10:00:00+00:00', url: null, version: 1, conversation_id: null }

    expect(titles((await setup('/library?view=file', [code, ...items])).wrapper)).toEqual(['backup.sh', 'report.pdf'])
  })

  it('sorts by size from the URL', async () => {
    expect(titles((await setup('/library?sort=size')).wrapper)).toEqual(['report.pdf', 'Dashboard', 'a cat'])
  })

  it('deletes an artifact or a file through its own route, once confirmed', async () => {
    confirmed.mockResolvedValue(true)
    const { wrapper, calls } = await setup()
    const remove = wrapper.findAll('[role="menuitem"]').filter((item) => item.text() === 'common.delete')

    await remove[0].trigger('click')
    await flushPromises()
    await remove[1].trigger('click')
    await flushPromises()

    expect(calls).toContain(`DELETE /api/web/artifacts/${A}`)
    expect(calls).toContain('DELETE /api/web/media/m-1')
  })

  it('deletes nothing when the confirmation is refused', async () => {
    confirmed.mockResolvedValue(false)
    const { wrapper, calls } = await setup()

    await wrapper.findAll('[role="menuitem"]').find((item) => item.text() === 'common.delete')!.trigger('click')
    await flushPromises()

    expect(calls.filter((call) => call.startsWith('DELETE'))).toEqual([])
  })

  it('says what the library is for when it is empty, with no way to add from here', async () => {
    const { wrapper } = await setup('/library', [])

    expect(wrapper.text()).toContain('library.empty.title')
    expect(wrapper.find('[data-resource-card]').exists()).toBe(false)
  })
})
