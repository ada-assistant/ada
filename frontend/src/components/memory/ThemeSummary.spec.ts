import { mount } from '@vue/test-utils'
import { beforeAll, describe, expect, it } from 'vitest'
import { setLocale } from '@/composables/useTrans'
import type { Audience, MemoryTheme } from '@/stores/memory'
import ThemeSummary from './ThemeSummary.vue'

const theme = (extra: Partial<MemoryTheme> = {}): MemoryTheme => ({
  id: 1,
  name: 'Work',
  summary: 'Private index.',
  public_summary: 'Public index.',
  updated_at: null,
  catch_all: false,
  facts: [{ id: 10, content: 'Builds apps', privacy: 'public', derived: false, learned_at: null }],
  archived_count: 0,
  synthesis: 'Private note.',
  public_synthesis: 'Public note.',
  synthesis_stale: false,
  synthesis_updated_at: '2026-11-05T10:00:00+00:00',
  ...extra,
})

const block = (audience: Audience, extra: Partial<MemoryTheme> = {}) => mount(ThemeSummary, { props: { theme: theme(extra), audience } })

describe('ThemeSummary', () => {
  beforeAll(() => setLocale('en'))

  it('says when each text is read, in the version of the chosen audience', () => {
    const text = block('private').text()
    expect(text).toContain('At the start of a new conversation')
    expect(text).toContain('Private index.')
    expect(text).toContain('When Ada opens this theme')
    expect(text).toContain('Private note.')
    expect(text).toContain('Written')
    expect(text).not.toContain('Public note.')

    expect(block('public').text()).toContain('Public index.')
    expect(block('public').text()).toContain('Public note.')
    expect(block('public').text()).not.toContain('Private note.')
  })

  it('asks its owner for the other audience', async () => {
    const w = block('private')
    await w.findAll('button').find((b) => b.text() === 'Public models')!.trigger('click')

    expect(w.emitted('update:audience')).toEqual([['public']])
  })

  it('announces no note for a theme whose lone fact is its own summary', () => {
    const text = block('private', { synthesis: null }).text()
    expect(text).toContain('Private index.')
    expect(text).not.toContain('When Ada opens this theme')
    expect(text).not.toContain('Summary pending')
  })

  it('says the note is being rewritten instead of showing a stale one', () => {
    const text = block('private', { synthesis: null, synthesis_stale: true }).text()
    expect(text).toContain('Being rewritten')
    expect(text).toContain('Private index.')
  })

  it('says the summary is pending while nothing is written', () => {
    expect(block('private', { summary: null, synthesis: null }).text()).toContain('Summary pending')
  })

  it('says public models get nothing from a theme of private facts', () => {
    const text = block('public', { facts: [{ id: 11, content: 'Secret', privacy: 'private', derived: false, learned_at: null }] }).text()
    expect(text).toContain('Nothing is sent to public models')
    expect(text).not.toContain('Public index.')
  })
})
