import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useToastStore } from '@/stores/toasts'
import ImportButton from './ImportButton.vue'

const respond = (status: number, body: unknown, type = 'application/json') => (input: RequestInfo | URL) => {
  const request = input instanceof Request ? input : new Request(String(input))
  const response = new Response(JSON.stringify(body), { status, headers: { 'Content-Type': type } })
  Object.defineProperty(response, 'url', { value: request.url })
  return Promise.resolve(response)
}

async function choose(wrapper: ReturnType<typeof mount>, files: File[]) {
  const input = wrapper.find('[data-import-input]')
  Object.defineProperty(input.element, 'files', { value: files, configurable: true })
  await input.trigger('change')
  await flushPromises()
}

describe('ImportButton', () => {
  beforeEach(() => setActivePinia(createPinia()))
  afterEach(() => vi.unstubAllGlobals())

  it('sends the chosen documents as one multipart form, with the project they go into', async () => {
    const fetchMock = vi.fn(respond(201, { items: [{ id: 'a' }, { id: 'b' }] }))
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mount(ImportButton, { props: { label: 'Add files', projectId: 3 } })

    await choose(wrapper, [new File(['# Plan'], 'plan.md'), new File(['%PDF'], 'contract.pdf')])

    const request = fetchMock.mock.calls[0][0] as Request
    expect(`${request.method} ${new URL(request.url).pathname}`).toBe('POST /api/web/artifacts')
    const form = await request.formData()
    expect(form.get('project_id')).toBe('3')
    expect(form.getAll('attachments[]').map((file) => (file as File).name)).toEqual(['plan.md', 'contract.pdf'])
    expect(wrapper.emitted('imported')).toHaveLength(1)
    expect(useToastStore().items.map((toast) => toast.message)).toEqual(['library.imported'])
  })

  it('only offers documents, and sends no project when it has none', async () => {
    const fetchMock = vi.fn(respond(201, { items: [{ id: 'a' }] }))
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mount(ImportButton, { props: { label: 'Import' } })

    expect(wrapper.find('[data-import-input]').attributes('accept')).not.toContain('image/')
    await choose(wrapper, [new File(['# Plan'], 'plan.md')])

    expect((await (fetchMock.mock.calls[0][0] as Request).formData()).has('project_id')).toBe(false)
  })

  it('says why a file was refused and reports nothing as imported', async () => {
    vi.stubGlobal('fetch', vi.fn(respond(422, { code: 'validation_failed', detail: 'Invalid', violations: [{ propertyPath: 'attachments', title: 'scan.pdf holds no text.' }] }, 'application/problem+json')))
    const wrapper = mount(ImportButton, { props: { label: 'Import' } })

    await choose(wrapper, [new File(['%PDF'], 'scan.pdf')])

    expect(wrapper.emitted('imported')).toBeUndefined()
    expect(useToastStore().items.map((toast) => toast.message)).toEqual(['scan.pdf holds no text.'])
    expect(wrapper.find('button').attributes('disabled')).toBeUndefined()
  })

  it('does nothing when the picker is closed without a file', async () => {
    const fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)
    const wrapper = mount(ImportButton, { props: { label: 'Import' } })

    await choose(wrapper, [])

    expect(fetchMock).not.toHaveBeenCalled()
  })
})
