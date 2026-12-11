import { describe, expect, it } from 'vitest'
import { renderMarkdown } from './markdown'
import { type CitationSource, citedSources } from './markdownCitations'

const sources = (...entries: [number, CitationSource][]) => new Map(entries)
const hf = { url: 'https://huggingface.co/unsloth/model', site: 'huggingface' }
const dev = { url: 'https://dev.to/post', site: 'dev' }
const known = sources([1, hf], [2, dev])

describe('citations', () => {
  it('turns [n] into a chip naming the site and linking to the page', () => {
    const html = renderMarkdown('Trains run late [2].', { sources: known })
    expect(html).toContain('<a class="cite" data-cite="2" href="https://dev.to/post" target="_blank" rel="noopener noreferrer" aria-label="Source 2">dev</a>')
    expect(html).not.toContain('[2]')
  })

  it('merges markers side by side into one chip standing for all of them', () => {
    const html = renderMarkdown('Both agree [1][2] and [1] [2].', { sources: known })
    expect(html.match(/class="cite"/g)).toHaveLength(2)
    expect(html).toContain('data-cite="1,2" href="#" aria-label="Source 1, 2">huggingface<span class="cite-more">+1</span></a>')
  })

  it('does not merge markers that have words between them', () => {
    expect(renderMarkdown('A [1] then B [2].', { sources: known }).match(/class="cite"/g)).toHaveLength(2)
  })

  it('opens the sheet rather than a page when the source has no safe address', () => {
    const html = renderMarkdown('Fact [1].', { sources: sources([1, { url: null, site: 'weird' }]) })
    expect(html).toContain('data-cite="1" href="#"')
    expect(html).not.toContain('target=')
  })

  it('removes a marker with no source behind it, and the space that led it', () => {
    expect(renderMarkdown('Fact [9].', { sources: known }).trim()).toBe('Fact.')
    expect(renderMarkdown('One [9] two', { sources: sources() }).trim()).toBe('One two')
  })

  it('leaves the text alone when it is not told which sources exist', () => {
    expect(renderMarkdown('Array [1] of items')).toContain('Array [1] of items')
  })

  it('never touches code', () => {
    expect(renderMarkdown('Use `a[1]` here', { sources: known })).toContain('<code>a[1]</code>')
    expect(renderMarkdown('```\nx[1]\n```', { sources: known })).toContain('x[1]')
    expect(renderMarkdown('```\nx[1]\n```', { sources: sources() })).toContain('x[1]')
  })

  it('never touches a link label', () => {
    const html = renderMarkdown('[see [1]](https://example.com) and [1]', { sources: known })
    expect(html).toContain('>see [1]</a>')
    expect(html.match(/data-cite/g)).toHaveLength(1)
  })

  it('escapes the site, the address and the label, and ignores anything but short integers', () => {
    const evil = { url: 'https://a.test/?q="><i>', site: '<b>x</b>' }
    const html = renderMarkdown('a [1] b [x] c [12345]', { sources: sources([1, evil], [12345, hf]), label: () => '"><u>' })
    const doc = new DOMParser().parseFromString(html, 'text/html')
    expect(doc.querySelector('b, i, u')).toBeNull()
    expect(doc.querySelector('a.cite')!.getAttribute('aria-label')).toBe('"><u>')
    expect(doc.querySelector('a.cite')!.textContent).toBe('<b>x</b>')
    expect(html).toContain('[x]')
  })

  it('works inside lists and emphasis', () => {
    const html = renderMarkdown('- **bold [1]**\n- plain [2]', { sources: known })
    expect(html.match(/data-cite/g)).toHaveLength(2)
  })

  it('drops the space before a chip: it brings its own margin', () => {
    expect(renderMarkdown('Fact [2] holds.', { sources: known })).toContain('Fact<a class="cite"')
    expect(renderMarkdown('Fact [2] holds.', { sources: known })).toContain('</a> holds.')
  })
})

describe('citedSources', () => {
  const list = [{ index: 1 }, { index: 2 }, { index: 3 }]

  it('keeps only the sources the answer cites, with their numbers', () => {
    expect(citedSources('A [1] and B [3].', list)).toEqual([{ index: 1 }, { index: 3 }])
  })

  it('ignores markers inside code', () => {
    expect(citedSources('Use `a[1]` then [2]\n```\nx[3]\n```', list)).toEqual([{ index: 2 }])
  })

  it('lists nothing when the answer cites none, or only unknown ones', () => {
    expect(citedSources('No marker here.', list)).toEqual([])
    expect(citedSources('Ghost [9].', list)).toEqual([])
  })

  it('numbers a source without an index by its position', () => {
    expect(citedSources('See [2].', [{}, {}])).toEqual([{}])
  })
})
