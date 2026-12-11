import { describe, expect, it } from 'vitest'
import { renderMarkdown } from './markdown'

describe('renderMarkdown', () => {
  it('renders basic markdown', () => {
    expect(renderMarkdown('**bold**')).toContain('<strong>bold</strong>')
  })

  it('escapes raw HTML instead of executing it', () => {
    const html = renderMarkdown('<script>alert(1)</script><img src=x onerror=alert(1)>')
    expect(html).not.toMatch(/<script/i)
    expect(html).not.toMatch(/<img/i)
    expect(html).toContain('&lt;script&gt;')
  })

  it.each(['javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'vbscript:x', 'data:text/html;base64,PHNjcmlwdD4='])('drops the dangerous link target %s', (target) => {
    const html = renderMarkdown(`[click](${target})`)
    expect(html).not.toMatch(/href=/i)
  })

  it('opens external links in a new tab without leaking the opener', () => {
    const html = renderMarkdown('[a](https://example.com)')
    expect(html).toContain('target="_blank"')
    expect(html).toContain('rel="noopener noreferrer"')
  })

  it.each(['https://evil.test/p.png', 'http://evil.test/p.png', '//evil.test/p.png'])('renders the remote image %s as a link, never an img', (src) => {
    const html = renderMarkdown(`![a chart](${src})`)
    expect(html).not.toMatch(/<img/i)
    expect(html).toContain('rel="noopener noreferrer"')
    expect(html).toContain('>a chart</a>')
  })

  it('falls back to the url when a remote image has no alt text', () => {
    expect(renderMarkdown('![](https://evil.test/p.png)')).toContain('>https://evil.test/p.png</a>')
  })

  it('escapes the alt text of a remote image', () => {
    expect(renderMarkdown('![<b>x</b>](https://evil.test/p.png)')).not.toContain('<b>')
  })

  it('keeps local images', () => {
    expect(renderMarkdown('![a](/avatars/1.png)')).toContain('<img')
  })

  it('does not decorate relative links', () => {
    expect(renderMarkdown('[a](/chat/1)')).not.toContain('target=')
  })

  it('keeps tables', () => {
    expect(renderMarkdown('intro\n\n| a | b |\n|---|---|\n| 1 | 2 |')).toContain('<table>')
  })

  it('neutralizes HTML smuggled through link titles and images', () => {
    const html = renderMarkdown('![x](x "\\" onerror=\\"alert(1)")\n\n[a](https://e.com "\\"><script>x</script>")')
    const dom = new DOMParser().parseFromString(html, 'text/html')
    expect(dom.querySelector('script')).toBeNull()
    expect(dom.querySelector('[onerror]')).toBeNull()
  })

  // a leading paragraph each time: under happy-dom the sanitizer unwraps the first element of the document
  it('frames a code block under a header naming its language, escaped', () => {
    const html = renderMarkdown('Code:\n\n```php title\necho 1;\n```')
    expect(html).toContain('<div class="code-block"><div class="code-block__head"><span>php</span></div><pre>')
    expect(renderMarkdown('Code:\n\n```<b>\nx\n```')).toContain('<span>&lt;b&gt;</span>')
    expect(renderMarkdown('Code:\n\n    indented')).toContain('<div class="code-block__head"><span></span></div>')
  })
})
