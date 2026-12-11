import { type VueWrapper, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { scenes } from '@/lib/loginShowcase'
import LoginShowcase from './LoginShowcase.vue'

let callbacks = new Map<number, FrameRequestCallback>()
let nextId = 1
let clock = 0

// plays every frame requested so far, `ms` apart
async function advance(ms: number, frames = 1): Promise<void> {
  for (let i = 0; i < frames; i++) {
    clock += ms
    const due = [...callbacks.values()]
    callbacks = new Map()
    for (const callback of due) callback(clock)
    await nextTick()
  }
}

function hidden(value: boolean): void {
  Object.defineProperty(document, 'hidden', { configurable: true, get: () => value })
  document.dispatchEvent(new Event('visibilitychange'))
}

const mounted: VueWrapper[] = []
function mountShowcase(): VueWrapper {
  const wrapper = mount(LoginShowcase, { global: { stubs: { Icon: true } } })
  mounted.push(wrapper)
  return wrapper
}

describe('LoginShowcase', () => {
  beforeEach(() => {
    callbacks = new Map()
    nextId = 1
    clock = 0
    vi.stubGlobal('requestAnimationFrame', (callback: FrameRequestCallback) => {
      const id = nextId++
      callbacks.set(id, callback)
      return id
    })
    vi.stubGlobal('cancelAnimationFrame', (id: number) => callbacks.delete(id))
    vi.stubGlobal('matchMedia', () => ({ matches: false }))
  })

  afterEach(() => {
    for (const wrapper of mounted.splice(0)) wrapper.unmount()
    hidden(false)
    vi.unstubAllGlobals()
  })

  it('is hidden from assistive technology', () => {
    expect(mountShowcase().attributes('aria-hidden')).toBe('true')
  })

  it('starts on the chat scene and moves on to the next ones', async () => {
    const wrapper = mountShowcase()
    expect(wrapper.find('.font-mono').exists()).toBe(false)
    await advance(0)
    await advance(100, Math.ceil((scenes[0]!.duration + 2000) / 100))
    expect(wrapper.text()).toContain('login.showcase.task.prompt')
    await advance(100, Math.ceil(scenes[1]!.duration / 100))
    expect(wrapper.find('.font-mono').exists()).toBe(true)
  })

  it('pops the notification of the scheduled task', async () => {
    const wrapper = mountShowcase()
    await advance(0)
    await advance(100, Math.ceil((scenes[0]!.duration + scenes[1]!.final! + 100) / 100))
    expect(wrapper.find('.showcase-notify').exists()).toBe(true)
  })

  it('stops the clock while the tab is hidden and resumes afterwards', async () => {
    const wrapper = mountShowcase()
    await advance(0)
    expect(callbacks.size).toBe(1)
    hidden(true)
    expect(callbacks.size).toBe(0)
    hidden(false)
    expect(callbacks.size).toBe(1)
    wrapper.unmount()
    expect(callbacks.size).toBe(0)
  })

  it('does not count the time spent hidden', async () => {
    const wrapper = mountShowcase()
    await advance(0)
    await advance(100, 5)
    const before = wrapper.html()
    hidden(true)
    clock += 60_000
    hidden(false)
    await advance(0)
    await advance(16)
    expect(wrapper.html()).not.toBe('')
    expect(wrapper.find('.font-mono').exists()).toBe(false)
    expect(before).toContain('data-showcase')
  })

  it('stays on the finished chat scene without a clock under reduced motion', () => {
    vi.stubGlobal('matchMedia', () => ({ matches: true }))
    const wrapper = mountShowcase()
    expect(callbacks.size).toBe(0)
    expect(wrapper.text()).toContain('login.showcase.chat.reply')
  })
})
