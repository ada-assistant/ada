<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, useTemplateRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { api, call } from '@/api/client'
import type { components } from '@/api/schema'
import Icon from '@/components/ui/Icon.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import SkeletonGroup from '@/components/ui/SkeletonGroup.vue'
import SkeletonText from '@/components/ui/SkeletonText.vue'
import { useShell } from '@/composables/useShell'
import { useShortcut } from '@/composables/useShortcuts'
import { useTrans } from '@/composables/useTrans'
import { ageBucket } from '@/lib/age'
import { log } from '@/lib/log'
import { dismissOverlays } from '@/lib/overlays'
import { normalize } from '@/lib/text'

type Palette = components['schemas']['PaletteResource']
interface Row {
  key: string
  group: 'conversations' | 'projects' | 'tools' | 'new'
  icon: string
  title: string
  meta?: string | null
  to: { name: string; params?: Record<string, string> }
}

const SEARCH_DEBOUNCE_MS = 200
const { t } = useTrans()
const router = useRouter()
const shell = useShell()

const dialog = useTemplateRef<HTMLDialogElement>('dialog')
const input = useTemplateRef<HTMLInputElement>('input')
const list = useTemplateRef<HTMLElement>('list')
const query = ref('')
const searched = ref(false)
const results = ref<Palette>({ conversations: [], projects: [] })
const active = ref(0)

const tools = [
  { name: 'conversations', label: 'sidebar.all_conversations', icon: 'lucide:messages-square' },
  { name: 'projects', label: 'sidebar.projects', icon: 'lucide:folder' },
  { name: 'library', label: 'sidebar.library', icon: 'lucide:library' },
  { name: 'scheduled-tasks', label: 'sidebar.scheduled_tasks', icon: 'lucide:calendar-clock' },
  { name: 'notifications', label: 'sidebar.inbox', icon: 'lucide:bell' },
  { name: 'profile', label: 'sidebar.menu.my_profile', icon: 'lucide:user' },
  { name: 'memory', label: 'sidebar.menu.memory', icon: 'lucide:brain' },
  { name: 'calendars', label: 'sidebar.menu.calendars', icon: 'lucide:calendar' },
  { name: 'feeds', label: 'sidebar.menu.feeds', icon: 'lucide:rss' },
  { name: 'connectors', label: 'sidebar.menu.connectors', icon: 'lucide:plug' },
]

// group order is display order; tools stay out of the resting state: an empty query answers
// "where were we", not "everything Ada can do"
const rows = computed<Row[]>(() => {
  const needle = normalize(query.value.trim())
  const out: Row[] = []
  if (needle === '' || normalize(t('palette.new_conversation')).includes(needle)) {
    out.push({ key: 'new', group: 'new', icon: 'lucide:square-pen', title: t('palette.new_conversation'), to: { name: 'new' } })
  }
  for (const c of results.value.conversations) {
    out.push({
      key: `c${c.uuid}`,
      group: 'conversations',
      icon: c.scheduled ? 'lucide:calendar-clock' : 'lucide:message-square',
      title: c.title ?? t('sidebar.conversation.default_title'),
      meta: c.last_activity_at ? t(`palette.age.${ageBucket(new Date(c.last_activity_at))}`) : null,
      to: { name: 'chat', params: { uuid: c.uuid } },
    })
  }
  for (const p of results.value.projects) {
    out.push({ key: `p${p.id}`, group: 'projects', icon: 'lucide:folder', title: p.name, to: { name: 'project', params: { id: String(p.id) } } })
  }
  if (needle !== '') {
    for (const tool of tools.filter((x) => normalize(t(x.label)).includes(needle))) {
      out.push({ key: `t${tool.name}`, group: 'tools', icon: tool.icon, title: t(tool.label), to: { name: tool.name } })
    }
  }
  return out
})

const headings: Record<Row['group'], string | null> = {
  new: null,
  conversations: 'palette.section.conversations',
  projects: 'palette.section.projects',
  tools: 'palette.section.tools',
}
const headingBefore = (index: number): string | null => {
  const group = rows.value[index].group
  return index === 0 || rows.value[index - 1].group !== group ? headings[group] : null
}

let debounce: ReturnType<typeof setTimeout> | undefined
let pending: AbortController | null = null

async function search(q: string): Promise<void> {
  pending?.abort()
  const controller = new AbortController()
  pending = controller
  try {
    results.value = await call(api.GET('/api/web/search/palette', { params: { query: { q } }, signal: controller.signal }))
    active.value = 0
  } catch (e) {
    // an aborted request is the normal outcome of typing another character; anything else leaves the palette quietly empty
    if ((e as Error).name !== 'AbortError') log.warn('The command palette search failed', { query_length: q.length }, e)
  } finally {
    if (pending === controller) searched.value = true
  }
}

