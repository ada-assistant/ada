import { beforeAll, describe, expect, it } from 'vitest'
import { setLocale } from '@/composables/useTrans'
import { nextOccurrences, scheduleLabel, scheduleSummary, upcomingDates } from './schedule'

// Monday 5 October 2026, local time
const at = (day: number, hour: number, minute = 0) => new Date(2026, 9, day, hour, minute)
const days = (dates: Date[]) => dates.map((d) => `${d.getDate()} ${d.getHours()}:${d.getMinutes()}`)

describe('nextOccurrences', () => {
  it('daily: today when the time is still ahead, tomorrow once it passed', () => {
    expect(days(nextOccurrences({ frequency: 'daily', time: '09:00' }, at(5, 8), 2))).toEqual(['5 9:0', '6 9:0'])
    expect(days(nextOccurrences({ frequency: 'daily', time: '09:00' }, at(5, 9), 2))).toEqual(['6 9:0', '7 9:0'])
  })

  it('daily: crosses midnight and the end of the month', () => {
    expect(days(nextOccurrences({ frequency: 'daily', time: '00:30' }, at(30, 23, 50), 3))).toEqual(['31 0:30', '1 0:30', '2 0:30'])
  })

  it('weekly: the same day before the hour, the next week after it', () => {
    const rule = { frequency: 'weekly', time: '09:00', weekday: 1 }
    expect(days(nextOccurrences(rule, at(5, 8), 2))).toEqual(['5 9:0', '12 9:0'])
    expect(days(nextOccurrences(rule, at(5, 10), 2))).toEqual(['12 9:0', '19 9:0'])
  })

  it('weekly: Sunday is 0', () => {
    expect(days(nextOccurrences({ frequency: 'weekly', time: '18:00', weekday: 0 }, at(5, 8), 1))).toEqual(['11 18:0'])
  })

  it('once: the date when ahead, nothing once past or missing', () => {
    expect(nextOccurrences({ frequency: 'once', once_at: at(9, 10).toISOString() }, at(5, 8), 3)).toHaveLength(1)
    expect(nextOccurrences({ frequency: 'once', once_at: at(1, 10).toISOString() }, at(5, 8), 3)).toEqual([])
    expect(nextOccurrences({ frequency: 'once' }, at(5, 8), 3)).toEqual([])
  })

  it('nothing for an unreadable time', () => {
    expect(nextOccurrences({ frequency: 'daily', time: '' }, at(5, 8), 3)).toEqual([])
    expect(nextOccurrences({ frequency: 'daily', time: '25:00' }, at(5, 8), 3)).toEqual([])
  })
})

describe('summaries (en)', () => {
  beforeAll(() => setLocale('en'))

  it('daily names tomorrow', () => {
    expect(scheduleSummary({ frequency: 'daily', time: '07:30' }, at(5, 8), 'en')).toBe('Every day at 07:30 AM. Next run: tomorrow, Tuesday, October 6 at 07:30 AM.')
  })

  it('daily names today when the hour is ahead', () => {
    expect(scheduleSummary({ frequency: 'daily', time: '09:00' }, at(5, 8), 'en')).toContain('Next run: today, ')
  })

  it('weekly names the day and the next date', () => {
    expect(scheduleSummary({ frequency: 'weekly', time: '09:00', weekday: 1 }, at(5, 10), 'en')).toBe('Every Monday at 09:00 AM. Next run: Monday, October 12 at 09:00 AM.')
  })

  it('once says it switches off afterwards', () => {
    expect(scheduleSummary({ frequency: 'once', once_at: at(9, 10).toISOString() }, at(5, 8), 'en')).toBe('Once, on Friday, October 9, 2026 at 10:00 AM. The task switches off afterwards.')
  })

  it('is empty while the fields are incomplete', () => {
    expect(scheduleSummary({ frequency: 'once', once_at: '' }, at(5, 8), 'en')).toBe('')
    expect(scheduleSummary({ frequency: 'daily', time: '' }, at(5, 8), 'en')).toBe('')
  })

  it('labels and lists upcoming dates', () => {
    expect(scheduleLabel({ frequency: 'weekly', time: '09:00', weekday: 2 }, 'en')).toBe('Every Tuesday at 09:00 AM')
    expect(scheduleLabel({ frequency: 'daily', time: '07:00', has_advanced_cron: true }, 'en')).toBe('Advanced schedule')
    expect(upcomingDates([at(6, 7), at(7, 7)], 'en')).toBe('Tue, Oct 6 · Wed, Oct 7')
  })

  it('a task started by something else than the clock is labelled by its trigger', () => {
    expect(scheduleLabel({ frequency: 'daily', time: '09:00', trigger: 'feed' }, 'en')).toBe('On a new article')
    expect(scheduleLabel({ frequency: 'daily', time: '09:00', trigger: 'calendar', minutes_before: 20 }, 'en')).toBe('20 min before an event')
    expect(scheduleLabel({ frequency: 'daily', time: '09:00', trigger: 'webhook' }, 'en')).toBe('On a webhook call')
    expect(scheduleLabel({ frequency: 'daily', time: '09:00', trigger: 'schedule' }, 'en')).toBe('Every day at 09:00 AM')
  })
})

