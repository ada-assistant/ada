import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useUpdatePrompt } from '@/composables/useSwUpdate'
import UpdatePrompt from './UpdatePrompt.vue'

const update = vi.fn(async () => undefined)
let callbacks: { onNeedRefresh?: () => void } = {}

vi.mock('virtual:pwa-register', () => ({
  registerSW: (options: typeof callbacks) => {
    callbacks = options
    return update
  },
}))

beforeEach(async () => {
  vi.clearAllMocks()
  vi.stubEnv('PROD', true)
  const { useSwUpdate } = await import('@/composables/useSwUpdate')
  useSwUpdate()
  useUpdatePrompt().dismiss()
})

const buttons = (w: ReturnType<typeof mount>) => w.findAll('button')

describe('UpdatePrompt', () => {
  it('shows the card with the Ada mark and both actions', () => {
    const w = mount(UpdatePrompt)
    expect(w.attributes('role')).toBe('status')
    expect(w.find('.ada-logo__mark').exists()).toBe(true)
    expect(buttons(w)).toHaveLength(2)
  })

  it('reloads on the primary action', async () => {
    const w = mount(UpdatePrompt)
    callbacks.onNeedRefresh?.()
    await flushPromises()

    await buttons(w)[1].trigger('click')
    expect(update).toHaveBeenCalledWith(true)
  })

  it('goes away on "later"', async () => {
    const w = mount(UpdatePrompt)
    callbacks.onNeedRefresh?.()
    await flushPromises()

    await buttons(w)[0].trigger('click')
    await flushPromises()
    expect(useUpdatePrompt().available.value).toBe(false)
  })
})
