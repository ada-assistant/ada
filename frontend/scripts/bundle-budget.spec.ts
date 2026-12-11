import { gzipSync } from 'node:zlib'
import { describe, expect, it } from 'vitest'
import { check, initialAssets, measure } from './bundle-budget'

const html = `<!doctype html><html><head>
<script src="/theme.js"></script>
<script type="module" crossorigin src="/app/index-A.js"></script>
<link rel="modulepreload" crossorigin href="/app/vendor-B.js">
<link rel="stylesheet" crossorigin href="/app/index-C.css">
<link rel="icon" href="/icons/favicon.svg">
<link rel="manifest" href="/manifest.webmanifest">
</head></html>`

describe('bundle budget', () => {
  it('picks the entry script, the modulepreloads and the stylesheet only', () => {
    expect(initialAssets(html)).toEqual({ js: ['/app/index-A.js', '/app/vendor-B.js'], css: ['/app/index-C.css'] })
  })

  it('sums the gzip size of each initial file', () => {
    const files: Record<string, Buffer> = {
      '/app/index-A.js': Buffer.from('a'.repeat(5000)),
      '/app/vendor-B.js': Buffer.from('b'.repeat(5000)),
      '/app/index-C.css': Buffer.from('c'.repeat(5000)),
    }
    const sizes = measure(html, (url) => files[url])

    expect(sizes.js).toBe(gzipSync(files['/app/index-A.js'], { level: 9 }).length + gzipSync(files['/app/vendor-B.js'], { level: 9 }).length)
    expect(sizes.css).toBe(gzipSync(files['/app/index-C.css'], { level: 9 }).length)
  })

  it('reports each kind that goes over its budget', () => {
    expect(check({ js: 10, css: 10 }, { js: 10, css: 10 })).toEqual([])
    expect(check({ js: 11, css: 10 }, { js: 10, css: 10 })).toEqual(['initial js is 11 B gzip, over the 10 B budget'])
    expect(check({ js: 11, css: 12 }, { js: 10, css: 10 })).toHaveLength(2)
  })
})
