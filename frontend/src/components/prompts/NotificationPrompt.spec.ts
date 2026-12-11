import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { useAuthStore } from '@/stores/auth'
import NotificationPrompt from './NotificationPrompt.vue'

const pushManager = { getSubscription: vi.fn(async () => null) }

function setup(session: Record<string, unknown> = {}, permission = 'default') {
  setActivePinia(createPinia())
  useAuthStore().session = { vapid_public_key: 'AQID', passkey_prompt_eligible: false, ...session } as never
  Object.defineProperty(navigator, 'serviceWorker', { value: { getRegistration: async () => ({ pushManager }) }, configurable: true })
  vi.stubGlobal('PushManager', function PushManager() {})
  vi.stubGlobal('Notification', Object.assign(function Notification() {}, { permission, requestPermission: vi.fn(async () => 'granted') }))
  return mount(NotificationPrompt, { global: { stubs: { Icon: true } } })
}

beforeEach(() => {
  localStorage.clear()
  sessionStorage.clear()
})
afterEach(() => vi.unstubAllGlobals())

describe('NotificationPrompt', () => {
  it('shows once the permission is still undecided and the server has a VAPID key', async () => {
    const wrapper = setup()
    await flushPromises()
    expect(wrapper.find('[role="dialog"]').exists()).toBe(true)
  })

  it.each([
    ['no VAPID key', { vapid_public_key: null }, 'default'],
    ['permission already decided', {}, 'denied'],
  ])('stays hidden with %s', async (_label, session, permission) => {
    const wrapper = setup(session, permission)
    await flushPromises()
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
  })

  it('stays hidden for a week after being dismissed', async () => {
    localStorage.setItem('ada:push-prompt-dismissed-at', String(Date.now() - 3 * 24 * 3600 * 1000))
    const wrapper = setup()
    await flushPromises()
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
  })

  it('comes back after the snooze', async () => {
    localStorage.setItem('ada:push-prompt-dismissed-at', String(Date.now() - 8 * 24 * 3600 * 1000))
    const wrapper = setup()
    await flushPromises()
    expect(wrapper.find('[role="dialog"]').exists()).toBe(true)
  })

  it('waits for the passkey prompt to be answered', async () => {
    const wrapper = setup({ passkey_prompt_eligible: true })
    await flushPromises()
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
  })

  it('is not shown twice in one session', async () => {
    sessionStorage.setItem('ada:push-prompt-shown', '1')
    const wrapper = setup()
    await flushPromises()
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
  })
})
