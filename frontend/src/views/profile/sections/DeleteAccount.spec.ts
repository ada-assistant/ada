import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { answerReauth, reauthState } from '@/lib/reauth'
import { useAuthStore } from '@/stores/auth'
import DeleteAccount from './DeleteAccount.vue'

let status = 204
let bodies: unknown[]

async function render(user: Record<string, unknown> = { email: 'ada@example.com' }) {
  useAuthStore().session = { user } as never
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/profile', name: 'profile', component: { template: '<i />' } },
      { path: '/login', name: 'login', component: { template: '<i />' } },
    ],
  })
  await router.push('/profile')
  const w = mount(DeleteAccount, { global: { plugins: [router], stubs: { Icon: true } }, attachTo: document.body })
  await w.find('button').trigger('click')
  return { w, router }
}

async function fill(w: Awaited<ReturnType<typeof render>>['w'], email: string): Promise<void> {
  await w.find('#delete_account_email').setValue(email)
  await w.find('#delete_account_password').setValue('secret')
}

describe('DeleteAccount', () => {
  beforeEach(() => {
    status = 204
    bodies = []
    setActivePinia(createPinia())
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        const request = input instanceof Request ? input : new Request(String(input))
        bodies.push(await request.clone().json())
        const problems: Record<number, unknown> = {
          403: { code: 'reauth_required', detail: '' },
          422: { code: 'validation_failed', violations: [{ propertyPath: 'password', title: 'Wrong password' }] },
        }
        const response = new Response(status === 204 ? null : JSON.stringify(problems[status]), { status, headers: { 'Content-Type': 'application/problem+json' } })
        Object.defineProperty(response, 'url', { value: request.url })
        return response
      }),
    )
  })
  afterEach(() => {
    answerReauth(false)
    vi.unstubAllGlobals()
    document.body.innerHTML = ''
  })

  it('stays locked until the address of the account is typed', async () => {
    const { w } = await render()
    await fill(w, 'someone@example.com')

    expect(w.find('button[type="submit"]').attributes('disabled')).toBeDefined()
    await w.find('form').trigger('submit')
    await flushPromises()

    expect(bodies).toEqual([])
  })

  it('deletes the account, forgets the session and goes to the sign-in page', async () => {
    const { w, router } = await render()
    await fill(w, ' Ada@Example.com ')

    await w.find('form').trigger('submit')
    await flushPromises()

    expect(bodies).toEqual([{ password: 'secret' }])
    expect(useAuthStore().session).toBeNull()
    expect(router.currentRoute.value.name).toBe('login')
  })

  it('shows a wrong password under its field and keeps the account', async () => {
    status = 422
    const { w, router } = await render()
    await fill(w, 'ada@example.com')

    await w.find('form').trigger('submit')
    await flushPromises()

    expect(w.text()).toContain('Wrong password')
    expect(useAuthStore().session).not.toBeNull()
    expect(router.currentRoute.value.name).toBe('profile')
  })

  it('confirms the identity in a dialog when the session is too old, then deletes', async () => {
    status = 403
    const { w, router } = await render()
    await fill(w, 'ada@example.com')

    await w.find('form').trigger('submit')
    await flushPromises()
    expect(reauthState.open).toBe(true)
    expect(router.currentRoute.value.name).toBe('profile')
    expect(useAuthStore().session).not.toBeNull()

    status = 204
    answerReauth(true)
    await flushPromises()

    expect(bodies).toHaveLength(2)
    expect(useAuthStore().session).toBeNull()
    expect(router.currentRoute.value.name).toBe('login')
  })

  it('keeps the form and the account when the dialog is closed', async () => {
    status = 403
    const { w, router } = await render()
    await fill(w, 'ada@example.com')

    await w.find('form').trigger('submit')
    await flushPromises()
    answerReauth(false)
    await flushPromises()

    expect(bodies).toHaveLength(1)
    expect(w.find('form').exists()).toBe(true)
    expect(w.find('[role=alert]').exists()).toBe(false)
    expect(router.currentRoute.value.name).toBe('profile')
  })

  it('asks no password of an account that has none', async () => {
    const { w } = await render({ email: 'ada@example.com', has_password: false })

    expect(w.find('#delete_account_password').exists()).toBe(false)
    await w.find('#delete_account_email').setValue('ada@example.com')
    await w.find('form').trigger('submit')
    await flushPromises()

    expect(bodies).toEqual([{ password: '' }])
    expect(useAuthStore().session).toBeNull()
  })
})
