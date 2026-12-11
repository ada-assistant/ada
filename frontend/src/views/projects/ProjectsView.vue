<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { api, call } from '@/api/client'
import ListingPage from '@/components/layout/ListingPage.vue'
import Button from '@/components/ui/Button.vue'
import CardMenu from '@/components/ui/CardMenu.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Icon from '@/components/ui/Icon.vue'
import ListingSearch from '@/components/ui/ListingSearch.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import MenuSeparator from '@/components/ui/menu/MenuSeparator.vue'
import ResourceCard from '@/components/ui/ResourceCard.vue'
import SortMenu from '@/components/ui/SortMenu.vue'
import { confirm } from '@/composables/useConfirm'
import { useListFilter } from '@/composables/useListFilter'
import { useQueryChoice } from '@/composables/useQueryChoice'
import { guarded, useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { monogram } from '@/lib/monogram'
import { timeAgo } from '@/lib/timeAgo'
import { useSidebarStore } from '@/stores/sidebar'
import { useToastStore } from '@/stores/toasts'

const { t } = useTrans()
const toasts = useToastStore()
const sidebar = useSidebarStore()
const { data, loading, error, reload, retry } = useRequest(() => call(api.GET('/api/web/projects')))

const sort = useQueryChoice('sort', ['recent', 'name'])
const sorts = computed(() => [
  { value: 'recent' as const, label: t('project.sort.recent') },
  { value: 'name' as const, label: t('project.sort.name') },
])
const rows = computed(() => {
  const list = [...(data.value?.projects ?? [])]
  return sort.value === 'name'
    ? list.sort((a, b) => a.name.localeCompare(b.name))
    : list.sort((a, b) => (b.last_activity_at ?? '').localeCompare(a.last_activity_at ?? ''))
})
const { query, filtered } = useListFilter(rows, (p) => `${p.name} ${p.description ?? ''}`)

async function remove(id: number): Promise<void> {
  if (!(await confirm(t('project.delete_confirm')))) return
  const ok = await guarded(() => call(api.DELETE('/api/web/projects/{id}', { params: { path: { id: String(id) } } })))
  if (!ok) return
  toasts.success(t('project.flash.deleted'))
  await Promise.all([reload(), sidebar.load()])
}
</script>

<template>
  <ListingPage
    :title="t('project.heading')"
    :loading="loading"
    :error="data ? null : error"
    :empty="rows.length === 0"
    :no-results="filtered.length === 0"
    skeleton-meta="text"
    @retry="retry"
  >
    <template #tools>
      <ListingSearch v-model="query" :placeholder="t('project.search')" />
      <SortMenu v-model="sort" :label="t('common.sort')" :options="sorts" />
    </template>
    <template #action>
      <Button :as="RouterLink" :to="{ name: 'project-new' }"><Icon name="lucide:plus" class="max-sm:hidden" />{{ t('project.new') }}</Button>
    </template>
    <template #empty>
      <EmptyState :title="t('project.empty.title')" :description="t('project.empty.help')">
        <template #action><Button :as="RouterLink" :to="{ name: 'project-new' }">{{ t('project.new') }}</Button></template>
      </EmptyState>
    </template>

    <ResourceCard v-for="project in filtered" :key="project.id ?? project.name" :title="project.name" :to="`/projects/${project.id}`" :monogram="monogram(project.name)" :description="project.description">
      <template #actions>
        <CardMenu :title="t('project.options')">
          <MenuItem :as="RouterLink" :to="`/projects/${project.id}/edit`"><Icon name="lucide:pencil" class="h-4 w-4 shrink-0" />{{ t('common.edit') }}</MenuItem>
          <MenuSeparator />
          <MenuItem destructive @click="remove(project.id as number)"><Icon name="lucide:trash-2" class="h-4 w-4 shrink-0" />{{ t('common.delete') }}</MenuItem>
        </CardMenu>
      </template>
      <template #meta>
        <span>{{ t('project.conversation_count', { count: project.conversation_count }) }}</span>
        <template v-if="project.last_activity_at">
          <span aria-hidden="true">·</span>
          <time :datetime="project.last_activity_at">{{ timeAgo(project.last_activity_at) }}</time>
        </template>
      </template>
    </ResourceCard>
  </ListingPage>
</template>
