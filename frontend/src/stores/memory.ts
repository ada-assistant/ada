import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { api, call } from '@/api/client'
import type { components } from '@/api/schema'
import { normalize } from '@/lib/text'

export type MemoryTheme = components['schemas']['MemoryThemeResource']
export type MemoryFact = components['schemas']['MemoryFactResource']
export type Privacy = components['schemas']['PrivacyLevel']
export type ArchivedFact = components['schemas']['MemoryArchiveResource']

export interface FactMatch {
  theme: MemoryTheme
  fact: MemoryFact
}

/** The catch-all theme ("Other") sorts last; the sort is stable, so everything else keeps the server's order. */
const catchAllLast = (list: MemoryTheme[]): MemoryTheme[] => [...list].sort((a, b) => Number(a.catch_all) - Number(b.catch_all))

const NEW_FOR_MS = 7 * 24 * 60 * 60 * 1000

export const isNew = (fact: MemoryFact): boolean => !!fact.learned_at && Date.now() - Date.parse(fact.learned_at) < NEW_FOR_MS

export type FactFilter = 'all' | 'private' | 'new'
export type Audience = Privacy

export const matchesFilter = (fact: MemoryFact, filter: FactFilter): boolean => filter === 'all' || (filter === 'private' ? fact.privacy === 'private' : isNew(fact))

const idPath = (id: number | null | undefined) => ({ params: { path: { id: String(id) } } })

export const useMemoryStore = defineStore('memory', () => {
  const themes = ref<MemoryTheme[]>([])
  const memoryPrivacy = ref<string>('private')
  const loaded = ref(false)

  async function load(): Promise<void> {
    const data = await call(api.GET('/api/web/memory'))
    themes.value = catchAllLast(data.themes)
    memoryPrivacy.value = data.memory_privacy
    loaded.value = true
  }

  const theme = (id: number | null | undefined): MemoryTheme | undefined => themes.value.find((t) => t.id === id)
  const privateCount = (list: readonly MemoryTheme[] = themes.value): number => list.reduce((n, t) => n + t.facts.filter((f) => f.privacy === 'private').length, 0)

  const newCount = (list: readonly MemoryTheme[] = themes.value): number => list.reduce((n, t) => n + t.facts.filter(isNew).length, 0)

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

  // how many times each theme was edited here: a re-read that started before an edit is out of date
  const edits = new Map<number | null | undefined, number>()
  const edited = (id: number | null | undefined) => edits.set(id, (edits.get(id) ?? 0) + 1)

  // the server drops the note as soon as the facts change and writes it again a minute later
  function markStale(id: number | null | undefined): void {
    const target = theme(id)
    if (!target) return
    edited(id)
    target.synthesis = null
    target.public_synthesis = null
    target.synthesis_stale = !target.catch_all && target.facts.length > 0
  }

  /** Reads the written notes again, and nothing else: the facts may be in the middle of an edit. */
  async function refreshNotes(): Promise<void> {
    if (!loaded.value) return
    const before = new Map(edits)
    const data = await call(api.GET('/api/web/memory'))
    for (const fresh of data.themes) {
      const target = theme(fresh.id)
      if (!target || before.get(fresh.id) !== edits.get(fresh.id)) continue
      const { summary, synthesis, public_synthesis, synthesis_stale, synthesis_updated_at } = fresh
      Object.assign(target, { summary, synthesis, public_synthesis, synthesis_stale, synthesis_updated_at })
    }
  }

  const replaceTheme = (next: MemoryTheme): void => {
    edited(next.id)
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
    markStale(themeId)
  }

  const factOf = (id: number | null | undefined): MemoryFact | undefined => themes.value.flatMap((t) => t.facts).find((f) => f.id === id)
  const themeOf = (factId: number) => themes.value.find((t) => t.facts.some((f) => f.id === factId))?.id

  async function updateFact(id: number, content: string): Promise<void> {
    const fact = factOf(id)
    if (!fact) return
    await optimistic(
      () => (fact.content = content),
      async () => Object.assign(fact, await call(api.PUT('/api/web/memory/facts/{id}', { ...idPath(id), body: { content } }))),
    )
    markStale(themeOf(id))
  }

  async function toggleFactPrivacy(id: number): Promise<void> {
    const fact = factOf(id)
    if (!fact) return
    const privacy: Privacy = fact.privacy === 'private' ? 'public' : 'private'
    await optimistic(
      () => (fact.privacy = privacy),
      () => call(api.PATCH('/api/web/memory/facts/{id}/privacy', { ...idPath(id), body: { privacy } })),
    )
    markStale(themeOf(id))
  }

  async function deleteFact(id: number): Promise<void> {
    const themeId = themeOf(id)
    await optimistic(
      () => (themes.value = themes.value.map((t) => ({ ...t, facts: t.facts.filter((f) => f.id !== id) }))),
      () => call(api.DELETE('/api/web/memory/facts/{id}', idPath(id))),
    )
    markStale(themeId)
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
    memoryPrivacy,
    loaded,
    count: computed(() => themes.value.length),
    load,
    refreshNotes,
    theme,
    privateCount,
    newCount,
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
