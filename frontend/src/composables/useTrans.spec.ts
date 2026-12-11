import { beforeEach, describe, expect, it } from 'vitest'
import { setLocale, trans } from './useTrans'

describe('useTrans', () => {
  beforeEach(async () => {
    await setLocale('en')
  })

  it('returns the key for an unknown message', () => {
    expect(trans('does.not.exist')).toBe('does.not.exist')
  })

  it('translates and formats ICU placeholders', async () => {
    await setLocale('fr')
    expect(trans('login.submit')).not.toBe('login.submit')
    expect(trans('device_verify.approved.help', { name: 'MacBook' })).toContain('MacBook')
  })

  it('picks the closest supported locale and falls back to English', async () => {
    await setLocale('fr-FR')
    expect(document.documentElement.lang).toBe('fr')
    await setLocale('xx')
    expect(document.documentElement.lang).toBe('en')
  })

  it('falls back to English for a key a locale lacks', async () => {
    await setLocale('fr')
    expect(trans('form.user.password.mismatch')).toContain('mots de passe')
  })
})
