import { describe, expect, it } from 'vitest'
import { safeHttpUrl, siteName } from './url'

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

describe('safeHttpUrl', () => {
  it('only lets http(s) through', () => {
    expect(safeHttpUrl('https://a.example/x')).toBe('https://a.example/x')
    expect(safeHttpUrl('javascript:alert(1)')).toBeNull()
    expect(safeHttpUrl('not a url')).toBeNull()
  })
})
