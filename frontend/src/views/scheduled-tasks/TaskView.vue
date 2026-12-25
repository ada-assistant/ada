<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, ApiError, call } from '@/api/client'
import type { components } from '@/api/schema'
import CopyButton from '@/components/chat/CopyButton.vue'
import DetailMenu from '@/components/layout/DetailMenu.vue'
import DetailPage from '@/components/layout/DetailPage.vue'
import RunQuestion from '@/components/scheduled-tasks/RunQuestion.vue'
import RunResult from '@/components/scheduled-tasks/RunResult.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import ItemList from '@/components/ui/ItemList.vue'
import ItemRow from '@/components/ui/ItemRow.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import MenuSeparator from '@/components/ui/menu/MenuSeparator.vue'
import PanelLinks from '@/components/ui/PanelLinks.vue'
import PanelSection from '@/components/ui/PanelSection.vue'
import RunStatusBadge from '@/components/ui/RunStatusBadge.vue'
import SectionHeading from '@/components/ui/SectionHeading.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import SkeletonText from '@/components/ui/SkeletonText.vue'
import Tabs from '@/components/ui/Tabs.vue'
import StatList from '@/components/ui/StatList.vue'
import Switch from '@/components/ui/Switch.vue'
import { confirm } from '@/composables/useConfirm'
import { guarded, useRequest } from '@/composables/useRequest'
import { useQueryChoice } from '@/composables/useQueryChoice'
import { useTrans } from '@/composables/useTrans'
import { monogram } from '@/lib/monogram'
import { ReauthCancelled, withReauth } from '@/lib/reauth'
import { formatDate, formatDayTime } from '@/lib/dates'
import { keepScroll } from '@/lib/pageScroll'
import { upcomingDates } from '@/lib/schedule'
import { timeAgo } from '@/lib/timeAgo'
import { useTaskRunsStore } from '@/stores/taskRuns'
import { useTiersStore } from '@/stores/tiers'
import { useToastStore } from '@/stores/toasts'

const { t, locale } = useTrans()
const route = useRoute()
const router = useRouter()
const toasts = useToastStore()
const tiers = useTiersStore()
void tiers.load()
const taskRuns = useTaskRunsStore()

const id = computed(() => String(route.params.id))
const params = computed(() => ({ params: { path: { id: id.value } } }))
const { data, loading, error, reload, retry } = useRequest(() => call(api.GET('/api/web/scheduled-tasks/{id}', params.value)))
const task = computed(() => data.value?.task)
const latest = computed(() => data.value?.latest_result ?? null)

type RunRow = components['schemas']['ScheduledTaskRunResource']
const filter = useQueryChoice('runs', ['all', 'success', 'failure', 'silent'] as const)
const filterTabs = computed(() => (['all', 'success', 'failure', 'silent'] as const).map((value) => ({ value, label: t(`scheduled_task.runs_filter.${value}`) })))
const history = ref<RunRow[]>([])
const hasMore = ref(false)
const historyLoading = ref(true)
let historySeq = 0

// a page of the history, replacing the list or extending it; an answer for a filter left since is dropped
async function loadHistory(more = false): Promise<void> {
  const seq = ++historySeq
  historyLoading.value = true
  try {
    const before = more ? history.value.at(-1)?.id : undefined
    const page = await call(api.GET('/api/web/scheduled-tasks/{id}/runs', { params: { path: { id: id.value }, query: { status: filter.value, ...(before != null && { before }) } } }))
    if (seq !== historySeq) return
    history.value = more ? [...history.value, ...page.runs] : page.runs
    hasMore.value = page.has_more
  } catch (e) {
    if (!(e instanceof ApiError)) throw e
    if (seq === historySeq) toasts.error(e.message)
  } finally {
    if (seq === historySeq) historyLoading.value = false
  }
}
onMounted(() => loadHistory())
watch(filter, () => loadHistory())

async function showMore(): Promise<void> {
  keepScroll()
  await loadHistory(true)
}

