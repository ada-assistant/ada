import { beforeAll, describe, expect, it } from 'vitest'
import { setLocale } from '@/composables/useTrans'
import { monogram } from './monogram'
import { timeAgo } from './timeAgo'

const now = new Date('2026-10-03T12:00:00Z')
const ago = (seconds: number) => new Date(now.getTime() - seconds * 1000).toISOString()

describe('timeAgo', () => {
  beforeAll(() => setLocale('en'))

  it.each([
    [10, 'Just now'],
    [120, '2 minutes ago'],
    [3600, '1 hour ago'],
    [86400 * 3, '3 days ago'],
    [86400 * 14, '2 weeks ago'],
    [86400 * 90, '3 months ago'],
    [86400 * 800, '2 years ago'],
  ])('%is → %s', (seconds, expected) => expect(timeAgo(ago(seconds), now)).toBe(expected))

  it('is empty without a date', () => expect(timeAgo(null)).toBe(''))
})

describe('monogram', () => {
  it.each([
    ['Mon Projet', 'MP'],
    ['alpha', 'AL'],
    ['a-b-c', 'AC'],
    ['', '?'],
    [null, '?'],
  ])('%s → %s', (label, expected) => expect(monogram(label)).toBe(expected))
})
