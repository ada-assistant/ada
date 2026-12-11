import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeAll, beforeEach, describe, expect, it } from 'vitest'
import { setLocale } from '@/composables/useTrans'
import type { MemoryTheme } from '@/stores/memory'
import ThemePanel from './ThemePanel.vue'

const theme = (facts: MemoryTheme['facts'], extra: Partial<MemoryTheme> = {}): MemoryTheme => ({ id: 1, name: 'Work', summary: null, updated_at: null, catch_all: false, facts, ...extra })
const publicFact = { id: 10, content: 'Builds Symfony apps', privacy: 'public' } as const

const panel = (facts: MemoryTheme['facts'], onlyPrivate: boolean, extra: Partial<MemoryTheme> = {}) => mount(ThemePanel, { props: { theme: theme(facts, extra), onlyPrivate }, global: { stubs: { FactRow: true } } })

describe('ThemePanel', () => {
  beforeAll(() => setLocale('en'))
  beforeEach(() => setActivePinia(createPinia()))

  it('says there is no private fact only when the filter asks for them', () => {
    expect(panel([publicFact], true).text()).toContain('No private fact in this theme.')
    expect(panel([publicFact], false).text()).not.toContain('No private fact in this theme.')
  })

  it('stays silent on an empty theme without the filter', () => {
    expect(panel([], false).text()).not.toContain('No private fact in this theme.')
  })

  it('shows the summary and the date of the last change', () => {
    const text = panel([publicFact], false, { summary: 'Builds Symfony apps for a living.', updated_at: '2026-11-05T10:00:00+00:00' }).text()
    expect(text).toContain('Builds Symfony apps for a living.')
    expect(text).toContain('Updated')
    expect(text).toContain('2026')
  })

  it('says the summary is pending while it is not written', () => {
    expect(panel([publicFact], false).text()).toContain('Summary pending')
    expect(panel([], false).text()).not.toContain('Summary pending')
  })

  it('explains the catch-all theme instead of summarising it', () => {
    const text = panel([publicFact], false, { catch_all: true, summary: 'ignored' }).text()
    expect(text).toContain('Facts waiting here move into a theme of their own')
    expect(text).not.toContain('ignored')
  })
})
