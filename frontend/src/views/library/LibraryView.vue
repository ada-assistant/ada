<script setup lang="ts">
import { computed } from 'vue'
import { api, call } from '@/api/client'
import type { components } from '@/api/schema'
import ListingPage from '@/components/layout/ListingPage.vue'
import CardMenu from '@/components/ui/CardMenu.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Icon from '@/components/ui/Icon.vue'
import ListingSearch from '@/components/ui/ListingSearch.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import MenuSeparator from '@/components/ui/menu/MenuSeparator.vue'
import Progress from '@/components/ui/Progress.vue'
import ResourceCard from '@/components/ui/ResourceCard.vue'
import SortMenu from '@/components/ui/SortMenu.vue'
import Tabs from '@/components/ui/Tabs.vue'
import { confirm } from '@/composables/useConfirm'
import { useListFilter } from '@/composables/useListFilter'
import { useQueryChoice } from '@/composables/useQueryChoice'
import { guarded, useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import ImportButton from '@/components/artifact/ImportButton.vue'
import { artifactIcon, downloadUrl } from '@/lib/artifacts'
import { formatBytes } from '@/lib/playback'
import { timeAgo } from '@/lib/timeAgo'
import { useToastStore } from '@/stores/toasts'

type Item = components['schemas']['LibraryItemResource']

/**
 * Everything Ada made for the user, the artifacts that keep living and the files generated once, and the
 * documents the user imported for Ada to read.
 */
const { t } = useTrans()
const toasts = useToastStore()
const { data, loading, error, reload, retry } = useRequest(() => call(api.GET('/api/web/library')))

const VIEWS = ['all', 'imported', 'document', 'slides', 'html', 'visual', 'file'] as const
const GROUPS: Record<(typeof VIEWS)[number], string[] | null> = {
  all: null,
  imported: ['upload'],
  document: ['document'],
  slides: ['slides'],
  html: ['html'],
  visual: ['svg', 'diagram', 'image'],
  file: ['code', 'file', 'audio', 'video'],
}
const view = useQueryChoice('view', VIEWS)
const views = computed(() => VIEWS.map((value) => ({ value, label: t(`library.view.${value}`) })))
const sort = useQueryChoice('sort', ['recent', 'name', 'size'])
const sorts = computed(() => (['recent', 'name', 'size'] as const).map((value) => ({ value, label: t(`library.sort.${value}`) })))

const items = computed(() => data.value?.items ?? [])
const rows = computed(() => {
  const group = GROUPS[view.value]
  const list = group ? items.value.filter((item) => group.includes(item.type)) : [...items.value]
  if (sort.value === 'name') return list.sort((a, b) => a.title.localeCompare(b.title))
  if (sort.value === 'size') return list.sort((a, b) => b.size - a.size)
  return list.sort((a, b) => b.updated_at.localeCompare(a.updated_at))
})
const { query, filtered } = useListFilter(rows, (item) => item.title)

const typeLabel = (item: Item) => (item.kind === 'artifact' ? t(`artifact.type.${item.type}`) : t(`library.type.${item.type}`))
const download = (item: Item) => (item.kind === 'artifact' ? downloadUrl(item) : (item.url ?? ''))
const percent = computed(() => (data.value && data.value.storage_limit > 0 ? (data.value.storage_used / data.value.storage_limit) * 100 : 0))

async function remove(item: Item): Promise<void> {
  const artifact = item.kind === 'artifact'
  if (!(await confirm(t(artifact ? 'artifact.delete_confirm' : 'library.delete_file_confirm')))) return
  const ok = await guarded(() =>
    artifact
      ? call(api.DELETE('/api/web/artifacts/{uuid}', { params: { path: { uuid: item.id } } }))
      : call(api.DELETE('/api/web/media/{uuid}', { params: { path: { uuid: item.id } } })),
  )
  if (!ok) return
  toasts.success(t(artifact ? 'artifact.deleted' : 'library.file_deleted'))
  await reload()
}
</script>

<template>
  <ListingPage :title="t('library.heading')" :loading="loading" :error="data ? null : error" :empty="items.length === 0" :no-results="filtered.length === 0" skeleton-meta="text" @retry="retry">
    <template #tabs><Tabs v-model="view" :options="views" :label="t('library.view.label')" /></template>
    <template #tools>
      <ListingSearch v-model="query" :placeholder="t('library.search')" />
      <SortMenu v-model="sort" :label="t('common.sort')" :options="sorts" />
    </template>
    <template #action><ImportButton :label="t('library.import')" @imported="reload" /></template>
    <template #empty>
      <EmptyState icon="lucide:library" :title="t('library.empty.title')" :description="t('library.empty.help')" />
    </template>

    <div v-if="data" class="col-span-full -mt-1 mb-1 flex items-center gap-3" data-storage>
      <Progress :percent="percent" size="sm" class="max-w-48" :aria-label="t('library.storage.label')" />
      <span class="shrink-0 text-xs tabular-nums text-ink-secondary">{{ t('library.storage', { used: formatBytes(data.storage_used), limit: formatBytes(data.storage_limit) }) }}</span>
    </div>

    <p v-if="data?.truncated" class="col-span-full text-xs text-ink-secondary" data-truncated>{{ t('library.truncated') }}</p>

    <ResourceCard
      v-for="item in filtered"
      :key="item.id"
      :title="item.title"
      :icon="artifactIcon(item.type)"
      :to="item.kind === 'artifact' ? `/library/${item.id}` : null"
      :href="item.kind === 'media' ? item.url : null"
      :download="item.kind === 'media' && item.type === 'file' ? item.title : null"
    >
      <template #actions>
        <CardMenu :title="t('library.options')">
          <MenuItem as="a" :href="download(item)" :download="item.title"><Icon name="lucide:download" class="h-4 w-4 shrink-0" />{{ t('library.download') }}</MenuItem>
          <MenuSeparator />
          <MenuItem destructive @click="remove(item)"><Icon name="lucide:trash-2" class="h-4 w-4 shrink-0" />{{ t('common.delete') }}</MenuItem>
        </CardMenu>
      </template>
      <template #meta>
        <span>{{ typeLabel(item) }}</span>
        <span class="dot-sep">{{ formatBytes(item.size) }}</span>
        <time class="dot-sep" :datetime="item.updated_at">{{ timeAgo(item.updated_at) }}</time>
      </template>
    </ResourceCard>
  </ListingPage>
</template>
