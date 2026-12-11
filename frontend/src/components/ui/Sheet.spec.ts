import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import Sheet from './Sheet.vue'

const showModal = vi.fn(function (this: HTMLDialogElement) {
  this.setAttribute('open', '')
})
const close = vi.fn(function (this: HTMLDialogElement) {
  this.removeAttribute('open')
  this.dispatchEvent(new Event('close'))
})

beforeEach(() => {
  showModal.mockClear()
  close.mockClear()
  HTMLDialogElement.prototype.showModal = showModal
  HTMLDialogElement.prototype.close = close
})
afterEach(() => vi.restoreAllMocks())

const render = (open: boolean) => mount(Sheet, { props: { open, title: 'Pick' }, slots: { default: '<p>body</p>' }, global: { stubs: { Icon: true } } })

describe('Sheet', () => {
  it('shows itself modally when opened and labels the dialog with its title', async () => {
    const w = render(false)
    expect(showModal).not.toHaveBeenCalled()
    await w.setProps({ open: true })
    await nextTick()
    expect(showModal).toHaveBeenCalledOnce()
    expect(w.find('dialog').attributes('aria-labelledby')).toBe(w.find('h2').attributes('id'))
    expect(w.text()).toContain('body')
  })

  it('closes the dialog when the parent closes it', async () => {
    const w = render(true)
    await nextTick()
    await nextTick()
    await w.setProps({ open: false })
    await nextTick()
    expect(close).toHaveBeenCalled()
  })

  it('asks to close from the button, the backdrop and the native close event', async () => {
    const w = render(true)
    await w.find('button').trigger('click')
    await w.find('dialog').trigger('click')
    await w.find('dialog').trigger('close')
    expect(w.emitted('update:open')).toEqual([[false], [false], [false]])
  })

  it('does not close when the click lands inside the panel', async () => {
    const w = render(true)
    await w.find('p').trigger('click')
    expect(w.emitted('update:open')).toBeUndefined()
  })
})