// the run going now, from what the page fetched and then from the events; its end reloads what it changed
const runningRun = computed(() => taskRuns.running.get(Number(id.value)) ?? null)
watch(
  () => task.value?.running_run_id,
  (runId) => {
    if (runId != null) taskRuns.seed([{ id: Number(id.value), running_run_id: runId, latest_run: task.value?.latest_run }])
  },
  { immediate: true },
)
watch(
  () => taskRuns.finished,
  () => {
    if (!runningRun.value) void Promise.all([reload(), loadHistory()])
  },
)

const runLink = (runId: number | null | undefined) => ({ name: 'scheduled-task-run', params: { id: id.value, runId: runId ?? 0 } })

const fmt = (iso: string) => formatDayTime(iso, locale.value)

function duration(ms: number | null | undefined): string {
  if (ms == null) return ''
  if (ms < 1000) return t('scheduled_task.duration.ms', { count: ms })
  if (ms < 60000) return t('scheduled_task.duration.seconds', { count: Math.round(ms / 100) / 10 })
  return t('scheduled_task.duration.minutes', { min: Math.floor(ms / 60000), sec: Math.round((ms % 60000) / 1000) })
}

const runIcon = (status: string) => (status === 'success' ? 'lucide:circle-check' : status === 'failure' ? 'lucide:triangle-alert' : status === 'silent' ? 'lucide:moon' : 'lucide:loader')

// the server computes the next runs: it knows the cron and the task's time zone
const upcoming = computed(() => (task.value?.active ? (data.value?.upcoming_run_at ?? []).map((iso) => new Date(iso)) : []))
const sourcesRead = computed(() => data.value?.sources_read ?? [])

const tier = computed(() => tiers.byName(task.value?.model))
const mode = computed(() => tier.value?.reasoning?.find((m) => m.name === task.value?.reasoning))
const modelLabel = computed(() =>
  [tier.value?.label ?? task.value?.model, mode.value ? t('chat.welcome.reasoning', { mode: mode.value.label.toLowerCase() }) : null].filter(Boolean).join(' · '),
)
const sourceLinks = computed(() =>
  sourcesRead.value.map((source) => ({
    key: `${source.type}-${source.id}`,
    to: { name: source.type === 'feed' ? 'feed' : 'calendar', params: { id: source.id } },
    icon: source.type === 'feed' ? 'lucide:rss' : 'lucide:calendar',
    label: source.label,
    meta: source.status === 'error' ? t('source.error') : t(source.type === 'feed' ? 'source.link_feed' : 'source.link_calendar'),
    error: source.status === 'error',
  })),
)

// what the trigger watches: one source the detail names, else every feed or calendar
const clock = computed(() => !task.value || task.value.trigger === 'schedule')
const triggerSource = computed(() => {
  const source = data.value?.trigger_source
  if (!source) return []
  return [{
    key: `trigger-${source.type}-${source.id}`,
    to: { name: source.type === 'feed' ? 'feed' : 'calendar', params: { id: source.id } },
    icon: source.type === 'feed' ? 'lucide:rss' : 'lucide:calendar',
    label: source.label,
    meta: source.status === 'error' ? t('source.error') : t(source.type === 'feed' ? 'source.link_feed' : 'source.link_calendar'),
    error: source.status === 'error',
  }]
})

// the URL is answered once by the API and kept nowhere: it lives in this page until it is left
const webhookUrl = ref<string | null>(null)

async function generateWebhook(): Promise<void> {
  if (task.value?.has_webhook_token && !(await confirm(t('scheduled_task.webhook.regenerate_confirm'), { label: t('scheduled_task.webhook.regenerate') }))) return
  try {
    webhookUrl.value = (await withReauth(() => call(api.POST('/api/web/scheduled-tasks/{id}/webhook-token', params.value)))).url
  } catch (e) {
    if (e instanceof ReauthCancelled) return
    if (!(e instanceof ApiError)) throw e
    toasts.error(e.message)
    return
  }
  await reload()
}

