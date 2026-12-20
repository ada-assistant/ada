import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import RichEditor from './RichEditor.vue'

vi.mock('@/composables/useTrans', () => ({ useTrans: () => ({ t: (key: string, params?: Record<string, unknown>) => (params ? `${key} ${JSON.stringify(params)}` : key) }) }))

const DOC = '# Plan\n\nThree words here.\n\n## Steps\n\n| a | b |\n| --- | --- |\n| 1 | 2 |\n'
async function render(props: { content?: string; slides?: boolean } = {}) {
  const w = mount(RichEditor, { props: { content: DOC, ...props }, attachTo: document.body, global: { stubs: { Icon: true } } })
  // the editor says it is ready on the next task
  await new Promise((resolve) => setTimeout(resolve))
  await flushPromises()
  return w
}
type Rich = Awaited<ReturnType<typeof render>>
const button = (w: Rich, label: string) => w.find(`button[aria-label="${label}"]`)
const markdown = (w: Rich) => (w.vm as unknown as { markdown: () => string }).markdown()

describe('RichEditor', () => {
  afterEach(() => (document.body.innerHTML = ''))

  it('edits the text on the sheet it is read on, and counts what is being typed', async () => {
    const w = await render()

    expect(w.find('.doc-sheet .ProseMirror').classes()).toContain('doc-prose')
    expect(w.find('.doc-sheet h1').text()).toBe('Plan')
    expect(w.find('.doc-status').text()).toContain('document.words {"count":9}')
    w.unmount()
  })

  it('hands back Markdown, and says so when the text changes', async () => {
    const w = await render({ content: 'Hello' })

    await button(w, 'editor.rule').trigger('click')
    expect(w.emitted('change')).toBeTruthy()
    expect(markdown(w)).toContain('Hello')
    expect(markdown(w)).toContain('---')
    w.unmount()
  })

  it('names the style of the block the caret is in and changes it', async () => {
    const w = await render({ content: 'Hello' })
    const style = () => w.find('.doc-ribbon__style').text()

    expect(style()).toBe('editor.paragraph')
    await w.find('.doc-ribbon__style').trigger('click')
    await w.findAll('[role="menuitem"]').find((item) => item.text().includes('editor.heading2'))!.trigger('click')
    await flushPromises()
    expect(markdown(w).trim()).toBe('## Hello')
    expect(style()).toBe('editor.heading2')
    w.unmount()
  })

  it('offers what cannot be done as disabled, and the table tools only in a table', async () => {
    const w = await render({ content: 'Hello' })

    expect(button(w, 'editor.undo').attributes('disabled')).toBeDefined()
    expect(button(w, 'editor.row_add').exists()).toBe(false)

    await button(w, 'editor.table').trigger('click')
    await flushPromises()
    expect(button(w, 'editor.undo').attributes('disabled')).toBeUndefined()
    expect(button(w, 'editor.row_add').exists()).toBe(true)

    await button(w, 'editor.table_delete').trigger('click')
    await flushPromises()
    expect(button(w, 'editor.row_add').exists()).toBe(false)
    expect(markdown(w)).not.toContain('|')
    w.unmount()
  })

  it('calls a rule the end of a slide in a deck', async () => {
    const w = await render({ slides: true })

    expect(w.classes()).toContain('rich-editor--slides')
    expect(button(w, 'editor.new_slide').exists()).toBe(true)
    expect(button(w, 'editor.rule').exists()).toBe(false)
    w.unmount()
  })
})
