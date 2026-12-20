import { beforeAll, describe, expect, it } from 'vitest'
import { setLocale } from '@/composables/useTrans'
import { instantToWallClock, upcomingDates, wallClockToInstant } from './schedule'

describe('upcomingDates', () => {
  beforeAll(() => setLocale('en'))

  it('lists the dates in the given locale', () => {
    expect(upcomingDates([new Date(2026, 9, 6, 7), new Date(2026, 9, 7, 7)], 'en')).toBe('Tue, Oct 6 · Wed, Oct 7')
  })
})

describe('wall clock of a time zone', () => {
  it('reads a typed date and time in the zone, not in the browser', () => {
    expect(wallClockToInstant('2026-10-12', '09:30', 'Asia/Tokyo').toISOString()).toBe('2026-10-12T00:30:00.000Z')
    expect(wallClockToInstant('2026-10-12', '09:30', 'America/New_York').toISOString()).toBe('2026-10-12T13:30:00.000Z')
  })

  it('follows a daylight-saving change', () => {
    // Paris is UTC+1 in winter, UTC+2 in summer
    expect(wallClockToInstant('2026-01-15', '09:00', 'Europe/Paris').toISOString()).toBe('2026-01-15T08:00:00.000Z')
    expect(wallClockToInstant('2026-07-15', '09:00', 'Europe/Paris').toISOString()).toBe('2026-07-15T07:00:00.000Z')
  })

  it('round-trips with the inverse', () => {
    const instant = wallClockToInstant('2026-03-29', '10:15', 'Europe/Paris')
    expect(instantToWallClock(instant.toISOString(), 'Europe/Paris')).toEqual({ date: '2026-03-29', time: '10:15' })
  })

  it('shows an instant on the wall clock of another zone', () => {
    expect(instantToWallClock('2026-10-12T00:30:00.000Z', 'Asia/Tokyo')).toEqual({ date: '2026-10-12', time: '09:30' })
  })
})
