import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import Toast from './Toast.vue'

describe('Toast', () => {
  it('is a neutral card whose tone lives in the icon', () => {
    const w = mount(Toast, { props: { variant: 'error', delay: 0 }, slots: { default: 'Failed' } })
    expect(w.classes()).toContain('bg-field')
    expect(w.attributes('role')).toBe('status')
    expect(w.text()).toContain('Failed')
    expect(w.html()).toContain('text-danger-ink')
  })

  it('dismisses itself after its delay and on demand', async () => {
    vi.useFakeTimers()
    const w = mount(Toast, { props: { delay: 1000 } })
    vi.advanceTimersByTime(1000)
    expect(w.emitted('dismiss')).toHaveLength(1)
    await w.findAll('button').at(-1)!.trigger('click')
    expect(w.emitted('dismiss')).toHaveLength(2)
    vi.useRealTimers()
  })

})
