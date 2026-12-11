import { mount } from '@vue/test-utils'
import { defineComponent, h, ref } from 'vue'
import { describe, expect, it } from 'vitest'
import { useScrollSpy } from './useScrollSpy'

const rect = (top: number) => ({ top }) as DOMRect

function setup(tops: Record<string, number>, scroll = { scrollTop: 0, clientHeight: 500, scrollHeight: 2000 }) {
  let spy!: ReturnType<typeof useScrollSpy>
  const Host = defineComponent({
    setup() {
      const el = ref<HTMLElement | null>(null)
      spy = useScrollSpy(el, ['a', 'b', 'c'], 140)
      return () => h('div', { ref: el }, ['a', 'b', 'c'].map((id) => h('section', { id })))
    },
  })
  const wrapper = mount(Host, { attachTo: document.body })
  const root = wrapper.element as HTMLElement
  root.getBoundingClientRect = () => rect(0)
  for (const id of ['a', 'b', 'c']) root.querySelector(`#${id}`)!.getBoundingClientRect = () => rect(tops[id])
  Object.defineProperty(root, 'scrollTop', { value: scroll.scrollTop, writable: true })
  Object.defineProperty(root, 'clientHeight', { value: scroll.clientHeight })
  Object.defineProperty(root, 'scrollHeight', { value: scroll.scrollHeight })
  return { spy, wrapper, root }
}

describe('useScrollSpy', () => {
  it('starts on the first section', () => {
    const { spy } = setup({ a: 10, b: 600, c: 1200 })
    spy.update()
    expect(spy.current.value).toBe('a')
  })

  it('picks the last section whose top is within the offset', () => {
    const { spy } = setup({ a: -400, b: 120, c: 700 })
    spy.update()
    expect(spy.current.value).toBe('b')
  })

  it('does not switch before the next section is within the offset', () => {
    const { spy } = setup({ a: -400, b: 141, c: 700 })
    spy.update()
    expect(spy.current.value).toBe('a')
  })

  it('measures from below the overlay header', () => {
    const { spy, root } = setup({ a: -400, b: 150, c: 700 })
    root.style.scrollPaddingTop = '52px'
    spy.update()
    expect(spy.current.value).toBe('b')
  })

  it('picks the last section at the bottom of the page', () => {
    const { spy } = setup({ a: -1500, b: -900, c: 300 }, { scrollTop: 1500, clientHeight: 500, scrollHeight: 2000 })
    spy.update()
    expect(spy.current.value).toBe('c')
  })
})
