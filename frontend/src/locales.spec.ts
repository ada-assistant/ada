import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import en from '@/locales/en.json'

const root = join(process.cwd(), 'src')
const repo = join(process.cwd(), '..')

// keys read through a template literal (t(`family.${x}`)), which no quoted literal can prove used
const DYNAMIC = [
  /^palette\.age\./,
  /^chat\.greeting\./,
  /^chat\.examples\./,
  /^chat\.composer\.dictation\.error\./,
  /^chat\.assistant\.read_aloud_error\./,
  /^login\.sso\.error\./,
  /^calendar\.provider\./,
  /^device_verify\.(approved|denied)\./,
  /^scheduled_task\.(privacy|trigger_label|trigger_help|runs_filter|view|sort)\./,
  /^notification\.scheduled_task\.suspended\./,
  /^form\.scheduled_task\.(weekday\.|notify_)/,
  /^enum\.(privacy|schedule_frequency|task_trigger|theme|notification_email)\./,
  /^source\.reason\./,
  /^memory\.archive\.reason\./,
  /^shortcuts\.(palette|new|help|focus|stop|model|copy|edit_last)$/,
  /^common\.day\./,
  /^audit\.(action|reason|method|context|family|origin|view)\./,
  /^connector\.(auth\.|oauth\.error\.)/,
  /^(calendar|feed)\.(delete_confirm|flash\.deleted)$/,
  /^profile\.sessions\.method\./,
  /^artifact\.(refused|type|author|view|viewport|export)\./,
  /^library\.(view|sort|type)\./,
  /^editor\./,
  /^slides\.theme\./,
  /^admin\.users\.status\./,
  /^usage\.(account|group|source)\./,
  /^admin\.diagnostics\.level\./,
  /^admin\.channels\.(field|app)\./,
  /^admin\.models\.output_kind\./,
  /^admin\.advanced\.(group|group_help|field|help)\./,
]

function files(dir: string, pattern: RegExp, keep: (file: string) => boolean = () => true): string[] {
  return readdirSync(dir, { recursive: true, encoding: 'utf8' })
    .filter((file) => pattern.test(file) && keep(file))
    .map((file) => join(dir, file))
}

const sources = () => files(root, /\.(ts|vue)$/, (file) => !/\.spec\.ts$/.test(file) && !file.startsWith('locales'))

describe('translation keys', () => {
  it('declares every literal key the SPA asks for in the English catalogue', () => {
    const known = new Set(Object.keys(en))
    const missing: string[] = []

    for (const file of sources()) {
      // keys built at runtime (t(`enum.x.${y}`), t('enum.x.' + y)) cannot be checked here
      for (const [, key] of readFileSync(file, 'utf8').matchAll(/\b(?:t|trans)\(\s*['"]([A-Za-z0-9_.-]+)['"]/g)) {
        if (!key.endsWith('.') && !known.has(key)) missing.push(`${file.slice(root.length + 1)}: ${key}`)
      }
    }

    expect(missing).toEqual([])
  })

  it('has no key that nothing reads, in the SPA or in the API', () => {
    const corpus = [
      ...sources(),
      ...['api/src', 'api/templates', 'api/config'].flatMap((dir) => files(join(repo, dir), /\.(php|twig|ya?ml)$/)),
    ]
      .map((file) => readFileSync(file, 'utf8'))
      .join('\n')

    const unused = Object.keys(en).filter((key) => !DYNAMIC.some((family) => family.test(key)) && !['\'', '"', '`'].some((quote) => corpus.includes(quote + key + quote)))

    expect(unused).toEqual([])
  })
})
