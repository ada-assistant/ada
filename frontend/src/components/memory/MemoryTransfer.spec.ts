import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useToastStore } from '@/stores/toasts'
import MemoryTransfer from './MemoryTransfer.vue'

let posted: unknown[]
let status = 200

function pick(w: ReturnType<typeof mount>, content: string, size?: number) {
  const file = new File([content], 'memory.json', { type: 'application/json' })
  if (size) Object.defineProperty(file, 'size', { value: size })
  const input = w.find('input[type="file"]')
  Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
  return input.trigger('change')
}

describe('MemoryTransfer', () => {
  beforeEach(() => {
    posted = []
    status = 200
    setActivePinia(createPinia())
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        const request = input instanceof Request ? input : new Request(String(input))
        posted.push(await request.clone().json())
        const payload = status === 200 ? { imported: 2, skipped: 1 } : { detail: 'This file is not a memory export.', code: 'invalid_memory_file' }
        const response = new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': status === 200 ? 'application/json' : 'application/problem+json' } })
        Object.defineProperty(response, 'url', { value: request.url })
        return response
      }),
    )
  })
  afterEach(() => vi.unstubAllGlobals())

  it('offers the memory as a download', () => {
    const w = mount(MemoryTransfer, { global: { stubs: { Icon: true } } })

    expect(w.find('a[download]').attributes('href')).toBe('/api/web/memory/export')
  })

  it('sends the picked file as it is and says what came of it', async () => {
    const w = mount(MemoryTransfer, { global: { stubs: { Icon: true } } })

    await pick(w, '{"version":1,"themes":[]}')
    await flushPromises()

    expect(posted).toEqual([{ version: 1, themes: [] }])
    expect(w.emitted('imported')).toHaveLength(1)
    expect(useToastStore().items[0].message).toContain('memory.import.done')
  })

  it.each([
    ['is not JSON', 'not json', undefined],
    ['is too large', '{}', 1_000_001],
  ])('refuses a file that %s without asking the server', async (_, content, size) => {
    const w = mount(MemoryTransfer, { global: { stubs: { Icon: true } } })

    await pick(w, content, size)
    await flushPromises()

    expect(posted).toEqual([])
    expect(w.emitted('imported')).toBeUndefined()
    expect(useToastStore().items).toHaveLength(1)
  })

  it('shows the reason the server gives for a refusal', async () => {
    status = 422
    const w = mount(MemoryTransfer, { global: { stubs: { Icon: true } } })

    await pick(w, '{"version":2}')
    await flushPromises()

    expect(useToastStore().items[0].message).toBe('This file is not a memory export.')
    expect(w.emitted('imported')).toBeUndefined()
  })
})
