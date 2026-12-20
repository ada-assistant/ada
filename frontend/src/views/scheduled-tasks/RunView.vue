<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { api, ApiError, call } from '@/api/client'
import type { components } from '@/api/schema'
import AssistantMessage from '@/components/chat/AssistantMessage.vue'
import DetailMenu from '@/components/layout/DetailMenu.vue'
import DetailPage from '@/components/layout/DetailPage.vue'
import RunQuestion from '@/components/scheduled-tasks/RunQuestion.vue'
import RunResult from '@/components/scheduled-tasks/RunResult.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import PanelSection from '@/components/ui/PanelSection.vue'
import RunStatusBadge from '@/components/ui/RunStatusBadge.vue'
import Banner from '@/components/ui/Banner.vue'
import { mercure } from '@/composables/useMercure'
import { guarded } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { type ConversationState, emptyState, hydrate, reduce } from '@/lib/conversationReducer'
import { formatDayTime } from '@/lib/dates'
import { isConversationEvent } from '@/lib/events'
import { keepScroll } from '@/lib/pageScroll'
import { useTaskRunsStore } from '@/stores/taskRuns'
import { useTiersStore } from '@/stores/tiers'
import { useToastStore } from '@/stores/toasts'

type Detail = components['schemas']['ScheduledTaskRunDetailResource']

const { t, locale } = useTrans()
const route = useRoute()
const toasts = useToastStore()
const tiers = useTiersStore()
void tiers.load()
const taskRuns = useTaskRunsStore()

const taskId = computed(() => String(route.params.id))
const runId = computed(() => String(route.params.runId))
const data = ref<Detail | null>(null)
const loading = ref(true)
const error = ref<ApiError | null>(null)

async function load(): Promise<void> {
  try {
    data.value = await call(api.GET('/api/web/scheduled-tasks/{id}/runs/{runId}', { params: { path: { id: taskId.value, runId: runId.value } } }))
    error.value = null
    markRead(data.value.run.conversation_uuid)
    await follow(data.value)
  } catch (e) {
    if (!(e instanceof ApiError)) throw e
    error.value = e
  } finally {
    loading.value = false
  }
}

// reading the result reads the channel, so the sidebar dot and the inbox entry go out; an empty body, like the chat's own mark
let marked: string | null = null
function markRead(uuid: string | null | undefined): void {
  if (!uuid || marked === uuid) return
  marked = uuid
  void fetch(`/api/web/conversations/${uuid}/read`, { method: 'POST', keepalive: true }).catch(() => {
    marked = null
  })
}

// a run still going is followed in its conversation: the same events and the same reducer as the chat
const live = ref<ConversationState | null>(null)
let unsubscribe: (() => void) | undefined

function stopFollowing(): void {
  unsubscribe?.()
  unsubscribe = undefined
  live.value = null
}

async function follow(detail: Detail): Promise<void> {
  stopFollowing()
  const conversationId = detail.run.conversation_id
  if (detail.run.status !== 'running' || conversationId == null || !detail.run.conversation_uuid) return

  // the bubble that was already building when the page opened comes with the conversation; its past runs stay out of it
  live.value = { ...emptyState(), conversationId, busy: true, typing: true }
  unsubscribe = mercure.subscribe((event) => {
    if (!live.value || !isConversationEvent(event)) return
    live.value = reduce(live.value, event)
    if (event.type === 'turn_complete' && event.conversation_id === conversationId) void load()
  })
  try {
    const conversation = await call(api.GET('/api/web/conversations/{uuid}', { params: { path: { uuid: detail.run.conversation_uuid } } }))
    const started = hydrate(conversation)
    if (live.value) live.value = { ...live.value, messages: [...started.messages.filter((m) => m.streaming), ...live.value.messages], typing: live.value.typing && started.typing }
  } catch (e) {
    if (!(e instanceof ApiError)) throw e
  }
}

const bubble = computed(() => live.value?.messages.filter((m) => m.role === 'assistant' && !m.error).at(-1) ?? null)
onBeforeUnmount(stopFollowing)
// the run ended while the stream was not heard (a drop, a reaped run): the event of the user's own topic says so
watch(
  () => taskRuns.finished,
  () => {
    if (data.value?.run.status === 'running') void load()
  },
)

// moving to the previous or next run is a change of URL on the same page
watch(runId, () => void load(), { immediate: true })

