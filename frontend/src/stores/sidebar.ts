import { defineStore } from 'pinia'
import { ref } from 'vue'
import { api, call } from '@/api/client'
import type { components } from '@/api/schema'
import type { MercureEvent } from '@/lib/events'
import { useInboxStore } from './inbox'

export type ConversationSummary = components['schemas']['ConversationSummaryResource']
type ProjectSummary = components['schemas']['ProjectSummaryResource']

// the sidebar keeps the latest ones only: the rest is the listing's
const RECENTS = 15

export const useSidebarStore = defineStore('sidebar', () => {
  const favorites = ref<ConversationSummary[]>([])
  const recents = ref<ConversationSummary[]>([])
  const projects = ref<ProjectSummary[]>([])
  const hasMore = ref(false)
  const unreadTotal = ref(0)
  const loaded = ref(false)

  async function load(): Promise<void> {
    const [list, projectList] = await Promise.all([
      call(api.GET('/api/web/conversations', { params: { query: { offset: 0, limit: RECENTS } } })),
      call(api.GET('/api/web/projects')),
    ])
    favorites.value = list.favorites
    recents.value = list.recents
    hasMore.value = list.has_more
    unreadTotal.value = list.unread_total
    useInboxStore().setBadge(list.badge)
    projects.value = projectList.projects
    loaded.value = true
  }

  const all = () => [...favorites.value, ...recents.value]

  function apply(event: MercureEvent): void {
    if (event.type === 'conversation_updated') {
      const known = all().find((c) => c.id === event.id)
      if (event.archived) {
        // archived conversations live in the listing only
        drop(event.id)
      } else if (known) {
        known.title = event.title
        known.title_pending = false
        if (event.favorite !== undefined && event.favorite !== known.favorite) void load()
      } else {
        // a conversation we have never listed (first message of a new one): fetch the head
        void load()
      }
    } else if (event.type === 'conversation_activity') {
      unreadTotal.value = event.unread_total
      const known = all().find((c) => c.id === event.id)
      if (known) known.unread = event.unread
      else void load()
    } else if (event.type === 'conversation_turn') {
      const known = all().find((c) => c.id === event.id)
      if (known) known.responding = event.running
    } else if (event.type === 'conversation_removed') {
      drop(event.id)
    }
  }

  function drop(id: number): void {
    favorites.value = favorites.value.filter((c) => c.id !== id)
    recents.value = recents.value.filter((c) => c.id !== id)
  }

  async function rename(uuid: string, title: string): Promise<void> {
    const updated = await call(api.PATCH('/api/web/conversations/{uuid}', { params: { path: { uuid } }, body: { title } as never }))
    const known = all().find((c) => c.uuid === uuid)
    if (known) known.title = updated.title
  }

  async function setFavorite(uuid: string, favorite: boolean): Promise<void> {
    await call(api.PATCH('/api/web/conversations/{uuid}', { params: { path: { uuid } }, body: { favorite } as never }))
    await load()
  }

  async function moveToProject(uuid: string, projectId: number | null): Promise<void> {
    await call(api.PATCH('/api/web/conversations/{uuid}', { params: { path: { uuid } }, body: { project_id: projectId } as never }))
    await load()
  }

  async function setArchived(uuid: string, archived: boolean): Promise<void> {
    await call(api.PATCH('/api/web/conversations/{uuid}', { params: { path: { uuid } }, body: { archived } as never }))
    await load()
  }

  async function remove(uuid: string): Promise<void> {
    await call(api.DELETE('/api/web/conversations/{uuid}', { params: { path: { uuid } } }))
    await load()
  }

  return { favorites, recents, projects, hasMore, unreadTotal, loaded, load, apply, rename, setFavorite, moveToProject, setArchived, remove }
})
