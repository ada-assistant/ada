import { describe, expect, it } from 'vitest'
import { initials } from './initials'

describe('initials', () => {
  it('uses the first letters of the first and last name', () => {
    expect(initials({ first_name: 'ada', last_name: 'lovelace', email: 'x@y.z' })).toBe('AL')
  })

  it('falls back to the e-mail for a missing last name, or entirely', () => {
    expect(initials({ first_name: 'Ada', last_name: null, email: 'x@y.z' })).toBe('AX')
    expect(initials({ email: 'x@y.z' })).toBe('X')
  })

  it('is a question mark when nothing is known', () => {
    expect(initials(undefined)).toBe('?')
  })
})
