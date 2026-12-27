import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeAll, beforeEach, describe, expect, it } from 'vitest'
import { setLocale } from '@/composables/useTrans'
import type { MemoryTheme } from '@/stores/memory'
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
  ...extra,
})
const publicFact = { id: 10, content: 'Builds Symfony apps', privacy: 'public', derived: false } as const

// the menu's panel only renders once opened: a pass-through keeps its items reachable
const menuStubs = { CardMenu: { template: '<div><slot /></div>' }, MenuItem: { emits: ['click'], template: '<button @click="$emit(\'click\')"><slot /></button>' } }

const panel = (facts: MemoryTheme['facts'], onlyPrivate: boolean, extra: Partial<MemoryTheme> = {}) => mount(ThemePanel, { props: { theme: theme(facts, extra), onlyPrivate }, global: { stubs: { FactRow: true, ArchiveList: true, ...menuStubs } } })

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

  describe('the written note', () => {
    const note = { synthesis: 'Builds Symfony apps and has done so since 2019.', synthesis_updated_at: '2026-11-05T10:00:00+00:00' }

    it('puts the note first and folds the facts under a toggle with their count', async () => {
      const w = panel([publicFact], false, note)

      expect(w.text()).toContain('Builds Symfony apps and has done so since 2019.')
      expect(w.text()).toContain('Written')
      expect(w.text()).toContain('Facts (1)')
      expect(w.findAllComponents({ name: 'FactRow' })).toHaveLength(0)

      await w.find('button[aria-expanded]').trigger('click')

      expect(w.find('button[aria-expanded]').attributes('aria-expanded')).toBe('true')
      expect(w.findAllComponents({ name: 'FactRow' })).toHaveLength(1)
    })

    it('keeps the facts open when the note arrives', async () => {
      const w = panel([publicFact], false, { synthesis_stale: true })

      await w.setProps({ theme: theme([publicFact], note) })

      expect(w.text()).toContain(note.synthesis)
      expect(w.findAllComponents({ name: 'FactRow' })).toHaveLength(1)
    })

    it('leaves the facts folded when they were folded on purpose', async () => {
      const w = panel([publicFact], false, note)
      await w.find('button[aria-expanded]').trigger('click')
      await w.find('button[aria-expanded]').trigger('click')

      await w.setProps({ theme: theme([publicFact]) })
      await w.setProps({ theme: theme([publicFact], note) })

      expect(w.findAllComponents({ name: 'FactRow' })).toHaveLength(0)
    })

    it('opens the facts from the start when there is no note, and offers no toggle', () => {
      const w = panel([publicFact], false)

      expect(w.findAllComponents({ name: 'FactRow' })).toHaveLength(1)
      expect(w.find('button[aria-expanded]').exists()).toBe(false)
    })

    it('opens the facts when the filter asks for the private ones, which a note does not list', () => {
      const w = panel([{ id: 11, content: 'Café lover', privacy: 'private', derived: false }], true, note)

      expect(w.findAllComponents({ name: 'FactRow' })).toHaveLength(1)
    })

    it('says the note is being rewritten while the facts are listed, instead of showing a stale one', () => {
      const w = panel([publicFact], false, { synthesis_stale: true, summary: 'Builds apps.' })

      expect(w.text()).toContain('The note is being rewritten')
      expect(w.text()).toContain('Builds apps.')
      expect(w.findAllComponents({ name: 'FactRow' })).toHaveLength(1)
    })

    it('shows what a public model reads only when it differs from the note', () => {
      expect(panel([publicFact], false, { ...note, public_synthesis: 'Builds apps.' }).text()).toContain('Read by public models: Builds apps.')
      expect(panel([publicFact], false, { ...note, public_synthesis: note.synthesis }).text()).not.toContain('Read by public models')
      expect(panel([publicFact], false, note).text()).not.toContain('Read by public models')
    })

    it('never writes a note for the catch-all, whatever the theme carries', () => {
      const w = panel([publicFact], false, { ...note, catch_all: true })

      expect(w.text()).not.toContain('Builds Symfony apps and has done so since 2019.')
      expect(w.find('button[aria-expanded]').exists()).toBe(false)
    })
  })

  describe('the recent merges', () => {
    it('is offered only when something was merged away, and opens the list in place of the facts', async () => {
      expect(panel([publicFact], false).text()).not.toContain('Recent merge')

      const w = panel([publicFact], false, { archived_count: 2 })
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
