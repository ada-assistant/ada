import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import ArtifactCard from './ArtifactCard.vue'

vi.mock('@/composables/useTrans', () => ({ useTrans: () => ({ t: (key: string, params?: Record<string, unknown>) => (params ? `${key} ${JSON.stringify(params)}` : key) }) }))

const render = (active = false) =>
  mount(ArtifactCard, { props: { artifact: { id: 'a-1', version: 3, type: 'html', title: 'Budget' }, active }, global: { stubs: { Icon: true } } })

describe('ArtifactCard', () => {
  it('names the artifact, its type and its version, and asks to open it', async () => {
    const w = render()

    expect(w.text()).toContain('Budget')
    expect(w.text()).toContain('artifact.type.html')
    expect(w.text()).toContain('artifact.version {"number":3}')
    await w.trigger('click')
    expect(w.emitted('open')).toEqual([['a-1']])
  })

  it('says when it is the one open in the panel', () => {
    expect(render(true).attributes('aria-pressed')).toBe('true')
    expect(render().attributes('aria-pressed')).toBe('false')
  })
})
