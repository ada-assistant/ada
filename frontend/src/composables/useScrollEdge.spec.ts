import { mount } from '@vue/test-utils'
import { defineComponent, h, useTemplateRef } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { useScrollEdge } from './useScrollEdge'
import { useShell } from './useShell'

const Probe = defineComponent({
  setup() {
    const el = useTemplateRef<HTMLElement>('el')
    useScrollEdge(el)
    return () => h('div', { ref: 'el' })
  },
})

describe('useScrollEdge', () => {
  afterEach(() => vi.unstubAllGlobals())

  it('mirrors the scroll position into the shell and resets it on unmount', () => {
    vi.stubGlobal('requestAnimationFrame', (cb: FrameRequestCallback) => (cb(0), 1))
    const w = mount(Probe)
    const el = w.element as HTMLElement
    el.scrollTop = 120
    el.dispatchEvent(new Event('scroll'))
    expect(useShell().scrollTop.value).toBe(120)
    w.unmount()
    expect(useShell().scrollTop.value).toBe(0)
  })
})
