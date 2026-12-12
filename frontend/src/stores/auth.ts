import { defineStore } from 'pinia'
import { ref } from 'vue'
import { ApiError, api, call } from '@/api/client'
import type { components } from '@/api/schema'
import { setLocale } from '@/composables/useTrans'

export type Session = components['schemas']['SessionResource']
export type LoginOutcome = { status: 'ok' } | { status: 'totp' } | { status: 'error'; message: string }
type LoginResult = components['schemas']['LoginResultResource']

export const useAuthStore = defineStore('auth', () => {
  const session = ref<Session | null>(null)

  // a timezone is proposed once per page load, whatever the outcome: a refused or failed PATCH is not retried
  let timezoneProposed = false

  async function proposeTimezone(): Promise<void> {
    if (timezoneProposed || !session.value || session.value.user.timezone) return
    timezoneProposed = true
    const detected = Intl.DateTimeFormat().resolvedOptions().timeZone
    if (!detected) return
    try {
      const { user } = await call(api.PATCH('/api/web/me/preferences', { body: { timezone: detected } as never }))
      if (session.value) session.value.user.timezone = user.timezone
    } catch {
      // best effort: the user can still pick one in the profile
    }
  }

  async function load(): Promise<boolean> {
    try {
      session.value = await call(api.GET('/api/web/me'))
    } catch (e) {
      if (e instanceof ApiError && e.status === 401) {
        session.value = null
        return false
      }
      throw e
    }
    await setLocale(session.value.user.locale)
    void proposeTimezone()
    return true
  }

  // the header tells the API the signed-in account is confirming itself, not switching to another
  const REAUTH_HEADERS = { 'X-Ada-Reauth': '1' }
  const headersFor = (reauth?: boolean) => (reauth ? REAUTH_HEADERS : undefined)

  // a 401 is the form's own error: bad credentials, a wrong code, too many attempts
  async function settle(request: Promise<{ data?: LoginResult; error?: unknown; response: Response }>): Promise<LoginOutcome> {
    try {
      if ((await call(request)).two_factor) return { status: 'totp' }
    } catch (e) {
      if (e instanceof ApiError && e.status === 401) return { status: 'error', message: e.message }
      throw e
    }
    await load()
    return { status: 'ok' }
  }

  /** `totp` when the password was right and the code of the authenticator app is still owed. */
  function login(username: string, password: string, remember: boolean, options: { reauth?: boolean } = {}): Promise<LoginOutcome> {
    return settle(api.POST('/api/web/login', { body: { username, password, _remember_me: remember }, headers: headersFor(options.reauth) }))
  }

  /** The second step of `login`: six digits of the app, or a recovery code. */
  function verifyTotp(code: string, remember: boolean, options: { reauth?: boolean } = {}): Promise<LoginOutcome> {
    return settle(api.POST('/api/web/login/totp', { body: { code, _remember_me: remember }, headers: headersFor(options.reauth) }))
  }

  async function logout(): Promise<void> {
    await api.POST('/api/web/logout')
    session.value = null
  }

  function clear(): void {
    session.value = null
  }

  return { session, load, login, verifyTotp, logout, clear }
})