const run = computed(() => data.value?.run)
// only a run that delivered a text can be asked about: not one going, silent or failed
const askable = computed(() => run.value?.status === 'success' && !!(data.value?.message?.content || data.value?.output))
const duration = computed(() => (run.value?.duration_ms == null ? null : formatDuration(run.value.duration_ms)))
const formatDuration = (ms: number) => (ms < 1000 ? t('scheduled_task.duration.ms', { count: ms }) : ms < 60000 ? t('scheduled_task.duration.seconds', { count: Math.round(ms / 100) / 10 }) : t('scheduled_task.duration.minutes', { min: Math.floor(ms / 60000), sec: Math.round((ms % 60000) / 1000) }))
const tierLabel = computed(() => tiers.byName(data.value?.message?.model)?.label ?? data.value?.message?.model ?? null)
const threadLink = computed(() => (run.value?.conversation_uuid ? `/chat/${run.value.conversation_uuid}${data.value?.message?.id ? `#message-${data.value.message.id}` : ''}` : null))
const runTo = (id: number | null | undefined) => ({ name: 'scheduled-task-run', params: { id: taskId.value, runId: id ?? 0 } })

async function retry(): Promise<void> {
  if (await guarded(() => call(api.POST('/api/web/scheduled-tasks/{id}/runs/{runId}/retry', { params: { path: { id: taskId.value, runId: runId.value } } })))) {
    toasts.success(t('scheduled_task.flash.retry'))
  }
}
</script>

<template>
  <DetailPage
    :parent-label="data?.task_title ?? t('scheduled_task.heading')"
    :parent-to="`/scheduled-tasks/${taskId}`"
    :title="run ? formatDayTime(run.started_at, locale) : null"
    :loading="loading"
    :error="error"
    @retry="load"
  >
    <template #menu>
      <DetailMenu :title="t('scheduled_task.run_options')">
        <MenuItem :as="RouterLink" :to="`/scheduled-tasks/${taskId}/edit`" data-menu-edit><Icon name="lucide:square-pen" class="h-4 w-4 shrink-0" />{{ t('scheduled_task.edit') }}</MenuItem>
        <MenuItem class="disabled:opacity-50" :disabled="run?.status === 'running'" data-menu-retry @click="retry"><Icon name="lucide:rotate-cw" class="h-4 w-4 shrink-0" />{{ t('scheduled_task.run_retry') }}</MenuItem>
        <MenuItem v-if="threadLink" :as="RouterLink" :to="threadLink" data-menu-thread><Icon name="lucide:messages-square" class="h-4 w-4 shrink-0" />{{ t('scheduled_task.run_in_thread') }}</MenuItem>
      </DetailMenu>
    </template>

    <template #badge><RunStatusBadge v-if="run" :status="run.status" /></template>

    <template #main>
      <template v-if="data">
        <template v-if="run?.status === 'running'">
          <AssistantMessage v-if="bubble" :message="bubble" :is-last="true" scheduled />
          <Banner v-else tone="info" icon="lucide:loader" data-running>{{ t('scheduled_task.running') }}</Banner>
        </template>
        <RunResult v-else :detail="data" />
        <RunQuestion v-if="askable" :run-id="data.run.id as number" :autofocus="route.query.ask !== undefined" />
        <nav v-if="data.previous_id || data.next_id" data-run-pager class="flex items-center justify-between gap-2" :aria-label="t('scheduled_task.runs_pager')">
          <Button v-if="data.previous_id" :as="RouterLink" :to="runTo(data.previous_id)" variant="ghost" size="sm" data-previous :aria-label="t('scheduled_task.run_previous')" @click="keepScroll()"><Icon name="lucide:chevron-left" class="h-4 w-4" />{{ t('scheduled_task.run_previous_short') }}</Button>
          <span v-else />
          <Button v-if="data.next_id" :as="RouterLink" :to="runTo(data.next_id)" variant="ghost" size="sm" data-next :aria-label="t('scheduled_task.run_next')" @click="keepScroll()">{{ t('scheduled_task.run_next_short') }}<Icon name="lucide:chevron-right" class="h-4 w-4" /></Button>
        </nav>
        <details v-if="data.trigger_payload" data-trigger-payload class="rounded-xl bg-field ring-1 ring-line">
          <summary class="cursor-pointer px-4 py-3 text-sm font-semibold text-ink">{{ t('scheduled_task.run_trigger_data') }}</summary>
          <!-- third-party content (article titles, a webhook body): text, never Markdown -->
          <pre class="px-4 pb-4 text-caption whitespace-pre-wrap break-words text-ink-secondary">{{ data.trigger_payload }}</pre>
        </details>
      </template>
    </template>

    <template #aside>
      <PanelSection v-if="run" :label="t('scheduled_task.run_details')">
        <dl class="flex flex-col gap-1.5 text-xs">
          <div class="flex justify-between gap-4"><dt>{{ t('scheduled_task.run_trigger') }}</dt><dd class="text-ink">{{ t(`enum.task_trigger.${run.trigger}`) }}</dd></div>
          <div v-if="duration" class="flex justify-between gap-4"><dt>{{ t('scheduled_task.run_duration') }}</dt><dd class="text-ink">{{ duration }}</dd></div>
          <div v-if="tierLabel" class="flex justify-between gap-4"><dt>{{ t('scheduled_task.model') }}</dt><dd class="text-ink">{{ tierLabel }}</dd></div>
        </dl>
      </PanelSection>
      <div v-if="data" class="flex flex-col gap-2">
        <Button variant="secondary" data-retry :disabled="run?.status === 'running'" @click="retry"><Icon name="lucide:rotate-cw" />{{ t('scheduled_task.run_retry') }}</Button>
        <Button v-if="threadLink" :as="RouterLink" :to="threadLink" variant="ghost" data-thread><Icon name="lucide:messages-square" />{{ t('scheduled_task.run_in_thread') }}</Button>
      </div>
    </template>
  </DetailPage>
</template>
