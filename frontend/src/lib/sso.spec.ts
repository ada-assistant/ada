import { describe, expect, it } from 'vitest'
import { knownSsoError, SSO_ERRORS } from './sso'

describe('knownSsoError', () => {
  it('keeps every code the server knows', () => {
    for (const code of SSO_ERRORS) expect(knownSsoError(code)).toBe(code)
  })

  it('turns anything else into a generic failure', () => {
    expect(knownSsoError('<script>')).toBe('sso_failed')
    expect(knownSsoError('')).toBe('sso_failed')
  })
})
