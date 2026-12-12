import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '@/api/client'
import { ReauthCancelled } from '@/lib/reauth'
import { useToastStore } from '@/stores/toasts'
import { useAutosave } from './useAutosave'

beforeEach(() => setActivePinia(createPinia()))

describe('useAutosave', () => {
  it('saves a changed value and toasts once', async () => {
    const save = vi.fn().mockResolvedValue(undefined)
    const autosave = useAutosave({ initial: 'a', save, success: 'Saved.' })
    expect(await autosave.commit('b')).toBe('saved')
    expect(save).toHaveBeenCalledWith('b')
    expect(useToastStore().items.map((t) => t.message)).toEqual(['Saved.'])
    expect(autosave.saved()).toBe('b')
  })

  it('ignores a value equal to the last saved one', async () => {
    const save = vi.fn()
    const autosave = useAutosave({ initial: 'a', save, success: 'Saved.' })
    expect(await autosave.commit('a')).toBe('unchanged')
    expect(save).not.toHaveBeenCalled()
  })

  it('runs calls one after the other', async () => {
    const order: string[] = []
    const save = vi.fn(async (v: string) => {
      order.push(`start ${v}`)
      await new Promise((r) => setTimeout(r, 5))
      order.push(`end ${v}`)
    })
    const autosave = useAutosave({ initial: '', save, success: 'ok' })
    await Promise.all([autosave.commit('1'), autosave.commit('2')])
    expect(order).toEqual(['start 1', 'end 1', 'start 2', 'end 2'])
  })

  it('puts the previous value back without a toast when the re-authentication dialog is closed', async () => {
    const onRevert = vi.fn()
    const autosave = useAutosave({ initial: 'a', save: () => Promise.reject(new ReauthCancelled()), success: 'Saved.', onRevert })

    expect(await autosave.commit('b')).toBe('failed')

    expect(onRevert).toHaveBeenCalledWith('a')
    expect(useToastStore().items).toEqual([])
  })

  it('hands a 422 to the caller and keeps the value unsaved', async () => {
    const onInvalid = vi.fn()
    const onRevert = vi.fn()
    const save = vi.fn().mockRejectedValue(new ApiError(422, { violations: [{ propertyPath: 'email', title: 'Taken' }] }))
    const autosave = useAutosave({ initial: 'a', save, success: 'ok', onInvalid, onRevert })
    expect(await autosave.commit('b')).toBe('invalid')
    expect(onInvalid).toHaveBeenCalledWith({ email: ['Taken'] })
    expect(onRevert).not.toHaveBeenCalled()
    expect(autosave.saved()).toBe('a')
    expect(useToastStore().items).toHaveLength(0)
  })

  it('toasts any other failure and restores the previous value', async () => {
    const onRevert = vi.fn()
    const save = vi.fn().mockRejectedValue(new ApiError(500, { detail: 'Boom' }))
    const autosave = useAutosave({ initial: 'a', save, success: 'ok', onRevert })
    expect(await autosave.commit('b')).toBe('failed')
    expect(onRevert).toHaveBeenCalledWith('a')
    expect(useToastStore().items[0]).toMatchObject({ variant: 'error', message: 'Boom' })
  })
})
