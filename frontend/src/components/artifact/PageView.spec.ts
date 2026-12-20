import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import PageView from './PageView.vue'

vi.mock('@/composables/useTrans', () => ({ useTrans: () => ({ t: (key: string) => key }) }))

const render = () => mount(PageView, { props: { id: 'a-1', title: 'Budget', version: 2, dark: false }, global: { stubs: { Icon: true } } })
const button = (w: ReturnType<typeof render>, label: string) => w.find(`button[aria-label="${label}"]`)

describe('PageView', () => {
  it('shows the page whole, in its isolated frame', () => {
    const w = render()

    expect(w.find('iframe').attributes('sandbox')).toBe('allow-scripts')
    expect(w.find('.page-device').attributes('style')).toBeUndefined()
    expect(button(w, 'artifact.viewport.full').attributes('aria-pressed')).toBe('true')
  })

  it('stands it up as a phone or a tablet', async () => {
    const w = render()

    await button(w, 'artifact.viewport.mobile').trigger('click')
    expect(w.find('.page-device--mobile').attributes('style')).toContain('width: 390px')
    expect(button(w, 'artifact.viewport.mobile').attributes('aria-pressed')).toBe('true')

    await button(w, 'artifact.viewport.tablet').trigger('click')
    expect(w.find('.page-device--tablet').attributes('style')).toContain('width: 768px')
  })

  it('marks the device choices so a narrow panel can drop them and keep the reload', () => {
    const w = render()

    expect(w.findAll('.artifact-bar__device')).toHaveLength(4)
    expect(button(w, 'artifact.reload').classes()).not.toContain('artifact-bar__device')
  })

  it('starts the page over only when asked', async () => {
    const w = render()
    const first = w.find('iframe').element

    await button(w, 'artifact.viewport.mobile').trigger('click')
    expect(w.find('iframe').element).toBe(first)

    await button(w, 'artifact.reload').trigger('click')
    expect(w.find('iframe').element).not.toBe(first)
  })
})
