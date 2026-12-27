import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeAll, beforeEach, describe, expect, it } from 'vitest'
import { setLocale } from '@/composables/useTrans'
import type { FactFilter, MemoryTheme } from '@/stores/memory'
import ThemePanel from './ThemePanel.vue'

const theme = (facts: MemoryTheme['facts'], extra: Partial<MemoryTheme> = {}): MemoryTheme => ({
  id: 1,
  name: 'Work',
  summary: null,
  updated_at: null,
  catch_all: false,
  facts,
  archived_count: 0,
  synthesis: null,
  public_synthesis: null,
  synthesis_stale: false,
  synthesis_updated_at: null,
  public_summary: null,
  ...extra,
})
const publicFact = { id: 10, content: 'Builds Symfony apps', privacy: 'public', derived: false, learned_at: null } as const

// the menu's panel only renders once opened: a pass-through keeps its items reachable
const menuStubs = { CardMenu: { template: '<div><slot /></div>' }, MenuItem: { emits: ['click'], template: '<button @click="$emit(\'click\')"><slot /></button>' } }

const panel = (facts: MemoryTheme['facts'], filter: FactFilter = 'all', extra: Partial<MemoryTheme> = {}) => mount(ThemePanel, { props: { theme: theme(facts, extra), filter }, global: { stubs: { FactRow: true, ArchiveList: true, ...menuStubs } } })
const rows = (w: ReturnType<typeof panel>) => w.findAllComponents({ name: 'FactRow' }).map((row) => row.props('fact').content)
const secret = { id: 11, content: 'Café lover', privacy: 'private', derived: false, learned_at: null } as const

describe('ThemePanel', () => {
  beforeAll(() => setLocale('en'))
  beforeEach(() => setActivePinia(createPinia()))

  it('says a filter leaves nothing only when one is on', () => {
    expect(panel([publicFact], 'private').text()).toContain('No private fact in this theme.')
    expect(panel([publicFact], 'new').text()).toContain('No new fact in this theme.')
    expect(panel([publicFact]).text()).not.toContain('No private fact')
    expect(panel([], 'all').text()).not.toContain('No new fact')
  })

  it('lists the facts unfolded whatever was written about them, last learned first', () => {
    const facts = [
      { ...publicFact, learned_at: '2026-01-01T00:00:00+00:00' },
      { ...secret, learned_at: '2026-02-01T00:00:00+00:00' },
    ]
    const w = panel(facts, 'all', { synthesis: 'A note.' })

    expect(rows(w)).toEqual(['Café lover', 'Builds Symfony apps'])
    expect(w.text()).toContain('Facts (2)')
    expect(w.find('button[aria-expanded]').exists()).toBe(false)
  })

  it('keeps only the facts the filter asks for, without an add row', () => {
    const fresh = { ...secret, learned_at: new Date().toISOString() }

    expect(rows(panel([publicFact, secret], 'private'))).toEqual(['Café lover'])
    expect(rows(panel([publicFact, fresh], 'new'))).toEqual(['Café lover'])
    expect(panel([publicFact], 'new').find('form').exists()).toBe(false)
    expect(panel([publicFact, fresh]).text()).toContain('1 new')
  })

  it('shows the date of the last change', () => {
    const text = panel([publicFact], 'all', { updated_at: '2026-11-05T10:00:00+00:00' }).text()

    expect(text).toContain('Updated')
    expect(text).toContain('2026')
  })

  it('explains the catch-all theme instead of summarising it, and summarises no empty theme', () => {
    const text = panel([publicFact], 'all', { catch_all: true, summary: 'ignored' }).text()

    expect(text).toContain('Facts waiting here move into a theme of their own')
    expect(text).not.toContain('ignored')
    expect(panel([publicFact], 'all', { catch_all: true }).findComponent({ name: 'ThemeSummary' }).exists()).toBe(false)
    expect(panel([]).findComponent({ name: 'ThemeSummary' }).exists()).toBe(false)
    expect(panel([publicFact]).findComponent({ name: 'ThemeSummary' }).exists()).toBe(true)
  })

  describe('the recent merges', () => {
    it('is offered only when something was merged away, and opens the list in place of the facts', async () => {
      expect(panel([publicFact]).text()).not.toContain('Recent merge')

      const w = panel([publicFact], 'all', { archived_count: 2 })
      expect(w.text()).toContain('Recent merges (2)')

      const open = w.findAll('button').find((b) => b.text().includes('Recent merges'))
      await open?.trigger('click')

      expect(w.findComponent({ name: 'ArchiveList' }).exists()).toBe(true)
      expect(w.findAllComponents({ name: 'FactRow' })).toHaveLength(0)

      await w.findAll('button').find((b) => b.text().includes('Back to the facts'))?.trigger('click')

      expect(w.findComponent({ name: 'ArchiveList' }).exists()).toBe(false)
      expect(w.findAllComponents({ name: 'FactRow' })).toHaveLength(1)
    })
  })
})
