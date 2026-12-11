import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useQueryChoice } from './useQueryChoice'

async function setup(path: string) {
  let choice!: ReturnType<typeof useQueryChoice<'all' | 'active' | 'inactive'>>
  const Host = defineComponent({
    setup() {
      choice = useQueryChoice('status', ['all', 'active', 'inactive'])
      return () => h('i')
    },
  })
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: Host }] })
  await router.push(path)
  mount(Host, { global: { plugins: [router] } })
  return { choice, router }
}

describe('useQueryChoice', () => {
  it('reads the choice from the URL and falls back to the first one on anything else', async () => {
    expect((await setup('/?status=active')).choice.value).toBe('active')
    expect((await setup('/')).choice.value).toBe('all')
    expect((await setup('/?status=nope')).choice.value).toBe('all')
  })

  it('writes the choice to the URL without touching the rest of the query', async () => {
    const { choice, router } = await setup('/?q=x')
    choice.value = 'inactive'
    await flushPromises()
    expect(router.currentRoute.value.query).toEqual({ q: 'x', status: 'inactive' })
    expect(choice.value).toBe('inactive')
  })

  it('keeps the default out of the URL', async () => {
    const { choice, router } = await setup('/?q=x&status=active')
    choice.value = 'all'
    await flushPromises()
    expect(router.currentRoute.value.query).toEqual({ q: 'x' })
  })
})
