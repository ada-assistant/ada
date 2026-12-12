import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { answerReauth, reauthState } from '@/lib/reauth'
import TotpSection from './TotpSection.vue'

vi.mock('@/composables/useConfirm', () => ({ confirm: vi.fn(async () => true) }))

const codes = ['aaaaa-bbbbb', 'ccccc-ddddd']
let status: { enabled: boolean; enabled_at: string | null; recovery_codes_left: number }
let answers: Record<string, () => Response>
const calls: { method: string; url: string; body: unknown }[] = []

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': status >= 400 ? 'application/problem+json' : 'application/json' } })
const reauthRequired = () => json({ status: 403, code: 'reauth_required' }, 403)

async function mountSection() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/profile', name: 'profile', component: { template: '<i />' } },
      { path: '/login', name: 'login', component: { template: '<i />' } },
    ],
  })
  await router.push('/profile')
  const wrapper = mount(TotpSection, { global: { plugins: [router], stubs: { Icon: true } } })
  await flushPromises()
  return { wrapper, router }
}

const button = (wrapper: Awaited<ReturnType<typeof mountSection>>['wrapper'], label: string) => wrapper.findAll('button').find((b) => b.text() === label)

describe('TotpSection', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    calls.length = 0
    status = { enabled: false, enabled_at: null, recovery_codes_left: 0 }
    answers = {
      'POST /api/web/me/totp/setup': () => json({ secret: 'JBSWY3DPEHPK3PXP', otpauth_uri: 'otpauth://totp/Ada:ada@example.com?secret=JBSWY3DPEHPK3PXP&issuer=Ada' }),
      'POST /api/web/me/totp/enable': () => json({ recovery_codes: codes }),
      'POST /api/web/me/totp/recovery-codes': () => json({ recovery_codes: codes }),
      'DELETE /api/web/me/totp': () => new Response(null, { status: 204 }),
    }
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        const request = input instanceof Request ? input : new Request(String(input), init)
        const url = new URL(request.url).pathname
        const text = request.method === 'GET' ? '' : await request.clone().text()
        calls.push({ method: request.method, url, body: text === '' ? null : JSON.parse(text) })
        const response = request.method === 'GET' ? json(status) : answers[`${request.method} ${url}`]()
        Object.defineProperty(response, 'url', { value: request.url })
        return response
      }),
    )
  })
  afterEach(() => {
    answerReauth(false)
    vi.unstubAllGlobals()
  })

  it('sets the app up with a QR code, then shows the recovery codes once', async () => {
    const { wrapper } = await mountSection()

    await button(wrapper, 'profile.totp.setup')?.trigger('click')
    await flushPromises()
    await vi.waitFor(() => expect(wrapper.find('svg[role="img"] path').attributes('d')).toMatch(/^M\d+ \d+h1v1h-1z/))
    expect(wrapper.find('[data-totp-secret]').text()).toBe('JBSWY3DPEHPK3PXP')

    status = { enabled: true, enabled_at: '2026-12-09T10:00:00+00:00', recovery_codes_left: 2 }
    await wrapper.find('#totp_code').setValue('123456')
    await wrapper.find('[data-totp-setup]').trigger('submit')
    await flushPromises()

    expect(calls).toContainEqual({ method: 'POST', url: '/api/web/me/totp/enable', body: { code: '123456' } })
    expect(wrapper.find('[data-totp-setup]').exists()).toBe(false)
    expect(wrapper.findAll('[data-totp-recovery] li').map((li) => li.text())).toEqual(codes)
    expect(button(wrapper, 'profile.totp.disable')).toBeDefined()

    await button(wrapper, 'profile.totp.saved')?.trigger('click')
    expect(wrapper.find('[data-totp-recovery]').exists()).toBe(false)
  })

  it('shows a refused code on its field and keeps the setup open', async () => {
    answers['POST /api/web/me/totp/enable'] = () => json({ status: 422, violations: [{ propertyPath: 'code', title: 'This code is not valid.' }] }, 422)
    const { wrapper } = await mountSection()
    await button(wrapper, 'profile.totp.setup')?.trigger('click')
    await flushPromises()

    await wrapper.find('#totp_code').setValue('000000')
    await wrapper.find('[data-totp-setup]').trigger('submit')
    await flushPromises()

    expect(wrapper.find('[data-totp-setup]').text()).toContain('This code is not valid.')
    expect(wrapper.find('[data-totp-recovery]').exists()).toBe(false)
  })

  it('confirms the identity in a dialog before setting the app up, then shows the setup', async () => {
    const setup = answers['POST /api/web/me/totp/setup']
    answers['POST /api/web/me/totp/setup'] = reauthRequired
    const { wrapper, router } = await mountSection()

    await button(wrapper, 'profile.totp.setup')?.trigger('click')
    await flushPromises()
    expect(reauthState.open).toBe(true)
    expect(wrapper.find('[data-totp-setup]').exists()).toBe(false)

    answers['POST /api/web/me/totp/setup'] = setup
    answerReauth(true)
    await flushPromises()

    expect(wrapper.find('[data-totp-setup]').exists()).toBe(true)
    expect(router.currentRoute.value.name).toBe('profile')
  })

  it('issues new recovery codes and disables the app', async () => {
    status = { enabled: true, enabled_at: '2026-12-09T10:00:00+00:00', recovery_codes_left: 1 }
    const { wrapper } = await mountSection()

    await button(wrapper, 'profile.totp.regenerate')?.trigger('click')
    await flushPromises()
    expect(wrapper.findAll('[data-totp-recovery] li')).toHaveLength(2)

    status = { enabled: false, enabled_at: null, recovery_codes_left: 0 }
    await button(wrapper, 'profile.totp.disable')?.trigger('click')
    await flushPromises()

    expect(calls).toContainEqual({ method: 'DELETE', url: '/api/web/me/totp', body: null })
    expect(wrapper.find('[data-totp-recovery]').exists()).toBe(false)
    expect(button(wrapper, 'profile.totp.setup')).toBeDefined()
  })
})
