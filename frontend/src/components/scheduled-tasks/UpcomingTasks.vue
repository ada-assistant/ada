<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { api, call } from '@/api/client'
import type { components } from '@/api/schema'
import ErrorState from '@/components/ui/ErrorState.vue'
import Icon from '@/components/ui/Icon.vue'
import ItemList from '@/components/ui/ItemList.vue'
import ItemRow from '@/components/ui/ItemRow.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import SectionHeading from '@/components/ui/SectionHeading.vue'
import { useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { formatDate, formatTime, sameDay } from '@/lib/dates'
import { useTaskRunsStore } from '@/stores/taskRuns'

type Occurrence = components['schemas']['UpcomingOccurrenceResource']

const props = defineProps<{ titles: Map<number, string> }>()
const { t, locale } = useTrans()
const runs = useTaskRunsStore()
const { data, loading, error, retry } = useRequest(() => call(api.GET('/api/web/scheduled-tasks/upcoming', { params: { query: { days: 7 } } })))

type Line = { key: string; taskId: number; title: string; at: Date; count: number; last: Date; zone: string }
type Day = { key: string; label: string; lines: Line[] }

const dayLabel = (date: Date, now: Date): string => {
  const tomorrow = new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1)
  if (sameDay(date, now)) return t('common.day.today')
  if (sameDay(date, tomorrow)) return t('common.day.tomorrow')
  const text = formatDate(date, locale.value, { weekday: 'long', day: 'numeric', month: 'long' })
  return text.charAt(0).toUpperCase() + text.slice(1)
}

// the browser's days; the runs of one task in one day fold into a single line, so an hourly task does not bury the rest
const days = computed<Day[]>(() => {
  const now = new Date()
  const byDay = new Map<string, Day>()
  for (const occurrence of data.value?.occurrences ?? ([] as Occurrence[])) {
    const at = new Date(occurrence.at)
    const key = `${at.getFullYear()}-${at.getMonth()}-${at.getDate()}`
    const day = byDay.get(key) ?? { key, label: dayLabel(at, now), lines: [] }
    byDay.set(key, day)
    const same = day.lines.find((line) => line.taskId === occurrence.task_id)
    if (same) {
      same.count++
      same.last = at
    } else {
      day.lines.push({ key: `${key}-${occurrence.task_id}`, taskId: occurrence.task_id, title: occurrence.title, at, count: 1, last: at, zone: occurrence.timezone })
    }
  }
  return [...byDay.values()]
})

const runningNow = computed(() => [...runs.running.keys()].map((id) => ({ id, title: props.titles.get(id) ?? '' })).filter((r) => r.title))
const browserZone = Intl.DateTimeFormat().resolvedOptions().timeZone
const empty = computed(() => days.value.length === 0 && (data.value?.event_tasks.length ?? 0) === 0 && runningNow.value.length === 0)
</script>

<template>
  <RowListSkeleton v-if="loading" :count="4" :actions="0" />
  <ErrorState v-else-if="error" :error="error" @retry="retry" />
  <p v-else-if="empty" data-upcoming-empty class="py-10 text-center text-sm text-ink-secondary">{{ t('scheduled_task.upcoming_empty') }}</p>
  <div v-else class="flex flex-col gap-6" data-upcoming>
    <section v-if="runningNow.length > 0" data-upcoming-running>
      <SectionHeading as="h2" class="mb-2 px-1">{{ t('scheduled_task.upcoming_running') }}</SectionHeading>
      <ItemList>
        <ItemRow v-for="run in runningNow" :key="run.id" :as="RouterLink" :to="`/scheduled-tasks/${run.id}`" icon="lucide:loader" :title="run.title" />
      </ItemList>
    </section>

    <section v-for="day in days" :key="day.key" data-upcoming-day>
      <SectionHeading as="h2" class="mb-2 px-1">{{ day.label }}</SectionHeading>
      <ItemList>
        <ItemRow v-for="line in day.lines" :key="line.key" :as="RouterLink" :to="`/scheduled-tasks/${line.taskId}`" icon="lucide:clock" :title="line.title" data-upcoming-line>
          <template #meta>
            <span :title="line.zone !== browserZone ? line.zone : undefined">
              <template v-if="line.count > 1">{{ t('scheduled_task.upcoming_group', { count: line.count, from: formatTime(line.at, locale), to: formatTime(line.last, locale) }) }}</template>
              <template v-else>{{ formatTime(line.at, locale) }}</template>
            </span>
          </template>
        </ItemRow>
      </ItemList>
    </section>

    <section v-if="(data?.event_tasks.length ?? 0) > 0" data-upcoming-events>
      <SectionHeading as="h2" class="mb-2 px-1">{{ t('scheduled_task.upcoming_events') }}</SectionHeading>
      <ItemList>
        <ItemRow v-for="task in data?.event_tasks" :key="task.task_id" :as="RouterLink" :to="`/scheduled-tasks/${task.task_id}`" icon="lucide:zap" :title="task.title" :meta="task.schedule_label" />
      </ItemList>
    </section>
    <p class="flex items-center gap-1.5 px-1 text-caption text-ink-tertiary"><Icon name="lucide:info" class="h-3.5 w-3.5" />{{ t('scheduled_task.upcoming_help') }}</p>
  </div>
</template>
