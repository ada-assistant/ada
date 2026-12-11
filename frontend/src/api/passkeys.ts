import { startAuthentication, startRegistration, WebAuthnError } from '@simplewebauthn/browser'
import { ApiError } from './client'

// the webauthn-bundle routes are not annotated, so they are absent from openapi.json
async function post<T>(path: string, body?: unknown): Promise<T> {
  const response = await fetch(path, {
    method: 'POST',
    headers: { Accept: 'application/json', ...(body === undefined ? {} : { 'Content-Type': 'application/json' }) },
    body: body === undefined ? undefined : JSON.stringify(body),
  })
  const text = await response.text()
  const parsed = text === '' ? null : JSON.parse(text)
  if (!response.ok) throw new ApiError(response.status, parsed)
  return parsed as T
}

export const isCeremonyAborted = (e: unknown): boolean => e instanceof WebAuthnError && e.code === 'ERROR_CEREMONY_ABORTED'

const LAST_USED_KEY = 'passkey_last_used'

// storage can be unavailable (private mode): the hint is then simply absent
export function lastSignInUsedPasskey(): boolean {
  try {
    return localStorage.getItem(LAST_USED_KEY) === '1'
  } catch {
    return false
  }
}

export function forgetPasskeySignIn(): void {
  try {
    localStorage.removeItem(LAST_USED_KEY)
  } catch {
    // nothing to forget
  }
}

/** Passkey sign-in; `conditional` hangs on the browser's autofill UI instead of opening a prompt. */
export async function authenticateWithPasskey(conditional: boolean): Promise<void> {
  const optionsJSON = await post<Parameters<typeof startAuthentication>[0]['optionsJSON']>('/api/web/login/passkey/options', {})
  const credential = await startAuthentication({ optionsJSON, useBrowserAutofill: conditional })
  await post('/api/web/login/passkey?_remember_me=1', credential)
  try {
    localStorage.setItem(LAST_USED_KEY, '1')
  } catch {
    // see lastSignInUsedPasskey()
  }
}

export async function registerPasskey(): Promise<void> {
  const optionsJSON = await post<Parameters<typeof startRegistration>[0]['optionsJSON']>('/api/web/profile/passkeys/register/options', {})
  const credential = await startRegistration({ optionsJSON })
  await post('/api/web/profile/passkeys/register', credential)
}
