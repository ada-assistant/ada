import { ref, watch } from 'vue'
import { defaultMode, useTiersStore } from '@/stores/tiers'

/**
 * The tier and reasoning mode a composer sends with: the conversation's own, else the user's default,
 * else the configured one. `source()` re-runs the initialisation when its `key` (the conversation) changes.
 */
export function useModelChoice(source: () => { key: string | null; model?: string | null; reasoning?: string | null }) {
  const tiers = useTiersStore()
  const tier = ref<string | null>(null)
  const reasoning = ref<string | null>(null)

  watch(
    () => [source().key, tiers.loaded] as const,
    () => {
      const { model, reasoning: own } = source()
      const resolved = tiers.resolve(model)
      tier.value = resolved?.name ?? null
      reasoning.value = own ?? defaultMode(resolved?.reasoning)?.name ?? null
    },
    { immediate: true },
  )
  watch(tier, (name, previous) => {
    // picking another tier drops a mode it does not declare
    if (previous === null) return
    const modes = tiers.byName(name)?.reasoning ?? []
    if (!modes.some((m) => m.name === reasoning.value)) reasoning.value = defaultMode(modes)?.name ?? null
  })

  return { tier, reasoning }
}
