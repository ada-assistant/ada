<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, ApiError, call } from '@/api/client'
import RenameDialog from '@/components/chat/RenameDialog.vue'
import ConversationMenu from '@/components/sidebar/ConversationMenu.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Icon from '@/components/ui/Icon.vue'
import ItemList from '@/components/ui/ItemList.vue'
import ItemRow from '@/components/ui/ItemRow.vue'
import ListingHeader from '@/components/ui/ListingHeader.vue'
import ListingSearch from '@/components/ui/ListingSearch.vue'
import Menu from '@/components/ui/Menu.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import MenuSeparator from '@/components/ui/menu/MenuSeparator.vue'
import MenuTrigger from '@/components/ui/menu/MenuTrigger.vue'
import PageBody from '@/components/ui/PageBody.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import Tabs from '@/components/ui/Tabs.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import { confirm } from '@/composables/useConfirm'
import { guarded } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { surfaceIcon } from '@/lib/conversationSurface'
import { log } from '@/lib/log'
import { keepScroll } from '@/lib/pageScroll'
import { timeAgo } from '@/lib/timeAgo'
import { type ConversationSummary, useSidebarStore } from '@/stores/sidebar'
import { useToastStore } from '@/stores/toasts'

type BulkAction = 'archive' | 'unarchive' | 'delete' | 'move'

const PAGE_SIZE = 30
// what one bulk request carries, and one page of the API
const MAX_BATCH = 100
const SEARCH_DEBOUNCE_MS = 200
const DONE: Record<BulkAction, string> = {
  archive: 'conversation.bulk.done.archive',
  unarchive: 'conversation.bulk.done.unarchive',
  delete: 'conversation.bulk.done.delete',
  move: 'conversation.bulk.done.move',
}

const { t } = useTrans()
const route = useRoute()
const router = useRouter()
const sidebar = useSidebarStore()
const toasts = useToastStore()

const archived = computed(() => route.query.tab === 'archived')
const query = ref('')
const rows = ref<ConversationSummary[]>([])
const total = ref<number | null>(null)
const hasMore = ref(false)
const loading = ref(true)
const loadingMore = ref(false)
const error = ref<ApiError | null>(null)
// the checkboxes only exist while a selection is under way
const selecting = ref(false)
const selected = ref(new Set<string>())
const busy = ref(false)
const renaming = ref<ConversationSummary | null>(null)
const renameOpen = ref(false)

let pending: AbortController | null = null
let debounce: ReturnType<typeof setTimeout> | undefined

const page = (offset: number, limit: number, signal?: AbortSignal) =>
  call(api.GET('/api/web/conversations/all', { params: { query: { q: query.value.trim(), archived: archived.value, offset, limit } }, signal }))

// replaces the list, keeping as many rows as were on screen so an action does not fold it back to one page
async function load(): Promise<void> {
  pending?.abort()
  const controller = new AbortController()
  pending = controller
  try {
    const result = await page(0, Math.min(MAX_BATCH, Math.max(PAGE_SIZE, rows.value.length)), controller.signal)
    rows.value = result.items
    total.value = result.total
    hasMore.value = result.has_more
    error.value = null
    const visible = new Set(result.items.map((c) => c.uuid))
    selected.value = new Set([...selected.value].filter((uuid) => visible.has(uuid)))
  } catch (e) {
    // an aborted request is the normal outcome of typing another character
    if ((e as Error).name === 'AbortError') return
    if (!(e instanceof ApiError)) throw e
    error.value = e
  } finally {
    if (pending === controller) loading.value = false
  }
}

async function loadMore(): Promise<void> {
  // the scroll sentinel and the button can both ask: one page at a time
  if (loadingMore.value || !hasMore.value) return
  loadingMore.value = true
  const controller = pending
  try {
    const result = await page(rows.value.length, PAGE_SIZE)
    // a search or a tab change started meanwhile: this page belongs to a list that is gone
    if (pending !== controller) return
    const known = new Set(rows.value.map((c) => c.uuid))
    rows.value.push(...result.items.filter((c) => !known.has(c.uuid)))
    total.value = result.total
    hasMore.value = result.has_more
  } catch (e) {
    log.warn('Loading more conversations failed', {}, e)
  } finally {
    loadingMore.value = false
  }
}

function retry(): void {
  loading.value = true
  void load()
}

const tabs = computed(() => [
  { value: 'active' as const, label: t('conversation.listing.tab_active') },
  { value: 'archived' as const, label: t('conversation.listing.tab_archived') },
])

function setTab(next: boolean): void {
  if (next === archived.value) return
  keepScroll()
  void router.replace({ query: next ? { tab: 'archived' } : {} })
}

