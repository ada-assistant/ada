import { mount } from '@vue/test-utils'
import { beforeAll, describe, expect, it } from 'vitest'
import { setLocale } from '@/composables/useTrans'
import FactRow from './FactRow.vue'

const row = (derived: boolean) => mount(FactRow, { props: { fact: { id: 1, content: 'Semble faire de la course à pied une habitude', privacy: 'private', derived, learned_at: null } }, global: { stubs: { CardMenu: true, PrivacyBadge: true } } })

describe('FactRow', () => {
  beforeAll(() => setLocale('en'))

  it('marks a fact the memory inferred instead of the user saying it', () => {
    expect(row(true).text()).toContain('Inferred')
    expect(row(true).find('[title]').attributes('title')).toContain('rather than said by you')
  })

  it('flags a fact learned during the last seven days', () => {
    const learned = (days: number) => mount(FactRow, { props: { fact: { id: 1, content: 'Runs', privacy: 'public', derived: false, learned_at: new Date(Date.now() - days * 86_400_000).toISOString() } }, global: { stubs: { CardMenu: true, PrivacyBadge: true } } }).text()

    expect(learned(6)).toContain('New')
    expect(learned(8)).not.toContain('New')
    expect(row(false).text()).not.toContain('New')
  })

  it('says nothing about a fact the user stated', () => {
    expect(row(false).text()).not.toContain('Inferred')
    expect(row(false).text()).toContain('Semble faire de la course à pied')
  })
})
