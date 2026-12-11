import { beforeAll, describe, expect, it } from 'vitest'
import { setLocale } from '@/composables/useTrans'
import { formatDate, formatDateTime, formatDayTime, formatDuration, formatNumber, formatTime } from './dates'

const at = new Date(2026, 9, 6, 14, 5)

describe('dates', () => {
  it('formats in the given locale, not the browser one', () => {
    expect(formatDate(at, 'fr', { dateStyle: 'long' })).toBe('6 octobre 2026')
    expect(formatDate(at, 'en', { dateStyle: 'long' })).toBe('October 6, 2026')
    expect(formatTime(at, 'fr')).toBe('14:05')
    expect(formatDateTime(at.toISOString(), 'en')).toContain('2026')
  })

  it('groups the digits as the locale does', () => {
    expect(formatNumber(1234567, 'en')).toBe('1,234,567')
    expect(formatNumber(1234567, 'fr').replace(/\s/g, ' ')).toBe('1 234 567')
  })

  describe('formatDayTime', () => {
    beforeAll(() => setLocale('en'))
    const now = new Date(2026, 9, 5, 8)

    it('names yesterday, today and tomorrow', () => {
      expect(formatDayTime(new Date(2026, 9, 4, 18, 2), 'en', now)).toBe('Yesterday · 06:02 PM')
      expect(formatDayTime(new Date(2026, 9, 5, 18, 30), 'en', now)).toBe('Today · 06:30 PM')
      expect(formatDayTime(new Date(2026, 9, 6, 7, 30), 'en', now)).toBe('Tomorrow · 07:30 AM')
    })

    it('capitalises the short date and adds the year outside the current one', () => {
      expect(formatDayTime(new Date(2026, 9, 12, 9), 'en', now)).toBe('Mon, Oct 12 · 09:00 AM')
      expect(formatDayTime(new Date(2025, 0, 12, 9), 'en', now)).toBe('Sun, Jan 12, 2025 · 09:00 AM')
    })

    it('always names the date when not relative', () => {
      expect(formatDayTime(new Date(2026, 9, 6, 7, 30), 'en', now, false)).toBe('Tue, Oct 6 · 07:30 AM')
    })
  })

  it('formats a duration in seconds, then minutes and seconds, never under a second', () => {
    expect(formatDuration(200, 'en')).toBe('1s')
    expect(formatDuration(6400, 'en')).toBe('6s')
    expect(formatDuration(120_000, 'en')).toBe('2m')
    expect(formatDuration(124_000, 'en')).toBe('2m 4s')
  })
})
