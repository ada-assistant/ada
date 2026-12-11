import { createPinia, setActivePinia } from 'pinia'
import { nextTick, ref } from 'vue'
import { beforeEach, describe, expect, it } from 'vitest'
import { type Tier, useTiersStore } from '@/stores/tiers'
import { useModelChoice } from './useModelChoice'

const tier = (name: string, extra: Partial<Tier> = {}): Tier => ({ name, label: name, description: '', is_default: false, privacy: 'public', reasoning: null, vision: false, withheld_private_fact_count: 0, context_budget: null, ...extra })

describe('useModelChoice', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    const tiers = useTiersStore()
    tiers.tiers = [
      tier('fast', { is_default: true }),
      tier('expert', { reasoning: [{ name: 'off', label: 'Off', description: '', is_default: true }, { name: 'deep', label: 'Deep', description: '', is_default: false }] }),
    ]
    tiers.loaded = true
  })

  it('starts on the configured default tier with no mode', () => {
    const { tier: t, reasoning } = useModelChoice(() => ({ key: null }))
    expect(t.value).toBe('fast')
    expect(reasoning.value).toBeNull()
  })

  it("follows the conversation's own tier and mode, and re-reads them when the conversation changes", async () => {
    const source = ref<{ key: string | null; model?: string; reasoning?: string }>({ key: 'a', model: 'expert', reasoning: 'deep' })
    const { tier: t, reasoning } = useModelChoice(() => source.value)
    expect([t.value, reasoning.value]).toEqual(['expert', 'deep'])

    source.value = { key: 'b', model: 'fast' }
    await nextTick()
    expect([t.value, reasoning.value]).toEqual(['fast', null])
  })

  it('takes the mode flagged default, wherever it sits, when the conversation has none', () => {
    useTiersStore().tiers = [
      tier('expert', {
        reasoning: [
          { name: 'off', label: 'Off', description: '', is_default: false },
          { name: 'balanced', label: 'Balanced', description: '', is_default: true },
          { name: 'deep', label: 'Deep', description: '', is_default: false },
        ],
      }),
    ]
    const { reasoning } = useModelChoice(() => ({ key: 'a', model: 'expert' }))
    expect(reasoning.value).toBe('balanced')
  })

  it('takes the default mode of the tier when the conversation has none', () => {
    const { reasoning } = useModelChoice(() => ({ key: 'a', model: 'expert' }))
    expect(reasoning.value).toBe('off')
  })

  it('drops a mode the newly picked tier does not declare, keeps one it does', async () => {
    const { tier: t, reasoning } = useModelChoice(() => ({ key: 'a', model: 'expert', reasoning: 'deep' }))
    t.value = 'fast'
    await nextTick()
    expect(reasoning.value).toBeNull()

    t.value = 'expert'
    await nextTick()
    expect(reasoning.value).toBe('off')
  })
})
