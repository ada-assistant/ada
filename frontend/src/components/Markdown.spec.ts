import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import Markdown from './Markdown.vue'

describe('Markdown', () => {
  // a leading paragraph: under happy-dom the sanitizer unwraps the first element of the document
  it('puts one copy button in the header of each code block, and copies the code', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined)
    vi.stubGlobal('navigator', { ...navigator, clipboard: { writeText } })
    const w = mount(Markdown, { props: { source: 'Code:\n\n```js\nconst a = 1\n```' }, attachTo: document.body })
    await vi.dynamicImportSettled()
    await flushPromises()

    const buttons = w.findAll('.code-block__head button')
    expect(buttons).toHaveLength(1)
    expect(buttons[0].attributes('aria-label')).toBe('js.code.copy')
    await buttons[0].trigger('click')
    expect(writeText).toHaveBeenCalledWith('const a = 1\n')

    await w.setProps({ source: 'Code:\n\n```js\nconst a = 1\n```\n\n```\nb\n```' })
    await vi.dynamicImportSettled()
    await flushPromises()
    expect(w.findAll('.code-block__head button')).toHaveLength(2)
    w.unmount()
    vi.unstubAllGlobals()
  })

  const sources = new Map([
    [1, { url: 'https://a.test/x', site: 'a' }],
    [2, { url: null, site: 'b' }],
    [3, { url: 'https://c.test/', site: 'c' }],
  ])

  it('leaves a chip that links to its page to the browser', async () => {
    const w = mount(Markdown, { props: { source: 'Fact [1].', sources } })
    expect(w.find('a.cite').attributes()).toMatchObject({ href: 'https://a.test/x', target: '_blank' })
    await w.find('a.cite').trigger('click')
    expect(w.emitted('cite')).toBeUndefined()
  })

  it('emits the numbers of a clicked chip that has no page of its own, or stands for several sources', async () => {
    const w = mount(Markdown, { props: { source: 'One [2]. Two [1][3].', sources } })
    const chips = w.findAll('a.cite')
    await chips[0].trigger('click')
    await chips[1].trigger('click')
    expect(w.emitted('cite')).toEqual([[[2]], [[1, 3]]])
  })

  it('asks for a preview when a citation takes the keyboard focus, and drops it when the focus leaves', async () => {
    const w = mount(Markdown, { props: { source: 'Fact [1].', sources } })
    await w.find('a.cite').trigger('focusin')
    expect(w.emitted('preview')?.[0]?.[0]).toBe(1)
    await w.find('a.cite').trigger('focusout')
    expect(w.emitted('preview')?.[1]).toEqual([null])
  })

  it('shows no preview for a chip standing for several sources', async () => {
    const w = mount(Markdown, { props: { source: 'Fact [1][3].', sources } })
    await w.find('a.cite').trigger('focusin')
    expect(w.emitted('preview')).toBeUndefined()
  })
})