const lastRun = computed(() => latest.value?.run.started_at ?? task.value?.last_run_at ?? null)
const stats = computed(() => {
  const items: { label: string; value: string }[] = []
  if (lastRun.value) items.push({ label: t('scheduled_task.last'), value: timeAgo(lastRun.value) })
  const counts = data.value?.stats
  if (counts && counts.run_count > 0) items.push({ label: t('scheduled_task.success_rate_label'), value: t('scheduled_task.success_rate', { ok: counts.success_count, total: counts.run_count }) })
  if (task.value) items.push({ label: t('scheduled_task.created_on'), value: formatDate(task.value.created_at, locale.value) })
  return items
})

async function toggle(): Promise<void> {
  if (!task.value) return
  const activating = !task.value.active
  if (await guarded(() => call(api.POST('/api/web/scheduled-tasks/{id}/toggle', params.value)))) {
    toasts.success(t(activating ? 'scheduled_task.flash.activated' : 'scheduled_task.flash.deactivated'))
    await reload()
  }
}

async function run(): Promise<void> {
  if (await guarded(() => call(api.POST('/api/web/scheduled-tasks/{id}/run', params.value)))) {
    toasts.success(t('scheduled_task.flash.run'))
    await Promise.all([reload(), loadHistory()])
  }
}

async function clearNote(): Promise<void> {
  if (!(await confirm(t('scheduled_task.memory_clear_confirm'), { label: t('scheduled_task.memory_clear') }))) return
  if (await guarded(() => call(api.DELETE('/api/web/scheduled-tasks/{id}/note', params.value)))) {
    toasts.success(t('scheduled_task.flash.note_cleared'))
    await reload()
  }
}

async function remove(): Promise<void> {
  if (!(await confirm(t('scheduled_task.delete_confirm')))) return
  if (await guarded(() => call(api.DELETE('/api/web/scheduled-tasks/{id}', params.value)))) {
    toasts.success(t('scheduled_task.flash.deleted'))
    await router.push({ name: 'scheduled-tasks' })
  }
}
</script>

