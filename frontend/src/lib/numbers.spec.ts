import { describe, expect, it } from 'vitest'
import { formatCompact } from './numbers'

describe('formatCompact', () => {
  it('shortens a count to one decimal at most', () => {
    expect(formatCompact(10_700, 'en')).toBe('10.7K')
    expect(formatCompact(128_000, 'en')).toBe('128K')
    expect(formatCompact(640, 'en')).toBe('640')
  })
})
