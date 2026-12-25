import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { cn } from './cn'

const theme = readFileSync(`${process.cwd()}/src/styles/app.css`, 'utf8')
const sizes = [...new Set([...theme.matchAll(/^\s*--text-([a-z0-9-]+):/gm)].map((m) => m[1]))].filter((name) => !['xs', 'sm', 'base'].includes(name))

describe('cn', () => {
  it('drops falsy values and lets the last conflicting class win', () => {
    expect(cn('px-2', false, null, undefined, 'px-4')).toBe('px-4')
  })

  it.each(sizes)('keeps the named size text-%s beside a text colour', (size) => {
    expect(cn(`text-${size} font-medium`, 'text-ink')).toBe(`text-${size} font-medium text-ink`)
    expect(cn('text-ink-secondary', `text-${size}`)).toBe(`text-ink-secondary text-${size}`)
  })

  it('lets a named size replace another size', () => {
    expect(cn('text-sm', 'text-meta')).toBe('text-meta')
    expect(cn('text-body-sm', 'text-ui')).toBe('text-ui')
  })
})
