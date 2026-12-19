import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import ArtifactView from './ArtifactView.vue'

vi.mock('@/composables/useTrans', () => ({ useTrans: () => ({ t: (key: string) => key }) }))

const render = (props: { type: string; content?: string; mode?: 'preview' | 'source'; dark?: boolean; viewport?: number }) =>
  mount(ArtifactView, { props: { id: 'a-1', title: 'Budget', version: 2, content: '<p>hi</p>', mode: 'preview', dark: false, ...props }, global: { stubs: { Markdown: true } } })

describe('ArtifactView', () => {
  it('runs a page in a frame that has scripts and nothing else of the app', () => {
    const frame = render({ type: 'html', viewport: 390 }).find('iframe')

    // no allow-same-origin: the page must keep an opaque origin
    expect(frame.attributes('sandbox')).toBe('allow-scripts')
    expect(frame.attributes('src')).toBe('/api/web/artifacts/a-1/frame?version=2&theme=light')
    expect(frame.attributes('style')).toContain('max-width: 390px')
  })

  it('never puts the markup of a page in the app itself', () => {
    const w = render({ type: 'html', content: '<img src=x onerror=alert(1)>' })

    expect(w.html()).not.toContain('onerror')
    expect(w.findComponent({ name: 'Markdown' }).exists()).toBe(false)
  })

  it('frames a diagram too, in the theme of the app', () => {
    expect(render({ type: 'diagram', dark: true }).find('iframe').attributes('src')).toContain('theme=dark')
  })

  it('shows an svg as an image, which runs no script', () => {
    const w = render({ type: 'svg', content: '<svg><script>alert(1)</script></svg>' })

    expect(w.find('img').attributes('src')).toBe('/api/web/artifacts/a-1/source?version=2')
    expect(w.find('iframe').exists()).toBe(false)
    expect(w.html()).not.toContain('<script')
  })

  it('renders a document through the Markdown pipeline', () => {
    expect(render({ type: 'document', content: '# Plan' }).findComponent({ name: 'Markdown' }).props('source')).toBe('# Plan')
  })

  it('shows any source as a fenced block of its language', () => {
    const w = render({ type: 'html', mode: 'source' })

    expect(w.find('iframe').exists()).toBe(false)
    expect(w.findComponent({ name: 'Markdown' }).props('source')).toBe('```html\n<p>hi</p>\n```')
  })
})
