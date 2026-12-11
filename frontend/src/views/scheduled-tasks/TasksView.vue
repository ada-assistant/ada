<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { api, call } from '@/api/client'
import ListingPage from '@/components/layout/ListingPage.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import CardMenu from '@/components/ui/CardMenu.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Icon from '@/components/ui/Icon.vue'
import ListingSearch from '@/components/ui/ListingSearch.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import MenuSeparator from '@/components/ui/menu/MenuSeparator.vue'
import ResourceCard from '@/components/ui/ResourceCard.vue'
import RunStatusBadge from '@/components/ui/RunStatusBadge.vue'
import Tabs from '@/components/ui/Tabs.vue'
import { confirm } from '@/composables/useConfirm'
import { useListFilter } from '@/composables/useListFilter'
import { useQueryChoice } from '@/composables/useQueryChoice'
import { guarded, useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { monogram } from '@/lib/monogram'
import { formatDayTime } from '@/lib/dates'
import { scheduleLabel } from '@/lib/schedule'
import { useToastStore } from '@/stores/toasts'

const { t, locale } = useTrans()
const toasts = useToastStore()
const { data, loading, error, reload, retry } = useRequest(() => call(api.GET('/api/web/scheduled-tasks')))
const tasks = computed(() => data.value?.tasks ?? [])
const presets = computed(() => data.value?.presets ?? [])

const status = useQueryChoice('status', ['all', 'active', 'inactive'])
const activeCount = computed(() => tasks.value.filter((task) => task.active).length)
const statusTabs = computed(() => [
  { value: 'all' as const, label: t('scheduled_task.filter.all') },
  { value: 'active' as const, label: t('scheduled_task.filter.active', { count: loading.value ? '…' : activeCount.value }) },
  { value: 'inactive' as const, label: t('scheduled_task.filter.inactive', { count: loading.value ? '…' : tasks.value.length - activeCount.value }) },
])
const byStatus = computed(() => (status.value === 'all' ? tasks.value : tasks.value.filter((task) => task.active === (status.value === 'active'))))
const { query, filtered } = useListFilter(byStatus, (task) => `${task.title} ${task.description}`)

const path = (id: number | null | undefined) => ({ params: { path: { id: String(id) } } })
const presetLink = (id: string) => ({ name: 'scheduled-task-new', query: { preset: id } })

async function run(id: number): Promise<void> {
  if (await guarded(() => call(api.POST('/api/web/scheduled-tasks/{id}/run', path(id))))) {
    toasts.success(t('scheduled_task.flash.run'))
    await reload()
  }
}

async function toggle(id: number, activating: boolean): Promise<void> {
  if (await guarded(() => call(api.POST('/api/web/scheduled-tasks/{id}/toggle', path(id))))) {
    toasts.success(t(activating ? 'scheduled_task.flash.activated' : 'scheduled_task.flash.deactivated'))
    await reload()
  }
}

async function remove(id: number): Promise<void> {
  if (!(await confirm(t('scheduled_task.delete_confirm')))) return
  if (await guarded(() => call(api.DELETE('/api/web/scheduled-tasks/{id}', path(id))))) {
    toasts.success(t('scheduled_task.flash.deleted'))
    await reload()
  }
}
</script>

<template>
  <ListingPage
    :title="t('scheduled_task.heading')"
    :loading="loading"
    :error="data ? null : error"
    :empty="tasks.length === 0"
    :no-results="filtered.length === 0"
    skeleton-meta="badges"
    @retry="retry"
  >
    <template #tabs><Tabs v-model="status" :label="t('common.filter')" :options="statusTabs" /></template>
    <template #tools><ListingSearch v-model="query" :placeholder="t('scheduled_task.search')" /></template>
    <template #action>
      <Button :as="RouterLink" :to="{ name: 'scheduled-task-new' }"><Icon name="lucide:plus" class="max-sm:hidden" />{{ t('scheduled_task.new') }}</Button>
    </template>
    <template #empty>
      <EmptyState :title="t('scheduled_task.empty.title')" :description="t('scheduled_task.empty.help')">
        <template #action>
          <div class="flex flex-wrap items-center justify-center gap-2">
            <Button v-for="preset in presets" :key="preset.id" :as="RouterLink" :to="presetLink(preset.id)" variant="secondary">
              <Icon :name="preset.icon" class="h-4 w-4" />{{ preset.title }}
            </Button>
            <Button :as="RouterLink" :to="{ name: 'scheduled-task-new' }">{{ t('scheduled_task.new') }}</Button>
          </div>
        </template>
      </EmptyState>
    </template>

    <ResourceCard v-for="task in filtered" :key="task.id ?? task.title" :title="task.title" :to="`/scheduled-tasks/${task.id}`" :monogram="monogram(task.title)" :description="task.description">
      <template #actions>
        <CardMenu :title="t('scheduled_task.options')">
          <MenuItem @click="run(task.id as number)"><Icon name="lucide:play" class="h-4 w-4 shrink-0" />{{ t('scheduled_task.run_now') }}</MenuItem>
          <MenuItem @click="toggle(task.id as number, !task.active)">
            <Icon :name="task.active ? 'lucide:circle-pause' : 'lucide:circle-play'" class="h-4 w-4 shrink-0" />{{ task.active ? t('scheduled_task.deactivate') : t('scheduled_task.activate') }}
          </MenuItem>
          <MenuItem :as="RouterLink" :to="`/scheduled-tasks/${task.id}/edit`"><Icon name="lucide:pencil" class="h-4 w-4 shrink-0" />{{ t('common.edit') }}</MenuItem>
          <MenuSeparator />
          <MenuItem destructive @click="remove(task.id as number)"><Icon name="lucide:trash-2" class="h-4 w-4 shrink-0" />{{ t('common.delete') }}</MenuItem>
        </CardMenu>
      </template>
      <template #meta>
        <Badge v-if="task.active" variant="brand" dot>{{ t('scheduled_task.status.active') }}</Badge>
        <Badge v-else variant="neutral">{{ t('scheduled_task.status.inactive') }}</Badge>
        <RunStatusBadge :status="task.latest_run?.status" />
        <time v-if="task.active && task.next_run_at" :datetime="task.next_run_at" class="truncate">{{ formatDayTime(task.next_run_at, locale) }}</time>
        <span v-else-if="!task.active || task.trigger !== 'schedule'" class="truncate">{{ scheduleLabel(task, locale) }}</span>
      </template>
    </ResourceCard>
  </ListingPage>
</template>
