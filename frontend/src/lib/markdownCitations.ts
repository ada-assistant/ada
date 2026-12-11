import type { Env, MarkdownIt } from 'markdown-it'

type CoreRule = Parameters<MarkdownIt['core']['ruler']['push']>[1]
type State = Parameters<CoreRule>[0]
type Tok = State['tokens'][number]

export interface CitationSource {
  /** Only an http(s) address: anything else makes the chip open the sources sheet instead. */
  url: string | null
  site: string
}

export interface CitationEnv extends Env {
  /** The sources the answer really has, by number. Absent: markers are left as plain text. */
  sources?: Map<number, CitationSource>
  /** Accessible name of a chip: the numbers it stands for and the site of the first. */
  label?: (numbers: number[], site: string) => string
}

// the optional space before a marker goes with it, converted or dropped: the chip carries its own margin
const MARKER = /(\s?)\[(\d{1,3})\]/g

/**
 * Turns `[n]` in running text into a site chip, when source n exists; markers side by side become one
 * chip, and a marker with no source behind it is removed. Only plain text is touched: never code, and
 * never a link's own label.
 */
export function citations(md: MarkdownIt): void {
  md.core.ruler.after('text_join', 'citations', (state: State) => {
    const known = (state.env as CitationEnv).sources
    if (!known) return

    for (const block of state.tokens) {
      if (block.type !== 'inline' || !block.children) continue
      const out: Tok[] = []
      let inLink = 0
      for (const child of block.children) {
        if (child.type === 'link_open') inLink++
        else if (child.type === 'link_close') inLink--
        if (child.type !== 'text' || inLink > 0 || !MARKER.test(child.content)) {
          MARKER.lastIndex = 0
          out.push(child)
          continue
        }
        MARKER.lastIndex = 0

        let last = 0
        let group: number[] = []
        let match: RegExpExecArray | null
        const push = (type: string, content: string): Tok => {
          const token = new state.Token(type, '', 0)
          token.content = content
          token.level = child.level
          out.push(token)
          return token
        }
        const flush = (): void => {
          if (group.length === 0) return
          push('cite', '').meta = { numbers: group }
          group = []
        }
        while ((match = MARKER.exec(child.content))) {
          const n = Number(match[2])
          const gap = child.content.slice(last, match.index)
          last = match.index + match[0].length
          // words between two markers end the chip; mere spaces keep it going
          if (gap.trim() !== '') {
            flush()
            push('text', gap)
          } else if (group.length === 0 && gap) {
            push('text', gap)
          }
          if (known.has(n) && !group.includes(n)) group.push(n)
        }
        flush()
        if (last < child.content.length) push('text', child.content.slice(last))
      }
      block.children = out
    }
  })

  md.renderer.rules.cite = (tokens, idx, _options, env: CitationEnv | undefined) => {
    const numbers = (tokens[idx].meta as { numbers: number[] }).numbers
    const source = env?.sources?.get(numbers[0])
    const site = source?.site ?? ''
    const label = md.utils.escapeHtml(env?.label?.(numbers, site) ?? `Source ${numbers.join(', ')}`)
    const name = md.utils.escapeHtml(site || `${numbers[0]}`)
    const data = `data-cite="${numbers.join(',')}"`
    // a lone source with a safe address is a plain link: the browser does the rest
    if (numbers.length === 1 && source?.url) {
      return `<a class="cite" ${data} href="${md.utils.escapeHtml(source.url)}" target="_blank" rel="noopener noreferrer" aria-label="${label}">${name}</a>`
    }
    const more = numbers.length > 1 ? `<span class="cite-more">+${numbers.length - 1}</span>` : ''
    return `<a class="cite" ${data} href="#" aria-label="${label}">${name}${more}</a>`
  }
}

const CODE = /```[\s\S]*?(?:```|$)|`[^`\n]*`/g

/**
 * The sources an answer really cites with `[n]`: what it merely read is not one of them, so an answer
 * that cites none lists none.
 */
export function citedSources<T extends { index?: number }>(content: string, sources: T[]): T[] {
  const cited = new Set<number>()
  for (const match of content.replace(CODE, '').matchAll(/\[(\d{1,3})\]/g)) cited.add(Number(match[1]))
  return sources.filter((s, i) => cited.has(s.index ?? i + 1))
}
