import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import RenameDialog from './RenameDialog.vue'

const showModal = vi.fn(function (this: HTMLDialogElement) {
  this.setAttribute('open', '')
})
const close = vi.fn(function (this: HTMLDialogElement) {
  this.removeAttribute('open')
})

beforeEach(() => {
  showModal.mockClear()
  close.mockClear()
  HTMLDialogElement.prototype.showModal = showModal
  HTMLDialogElement.prototype.close = close
})
afterEach(() => vi.restoreAllMocks())

const render = (open = true, title: string | null = 'Old title') => mount(RenameDialog, { props: { open, title }, attachTo: document.body })

describe('RenameDialog', () => {
  it('opens modally with the current title in the field', async () => {
    const w = render()
    await nextTick()
    expect(showModal).toHaveBeenCalledOnce()
    expect((w.find('input').element as HTMLInputElement).value).toBe('Old title')
    w.unmount()
  })

  it('saves the trimmed title and closes', async () => {
    const w = render()
    await nextTick()
    await w.find('input').setValue('  New title ')
    await w.find('form').trigger('submit')
    expect(w.emitted('save')).toEqual([['New title']])
    expect(w.emitted('update:open')?.at(-1)).toEqual([false])
    w.unmount()
  })

  it('saves nothing for an unchanged or blank title', async () => {
    const w = render()
    await nextTick()
    await w.find('form').trigger('submit')
    await w.find('input').setValue('   ')
    await w.find('form').trigger('submit')
    expect(w.emitted('save')).toBeUndefined()
    w.unmount()
  })

  it('closes on cancel and starts again from the current title when reopened', async () => {
    const w = render()
    await nextTick()
    await w.find('button[type="button"]').trigger('click')
    expect(w.emitted('update:open')?.at(-1)).toEqual([false])
    await w.find('input').setValue('Draft')
    await w.setProps({ open: false })
    await w.setProps({ open: true, title: 'Fresh' })
    await nextTick()
    expect((w.find('input').element as HTMLInputElement).value).toBe('Fresh')
    w.unmount()
  })
})
