<script setup lang="ts">
import { computed, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, ApiError, call } from '@/api/client'
import CopyButton from '@/components/chat/CopyButton.vue'
import DetailMenu from '@/components/layout/DetailMenu.vue'
import DetailPage from '@/components/layout/DetailPage.vue'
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
import StatList from '@/components/ui/StatList.vue'
import Switch from '@/components/ui/Switch.vue'
import { confirm } from '@/composables/useConfirm'
import { useReauth } from '@/composables/useReauth'
import { guarded, useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { monogram } from '@/lib/monogram'
import { formatDate, formatDayTime } from '@/lib/dates'
import { nextOccurrences, scheduleLabel, upcomingDates } from '@/lib/schedule'
import { timeAgo } from '@/lib/timeAgo'
import { useTiersStore } from '@/stores/tiers'
import { useToastStore } from '@/stores/toasts'

const { t, locale } = useTrans()
const route = useRoute()
const router = useRouter()
const toasts = useToastStore()
const tiers = useTiersStore()
void tiers.load()

const id = computed(() => String(route.params.id))
const params = computed(() => ({ params: { path: { id: id.value } } }))
const { data, loading, error, reload, retry } = useRequest(() => call(api.GET('/api/web/scheduled-tasks/{id}', params.value)))
const task = computed(() => data.value?.task)
const runs = computed(() => data.value?.runs ?? [])

const fmt = (iso: string) => formatDayTime(iso, locale.value)

function duration(ms: number | null | undefined): string {
  if (ms == null) return ''
  if (ms < 1000) return t('scheduled_task.duration.ms', { count: ms })
  if (ms < 60000) return t('scheduled_task.duration.seconds', { count: Math.round(ms / 100) / 10 })
  return t('scheduled_task.duration.minutes', { min: Math.floor(ms / 60000), sec: Math.round((ms % 60000) / 1000) })
}

const runIcon = (status: string) => (status === 'success' ? 'lucide:circle-check' : status === 'failure' ? 'lucide:triangle-alert' : 'lucide:loader')

// the server computes the next three runs (it knows the cron); the browser-side rule only covers an older answer
const upcoming = computed(() => {
  const x = task.value
  if (!x || !x.active) return []
  if (data.value?.upcoming_run_at) return data.value.upcoming_run_at.map((iso) => new Date(iso))
  if (x.has_advanced_cron) return x.next_run_at ? [new Date(x.next_run_at)] : []
  return nextOccurrences(x, new Date(), 3)
})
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
const reauth = useReauth(`/scheduled-tasks/${id.value}`)

async function generateWebhook(): Promise<void> {
  if (task.value?.has_webhook_token && !(await confirm(t('scheduled_task.webhook.regenerate_confirm')))) return
  try {
    webhookUrl.value = (await call(api.POST('/api/web/scheduled-tasks/{id}/webhook-token', params.value))).url
  } catch (e) {
    if (await reauth(e)) return
    if (!(e instanceof ApiError)) throw e
    toasts.error(e.message)
    return
  }
  await reload()
}

const lastRun = computed(() => runs.value[0]?.started_at ?? task.value?.last_run_at ?? null)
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
      <Button @click="run"><Icon name="lucide:play" />{{ t('scheduled_task.run_now') }}</Button>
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
        <div>
          <SectionHeading as="h2" class="mb-2 px-1">{{ t('scheduled_task.instructions') }}</SectionHeading>
          <p class="rounded-xl bg-field p-4 text-body-sm leading-relaxed whitespace-pre-wrap text-ink-secondary ring-1 ring-line">{{ task.prompt }}</p>
        </div>

        <div>
          <div class="mb-2 flex items-baseline justify-between px-1">
            <SectionHeading as="h2">{{ t('scheduled_task.history') }}</SectionHeading>
            <span class="text-xs text-ink-secondary">{{ t('scheduled_task.runs_count', { count: runs.length }) }}</span>
          </div>
          <div v-if="runs.length === 0" class="rounded-xl px-4 py-6 text-center text-sm text-ink-tertiary ring-1 ring-line">{{ t('scheduled_task.no_results') }}</div>
          <ItemList v-else>
            <ItemRow v-for="(item, index) in runs" :key="item.id ?? index" :icon="runIcon(item.status)" :title="fmt(item.started_at)">
              <template #meta>
                <span class="flex items-center gap-2">
                  <span v-if="item.duration_ms != null">{{ duration(item.duration_ms) }}</span>
                  <RunStatusBadge :status="item.status" />
                  <span v-if="!clock || item.trigger === 'manual'" data-run-trigger>{{ t(`enum.task_trigger.${item.trigger}`) }}</span>
                  <span v-if="item.error_message" class="truncate text-danger-ink">{{ item.error_message }}</span>
                </span>
              </template>
              <template v-if="item.conversation_uuid" #actions>
                <Button :as="RouterLink" :to="`/chat/${item.conversation_uuid}`" variant="ghost" size="sm" collapse :aria-label="t('scheduled_task.view_run')"><span class="hidden sm:inline">{{ t('scheduled_task.view_run') }}</span><Icon name="lucide:arrow-right" class="h-3.5 w-3.5" /></Button>
              </template>
            </ItemRow>
          </ItemList>
          <Button v-if="task.conversation_uuid" :as="RouterLink" :to="`/chat/${task.conversation_uuid}`" variant="tinted" class="mt-3">
            <Icon name="lucide:messages-square" class="h-3.5 w-3.5 shrink-0" />{{ t('scheduled_task.view_results') }}
          </Button>
        </div>
      </template>
    </template>

    <template #aside>
      <template v-if="task">
        <PanelSection v-if="!clock" :label="t('form.scheduled_task.trigger')" :action-label="t('common.edit')" :action-to="`/scheduled-tasks/${id}/edit`">
          <p>{{ data?.schedule_label || scheduleLabel(task, locale) }}</p>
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
          <p>{{ data?.schedule_label || scheduleLabel(task, locale) }}</p>
          <p v-if="upcoming.length > 0" class="mt-1 text-caption text-ink-tertiary">{{ t('scheduled_task.upcoming', { dates: upcomingDates(upcoming, locale) }) }}</p>
          <p v-else-if="!task.active" class="mt-1 text-caption text-ink-tertiary">{{ t('scheduled_task.paused') }}</p>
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
