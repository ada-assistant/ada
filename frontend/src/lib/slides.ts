/**
 * A slides artifact read as slides. The server reads it the same way to export it
 * (api/src/File/SlideDeck.php): the two must agree on where a slide ends.
 */
export interface Slide {
  markdown: string
  notes: string
}

export const SLIDE_THEMES = ['light', 'dark', 'brand'] as const
export type SlideTheme = (typeof SLIDE_THEMES)[number]

export interface Deck {
  theme: SlideTheme
  slides: Slide[]
}

const RULE = /^---\s*$/
const FENCE = /^\s*(`{3,}|~{3,})/
const SETTING = /^([a-z_]+):\s*(\S.*)$/
// the editor writes a mark it does not need to escape, but it may escape the colon
const NOTES = /^Notes?\\?:\s*$/i

// settings sit between two rules at the very top: "key: value" lines only, or it is a slide
function settings(lines: string[]): Record<string, string> | null {
  const found: Record<string, string> = {}
  for (const line of lines) {
    if (line.trim() === '') continue
    const match = SETTING.exec(line)
    if (!match) return null
    found[match[1]] = match[2].trim()
  }
  return Object.keys(found).length === 0 ? null : found
}

export function parseDeck(source: string): Deck {
  let blocks: string[][] = [[]]
  let fenced = false
  for (const line of source.replace(/\r\n?/g, '\n').split('\n')) {
    if (FENCE.test(line)) fenced = !fenced
    // a rule inside a code block is code, not the end of a slide
    if (!fenced && RULE.test(line)) {
      blocks.push([])
      continue
    }
    blocks[blocks.length - 1].push(line)
  }

  let theme: SlideTheme = 'light'
  if (blocks.length > 2 && blocks[0].join('').trim() === '') {
    const found = settings(blocks[1])
    if (found) {
      theme = SLIDE_THEMES.find((name) => name === found.theme) ?? theme
      blocks = blocks.slice(2)
    }
  }

  const slides: Slide[] = []
  for (const lines of blocks) {
    const at = lines.findIndex((line) => NOTES.test(line))
    const markdown = (at === -1 ? lines : lines.slice(0, at)).join('\n').trim()
    if (markdown !== '') slides.push({ markdown, notes: at === -1 ? '' : lines.slice(at + 1).join('\n').trim() })
  }

  return { theme, slides }
}

/**
 * A deck written back as source, in the one shape every reader cuts alike: settings first (left out for the
 * default theme), then the slides between rules standing alone on their line. A rule glued under a line of
 * text is a heading to a Markdown editor, which is why the rich editor is only ever given this shape.
 */
export function serializeDeck(deck: Deck): string {
  const settings = deck.theme === 'light' ? '' : `---\ntheme: ${deck.theme}\n---\n\n`
  return settings + serializeSlides(deck.slides) + '\n'
}

/** The slides alone, without the settings block: what the rich editor edits. */
export function serializeSlides(slides: Slide[]): string {
  return slides.map((slide) => (slide.notes === '' ? slide.markdown : `${slide.markdown}\n\nNote:\n\n${slide.notes}`)).join('\n\n---\n\n')
}
