import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import ArtifactCanvas from './ArtifactCanvas.vue'

vi.mock('@/composables/useTrans', () => ({ useTrans: () => ({ t: (key: string, params?: Record<string, unknown>) => (params ? `${key} ${JSON.stringify(params)}` : key) }) }))

const SIZE = { width: 400, height: 200 }
// the stage is measured once mounted: the first view is on the next tick
async function render(props: Record<string, unknown> = {}) {
  const w = mount(ArtifactCanvas, { props: { size: SIZE, label: 'Canvas', ...props }, slots: { default: '<img alt="drawing" />' }, global: { stubs: { Icon: true } } })
  await w.vm.$nextTick()
  return w
}
type Canvas = Awaited<ReturnType<typeof render>>
const scale = (w: Canvas) => w.find('.canvas-tools__scale').text()
const box = (w: Canvas) => w.find('.artifact-canvas__content').attributes('style') ?? ''
const button = (w: Canvas, label: string) => w.find(`button[aria-label="${label}"]`)

describe('ArtifactCanvas', () => {
  // a stage of 864 by 512: 800 by 400 once the margins and the tools are taken off
  beforeEach(() => {
    vi.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(864)
    vi.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockReturnValue(512)
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockReturnValue({ left: 0, top: 0, width: 864, height: 512 } as DOMRect)
  })
  afterEach(() => vi.restoreAllMocks())

  it('opens on the whole drawing, at its natural size times the scale', async () => {
    const w = await render()

    expect(scale(w)).toBe('canvas.percent {"value":200}')
    expect(box(w)).toContain('width: 800px')
    expect(box(w)).toContain('height: 400px')
    expect(box(w)).toContain('translate(32px, 32px)')
    expect(button(w, 'canvas.fit').attributes('aria-pressed')).toBe('true')
  })

  it('does not blow a small drawing up past what it is told', async () => {
    expect(scale(await render({ maxFit: 1.5 }))).toBe('canvas.percent {"value":150}')
  })

  it('zooms by round steps with the buttons and comes back to the whole', async () => {
    const w = await render()

    await button(w, 'canvas.zoom_in').trigger('click')
    expect(scale(w)).toBe('canvas.percent {"value":300}')
    expect(button(w, 'canvas.fit').attributes('aria-pressed')).toBe('false')

    await button(w, 'canvas.zoom_out').trigger('click')
    await button(w, 'canvas.zoom_out').trigger('click')
    expect(scale(w)).toBe('canvas.percent {"value":150}')

    await w.find('.canvas-tools__scale').trigger('click')
    expect(scale(w)).toBe('canvas.percent {"value":100}')
    expect(box(w)).toContain('translate(232px, 156px)')

    await button(w, 'canvas.fit').trigger('click')
    expect(scale(w)).toBe('canvas.percent {"value":200}')
  })

  it('is driven from the keyboard', async () => {
    const w = await render()
    const stage = w.find('.artifact-canvas__stage')

    await stage.trigger('keydown', { key: '1' })
    expect(scale(w)).toBe('canvas.percent {"value":100}')
    await stage.trigger('keydown', { key: '+' })
    expect(scale(w)).toBe('canvas.percent {"value":150}')
    await stage.trigger('keydown', { key: '-' })
    await stage.trigger('keydown', { key: 'ArrowRight' })
    expect(box(w)).toContain('translate(192px, 156px)')
    await stage.trigger('keydown', { key: '0' })
    expect(scale(w)).toBe('canvas.percent {"value":200}')
  })

  it('leaves a shortcut of the browser alone', async () => {
    const w = await render()
    await w.find('.artifact-canvas__stage').trigger('keydown', { key: '+', metaKey: true })
    expect(scale(w)).toBe('canvas.percent {"value":200}')
  })

  it('zooms on a wheel that turns in notches, around the cursor', async () => {
    const w = await render()
    const stage = w.find('.artifact-canvas__stage')

    await stage.trigger('wheel', { deltaY: -100, deltaX: 0, deltaMode: 0, clientX: 32, clientY: 32 })
    // the corner under the cursor has not moved
    expect(box(w)).toContain('translate(32px, 32px)')
    expect(scale(w)).toBe('canvas.percent {"value":244}')
  })

  it('pans on a trackpad scroll and zooms on its pinch', async () => {
    const w = await render()
    const stage = w.find('.artifact-canvas__stage')

    await stage.trigger('wheel', { deltaY: 10.5, deltaX: 4, deltaMode: 0, clientX: 400, clientY: 200 })
    expect(scale(w)).toBe('canvas.percent {"value":200}')
    expect(box(w)).toContain('translate(28px, 21.5px)')

    await stage.trigger('wheel', { deltaY: -10, deltaX: 0, deltaMode: 0, ctrlKey: true, clientX: 400, clientY: 200 })
    expect(scale(w)).toBe('canvas.percent {"value":221}')
  })

  it('follows a drag, and never lets the drawing leave the stage', async () => {
    const w = await render()
    const stage = w.find('.artifact-canvas__stage')

    await stage.trigger('pointerdown', { pointerId: 1, pointerType: 'mouse', button: 0, clientX: 100, clientY: 100 })
    expect(stage.classes()).toContain('is-dragging')
    await stage.trigger('pointermove', { pointerId: 1, clientX: 110, clientY: 95 })
    expect(box(w)).toContain('translate(42px, 27px)')

    await stage.trigger('pointermove', { pointerId: 1, clientX: 9000, clientY: 9000 })
    expect(box(w)).toContain('translate(816px, 464px)')
    await stage.trigger('pointerup', { pointerId: 1 })
    expect(stage.classes()).not.toContain('is-dragging')
  })

  it('zooms between two fingers', async () => {
    const w = await render()
    const stage = w.find('.artifact-canvas__stage')

    await stage.trigger('pointerdown', { pointerId: 1, pointerType: 'touch', clientX: 300, clientY: 200 })
    await stage.trigger('pointerdown', { pointerId: 2, pointerType: 'touch', clientX: 500, clientY: 200 })
    await stage.trigger('pointermove', { pointerId: 2, clientX: 600, clientY: 200 })
    expect(scale(w)).toBe('canvas.percent {"value":300}')
  })

  it('waits for a size before it shows or offers anything', async () => {
    const w = await render({ size: null })

    expect(button(w, 'canvas.zoom_in').attributes('disabled')).toBeDefined()
    await w.setProps({ size: SIZE })
    expect(scale(w)).toBe('canvas.percent {"value":200}')
  })
})
