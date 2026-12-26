import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import ArtifactView from './ArtifactView.vue'

vi.mock('@/composables/useTrans', () => ({ useTrans: () => ({ t: (key: string) => key }) }))
vi.mock('./CodeEditor.vue', () => ({ default: { name: 'CodeEditor', props: { content: String, type: String, name: String, readonly: Boolean }, template: '<pre class="code">{{ content }}</pre>' } }))

const render = (props: { type: string; content?: string; mode?: 'preview' | 'source'; dark?: boolean }) =>
  mount(ArtifactView, { props: { id: 'a-1', title: 'Budget', version: 2, content: '<p>hi</p>', mode: 'preview', dark: false, ...props }, global: { stubs: { Markdown: true, Icon: true } } })

describe('ArtifactView', () => {
  it('runs a page in a frame that has scripts and nothing else of the app', () => {
    const frame = render({ type: 'html' }).find('iframe')

    // no allow-same-origin: the page must keep an opaque origin
    expect(frame.attributes('sandbox')).toBe('allow-scripts')
    expect(frame.attributes('src')).toBe('/api/web/artifacts/a-1/frame?version=2&theme=light')
  })

  it('never puts the markup of a page in the app itself', () => {
    const w = render({ type: 'html', content: '<img src=x onerror=alert(1)>' })

    expect(w.html()).not.toContain('onerror')
    expect(w.findComponent({ name: 'Markdown' }).exists()).toBe(false)
  })

  it('puts a diagram and an svg on the canvas', () => {
    expect(render({ type: 'diagram', dark: true }).findComponent({ name: 'DrawingView' }).props()).toMatchObject({ type: 'diagram', dark: true })
    expect(render({ type: 'svg', content: '<svg viewBox="0 0 2 2"/>' }).findComponent({ name: 'ArtifactCanvas' }).exists()).toBe(true)
  })

  it('shows slides as a deck and a document as a page, both through the Markdown pipeline', () => {
    expect(render({ type: 'slides', content: '# Kickoff' }).find('.slide-deck').exists()).toBe(true)

    const w = render({ type: 'document', content: '# Plan' })
    expect(w.find('.doc-sheet').exists()).toBe(true)
    expect(w.findComponent({ name: 'Markdown' }).props('source')).toBe('# Plan')
  })

  it('shows code as its source only, highlighted by its file name', async () => {
    const w = render({ type: 'code', content: 'echo ok' })
    await flushPromises()

    expect(w.findComponent({ name: 'CodeEditor' }).props()).toMatchObject({ content: 'echo ok', type: 'code', name: 'Budget', readonly: true })
    expect(w.find('iframe').exists()).toBe(false)
  })

  it('shows any source as text that cannot be edited, and nothing of the preview', async () => {
    const w = render({ type: 'html', mode: 'source', content: '<script>alert(1)</script>' })
    await flushPromises()

    expect(w.find('iframe').exists()).toBe(false)
    expect(w.findComponent({ name: 'CodeEditor' }).props()).toMatchObject({ content: '<script>alert(1)</script>', type: 'html', readonly: true })
    expect(w.find('script').exists()).toBe(false)
  })
})
