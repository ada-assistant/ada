import { beforeAll, describe, expect, it } from 'vitest'
import { setLocale } from '@/composables/useTrans'
import { relativeInSentence, syncReason } from './sourceSync'

describe('relativeInSentence', () => {
  beforeAll(() => setLocale('fr'))

  it('lowercases the capital of "À l\'instant" so it reads inside a sentence', () => {
    expect(relativeInSentence(new Date().toISOString())).toBe('à l’instant')
    expect(relativeInSentence(null)).toBe('')
  })
})

describe('syncReason', () => {
  beforeAll(() => setLocale('en'))

  it('turns an HTTP status into its code', () => {
    expect(syncReason('HTTP 404')).toBe('the link returns an error 404')
  })

  it('maps the known short codes', () => {
    expect(syncReason('unreachable')).toBe('the server cannot be reached')
    expect(syncReason('invalid_document')).toBe('the link does not point to a valid document')
    expect(syncReason('blocked_address')).toBe('this address is not allowed (private network)')
  })

  it('falls back on an unknown or missing code', () => {
    expect(syncReason('boom')).toBe('the link cannot be read')
    expect(syncReason(null)).toBe('the link cannot be read')
  })
})
