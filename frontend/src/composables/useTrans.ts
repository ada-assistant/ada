import IntlMessageFormat from 'intl-messageformat'
import { shallowRef } from 'vue'
import { log } from '@/lib/log'

type Messages = Record<string, string>

const loaders = import.meta.glob<{ default: Messages }>('../locales/*.json')

const FALLBACK = 'en'
const locale = shallowRef(FALLBACK)
const messages = shallowRef<Messages>({})
const fallback = shallowRef<Messages>({})
const formatters = new Map<string, IntlMessageFormat>()

async function load(code: string): Promise<Messages> {
  const loader = loaders[`../locales/${code}.json`]
  return loader ? (await loader()).default : {}
}

/** Picks the closest supported locale ("fr-FR" → "fr"), then loads its catalogue. */
export async function setLocale(requested: string | null | undefined): Promise<void> {
  const short = (requested || navigator.language || FALLBACK).slice(0, 2).toLowerCase()
  const code = `../locales/${short}.json` in loaders ? short : FALLBACK
  // boot waits on this: fetch both catalogues together rather than one round-trip after the other
  const [base, target] = await Promise.all([
    Object.keys(fallback.value).length === 0 ? load(FALLBACK) : fallback.value,
    code === FALLBACK ? null : load(code),
  ])
  fallback.value = base
  messages.value = target ?? base
  locale.value = code
  formatters.clear()
  document.documentElement.lang = code
}

export function trans(key: string, params?: Record<string, string | number | boolean | null | undefined>): string {
  const raw = messages.value[key] ?? fallback.value[key]
  if (raw === undefined) return key
  if (!params && !raw.includes('{')) return raw

  const id = `${locale.value}:${key}`
  let formatter = formatters.get(id)
  if (!formatter) {
    try {
      formatter = new IntlMessageFormat(raw, locale.value)
    } catch (e) {
      // the screen shows the raw text, so a broken catalogue entry would otherwise go unnoticed
      log.warn('A translation message is not valid ICU', { key, locale: locale.value }, e)
      return raw
    }
    formatters.set(id, formatter)
  }
  try {
    return String(formatter.format((params ?? {}) as Record<string, string | number>))
  } catch (e) {
    log.warn('A translation message could not be formatted', { key, locale: locale.value }, e)
    return raw
  }
}

export function useTrans() {
  return { t: trans, locale }
}
