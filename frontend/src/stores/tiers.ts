import { defineStore } from 'pinia'
import { ref } from 'vue'
import { api, call } from '@/api/client'
import type { components } from '@/api/schema'
import { useAuthStore } from './auth'

export type Tier = components['schemas']['TierResource']
export type ReasoningMode = NonNullable<Tier['reasoning']>[number]

/** The mode a model flags as its default, else the first declared. */
export const defaultMode = (modes: readonly ReasoningMode[] | null | undefined): ReasoningMode | undefined => modes?.find((m) => m.is_default) ?? modes?.[0]

export const useTiersStore = defineStore('tiers', () => {
  const tiers = ref<Tier[]>([])
  const loaded = ref(false)

  async function load(): Promise<void> {
    if (loaded.value) return
    tiers.value = (await call(api.GET('/api/web/tiers'))).tiers
    loaded.value = true
  }

  const byName = (name: string | null | undefined): Tier | undefined => tiers.value.find((t) => t.name === name)

  /** The tier a new message goes to: the conversation's, else the user's default, else the configured default. */
  function resolve(preferred?: string | null): Tier | undefined {
    const auth = useAuthStore()
    return byName(preferred) ?? byName(auth.session?.user.default_tier) ?? tiers.value.find((t) => t.is_default) ?? tiers.value[0]
  }

  return { tiers, loaded, load, byName, resolve }
})
