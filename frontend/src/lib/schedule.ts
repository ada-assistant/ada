import { trans } from '@/composables/useTrans'
import { formatDayTime, formatTime, sameDay } from './dates'

export type ScheduleRule = {
  frequency: 'once' | 'daily' | 'weekly' | string
  time?: string | null
  // 0 = Sunday, as the API
  weekday?: number | null
  once_at?: string | null
  // a cron the form cannot express: there is no simple label for it
  has_advanced_cron?: boolean
  // what starts the task; anything but 'schedule' has no clock to describe
  trigger?: string
  minutes_before?: number | null
}

const parseTime = (time: string | null | undefined): [number, number] | null => {
  const match = /^(\d{1,2}):(\d{2})/.exec(time ?? '')
  if (!match || Number(match[1]) > 23 || Number(match[2]) > 59) return null
  return [Number(match[1]), Number(match[2])]
}

/** The next `count` runs after `now`, in the browser's time zone (a calendar-day step, so a DST change keeps the wall-clock hour). */
export function nextOccurrences(rule: ScheduleRule, now: Date, count: number): Date[] {
  if (rule.frequency === 'once') {
    const at = rule.once_at ? new Date(rule.once_at) : null
    return at && !Number.isNaN(at.getTime()) && at > now ? [at] : []
  }
  const time = parseTime(rule.time)
  if (!time || (rule.frequency === 'weekly' && rule.weekday == null)) return []

  const runs: Date[] = []
  for (let offset = 0; runs.length < count && offset < 400; offset++) {
    const candidate = new Date(now.getFullYear(), now.getMonth(), now.getDate() + offset, time[0], time[1])
    if (candidate <= now) continue
    if (rule.frequency === 'weekly' && candidate.getDay() !== rule.weekday) continue
    runs.push(candidate)
  }
  return runs
}

const longDate = (date: Date, locale: string, year = false) =>
  new Intl.DateTimeFormat(locale, { weekday: 'long', day: 'numeric', month: 'long', ...(year && { year: 'numeric' }) }).format(date)

/** "Tomorrow, Tuesday 6 October at 07:30" */
function when(date: Date, now: Date, locale: string): string {
  const tomorrow = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1)
  const relative = sameDay(date, now) ? 'today' : sameDay(date, tomorrow) ? 'tomorrow' : 'other'
  return trans(`scheduled_task.when.${relative}`, { date: longDate(date, locale), time: formatTime(date, locale) })
}

/** The sentence under the schedule fields of the task form; '' while the fields can't describe a run. */
export function scheduleSummary(rule: ScheduleRule, now: Date, locale: string): string {
  if (rule.frequency === 'once') {
    const at = rule.once_at ? new Date(rule.once_at) : null
    if (!at || Number.isNaN(at.getTime())) return ''
    return trans('scheduled_task.summary.once', { date: longDate(at, locale, true), time: formatTime(at, locale) })
  }
  const time = parseTime(rule.time)
  const next = nextOccurrences(rule, now, 1)[0]
  if (!time || !next) return ''
  const hhmm = formatTime(new Date(2000, 0, 1, time[0], time[1]), locale)
  if (rule.frequency === 'weekly') {
    return trans('scheduled_task.summary.weekly', { day: weekdayName(rule.weekday ?? 0, locale), time: hhmm, next: when(next, now, locale) })
  }
  return trans('scheduled_task.summary.daily', { time: hhmm, next: when(next, now, locale) })
}

/** "Every day at 07:30", for a card or a panel. */
export function scheduleLabel(rule: ScheduleRule, locale: string): string {
  if (rule.trigger && rule.trigger !== 'schedule') return trans(`scheduled_task.trigger_label.${rule.trigger}`, { minutes: rule.minutes_before ?? 0 })
  if (rule.has_advanced_cron) return trans('scheduled_task.frequency.advanced')
  if (rule.frequency === 'once') {
    const at = rule.once_at ? new Date(rule.once_at) : null
    if (!at || Number.isNaN(at.getTime())) return ''
    return trans('scheduled_task.frequency.once_at', { datetime: formatDayTime(at, locale, new Date(), false) })
  }
  const time = parseTime(rule.time)
  if (!time) return ''
  const hhmm = formatTime(new Date(2000, 0, 1, time[0], time[1]), locale)
  if (rule.frequency === 'weekly') return trans('scheduled_task.frequency.weekly_at', { weekday: weekdayName(rule.weekday ?? 0, locale), time: hhmm })
  return trans('scheduled_task.frequency.daily_at', { time: hhmm })
}

/** "Tue 6 Oct · Wed 7 Oct" */
export function upcomingDates(dates: Date[], locale: string): string {
  const format = new Intl.DateTimeFormat(locale, { weekday: 'short', day: 'numeric', month: 'short' })
  return dates.map((d) => format.format(d)).join(' · ')
}

// 2026-10-04 is a Sunday
const weekdayName = (weekday: number, locale: string) => new Intl.DateTimeFormat(locale, { weekday: 'long' }).format(new Date(2026, 9, 4 + weekday))
