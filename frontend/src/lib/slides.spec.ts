import { describe, expect, it } from 'vitest'
import { parseDeck } from './slides'

// the same deck as api/tests/File/SlideDeckTest.php: the two parsers must cut it alike
const DECK = '---\ntheme: dark\n---\n# Kickoff\n\nProject **Ada**\n\n---\n\n## Goals\n\n- Documents\n- [Pages](https://example.com/x)\n  - nested\n\nNote:\nSay hello first.\n\n---\n\n## Code\n\n```yaml\na: 1\n---\nb: 2\n```\n\n---\n\n## Table\n\n| Phase | Weeks |\n|---|---|\n| Design | 2 |\n'

describe('parseDeck', () => {
  it('cuts a deck on rules, with its settings and notes apart', () => {
    const deck = parseDeck(DECK)

    expect(deck.theme).toBe('dark')
    expect(deck.slides).toHaveLength(4)
    expect(deck.slides[0].markdown).toBe('# Kickoff\n\nProject **Ada**')
    expect(deck.slides[1].notes).toBe('Say hello first.')
    expect(deck.slides[1].markdown).not.toContain('Say hello')
    expect(deck.slides[2].markdown).toContain('a: 1\n---\nb: 2')
  })

  it('is light without settings, and does not mistake a first slide for settings', () => {
    expect(parseDeck('# One\n---\n# Two')).toMatchObject({ theme: 'light', slides: [{ markdown: '# One' }, { markdown: '# Two' }] })
    expect(parseDeck('---\n# A real slide\n---\n# Two').slides).toHaveLength(2)
    expect(parseDeck('---\ntheme: neon\n---\n# One').theme).toBe('light')
  })

  it('drops empty slides and reads Windows line ends', () => {
    expect(parseDeck('---\n\n---\n# Only\n---\n   \n').slides).toHaveLength(1)
    expect(parseDeck('').slides).toEqual([])
    expect(parseDeck('# One\r\n---\r\n# Two').slides).toHaveLength(2)
  })
})