function onInput(): void {
  active.value = 0
  clearTimeout(debounce)
  debounce = setTimeout(() => void search(query.value.trim()), SEARCH_DEBOUNCE_MS)
}

async function open(): Promise<void> {
  // the palette owns the screen while open: drawer and sources panel put themselves away
  dismissOverlays()
  query.value = ''
  results.value = { conversations: [], projects: [] }
  searched.value = false
  active.value = 0
  if (!dialog.value?.open) dialog.value?.showModal()
  await nextTick()
  input.value?.focus()
  void search('')
}

function close(): void {
  dialog.value?.close()
}

function onClosed(): void {
  clearTimeout(debounce)
  pending?.abort()
  shell.paletteOpen.value = false
}

function activate(row: Row | undefined): void {
  if (!row) return
  close()
  void router.push(row.to)
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault()
    const n = rows.value.length
    if (n === 0) return
    active.value = (active.value + (event.key === 'ArrowDown' ? 1 : -1) + n) % n
    void nextTick(() => list.value?.querySelector('.is-active')?.scrollIntoView({ block: 'nearest' }))
  } else if (event.key === 'Enter') {
    event.preventDefault()
    activate(rows.value[active.value])
  }
}

// a modal <dialog> is its own click target when the ::backdrop is hit (the panel fills it edge to edge)
const onBackdropClick = (event: MouseEvent) => event.target === dialog.value && close()

useShortcut({ id: 'palette', keys: 'mod+k', overOverlays: true, run: () => (dialog.value?.open ? close() : shell.openPalette()) })

watch(() => shell.paletteOpen.value, (value) => value && void open())
onBeforeUnmount(() => {
  clearTimeout(debounce)
  pending?.abort()
})
</script>

<template>
  <dialog ref="dialog" class="modal command-palette" @close="onClosed" @click="onBackdropClick">
    <div class="modal-panel command-palette-panel">
      <div class="flex items-center gap-2 border-line border-b px-4">
        <Icon name="lucide:search" class="h-4 w-4 shrink-0 text-ink-tertiary" />
        <input
          ref="input"
          v-model="query"
          type="text"
          autocomplete="off"
          :placeholder="t('palette.placeholder')"
          :aria-label="t('palette.placeholder')"
          class="w-full bg-transparent py-3.5 text-sm placeholder:text-ink-secondary text-ink focus:outline-none"
          @input="onInput"
          @keydown="onKeydown"
        />
      </div>

      <ul v-if="rows.length > 0" ref="list" class="overflow-y-auto max-h-[60dvh] py-2" role="listbox">
        <template v-for="(row, index) in rows" :key="row.key">
          <li v-if="headingBefore(index)" role="presentation" class="command-palette-heading">{{ t(headingBefore(index)!) }}</li>
          <li role="option" :aria-selected="index === active" :class="['command-palette-item', index === active && 'is-active']" @click="activate(row)" @mousemove="active = index">
            <Icon :name="row.icon" class="h-4 w-4 shrink-0 text-ink-tertiary" />
            <span class="truncate flex-1">{{ row.title }}</span>
            <span v-if="row.meta" class="command-palette-meta">{{ row.meta }}</span>
          </li>
        </template>
      </ul>
      <!-- a result is an icon and a line of title: the same row, without the hover of a real one -->
      <SkeletonGroup v-else-if="!searched" class="py-2">
        <div v-for="(width, i) in ['w-2/5', 'w-1/2', 'w-1/3', 'w-3/5']" :key="i" data-skeleton-row class="flex items-center gap-2.5 px-4 py-2 text-sm">
          <Skeleton class="h-4 w-4 shrink-0" />
          <SkeletonText class="min-w-0 flex-1" :width="width" />
        </div>
      </SkeletonGroup>
      <p v-else class="px-4 py-6 text-center text-sm text-ink-secondary">{{ t('palette.empty') }}</p>

      <!-- the shortcuts are the only place they are ever stated: Cmd+K is undiscoverable otherwise -->
      <div class="command-palette-footer">
        <span class="flex items-center gap-1.5"><kbd class="command-palette-kbd">↑</kbd><kbd class="command-palette-kbd">↓</kbd>{{ t('palette.shortcut.select') }}</span>
        <span class="flex items-center gap-1.5"><kbd class="command-palette-kbd">↵</kbd>{{ t('palette.shortcut.open') }}</span>
        <span class="flex items-center gap-1.5"><kbd class="command-palette-kbd">esc</kbd>{{ t('palette.shortcut.close') }}</span>
      </div>
    </div>
  </dialog>
</template>
