import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import DocumentPage from './DocumentPage.vue'

vi.mock('@/composables/useTrans', () => ({ useTrans: () => ({ t: (key: string, params?: Record<string, unknown>) => (params ? `${key} ${JSON.stringify(params)}` : key) }) }))

// the sanitizer of this DOM unwraps the element a text opens with: the headings come second
const DOC = 'Intro.\n\n## Plan\n\nThree words here.\n\n## Steps\n\n- one\n\n### Owners\n\ntext'
const render = (content = DOC) => mount(DocumentPage, { props: { content }, attachTo: document.body, global: { stubs: { Icon: true } } })
const button = (w: ReturnType<typeof render>, label: string) => w.find(`button[aria-label="${label}"]`)

describe('DocumentPage', () => {
  it('lays the text out on a sheet and says how long it is', () => {
    const w = render()

    expect(w.find('.doc-sheet .doc-prose h2').text()).toBe('Plan')
    expect(w.find('.doc-status').text()).toContain('document.words {"count":9}')
    expect(w.find('.doc-status').text()).toContain('document.reading {"minutes":1}')
    w.unmount()
  })

  it('zooms the sheet by steps and back', async () => {
    const w = render()
    const zoom = () => w.find('.doc-sheet').attributes('style')

    await button(w, 'canvas.zoom_in').trigger('click')
    expect(zoom()).toContain('zoom: 1.1')
    await button(w, 'canvas.actual_size').trigger('click')
    expect(zoom()).toContain('zoom: 1')
    await button(w, 'canvas.zoom_out').trigger('click')
    expect(zoom()).toContain('zoom: 0.9')
    w.unmount()
  })

  it('goes to a heading from the outline', async () => {
    const scroll = vi.fn()
    const w = render()
    w.findAll('.doc-sheet h2')[1].element.scrollIntoView = scroll

    await button(w, 'document.outline').trigger('click')
    const items = w.findAll('[role="menuitem"]')
    expect(items.map((item) => item.text())).toEqual(['Plan', 'Steps', 'Owners'])
    await items[1].trigger('click')
    expect(scroll).toHaveBeenCalled()
    w.unmount()
  })

  it('offers no outline to a text that has no parts', () => {
    const w = render('# Only a title\n\ntext')
    expect(button(w, 'document.outline').exists()).toBe(false)
    w.unmount()
  })
})
