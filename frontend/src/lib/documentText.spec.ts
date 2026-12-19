import { describe, expect, it } from 'vitest'
import { headingsOf, readingMinutes, stepZoom, wordCount } from './documentText'

describe('headingsOf', () => {
  it('lists the headings down to the third level, without their marks', () => {
    const markdown = '# Launch **plan**\n\ntext\n\n## Steps `now`\n### [Owners](https://example.com)\n#### Too deep\n## Closing ##'

    expect(headingsOf(markdown)).toEqual([
      { level: 1, text: 'Launch plan' },
      { level: 2, text: 'Steps now' },
      { level: 3, text: 'Owners' },
      { level: 2, text: 'Closing' },
    ])
  })

  it('leaves a code block alone', () => {
    expect(headingsOf('```sh\n# a comment\n```\n# Real')).toEqual([{ level: 1, text: 'Real' }])
  })

  it('wants a space after the marks', () => {
    expect(headingsOf('#hashtag\n#')).toEqual([])
  })
})

describe('wordCount', () => {
  it('counts words, not the marks around them', () => {
    expect(wordCount('# Plan\n\n- **Freeze** the scope\n- l’équipe est prête, c\'est-à-dire: 3 jours.\n\n| a | b |\n| --- | --- |')).toBe(12)
  })

  it('is zero for an empty text', () => {
    expect(wordCount('  \n ---')).toBe(0)
  })
})

describe('readingMinutes', () => {
  it('is at least a minute as soon as there is something to read', () => {
    expect(readingMinutes(0)).toBe(0)
    expect(readingMinutes(12)).toBe(1)
    expect(readingMinutes(1150)).toBe(5)
  })
})

describe('stepZoom', () => {
  it('moves by round steps and stops at both ends', () => {
    expect(stepZoom(1, 1)).toBe(1.1)
    expect(stepZoom(1, -1)).toBe(0.9)
    expect(stepZoom(2, 1)).toBe(2)
    expect(stepZoom(0.5, -1)).toBe(0.5)
  })
})
