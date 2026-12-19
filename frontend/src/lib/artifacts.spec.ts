import { describe, expect, it } from 'vitest'
import { artifactIcon, artifactsOf, fenced, frameUrl, isFramed, sourceUrl } from './artifacts'

const step = (artifact?: { id: string; version: number }) => ({ tool: 'artifact_update', label: '', icon: '', started_at: 'a', artifact: artifact ? { ...artifact, type: 'document', title: 'Plan' } : null })

describe('artifacts', () => {
  it('lists each artifact of a turn once, at the last version the turn left it', () => {
    const artifacts = artifactsOf([step({ id: 'a', version: 1 }), step(), step({ id: 'b', version: 4 }), step({ id: 'a', version: 2 })])

    expect(artifacts.map((a) => [a.id, a.version])).toEqual([
      ['a', 2],
      ['b', 4],
    ])
  })

  it('frames only what runs markup of its own', () => {
    expect(['document', 'slides', 'html', 'svg', 'diagram'].filter(isFramed)).toEqual(['html', 'diagram'])
  })

  it('addresses the frame and the source of one version', () => {
    expect(frameUrl('a b', 3, true)).toBe('/api/web/artifacts/a%20b/frame?version=3&theme=dark')
    expect(sourceUrl('x', 2)).toBe('/api/web/artifacts/x/source?version=2')
    expect(sourceUrl('x', 2, true)).toBe('/api/web/artifacts/x/source?version=2&download=1')
  })

  it('fences a source with more backticks than it holds', () => {
    expect(fenced('a', 'html')).toBe('```html\na\n```')
    expect(fenced('```js\nx\n```` y', 'markdown').split('\n')[0]).toBe('`````markdown')
    expect(fenced('` '.repeat(200_000), 'markdown').startsWith('```markdown\n')).toBe(true)
  })

  it('falls back to a file icon for a type it does not know', () => {
    expect(artifactIcon('html')).toBe('lucide:app-window')
    expect(artifactIcon('later')).toBe('lucide:file')
  })
})
