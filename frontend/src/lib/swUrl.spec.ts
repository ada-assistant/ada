import { describe, expect, it } from 'vitest'
import { resolveClickUrl } from './swUrl'

const scope = 'https://ada.test/'

describe('resolveClickUrl', () => {
  it('keeps a same-origin URL, hash included', () => {
    expect(resolveClickUrl('https://ada.test/chat/abc#message-3', scope)).toBe('https://ada.test/chat/abc#message-3')
  })

  it('resolves a relative path against the origin', () => {
    expect(resolveClickUrl('/scheduled-tasks/4', scope)).toBe('https://ada.test/scheduled-tasks/4')
  })

  it('falls back to the scope for another origin or a missing url', () => {
    expect(resolveClickUrl('https://evil.test/chat/abc', scope)).toBe(scope)
    expect(resolveClickUrl(undefined, scope)).toBe(scope)
  })
})
