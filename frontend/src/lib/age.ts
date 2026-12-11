/** Sliding buckets (not calendar boundaries), mirroring SearchController::ageBucket(). */
export function ageBucket(date: Date, now: Date = new Date()): string {
  const midnight = (d: Date) => new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime()
  const days = Math.round((midnight(now) - midnight(date)) / 86_400_000)
  if (days <= 0) return 'today'
  if (days === 1) return 'yesterday'
  if (days < 7) return 'this_week'
  if (days < 14) return 'last_week'
  if (days < 31) return 'this_month'
  if (days < 62) return 'last_month'
  if (days < 365) return 'months_ago'
  return 'year_ago'
}
