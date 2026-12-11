import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'

describe('index.html', () => {
  it('has no inline script, so the CSP can stay on script-src self', () => {
    const html = readFileSync(`${process.cwd()}/index.html`, 'utf8')
    const inline = [...html.matchAll(/<script(?![^>]*\ssrc=)[^>]*>/g)]
    expect(inline).toEqual([])
  })
})
