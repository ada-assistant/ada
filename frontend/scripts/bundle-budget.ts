import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { gzipSync } from 'node:zlib'

export interface Sizes {
  js: number
  css: number
}

// gzip bytes of what index.html pulls before the first paint: entry + modulepreloads, stylesheet.
// Lazy route chunks, the locale catalogue and the icon set are deliberately outside this budget.
// js raised from 96 kB in November 2026, at 95.1 kB: the chat gained its trace, citation previews and context gauge
export const BUDGET: Sizes = { js: 104_000, css: 20_000 }

const attribute = (tag: string, name: string) => tag.match(new RegExp(`\\s${name}="([^"]+)"`))?.[1]

export function initialAssets(html: string): { js: string[]; css: string[] } {
  const js: string[] = []
  const css: string[] = []
  for (const [tag] of html.matchAll(/<(?:script|link)\b[^>]*>/g)) {
    const url = attribute(tag, tag.startsWith('<script') ? 'src' : 'href')
    if (!url?.startsWith('/app/')) continue
    if (tag.startsWith('<script') ? attribute(tag, 'type') === 'module' : attribute(tag, 'rel') === 'modulepreload') js.push(url)
    else if (attribute(tag, 'rel') === 'stylesheet') css.push(url)
  }
  return { js, css }
}

export function measure(html: string, read: (url: string) => Buffer): Sizes {
  const { js, css } = initialAssets(html)
  const total = (urls: string[]) => urls.reduce((sum, url) => sum + gzipSync(read(url), { level: 9 }).length, 0)
  return { js: total(js), css: total(css) }
}

export function check(sizes: Sizes, budget: Sizes = BUDGET): string[] {
  return (Object.keys(budget) as (keyof Sizes)[])
    .filter((kind) => sizes[kind] > budget[kind])
    .map((kind) => `initial ${kind} is ${sizes[kind]} B gzip, over the ${budget[kind]} B budget`)
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const publicDir = fileURLToPath(new URL('../../api/public', import.meta.url))
  const html = readFileSync(`${publicDir}/index.html`, 'utf8')
  const sizes = measure(html, (url) => readFileSync(`${publicDir}${url}`))
  const kB = (bytes: number) => (bytes / 1000).toFixed(1)
  console.log(`initial js ${kB(sizes.js)} / ${kB(BUDGET.js)} kB gzip, css ${kB(sizes.css)} / ${kB(BUDGET.css)} kB gzip`)

  const violations = check(sizes)
  for (const violation of violations) console.error(violation)
  process.exit(violations.length > 0 ? 1 : 0)
}
