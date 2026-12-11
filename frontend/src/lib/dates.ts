import { trans } from '@/composables/useTrans'

type DateInput = string | number | Date

const toDate = (value: DateInput): Date => (value instanceof Date ? value : new Date(value))

export const formatDate = (value: DateInput, locale: string, options: Intl.DateTimeFormatOptions = { dateStyle: 'medium' }): string => new Intl.DateTimeFormat(locale, options).format(toDate(value))

export const formatTime = (value: DateInput, locale: string): string => new Intl.DateTimeFormat(locale, { hour: '2-digit', minute: '2-digit' }).format(toDate(value))

export const formatDateTime = (value: DateInput, locale: string): string => new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' }).format(toDate(value))

export const sameDay = (a: Date, b: Date): boolean => a.toDateString() === b.toDateString()

/** "Tomorrow · 07:30", or "Tue, Oct 6 · 07:30" (with the year outside the current one); `relative: false` always names the date. */
export function formatDayTime(value: DateInput, locale: string, now: Date = new Date(), relative = true): string {
  const date = toDate(value)
  const offset = (days: number) => new Date(now.getFullYear(), now.getMonth(), now.getDate() + days)
  const named = relative ? ([[0, 'today'], [1, 'tomorrow'], [-1, 'yesterday']] as const).find(([days]) => sameDay(date, offset(days)))?.[1] : undefined
  let day: string
  if (named) day = trans(`common.day.${named}`)
  else {
    const text = formatDate(date, locale, { weekday: 'short', day: 'numeric', month: 'short', ...(date.getFullYear() !== now.getFullYear() && { year: 'numeric' }) })
    day = text.charAt(0).toUpperCase() + text.slice(1)
  }
  return trans('common.day_time', { day, time: formatTime(date, locale) })
}

/** "8s", then "2m 4s" from a minute on, in the locale's narrow units; never under a second. */
export function formatDuration(ms: number, locale: string): string {
  const total = Math.max(1, Math.round(ms / 1000))
  const unit = (value: number, name: 'minute' | 'second') => new Intl.NumberFormat(locale, { style: 'unit', unit: name, unitDisplay: 'narrow' }).format(value)
  const minutes = Math.floor(total / 60)
  const seconds = total % 60
  if (minutes === 0) return unit(seconds, 'second')
  return seconds === 0 ? unit(minutes, 'minute') : `${unit(minutes, 'minute')} ${unit(seconds, 'second')}`
}

export const formatNumber = (value: number, locale: string): string => new Intl.NumberFormat(locale).format(value)
