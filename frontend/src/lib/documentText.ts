/** What a document's status bar and outline say about its Markdown. */
export interface Heading {
  level: 1 | 2 | 3
  text: string
}

const FENCE = /^\s*(`{3,}|~{3,})/
const HEADING = /^ {0,3}(#{1,3})\s+(.+?)\s*#*\s*$/
const WORD = /[\p{L}\p{N}]+(?:['’.-][\p{L}\p{N}]+)*/gu
const WORDS_PER_MINUTE = 230

// the marks a heading may carry, without the text they dress
const plain = (text: string): string =>
  text
    .replace(/!?\[([^\]]*)\]\([^)]*\)/g, '$1')
    .replace(/[*_`~]/g, '')
    .trim()

/** The headings a reader navigates by, down to the third level, in order. */
export function headingsOf(markdown: string): Heading[] {
  const found: Heading[] = []
  let fenced = false
  for (const line of markdown.split(/\r?\n/)) {
    if (FENCE.test(line)) fenced = !fenced
    if (fenced) continue
    const match = HEADING.exec(line)
    const text = match ? plain(match[2]) : ''
    if (match && text !== '') found.push({ level: match[1].length as Heading['level'], text })
  }
  return found
}

export const wordCount = (text: string): number => text.match(WORD)?.length ?? 0

export const readingMinutes = (words: number): number => (words === 0 ? 0 : Math.max(1, Math.round(words / WORDS_PER_MINUTE)))

const ZOOMS = [0.5, 0.75, 0.9, 1, 1.1, 1.25, 1.5, 2]

/** The next page zoom above or below the current one. */
export function stepZoom(zoom: number, direction: 1 | -1): number {
  if (direction === 1) return ZOOMS.find((step) => step > zoom + 0.001) ?? ZOOMS[ZOOMS.length - 1]
  return [...ZOOMS].reverse().find((step) => step < zoom - 0.001) ?? ZOOMS[0]
}
