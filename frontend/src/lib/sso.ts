// what `?sso_error=<code>` may say, on the login page or the profile: the codes of App\Security\Sso\SsoException
export const SSO_ERRORS = [
  'sso_denied',
  'sso_invalid_state',
  'sso_unknown_account',
  'sso_email_unverified',
  'sso_link_required',
  'sso_identity_taken',
  'sso_blocked',
  'sso_throttled',
  'sso_failed',
] as const

export type SsoError = (typeof SSO_ERRORS)[number]

/** An unknown code is a generic failure: the address is anyone's to write. */
export function knownSsoError(code: string): SsoError {
  return (SSO_ERRORS as readonly string[]).includes(code) ? (code as SsoError) : 'sso_failed'
}
