import type { components } from '@/api/schema'
import { formatDate, formatNumber } from '@/lib/dates'

export type UsageRow = components['schemas']['UsageRowResource']

/** An estimate in the instance's currency; a dash when no model of the line has a price. */
export const formatCost = (cost: number | null | undefined, currency: string, locale: string): string =>
  cost === null || cost === undefined ? '—' : new Intl.NumberFormat(locale, { style: 'currency', currency, maximumFractionDigits: cost !== 0 && Math.abs(cost) < 1 ? 4 : 2 }).format(cost)

// the days of the history are UTC days: read in another zone they would slide to their eve
export const formatUsageDay = (day: string, locale: string): string => formatDate(day, locale, { dateStyle: 'medium', timeZone: 'UTC' })

export const formatUsageMonth = (month: string, locale: string): string => formatDate(`${month}-01`, locale, { month: 'long', year: 'numeric', timeZone: 'UTC' })

/** The real tokens of a line, or what it debited for one taken over from the monthly counter. */
export const usageWeight = (row: UsageRow): number => row.input_tokens + row.output_tokens || row.weighted_input_tokens + row.weighted_output_tokens

export function usageFigures(row: UsageRow, locale: string): { input: string; output: string } {
  const real = row.input_tokens + row.output_tokens > 0
  return {
    input: formatNumber(real ? row.input_tokens : row.weighted_input_tokens, locale),
    output: formatNumber(real ? row.output_tokens : row.weighted_output_tokens, locale),
  }
}
