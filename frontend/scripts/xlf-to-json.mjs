// translations/messages+intl-icu.<locale>.xlf → src/locales/<locale>.json (flat key → ICU message)
import { mkdirSync, readdirSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = join(dirname(fileURLToPath(import.meta.url)), '..')
const source = join(root, '..', 'translations')
const target = join(root, 'src', 'locales')

const entities = { '&amp;': '&', '&lt;': '<', '&gt;': '>', '&quot;': '"', '&apos;': "'" }
const decode = (value) =>
  value
    .replace(/<!\[CDATA\[([\s\S]*?)\]\]>/g, '$1')
    .replace(/&(amp|lt|gt|quot|apos);/g, (m) => entities[m])
    .replace(/&#(\d+);/g, (_, code) => String.fromCodePoint(Number(code)))

mkdirSync(target, { recursive: true })

for (const file of readdirSync(source)) {
  const match = /^messages\+intl-icu\.([a-z]{2})\.xlf$/.exec(file)
  if (!match) continue

  const xml = readFileSync(join(source, file), 'utf8').replace(/<!--[\s\S]*?-->/g, '')
  const messages = {}
  for (const unit of xml.matchAll(/<trans-unit id="([^"]+)"[^>]*>([\s\S]*?)<\/trans-unit>/g)) {
    const text = /<target[^>]*>([\s\S]*?)<\/target>/.exec(unit[2])
    if (text) messages[decode(unit[1])] = decode(text[1])
  }

  writeFileSync(join(target, `${match[1]}.json`), `${JSON.stringify(messages, null, 1)}\n`)
}
