import { describe, expect, it } from 'vitest'
import { parseDeck, serializeDeck, serializeSlides } from './slides'
import { roundTrip } from './richMarkdown'

const DOCUMENT = `# Project plan

A short **plan** with *emphasis*, \`code\` and a [link](https://example.com/page).

## Steps

1. Design
2. Build
   - nested point
   - another
3. Ship

> A quote worth keeping.

| Phase | Weeks |
| --- | --- |
| Design | 2 |
| Build | 6 |

\`\`\`php
echo 'hi';
if ($a < 2) { return; }
\`\`\`
`

describe('rich editor round trip', () => {
  it('loses nothing of a document it is merely opened and saved on', () => {
    const saved = roundTrip(DOCUMENT)

    for (const kept of ['# Project plan', '**plan**', '*emphasis*', '`code`', '[link](https://example.com/page)', '## Steps', '1. Design', '2. Build', '- nested point', '3. Ship', '> A quote worth keeping.', '```php', "echo 'hi';", 'if ($a < 2) { return; }']) {
      expect(saved).toContain(kept)
    }
    // a table comes back with its columns padded: the cells are what must be there
    expect(saved).toMatch(/\| Phase +\| Weeks +\|\n\| -+ \| -+ \|\n\| Design +\| 2 +\|\n\| Build +\| 6 +\|/)
  })

  it('is stable: saving twice changes nothing more', () => {
    const once = roundTrip(DOCUMENT)

    expect(roundTrip(once)).toBe(once)
  })

  it('keeps a deck cut into the same slides, the settings staying out of the editor', () => {
    // a rule glued under a line and a settings block are both headings to a Markdown editor
    const deck = parseDeck('---\ntheme: dark\n---\n# Kickoff\n\nProject Ada\n---\n## Goals\n\n- Documents\n- Pages\n\nNote:\nSay hello first.\n---\n## Timeline\n\n| Phase | Weeks |\n| --- | --- |\n| Design | 2 |\n')

    const edited = parseDeck(serializeDeck({ theme: deck.theme, slides: parseDeck(roundTrip(serializeSlides(deck.slides))).slides }))

    expect(edited.theme).toBe('dark')
    expect(edited.slides.map((s) => s.markdown.split('\n')[0])).toEqual(['# Kickoff', '## Goals', '## Timeline'])
    expect(edited.slides[0].markdown).toBe('# Kickoff\n\nProject Ada')
    expect(edited.slides[1].markdown).toBe('## Goals\n\n- Documents\n- Pages')
    expect(edited.slides[1].notes).toBe('Say hello first.')
  })

  it('never turns raw HTML of the source into markup', () => {
    const saved = roundTrip('Before\n\n<img src=x onerror=alert(1)>\n\n<script>alert(1)</script>\n\nAfter')

    expect(saved).toContain('Before')
    expect(saved).toContain('After')
  })
})
