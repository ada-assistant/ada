import { describe, expect, it } from 'vitest'
import { artifactIcon, artifactsOf, downloadUrl, frameUrl, sourceUrl } from './artifacts'

const step = (artifact?: { id: string; version: number }) => ({ tool: 'artifact_update', label: '', icon: '', started_at: 'a', artifact: artifact ? { ...artifact, type: 'document', title: 'Plan' } : null })

describe('artifacts', () => {
  it('lists each artifact of a turn once, at the last version the turn left it', () => {
    const artifacts = artifactsOf([step({ id: 'a', version: 1 }), step(), step({ id: 'b', version: 4 }), step({ id: 'a', version: 2 })])

    expect(artifacts.map((a) => [a.id, a.version])).toEqual([
      ['a', 2],
      ['b', 4],
    ])
  })

  it('downloads the file of an imported document and the source of anything else', () => {
    expect(downloadUrl({ id: 'x', type: 'upload', version: 1 })).toBe('/api/web/artifacts/x/file')
    expect(downloadUrl({ id: 'x', type: 'document', version: 4 })).toBe('/api/web/artifacts/x/source?version=4&download=1')
  })

  it('addresses the frame and the source of one version', () => {
    expect(frameUrl('a b', 3, true)).toBe('/api/web/artifacts/a%20b/frame?version=3&theme=dark')
    expect(sourceUrl('x', 2)).toBe('/api/web/artifacts/x/source?version=2')
    expect(sourceUrl('x', 2, true)).toBe('/api/web/artifacts/x/source?version=2&download=1')
  })

  it('falls back to a file icon for a type it does not know', () => {
    expect(artifactIcon('html')).toBe('lucide:app-window')
    expect(artifactIcon('later')).toBe('lucide:file')
  })
})
