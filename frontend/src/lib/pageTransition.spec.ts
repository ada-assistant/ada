import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useShell } from '@/composables/useShell'
import { announceBack, announceSwipe, direction, installPageTransition } from './pageTransition'

const page = { template: '<div />' }
const route = (name: string, depth?: number) => ({ name, meta: depth === undefined ? {} : { depth } })

describe('direction', () => {
  it.each([
    { name: 'deeper', to: route('detail', 1), from: route('list'), pop: false, expected: 'forward' },
    { name: 'shallower', to: route('list'), from: route('edit', 2), pop: false, expected: 'back' },
    { name: 'same depth', to: route('a', 1), from: route('b', 1), pop: false, expected: null },
    { name: 'same route', to: route('detail', 1), from: route('detail', 1), pop: false, expected: null },
    { name: 'a pop nobody announced', to: route('detail', 1), from: route('list'), pop: true, expected: null },
  ])('$name', ({ to, from, pop, expected }) => {
    expect(direction(to, from, null, pop)).toBe(expected)
  })

  it('obeys an announcement over the depths', () => {
    expect(direction(route('a'), route('b'), 'back', true)).toBe('back')
    expect(direction(route('a'), route('b'), 'swipe', true)).toBe('back')
  })
})

describe('installPageTransition', () => {
  const start = vi.fn()
  let finish: () => void
  let router: ReturnType<typeof createRouter>

  const media = (coarse: boolean, reduced: boolean) =>
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('coarse') ? coarse : reduced }))
  const settle = () => new Promise((resolve) => setTimeout(resolve, 10))

  beforeEach(async () => {
    start.mockReset()
    start.mockImplementation((update: () => Promise<void>) => {
      const done = new Promise<void>((resolve) => (finish = resolve))
      void Promise.resolve(update()).then(() => finish())
      return { finished: done }
    })
    Object.assign(document, { startViewTransition: start })
    media(true, false)
    useShell().closeDrawer()
    router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/list', name: 'list', component: page },
        { path: '/list/:id', name: 'detail', component: page, meta: { depth: 1 } },
        { path: '/gone', redirect: '/list' },
      ],
    })
    installPageTransition(router)
    await router.push('/list')
    start.mockClear()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    Reflect.deleteProperty(document, 'startViewTransition')
    document.documentElement.removeAttribute('data-nav')
    document.body.replaceChildren()
  })

  it('slides forward into a deeper page, then clears the direction', async () => {
    let seen: string | undefined
    start.mockImplementationOnce((update: () => Promise<void>) => {
      seen = document.documentElement.dataset.nav
      const done = Promise.resolve(update()).then(() => undefined)
      return { finished: done }
    })
    await router.push('/list/1')
    await settle()
    expect(seen).toBe('forward')
    expect(start).toHaveBeenCalledTimes(1)
    expect(document.documentElement.dataset.nav).toBeUndefined()
  })

  it('slides back for an announced way up, even when the router pops the history', async () => {
    await router.push('/list/1')
    start.mockClear()
    announceBack()
    router.back()
    await settle()
    expect(start).toHaveBeenCalledTimes(1)
  })

  it('does not animate a pop nobody announced', async () => {
    await router.push('/list/1')
    start.mockClear()
    router.back()
    await settle()
    expect(start).not.toHaveBeenCalled()
  })

  it('carries on from where the finger let go for a swipe, and puts the page back before the capture', async () => {
    await router.push('/list/1')
    start.mockClear()
    const main = document.createElement('div')
    main.id = 'main-content'
    main.classList.add('page-swiping')
    main.style.transform = 'translateX(180px)'
    document.body.append(main)
    let seen = ''
    start.mockImplementationOnce((update: () => Promise<void>) => {
      seen = `${document.documentElement.dataset.nav}/${document.documentElement.style.getPropertyValue('--swipe-x')}`
      const done = new Promise<void>((resolve) => (finish = resolve))
      void Promise.resolve(update()).then(() => finish())
      return { finished: done }
    })
    announceSwipe(180.4)
    await router.push('/list')
    await settle()
    expect(seen).toBe('swipe/180px')
    expect(main.style.transform).toBe('')
    expect(main.classList.contains('page-swiping')).toBe(false)
    expect(document.documentElement.style.getPropertyValue('--swipe-x')).toBe('')
    main.remove()
  })

  it('puts the page back when a swipe cannot animate', async () => {
    media(false, false)
    await router.push('/list/1')
    const main = document.createElement('div')
    main.id = 'main-content'
    main.style.transform = 'translateX(180px)'
    document.body.append(main)
    announceSwipe(180)
    await router.push('/list')
    expect(start).not.toHaveBeenCalled()
    expect(main.style.transform).toBe('')
    main.remove()
  })

  it('stays still on the same route, whatever the query', async () => {
    await router.push('/list?tab=2')
    expect(start).not.toHaveBeenCalled()
  })

  it.each([
    { name: 'a fine pointer', setup: () => media(false, false) },
    { name: 'reduced motion', setup: () => media(true, true) },
    { name: 'no View Transitions API', setup: () => Reflect.deleteProperty(document, 'startViewTransition') },
    { name: 'an open drawer', setup: () => useShell().openDrawer() },
    {
      name: 'an open dialog',
      setup: () => {
        const dialog = document.createElement('dialog')
        dialog.setAttribute('open', '')
        document.body.append(dialog)
      },
    },
  ])('navigates plainly with $name', async ({ setup }) => {
    setup()
    await router.push('/list/1')
    expect(router.currentRoute.value.name).toBe('detail')
    expect(start).not.toHaveBeenCalled()
  })

  it('releases the screen when the navigation is cancelled after the capture, and after the guard delay', async () => {
    vi.useFakeTimers()
    try {
      let resolved = false
      start.mockImplementationOnce((update: () => Promise<void>) => {
        void Promise.resolve(update()).then(() => (resolved = true))
        return { finished: new Promise<void>(() => undefined) }
      })
      router.beforeResolve((to) => (to.params.id === '2' ? false : undefined))
      await router.push('/list/2')
      await vi.advanceTimersByTimeAsync(0)
      expect(resolved).toBe(true)

      resolved = false
      start.mockImplementationOnce((update: () => Promise<void>) => {
        void Promise.resolve(update()).then(() => (resolved = true))
        return { finished: new Promise<void>(() => undefined) }
      })
      await router.push('/list/3')
      await vi.advanceTimersByTimeAsync(1100)
      expect(resolved).toBe(true)
    } finally {
      vi.useRealTimers()
    }
  })
})