watch(archived, () => {
  rows.value = []
  total.value = null
  selected.value = new Set()
  loading.value = true
  void load()
})
watch(query, () => {
  clearTimeout(debounce)
  debounce = setTimeout(() => void load(), SEARCH_DEBOUNCE_MS)
})
onMounted(load)
onBeforeUnmount(() => {
  clearTimeout(debounce)
  pending?.abort()
})

const sentinel = useTemplateRef<HTMLElement>('sentinel')
// re-created with every page (see its :key): an observer only reports a change
watch(sentinel, (el, _previous, onCleanup) => {
  if (!el || typeof IntersectionObserver === 'undefined') return
  const observer = new IntersectionObserver((entries) => {
    if (entries.some((entry) => entry.isIntersecting)) void loadMore()
  })
  observer.observe(el)
  onCleanup(() => observer.disconnect())
})

const selectable = computed(() => rows.value.slice(0, MAX_BATCH).map((c) => c.uuid))
const allSelected = computed(() => selectable.value.length > 0 && selectable.value.every((uuid) => selected.value.has(uuid)))
// a scheduled channel belongs to its task: moving only makes sense when a chat is ticked
const movable = computed(() => rows.value.some((c) => selected.value.has(c.uuid) && !c.scheduled))

function toggle(uuid: string): void {
  const next = new Set(selected.value)
  if (!next.delete(uuid) && next.size < MAX_BATCH) next.add(uuid)
  selected.value = next
}

function stopSelecting(): void {
  selecting.value = false
  selected.value = new Set()
}

// a row taps like a checkbox while selecting, instead of opening the conversation: it runs in the capture phase, before the
// link's own handler, which skips a prevented click. The checkbox's label does its own toggling
function onRowClick(event: MouseEvent, uuid: string): void {
  if (!selecting.value || (event.target as Element).closest('label')) return
  event.preventDefault()
  toggle(uuid)
}

watch(archived, stopSelecting)

function toggleAll(): void {
  selected.value = new Set(allSelected.value ? [] : selectable.value)
}

async function bulk(action: BulkAction, projectId: number | null = null): Promise<void> {
  if (busy.value || selected.value.size === 0) return
  const uuids = [...selected.value]
  if (action === 'delete' && !(await confirm(t('conversation.bulk.delete_confirm', { count: uuids.length })))) return

  busy.value = true
  let done = 0
  const ok = await guarded(async () => {
    // project_id is only read by a move
    done = (await call(api.POST('/api/web/conversations/bulk', { body: { action, uuids, project_id: projectId } }))).done.length
  })
  busy.value = false
  if (!ok) return

  toasts.success(t(DONE[action], { count: done }))
  stopSelecting()
  await Promise.all([load(), sidebar.load()])
}

function startRename(conversation: ConversationSummary): void {
  renaming.value = conversation
  renameOpen.value = true
}

async function rename(title: string): Promise<void> {
  const target = renaming.value
  if (!target) return
  if (await guarded(() => sidebar.rename(target.uuid, title))) target.title = title
}

const iconOf = (c: ConversationSummary): string => (c.scheduled ? 'lucide:calendar-clock' : surfaceIcon(c.surface))
const titleOf = (c: ConversationSummary): string => c.title || t('sidebar.conversation.default_title')
</script>

