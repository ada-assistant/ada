import { trans } from '@/composables/useTrans'

/** "3 hours ago", scaling from minutes up to years. */
export function timeAgo(iso: string | null | undefined, now: Date = new Date()): string {
  if (!iso) return ''
  const seconds = Math.max(0, Math.floor((now.getTime() - new Date(iso).getTime()) / 1000))
  const minutes = Math.floor(seconds / 60)
  if (minutes < 1) return trans('common.time_ago.now')
  if (minutes < 60) return trans('common.time_ago.minutes', { count: minutes })
  const hours = Math.floor(minutes / 60)
  if (hours < 24) return trans('common.time_ago.hours', { count: hours })
  const days = Math.floor(hours / 24)
  if (days < 7) return trans('common.time_ago.days', { count: days })
  if (days < 30) return trans('common.time_ago.weeks', { count: Math.floor(days / 7) })
  if (days < 365) return trans('common.time_ago.months', { count: Math.floor(days / 30) })
  return trans('common.time_ago.years', { count: Math.floor(days / 365) })
}
