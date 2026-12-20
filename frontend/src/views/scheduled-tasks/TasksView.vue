<script setup lang="ts">
import { computed, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { api, call } from '@/api/client'
import ListingPage from '@/components/layout/ListingPage.vue'
import Button from '@/components/ui/Button.vue'
import CardMenu from '@/components/ui/CardMenu.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Icon from '@/components/ui/Icon.vue'
import ListingSearch from '@/components/ui/ListingSearch.vue'
import SortMenu from '@/components/ui/SortMenu.vue'
import UpcomingTasks from '@/components/scheduled-tasks/UpcomingTasks.vue'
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
import { formatDayTime } from '@/lib/dates'
import { useTaskRunsStore } from '@/stores/taskRuns'
import { useToastStore } from '@/stores/toasts'

const { t, locale } = useTrans()
const toasts = useToastStore()
const runs = useTaskRunsStore()
const { data, loading, error, reload, retry } = useRequest(() => call(api.GET('/api/web/scheduled-tasks')))
const tasks = computed(() => data.value?.tasks ?? [])
const presets = computed(() => data.value?.presets ?? [])

// a listing's view, filter and order live in the address, so a way back restores them
const view = useQueryChoice('view', ['tasks', 'upcoming'] as const)
const status = useQueryChoice('status', ['all', 'active', 'inactive'])
const sort = useQueryChoice('sort', ['next', 'recent', 'name'] as const)
const viewTabs = computed(() => (['tasks', 'upcoming'] as const).map((value) => ({ value, label: t(`scheduled_task.view.${value}`) })))
const activeCount = computed(() => tasks.value.filter((task) => task.active).length)
const statusOptions = computed(() => [
  { value: 'all' as const, label: t('scheduled_task.filter.all') },
  { value: 'active' as const, label: t('scheduled_task.filter.active', { count: loading.value ? '…' : activeCount.value }) },
  { value: 'inactive' as const, label: t('scheduled_task.filter.inactive', { count: loading.value ? '…' : tasks.value.length - activeCount.value }) },
])
const sortOptions = computed(() => (['next', 'recent', 'name'] as const).map((value) => ({ value, label: t(`scheduled_task.sort.${value}`) })))
const byStatus = computed(() => (status.value === 'all' ? tasks.value : tasks.value.filter((task) => task.active === (status.value === 'active'))))
const { query, filtered } = useListFilter(byStatus, (task) => `${task.title} ${task.description}`)

const time = (iso: string | null | undefined) => (iso ? Date.parse(iso) : null)
// the list is whole in memory: next run first (paused and event tasks last), last run first, or by name
const ordered = computed(() => {
  const rows = [...filtered.value]
  if (sort.value === 'name') return rows.sort((a, b) => a.title.localeCompare(b.title, locale.value))
  const by = (task: (typeof rows)[number]) => (sort.value === 'next' ? (task.active ? time(task.next_run_at) : null) : time(task.latest_run?.started_at))
  // a missing date goes last in both directions
  return rows.sort((a, b) => {
    const x = by(a)
    const y = by(b)
    if (x === null || y === null) return x === y ? 0 : x === null ? 1 : -1
    return sort.value === 'next' ? x - y : y - x
  })
})

const triggerIcons: Record<string, string> = { schedule: 'lucide:clock', feed: 'lucide:rss', calendar: 'lucide:calendar', webhook: 'lucide:webhook' }
const titles = computed(() => new Map(tasks.value.map((task) => [task.id as number, task.title])))
const isRunning = (id: number | null | undefined) => id != null && runs.running.has(id)

// what the listing knew at the load, then what the events say
watch(tasks, (list) => runs.seed(list), { immediate: true })
watch(() => runs.finished, () => void reload())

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
    :no-results="view === 'tasks' && filtered.length === 0"
    skeleton-meta="badges"
    @retry="retry"
  >
    <template #tabs><Tabs v-model="view" :label="t('scheduled_task.heading')" :options="viewTabs" /></template>
    <template #tools>
      <template v-if="view === 'tasks'">
        <ListingSearch v-model="query" :placeholder="t('scheduled_task.search')" />
        <SortMenu v-model="status" :label="t('common.filter')" :options="statusOptions" icon="lucide:list-filter" />
        <SortMenu v-model="sort" :label="t('common.sort')" :options="sortOptions" />
      </template>
    </template>
    <template #action>
      <Button :as="RouterLink" :to="{ name: 'scheduled-task-new' }"><Icon name="lucide:plus" class="max-sm:hidden" /><span class="sm:hidden">{{ t('scheduled_task.new_short') }}</span><span class="max-sm:hidden">{{ t('scheduled_task.new') }}</span></Button>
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

    <UpcomingTasks v-if="view === 'upcoming'" :titles="titles" class="col-span-full" />
    <template v-else>
    <ResourceCard v-for="task in ordered" :key="task.id ?? task.title" :title="task.title" :to="`/scheduled-tasks/${task.id}`" :icon="triggerIcons[task.trigger] ?? 'lucide:clock'" :description="task.description" :danger="!isRunning(task.id) && task.latest_run?.status === 'failure'" :data-task-id="task.id">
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
        <RunStatusBadge v-if="isRunning(task.id)" status="running" />
        <RunStatusBadge v-else-if="task.latest_run" :status="task.latest_run.status" />
        <span class="truncate">{{ task.schedule_label }}</span>
        <span v-if="!task.active" class="truncate" data-paused>{{ t('scheduled_task.status.inactive') }}</span>
        <time v-else-if="task.next_run_at" :datetime="task.next_run_at" class="truncate">{{ formatDayTime(task.next_run_at, locale) }}</time>
      </template>
    </ResourceCard>
    </template>
  </ListingPage>
</template>