<template>
  <PageHeader :title="t('conversation.listing.heading')" title-on-scroll />
  <PageBody width="wide">
    <ListingHeader :title="t('conversation.listing.heading')">
      <template #tabs><Tabs :model-value="archived ? 'archived' : 'active'" :label="t('common.filter')" :options="tabs" @update:model-value="setTab($event === 'archived')" /></template>
      <template #tools>
        <ListingSearch v-model="query" :placeholder="t('conversation.listing.search')" />
        <Button v-if="rows.length > 0 && !selecting" variant="ghost" size="icon" :aria-label="t('conversation.bulk.start')" :title="t('conversation.bulk.start')" data-bulk-start @click="selecting = true">
          <Icon name="lucide:list-checks" class="h-[18px] w-[18px]" />
        </Button>
      </template>
      <template #action>
        <!-- the full label leaves the tab menu no room on a narrow phone -->
        <Button :as="RouterLink" :to="{ name: 'new' }" :aria-label="t('sidebar.new_conversation')">
          <Icon name="lucide:plus" class="max-sm:hidden" />
          <span class="sm:hidden">{{ t('conversation.listing.new') }}</span>
          <span class="max-sm:hidden">{{ t('sidebar.new_conversation') }}</span>
        </Button>
      </template>
    </ListingHeader>

    <RowListSkeleton v-if="loading" :count="8" :actions="1" />
    <ErrorState v-else-if="error" :error="error" @retry="retry" />
    <p v-else-if="rows.length === 0 && query.trim() !== ''" class="py-10 text-center text-sm text-ink-secondary">{{ t('common.search_empty') }}</p>
    <EmptyState
      v-else-if="rows.length === 0"
      :icon="archived ? 'lucide:archive' : 'lucide:messages-square'"
      :title="archived ? t('conversation.listing.empty_archived') : t('conversation.listing.empty')"
      :description="archived ? t('conversation.listing.empty_archived_help') : null"
    />
    <template v-else>
      <div v-if="selecting" class="mb-3 flex min-h-9 flex-wrap items-center gap-2" role="toolbar" :aria-label="t('conversation.bulk.toolbar')">
        <label class="mr-auto flex cursor-pointer items-center gap-3 pl-4 text-sm text-ink-secondary">
          <input type="checkbox" class="h-4 w-4 cursor-pointer" data-select-all :checked="allSelected" :indeterminate="selected.size > 0 && !allSelected" @change="toggleAll" />
          <span v-if="selected.size > 0" class="font-medium text-ink">{{ t('conversation.bulk.selected', { count: selected.size }) }}</span>
          <span v-else>{{ t('conversation.bulk.select_all') }}</span>
        </label>
        <template v-if="selected.size > 0">
          <Button variant="secondary" :disabled="busy" data-bulk="archive" @click="bulk(archived ? 'unarchive' : 'archive')">
            <Icon :name="archived ? 'lucide:archive-restore' : 'lucide:archive'" />
            {{ archived ? t('sidebar.conversation.unarchive') : t('sidebar.conversation.archive') }}
          </Button>
          <Menu v-if="movable" :label="t('sidebar.conversation.move_to_project')" panel-width="w-64">
            <template #trigger>
              <MenuTrigger :as="Button" variant="secondary" :disabled="busy" data-bulk="move">
                <Icon name="lucide:folder-input" />
                {{ t('sidebar.conversation.move_to_project') }}
              </MenuTrigger>
            </template>
            <MenuItem v-for="project in sidebar.projects" :key="project.id ?? project.name" @click="bulk('move', project.id as number)">
              <Icon name="lucide:folder" class="h-4 w-4 shrink-0" />
              <span class="min-w-0 flex-1 truncate text-left">{{ project.name }}</span>
            </MenuItem>
            <MenuItem v-if="sidebar.projects.length === 0" :as="RouterLink" :to="{ name: 'project-new' }">
              <Icon name="lucide:folder-plus" class="h-4 w-4 shrink-0" />{{ t('sidebar.conversation.create_project') }}
            </MenuItem>
            <MenuSeparator />
            <MenuItem @click="bulk('move', null)">
              <Icon name="lucide:folder-minus" class="h-4 w-4 shrink-0" />{{ t('sidebar.conversation.remove_from_project') }}
            </MenuItem>
          </Menu>
          <Button variant="danger" :disabled="busy" data-bulk="delete" @click="bulk('delete')">
            <Icon name="lucide:trash-2" />
            {{ t('common.delete') }}
          </Button>
        </template>
        <Button variant="ghost" data-bulk-cancel @click="stopSelecting">{{ t('conversation.bulk.cancel') }}</Button>
      </div>

      <ItemList>
        <ItemRow v-for="c in rows" :key="c.uuid" :as="RouterLink" :to="{ name: 'chat', params: { uuid: c.uuid } }" :icon="iconOf(c)" :title="titleOf(c)" @click.capture="onRowClick($event, c.uuid)">
          <template v-if="selecting" #leading>
            <label class="flex h-11 w-6 cursor-pointer items-center justify-center" @click.stop>
              <input type="checkbox" class="h-4 w-4 cursor-pointer" :checked="selected.has(c.uuid)" :aria-label="t('conversation.bulk.select', { title: titleOf(c) })" @change="toggle(c.uuid)" />
            </label>
          </template>
          <template #meta>
            <time :datetime="c.last_activity_at ?? undefined">{{ timeAgo(c.last_activity_at) }}</time>
          </template>
          <template #actions>
            <ConversationMenu
              :conversation="c"
              flyout-prefix="listing"
              trigger-class="flex h-7 w-7 items-center justify-center rounded-md text-ink-secondary transition-colors hover:bg-hover hover:text-ink pointer-coarse:h-11 pointer-coarse:w-11"
              @rename="startRename(c)"
              @changed="load"
            />
          </template>
        </ItemRow>
      </ItemList>

      <template v-if="hasMore">
        <div ref="sentinel" :key="rows.length" aria-hidden="true" />
        <div class="mt-3 flex justify-center">
          <Button variant="ghost" size="sm" :disabled="loadingMore" @click="loadMore()">
            <Icon :name="loadingMore ? 'lucide:loader-circle' : 'lucide:chevron-down'" class="h-4 w-4" />
            {{ t('sidebar.load_more') }}
          </Button>
        </div>
      </template>
    </template>
  </PageBody>
  <RenameDialog v-model:open="renameOpen" :title="renaming?.title ?? null" @save="rename" />
</template>
