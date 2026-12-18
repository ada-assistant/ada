import { afterEach, beforeAll, describe, expect, it } from 'vitest'
import { createRouter, createWebHistory } from 'vue-router'
import { goUp, installPageScroll, keepScroll, registerScroller } from './pageScroll'

const page = { template: '<div />' }
const router = createRouter({
  history: createWebHistory(),
  routes: ['/a', '/b', '/c'].map((path) => ({ path, component: page })),
})
const settle = () => new Promise((resolve) => setTimeout(resolve, 30))
const scrollTo = (el: HTMLElement, top: number) => {
  el.scrollTop = top
  el.dispatchEvent(new Event('scroll'))
}

let el: HTMLElement
let unregister: () => void

beforeAll(async () => {
  installPageScroll(router)
  await router.push('/a')
})

afterEach(() => unregister?.())

async function start(path: string, top = 0): Promise<void> {
  await router.push(path)
  await settle()
  el = document.createElement('div')
  unregister = registerScroller(el)
  scrollTo(el, top)
}

describe('pageScroll', () => {
  it('starts a pushed page at the top even when its scroller is reused', async () => {
    await start('/a', 300)
    await router.push('/b')
    await settle()
    expect(el.scrollTop).toBe(0)
  })

  it('returns to the position an entry was left at on back, and to the top on a new push', async () => {
    await start('/a', 300)
    await router.push('/b')
    await settle()
    scrollTo(el, 50)
    router.back()
    await settle()
    expect(el.scrollTop).toBe(300)
    await router.push('/c')
    await settle()
    expect(el.scrollTop).toBe(0)
  })

  it('applies a pending restore to a scroller mounted after the navigation', async () => {
    await start('/a', 300)
    await router.push('/b')
    await settle()
    unregister()
    router.back()
    await settle()
    const late = document.createElement('div')
    unregister = registerScroller(late)
    expect(late.scrollTop).toBe(300)
  })

  it('leaves the scroll alone for an anchor or a kept navigation', async () => {
    await start('/a', 300)
    await router.push('/a#x')
    await settle()
    expect(el.scrollTop).toBe(300)
    keepScroll()
    await router.replace('/b')
    await settle()
    expect(el.scrollTop).toBe(300)
  })

  it('goes back to the parent when it is the previous entry, else pushes it', async () => {
    await router.push('/a')
    await router.push('/b')
    await goUp(router, '/a')
    await settle()
    expect(router.currentRoute.value.fullPath).toBe('/a')
    await goUp(router, '/c')
    await settle()
    expect(router.currentRoute.value.fullPath).toBe('/c')
    expect(history.state.back).toBe('/a')
  })

  it('goes up from where the finger let go when asked for a swipe', async () => {
    await router.push('/a')
    await router.push('/b')
    await goUp(router, '/a', { swipe: 120 })
    await settle()
    expect(router.currentRoute.value.fullPath).toBe('/a')
  })
})
