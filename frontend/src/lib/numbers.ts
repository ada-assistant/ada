// apart from lib/dates.ts on purpose: the composer is part of the first load, and importing one function of
// that module would bring the whole of it into the entry chunk

/** "10.7K": a token count, where the exact figure says nothing more. */
export const formatCompact = (value: number, locale: string): string => new Intl.NumberFormat(locale, { notation: 'compact', maximumFractionDigits: 1 }).format(value)
