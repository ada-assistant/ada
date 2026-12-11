import { describe, expect, it } from 'vitest'
import { safeRedirect } from './redirect'

describe('safeRedirect', () => {
  it.each(['/chat/abc', '/', '/projects?sort=name'])('accepts the in-app path %s', (value) => expect(safeRedirect(value)).toBe(value))

  it.each(['//evil.example', 'https://evil.example', '/\\evil.example', '/\t/evil.example', '/\n/evil.example', 'javascript:alert(1)', '', 'chat/abc', null, undefined, 42, ['/x']])(
    'rejects %j',
    (value) => expect(safeRedirect(value)).toBeNull(),
  )
})
