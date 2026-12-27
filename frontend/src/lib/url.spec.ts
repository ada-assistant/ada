import { describe, expect, it } from 'vitest'
import { safeHttpUrl, siteName, siteOf } from './url'

describe('siteName', () => {
  it.each([
    ['huggingface.co', 'huggingface'],
    ['dev.to', 'dev'],
    ['github.com', 'github'],
    ['www.lemonde.fr', 'lemonde'],
    ['fr.wikipedia.org', 'wikipedia'],
    ['bbc.co.uk', 'bbc'],
    ['service-public.gouv.fr', 'service-public'],
    ['localhost', 'localhost'],
  ])('%s is %s', (host, name) => expect(siteName(host)).toBe(name))
})

describe('siteOf', () => {
  it('names a source by its site, and a document of this instance by its own name', () => {
    expect(siteOf({ host: 'fr.wikipedia.org', reference: 'https://fr.wikipedia.org/wiki/Ada', name: 'Ada Lovelace' })).toBe('wikipedia')
    expect(siteOf({ reference: 'https://www.lemonde.fr/une' })).toBe('lemonde')
    expect(siteOf({ host: location.hostname, reference: `${location.origin}/library/abc`, name: 'contract.pdf' })).toBe('contract.pdf')
  })
})

describe('safeHttpUrl', () => {
  it('only lets http(s) through', () => {
    expect(safeHttpUrl('https://a.example/x')).toBe('https://a.example/x')
    expect(safeHttpUrl('javascript:alert(1)')).toBeNull()
    expect(safeHttpUrl('not a url')).toBeNull()
  })
})
