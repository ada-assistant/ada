import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { refreshStatusBarTint } from '@/lib/statusBarTint'
import { useAuthStore } from '@/stores/auth'
import { useTiersStore } from '@/stores/tiers'
import PreferencesSection from './PreferencesSection.vue'

vi.mock('@/lib/statusBarTint', () => ({ refreshStatusBarTint: vi.fn(), rememberStatusBarTint: vi.fn() }))
// a save reloads the catalogue, a lazy import that flushPromises does not wait for
vi.mock('@/composables/useTrans', async (original) => ({ ...(await original<typeof import('@/composables/useTrans')>()), setLocale: vi.fn() }))

let respond: (response: Response) => void

const answer = (status: number) =>
  new Response(status === 204 ? null : JSON.stringify({ detail: 'Boom' }), { status, headers: { 'Content-Type': 'application/problem+json' } })

async function pickDark() {
  const wrapper = mount(PreferencesSection, { global: { stubs: { Icon: true } } })
  await wrapper.findAll('button').find((button) => button.text() === 'enum.theme.dark')!.trigger('click')
  await flushPromises()
}

describe('PreferencesSection theme', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    localStorage.clear()
    vi.clearAllMocks()
    const auth = useAuthStore()
    auth.session = { user: { locale: 'en', timezone: 'UTC', default_tier: null } } as never
    auth.load = vi.fn()
    useTiersStore().load = vi.fn()
    vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener: () => {} }))
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL) => {
        const url = input instanceof Request ? input.url : String(input)
        return url.endsWith('/preferences') ? new Promise<Response>((resolve) => (respond = resolve)) : Promise.resolve(new Response(null, { status: 404 }))
      }),
    )
  })
  afterEach(() => {
    document.documentElement.classList.remove('dark')
    vi.unstubAllGlobals()
  })

  it('refreshes the status bar only once the choice is saved', async () => {
    await pickDark()
    expect(refreshStatusBarTint).not.toHaveBeenCalled()

    respond(answer(204))
    await flushPromises()

    expect(refreshStatusBarTint).toHaveBeenCalledTimes(1)
  })

  it('does not refresh it when the save fails', async () => {
    await pickDark()
    respond(answer(500))
    await flushPromises()

    expect(refreshStatusBarTint).not.toHaveBeenCalled()
  })
})
