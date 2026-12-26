import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { useAuthStore } from '@/stores/auth'
import ToastHost from './ToastHost.vue'

vi.mock('@/components/prompts/MissedNotificationPrompt.vue', () => ({ __esModule: true, default: { template: '<i data-missed />' } }))

async function offered(ios: boolean, signedIn: boolean): Promise<boolean> {
  vi.stubGlobal('matchMedia', () => ({ matches: ios }))
  vi.stubGlobal('CSS', { supports: () => ios })
  setActivePinia(createPinia())
  useAuthStore().session = signedIn ? ({} as never) : null
  const wrapper = mount(ToastHost)
  await flushPromises()
  await vi.dynamicImportSettled()
  const found = wrapper.find('[data-missed]').exists()
  wrapper.unmount()
  return found
}

afterEach(() => vi.unstubAllGlobals())

describe('ToastHost', () => {
  it.each([
    ['the installed ios app, signed in', true, true, true],
    ['another platform', false, true, false],
    ['a signed-out page', true, false, false],
  ])('decides whether to offer missed notifications on %s', async (_, ios, signedIn, expected) => {
    expect(await offered(ios, signedIn)).toBe(expected)
  })
})
