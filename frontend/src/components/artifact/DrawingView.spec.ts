import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import DrawingView from './DrawingView.vue'

vi.mock('@/composables/useTrans', () => ({ useTrans: () => ({ t: (key: string) => key }) }))

const render = (props: { type: 'svg' | 'diagram'; content?: string; dark?: boolean }) =>
  mount(DrawingView, { props: { id: 'a-1', title: 'Flow', version: 2, content: '<svg viewBox="0 0 240 120"></svg>', dark: false, ...props }, attachTo: document.body, global: { stubs: { Icon: true } } })
const size = (w: ReturnType<typeof render>) => w.findComponent({ name: 'ArtifactCanvas' }).props('size')

function post(source: unknown, data: unknown): void {
  window.dispatchEvent(new MessageEvent('message', { data, source: source as Window }))
}

describe('DrawingView', () => {
  it('shows an svg as an image, which runs no script, at the size it declares', () => {
    const w = render({ type: 'svg', content: '<svg viewBox="0 0 240 120"><script>alert(1)</script></svg>' })

    expect(w.find('img').attributes('src')).toBe('/api/web/artifacts/a-1/source?version=2')
    expect(w.find('iframe').exists()).toBe(false)
    expect(w.html()).not.toContain('<script')
    expect(size(w)).toEqual({ width: 240, height: 120 })
    w.unmount()
  })

  it('shows an svg on a light or a dark ground', async () => {
    const w = render({ type: 'svg' })

    expect(w.find('.canvas-artboard').attributes('data-ground')).toBe('light')
    await w.find('button[aria-label="canvas.ground"]').trigger('click')
    expect(w.find('.canvas-artboard').attributes('data-ground')).toBe('dark')
    w.unmount()
  })

  it('runs a diagram in a frame that has scripts, nothing else of the app, and no pointer', () => {
    const frame = render({ type: 'diagram', dark: true }).find('iframe')

    // no allow-same-origin: the frame must keep an opaque origin
    expect(frame.attributes('sandbox')).toBe('allow-scripts')
    expect(frame.attributes('src')).toBe('/api/web/artifacts/a-1/frame?version=2&theme=dark')
    expect(frame.classes()).toContain('pointer-events-none')
  })

  it('takes the size of a diagram from its own frame, as two numbers', async () => {
    const w = render({ type: 'diagram' })
    const frame = w.find('iframe').element as HTMLIFrameElement

    post(frame.contentWindow, { ada: 'diagram', width: 620.5, height: 300 })
    await w.vm.$nextTick()
    expect(size(w)).toEqual({ width: 620.5, height: 300 })

    post(frame.contentWindow, { ada: 'diagram', width: 9e9, height: 300 })
    await w.vm.$nextTick()
    expect(size(w)).toEqual({ width: 20000, height: 300 })
    w.unmount()
  })

  it('listens to no one else, and to nothing else', async () => {
    const w = render({ type: 'diagram' })
    const frame = w.find('iframe').element as HTMLIFrameElement
    const provisional = size(w)

    post(window, { ada: 'diagram', width: 10, height: 10 })
    post(frame.contentWindow, { ada: 'other', width: 10, height: 10 })
    post(frame.contentWindow, 'diagram')
    await w.vm.$nextTick()
    expect(size(w)).toEqual(provisional)
    w.unmount()
  })

  it('gives a diagram that failed a box to say so in', async () => {
    const w = render({ type: 'diagram' })
    const frame = w.find('iframe').element as HTMLIFrameElement

    post(frame.contentWindow, { ada: 'diagram', error: true })
    await w.vm.$nextTick()
    expect(size(w)).toEqual({ width: 640, height: 320 })

    post(frame.contentWindow, { ada: 'diagram', width: '<img>', height: 0 })
    await w.vm.$nextTick()
    expect(size(w)).toEqual({ width: 640, height: 320 })
    w.unmount()
  })
})
