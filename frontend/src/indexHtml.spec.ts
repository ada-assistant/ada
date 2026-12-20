import { existsSync, readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'

describe('index.html', () => {
  it('has no inline script, so the CSP can stay on script-src self', () => {
    const html = readFileSync(`${process.cwd()}/index.html`, 'utf8')
    const inline = [...html.matchAll(/<script(?![^>]*\ssrc=)[^>]*>/g)]
    expect(inline).toEqual([])
  })

  it('links an existing launch image for each iOS screen, in both orientations', () => {
    const html = readFileSync(`${process.cwd()}/index.html`, 'utf8')
    const links = [...html.matchAll(/<link rel="apple-touch-startup-image" media="([^"]*)" href="([^"]*)"/g)]
    expect(links.length).toBeGreaterThan(0)
    expect(links.some(([, media]) => media.includes('orientation: portrait'))).toBe(true)
    expect(links.some(([, media]) => media.includes('orientation: landscape'))).toBe(true)
    for (const [, , href] of links) expect(existsSync(`${process.cwd()}/public${href}`), href).toBe(true)
  })
})
