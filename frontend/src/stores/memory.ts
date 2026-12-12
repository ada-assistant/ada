import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { api, call } from '@/api/client'
import type { components } from '@/api/schema'
import { normalize } from '@/lib/text'

export type MemoryTheme = components['schemas']['MemoryThemeResource']
export type MemoryFact = components['schemas']['MemoryFactResource']
export type Privacy = components['schemas']['PrivacyLevel']
export type Topic = components['schemas']['OnboardingTopicResource']
export type ArchivedFact = components['schemas']['MemoryArchiveResource']

export interface FactMatch {
  theme: MemoryTheme
  fact: MemoryFact
}

/** The catch-all theme ("Other") sorts last; the sort is stable, so everything else keeps the server's order. */
const catchAllLast = (list: MemoryTheme[]): MemoryTheme[] => [...list].sort((a, b) => Number(a.catch_all) - Number(b.catch_all))

const idPath = (id: number | null | undefined) => ({ params: { path: { id: String(id) } } })

export const useMemoryStore = defineStore('memory', () => {
  const themes = ref<MemoryTheme[]>([])
  const topics = ref<Topic[]>([])
  const utilityPrivacy = ref<string>('private')
  const loaded = ref(false)

  async function load(): Promise<void> {
    const data = await call(api.GET('/api/web/memory'))
    themes.value = catchAllLast(data.themes)
    topics.value = data.topics
    utilityPrivacy.value = data.utility_privacy
    loaded.value = true
  }

  const theme = (id: number | null | undefined): MemoryTheme | undefined => themes.value.find((t) => t.id === id)
  const privateCount = (list: readonly MemoryTheme[] = themes.value): number => list.reduce((n, t) => n + t.facts.filter((f) => f.privacy === 'private').length, 0)

  /** Facts whose text or theme name contains the query, all themes together. */
  function search(query: string): FactMatch[] {
    const needle = normalize(query.trim())
    if (needle === '') return []
    return themes.value.flatMap((t) => t.facts.filter((f) => normalize(f.content).includes(needle) || normalize(t.name).includes(needle)).map((fact) => ({ theme: t, fact })))
  }

  /** Applies `change` right away and puts the previous state back if `request` fails. */
  async function optimistic<T>(change: () => void, request: () => Promise<T>): Promise<T> {
    const snapshot = JSON.stringify(themes.value)
    change()
    try {
      return await request()
    } catch (e) {
      themes.value = JSON.parse(snapshot)
      throw e
    }
  }

  const replaceTheme = (next: MemoryTheme): void => {
    themes.value = themes.value.map((t) => (t.id === next.id ? next : t))
  }

  async function createTheme(name: string, content: string): Promise<MemoryTheme> {
    const created = await call(api.POST('/api/web/memory/themes', { body: { name, content } }))
    themes.value = catchAllLast([...themes.value, created])
    return created
  }

  async function renameTheme(id: number, name: string): Promise<void> {
    const target = theme(id)
    if (!target) return
    await optimistic(
      () => (target.name = name),
      async () => replaceTheme(await call(api.PATCH('/api/web/memory/themes/{id}', { ...idPath(id), body: { name } }))),
    )
  }

  async function setThemePrivacy(id: number, privacy: Privacy): Promise<void> {
    const target = theme(id)
    if (!target) return
    await optimistic(
      () => target.facts.forEach((f) => (f.privacy = privacy)),
      async () => replaceTheme(await call(api.POST('/api/web/memory/themes/{id}/privacy', { ...idPath(id), body: { privacy } }))),
    )
  }

  async function deleteTheme(id: number): Promise<void> {
    await optimistic(
      () => (themes.value = themes.value.filter((t) => t.id !== id)),
      () => call(api.DELETE('/api/web/memory/themes/{id}', idPath(id))),
    )
  }

  /** A new fact is private unless told otherwise; not optimistic, it needs the id the server gives it. */
  async function addFact(themeId: number, content: string, privacy: Privacy = 'private'): Promise<void> {
    const target = theme(themeId)
    if (!target) return
    const fact = await call(api.POST('/api/web/memory/themes/{id}/facts', { ...idPath(themeId), body: { content, privacy } }))
    target.facts.push(fact)
  }

  const factOf = (id: number | null | undefined): MemoryFact | undefined => themes.value.flatMap((t) => t.facts).find((f) => f.id === id)

  async function updateFact(id: number, content: string): Promise<void> {
    const fact = factOf(id)
    if (!fact) return
    await optimistic(
      () => (fact.content = content),
      async () => Object.assign(fact, await call(api.PUT('/api/web/memory/facts/{id}', { ...idPath(id), body: { content } }))),
    )
  }

  async function toggleFactPrivacy(id: number): Promise<void> {
    const fact = factOf(id)
    if (!fact) return
    const privacy: Privacy = fact.privacy === 'private' ? 'public' : 'private'
    await optimistic(
      () => (fact.privacy = privacy),
      () => call(api.PATCH('/api/web/memory/facts/{id}/privacy', { ...idPath(id), body: { privacy } })),
    )
  }

  async function deleteFact(id: number): Promise<void> {
    await optimistic(
      () => (themes.value = themes.value.map((t) => ({ ...t, facts: t.facts.filter((f) => f.id !== id) }))),
      () => call(api.DELETE('/api/web/memory/facts/{id}', idPath(id))),
    )
  }

  /** What the memory pass merged away from a theme, newest first. */
  async function loadArchive(themeId: number): Promise<ArchivedFact[]> {
    return (await call(api.GET('/api/web/memory/themes/{id}/archive', idPath(themeId)))).archive
  }

  /** Puts a merged-away fact back; it may land in another theme (the catch-all) when its own is gone. */
  async function restore(archiveId: number, fromThemeId: number): Promise<MemoryTheme> {
    const restored = await call(api.POST('/api/web/memory/archive/{id}/restore', idPath(archiveId)))
    if (theme(restored.id)) replaceTheme(restored)
    else themes.value = catchAllLast([...themes.value, restored])
    const source = theme(fromThemeId)
    if (source && source.id !== restored.id) source.archived_count = Math.max(0, source.archived_count - 1)
    return restored
  }

  return {
    themes,
    topics,
    utilityPrivacy,
    loaded,
    count: computed(() => themes.value.length),
    load,
    theme,
    privateCount,
    search,
    createTheme,
    renameTheme,
    setThemePrivacy,
    deleteTheme,
    addFact,
    updateFact,
    toggleFactPrivacy,
    deleteFact,
    loadArchive,
    restore,
  }
})