<template>
  <DetailPage
    :parent-label="t('scheduled_task.heading')"
    :parent-to="{ name: 'scheduled-tasks' }"
    :edit-to="`/scheduled-tasks/${id}/edit`"
    :title="task?.title ?? null"
    :description="task?.description"
    :monogram="task ? monogram(task.title) : null"
    :loading="loading"
    :error="error"
    @retry="retry"
  >
    <template #menu>
      <DetailMenu :title="t('scheduled_task.options')">
        <MenuItem @click="toggle">
          <Icon :name="task?.active ? 'lucide:circle-pause' : 'lucide:circle-play'" class="h-4 w-4 shrink-0" />{{ task?.active ? t('scheduled_task.deactivate') : t('scheduled_task.activate') }}
        </MenuItem>
        <MenuItem :as="RouterLink" :to="{ name: 'scheduled-task-new', query: { from: id } }"><Icon name="lucide:copy" class="h-4 w-4 shrink-0" />{{ t('scheduled_task.duplicate') }}</MenuItem>
        <MenuSeparator />
        <MenuItem destructive @click="remove"><Icon name="lucide:trash-2" class="h-4 w-4 shrink-0" />{{ t('scheduled_task.delete_title') }}</MenuItem>
      </DetailMenu>
    </template>

    <template #bar>
      <div class="flex flex-wrap items-center gap-3">
        <button type="button" data-haptic :title="task?.active ? t('scheduled_task.deactivate') : t('scheduled_task.activate')" class="press -ml-2 flex items-center gap-2 rounded-lg px-2 py-1 text-sm font-medium transition-colors hover:bg-hover" @click="toggle">
          <Switch :checked="!!task?.active" />
          <span :class="task?.active ? 'text-brand-ink' : 'text-ink-secondary'">{{ task?.active ? t('scheduled_task.status.active') : t('scheduled_task.status.inactive') }}</span>
        </button>
        <span v-if="task?.active && !clock" data-trigger-status class="flex items-center gap-1.5 text-sm text-ink-secondary">
          <Icon name="lucide:zap" class="h-3.5 w-3.5 shrink-0" />{{ data?.schedule_label }}
        </span>
        <span v-else-if="task?.active && task.next_run_at" class="flex items-center gap-1.5 text-sm text-ink-secondary">
          <Icon name="lucide:clock" class="h-3.5 w-3.5 shrink-0" />{{ t('scheduled_task.next_run') }}
          <time :datetime="task.next_run_at">{{ fmt(task.next_run_at) }}</time>
        </span>
        <span v-else class="flex items-center gap-1.5 text-sm text-ink-secondary"><Icon name="lucide:circle-pause" class="h-3.5 w-3.5 shrink-0" />{{ t('scheduled_task.no_run') }}</span>
      </div>
      <div class="flex items-center gap-2">
        <Button v-if="runningRun" :as="RouterLink" :to="runLink(runningRun.runId)" variant="ghost" size="sm" data-run-follow>{{ t('scheduled_task.running_follow') }}</Button>
        <Button :disabled="!!runningRun" data-run-now @click="run"><Icon :name="runningRun ? 'lucide:loader' : 'lucide:play'" />{{ runningRun ? t('scheduled_task.running') : t('scheduled_task.run_now') }}</Button>
      </div>
    </template>

    <template #loading-bar>
      <div class="flex flex-wrap items-center gap-3">
        <span class="-ml-2 flex items-center gap-2 px-2 py-1 text-sm font-medium">
          <Switch :checked="false" />
          <SkeletonText class="text-sm" width="w-14" />
        </span>
        <SkeletonText class="text-sm" width="w-48" />
      </div>
      <Button disabled><Icon name="lucide:play" />{{ t('scheduled_task.run_now') }}</Button>
    </template>

    <template #loading-main>
      <div>
        <SectionHeading as="h2" class="mb-2 px-1">{{ t('scheduled_task.instructions') }}</SectionHeading>
        <div class="rounded-xl bg-field p-4 text-body-sm leading-relaxed ring-1 ring-line">
          <SkeletonText v-for="i in 3" :key="i" :width="i === 3 ? 'w-1/2' : 'w-full'" />
        </div>
      </div>
      <div>
        <div class="mb-2 flex items-baseline justify-between px-1">
          <SectionHeading as="h2">{{ t('scheduled_task.history') }}</SectionHeading>
          <SkeletonText class="text-xs" width="w-12" />
        </div>
        <RowListSkeleton :count="3" :actions="1" />
      </div>
    </template>

    <template #loading-aside>
      <PanelSection :label="t('scheduled_task.repetitions')" :action-label="t('common.edit')" :action-to="`/scheduled-tasks/${id}/edit`" loading />
      <PanelSection :label="t('scheduled_task.model')" :action-label="t('common.edit')" :action-to="`/scheduled-tasks/${id}/edit`" loading />
      <StatList :items="[{ label: t('scheduled_task.last'), value: null }, { label: t('scheduled_task.created_on'), value: null }]" />
    </template>

    <template #main>
      <template v-if="task">
        <div data-latest-result>
          <SectionHeading as="h2" class="mb-2 px-1">{{ t('scheduled_task.latest_result') }}</SectionHeading>
          <div v-if="latest" class="rounded-xl bg-field ring-1 ring-line">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 pt-3 text-xs text-ink-secondary">
              <time :datetime="latest.run.started_at">{{ fmt(latest.run.started_at) }}</time>
              <RunStatusBadge :status="latest.run.status" />
              <span v-if="latest.run.duration_ms != null">{{ duration(latest.run.duration_ms) }}</span>
            </div>
            <div class="relative max-h-72 overflow-hidden px-4 pt-3 pb-4">
              <RunResult :detail="latest" />
              <div class="pointer-events-none absolute inset-x-0 bottom-0 h-12 bg-gradient-to-t from-field to-transparent" aria-hidden="true" />
            </div>
            <div v-if="latest.run.status === 'success' && latest.run.id != null" class="border-t border-line px-4 py-2">
              <RunQuestion :run-id="latest.run.id" :autofocus="route.query.ask !== undefined" />
            </div>
            <div class="border-t border-line px-4 py-2">
              <Button :as="RouterLink" :to="runLink(latest.run.id)" variant="ghost" size="sm" data-read-more><span>{{ t('scheduled_task.read_more') }}</span><Icon name="lucide:arrow-right" class="h-3.5 w-3.5" /></Button>
            </div>
          </div>
          <div v-else class="rounded-xl px-4 py-6 text-center ring-1 ring-line">
            <p class="text-sm text-ink-tertiary">{{ t('scheduled_task.no_results') }}</p>
            <Button class="mt-3" @click="run"><Icon name="lucide:play" />{{ t('scheduled_task.run_now') }}</Button>
          </div>
        </div>

        <p v-if="(data?.stats.silent_streak ?? 0) > 0 && data?.stats.silent_since" data-silent-streak class="flex items-center gap-2 rounded-lg bg-fill px-3.5 py-2.5 text-sm text-ink-secondary">
          <Icon name="lucide:moon" class="h-4 w-4 shrink-0" />{{ t('scheduled_task.silent_streak', { count: data.stats.silent_streak, date: formatDate(data.stats.silent_since, locale) }) }}
        </p>

        <div data-history>
          <div class="mb-2 flex flex-wrap items-baseline justify-between gap-2 px-1">
            <SectionHeading as="h2">{{ t('scheduled_task.history') }}</SectionHeading>
            <span class="text-xs text-ink-secondary">{{ t('scheduled_task.runs_count', { count: data?.stats.run_count ?? 0 }) }}</span>
          </div>
          <div class="mb-3 px-1" data-history-filter><Tabs v-model="filter" :label="t('common.filter')" :options="filterTabs" /></div>
          <RowListSkeleton v-if="historyLoading && history.length === 0" :count="3" :actions="1" />
          <div v-else-if="history.length === 0" class="rounded-xl px-4 py-6 text-center text-sm text-ink-tertiary ring-1 ring-line">{{ t('scheduled_task.no_results') }}</div>
          <ItemList v-else>
            <ItemRow v-for="item in history" :key="item.id ?? 0" :as="RouterLink" :to="runLink(item.id)" :icon="runIcon(item.status)" :title="fmt(item.started_at)" data-run-row>
              <template #meta>
                <span class="flex items-center gap-2">
                  <span v-if="item.duration_ms != null">{{ duration(item.duration_ms) }}</span>
                  <RunStatusBadge :status="item.status" />
                  <span v-if="!clock || item.trigger === 'manual'" data-run-trigger>{{ t(`enum.task_trigger.${item.trigger}`) }}</span>
                  <span v-if="item.error_message" class="truncate text-danger-ink">{{ item.error_message }}</span>
                  <span v-else-if="item.excerpt" class="truncate">{{ item.excerpt }}</span>
                </span>
              </template>
            </ItemRow>
          </ItemList>
          <Button v-if="hasMore" type="button" variant="tinted" class="mt-3" :disabled="historyLoading" data-show-more @click="showMore">{{ t('scheduled_task.show_more') }}</Button>
          <Button v-if="task.conversation_uuid" :as="RouterLink" :to="`/chat/${task.conversation_uuid}`" variant="ghost" size="sm" class="mt-3">
            <Icon name="lucide:messages-square" class="h-3.5 w-3.5 shrink-0" />{{ t('scheduled_task.view_results') }}
          </Button>
        </div>

        <details data-instructions class="group rounded-xl bg-field ring-1 ring-line" :open="!latest && history.length === 0 && !historyLoading">
          <summary class="flex cursor-pointer list-none items-center justify-between px-4 py-3 text-sm font-semibold text-ink">
            {{ t('scheduled_task.instructions') }}
            <Icon name="lucide:chevron-down" class="h-4 w-4 text-ink-secondary transition-transform group-open:rotate-180" />
          </summary>
          <p class="px-4 pb-4 text-body-sm leading-relaxed whitespace-pre-wrap text-ink-secondary">{{ task.prompt }}</p>
        </details>
      </template>
    </template>

    <template #aside>
      <template v-if="task">
        <PanelSection v-if="!clock" :label="t('form.scheduled_task.trigger')" :action-label="t('common.edit')" :action-to="`/scheduled-tasks/${id}/edit`">
          <p>{{ task.schedule_label }}</p>
          <p v-if="task.keywords.length > 0" class="mt-1 text-caption text-ink-tertiary">{{ t('scheduled_task.trigger.keywords', { keywords: task.keywords.join(', ') }) }}</p>
          <PanelLinks v-if="triggerSource.length > 0" class="mt-2" :links="triggerSource" />
          <p v-else-if="task.trigger === 'feed' || task.trigger === 'calendar'" class="mt-1 text-caption text-ink-tertiary">{{ t(task.trigger === 'feed' ? 'form.scheduled_task.feed_any' : 'form.scheduled_task.calendar_any') }}</p>
          <p v-if="!task.active" class="mt-1 text-caption text-ink-tertiary">{{ t('scheduled_task.paused') }}</p>
        </PanelSection>
        <PanelSection v-if="task.trigger === 'webhook'" :label="t('scheduled_task.webhook.heading')">
          <template v-if="webhookUrl">
            <div class="flex items-start gap-2 rounded-lg bg-fill px-3 py-2">
              <code data-webhook-url class="min-w-0 flex-1 text-caption break-all text-ink">{{ webhookUrl }}</code>
              <CopyButton :text="webhookUrl" :label="t('scheduled_task.webhook.copy')" />
            </div>
            <p class="mt-2 text-caption text-ink-tertiary">{{ t('scheduled_task.webhook.shown_once') }}</p>
          </template>
          <template v-else>
            <p>{{ t(task.has_webhook_token ? 'scheduled_task.webhook.set' : 'scheduled_task.webhook.none') }}</p>
            <Button variant="secondary" class="mt-2" data-webhook-generate @click="generateWebhook">
              <Icon name="lucide:link" />{{ t(task.has_webhook_token ? 'scheduled_task.webhook.regenerate' : 'scheduled_task.webhook.generate') }}
            </Button>
          </template>
        </PanelSection>
        <PanelSection v-if="clock" :label="t('scheduled_task.repetitions')" :action-label="t('common.edit')" :action-to="`/scheduled-tasks/${id}/edit`">
          <p>{{ task.schedule_label }}</p>
          <p v-if="upcoming.length > 0" class="mt-1 text-caption text-ink-tertiary">{{ t('scheduled_task.upcoming', { dates: upcomingDates(upcoming, locale) }) }}</p>
          <p v-else-if="!task.active" class="mt-1 text-caption text-ink-tertiary">{{ t('scheduled_task.paused') }}</p>
        </PanelSection>
        <PanelSection v-if="task.remember" :label="t('scheduled_task.memory_heading')" :empty="!data?.note">
          <template v-if="data?.note">
            <!-- written by the model from what it read: text, never Markdown -->
            <pre data-note class="max-h-56 overflow-auto text-caption whitespace-pre-wrap break-words text-ink-secondary">{{ data.note.content }}</pre>
            <p v-if="data.note.updated_at" class="mt-1 text-caption text-ink-tertiary">{{ t('scheduled_task.memory_updated', { date: formatDayTime(data.note.updated_at, locale) }) }}</p>
            <Button variant="ghost" size="sm" class="mt-2" data-note-clear @click="clearNote"><Icon name="lucide:eraser" class="h-3.5 w-3.5" />{{ t('scheduled_task.memory_clear') }}</Button>
          </template>
          <template v-else>{{ t('scheduled_task.memory_empty') }}</template>
        </PanelSection>
        <PanelSection :label="t('scheduled_task.model')" :action-label="t('common.edit')" :action-to="`/scheduled-tasks/${id}/edit`">
          <p>{{ modelLabel }}</p>
          <p v-if="tier" class="mt-1 text-caption text-ink-tertiary">{{ t(`scheduled_task.privacy.${tier.privacy === 'private' ? 'private' : 'public'}`) }}</p>
        </PanelSection>
        <PanelSection v-if="sourcesRead.length > 0" :label="t('scheduled_task.sources_read')">
          <PanelLinks :links="sourceLinks" />
        </PanelSection>
        <StatList :items="stats" />
      </template>
    </template>
  </DetailPage>
</template>
