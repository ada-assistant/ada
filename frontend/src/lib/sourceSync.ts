import { trans } from '@/composables/useTrans'
import { timeAgo } from './timeAgo'

const REASONS = ['unreachable', 'invalid_document', 'blocked_address', 'auth_required', 'invalid_tools']

/** "3 hours ago" in the middle of a sentence: "À l'instant" must not keep its capital */
export function relativeInSentence(iso: string | null | undefined): string {
  const text = timeAgo(iso)
  return text.charAt(0).toLocaleLowerCase() + text.slice(1)
}

/** the short error code of a failed read ("HTTP 404", "unreachable"…) as a sentence fragment */
export function syncReason(error: string | null | undefined): string {
  const http = error?.match(/^HTTP (\d{3})$/)
  if (http) return trans('source.reason.http', { code: http[1] })
  return trans(`source.reason.${error && REASONS.includes(error) ? error : 'unknown'}`)
}
