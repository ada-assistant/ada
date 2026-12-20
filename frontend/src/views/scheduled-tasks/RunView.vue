<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { api, ApiError, call } from '@/api/client'
import type { components } from '@/api/schema'
import DetailPage from '@/components/layout/DetailPage.vue'
import RunResult from '@/components/scheduled-tasks/RunResult.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import PanelSection from '@/components/ui/PanelSection.vue'
import RunStatusBadge from '@/components/ui/RunStatusBadge.vue'
import { guarded } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { formatDayTime } from '@/lib/dates'
import { keepScroll } from '@/lib/pageScroll'
import { useTiersStore } from '@/stores/tiers'
import { useToastStore } from '@/stores/toasts'

type Detail = components['schemas']['ScheduledTaskRunDetailResource']

const { t, locale } = useTrans()
const route = useRoute()
const toasts = useToastStore()
const tiers = useTiersStore()
void tiers.load()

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

// moving to the previous or next run is a change of URL on the same page
watch(runId, () => void load(), { immediate: true })

const run = computed(() => data.value?.run)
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
    :edit-to="`/scheduled-tasks/${taskId}/edit`"
    :title="run ? formatDayTime(run.started_at, locale) : null"
    :loading="loading"
    :error="error"
    icon="lucide:history"
    @retry="load"
  >
    <template #bar>
      <div class="flex items-center gap-1">
        <Button v-if="data?.previous_id" :as="RouterLink" :to="runTo(data.previous_id)" variant="ghost" size="sm" collapse data-previous :aria-label="t('scheduled_task.run_previous')" @click="keepScroll()"><Icon name="lucide:chevron-left" class="h-4 w-4" /></Button>
        <Button v-if="data?.next_id" :as="RouterLink" :to="runTo(data.next_id)" variant="ghost" size="sm" collapse data-next :aria-label="t('scheduled_task.run_next')" @click="keepScroll()"><Icon name="lucide:chevron-right" class="h-4 w-4" /></Button>
      </div>
      <RunStatusBadge v-if="run" :status="run.status" />
    </template>

    <template #main>
      <template v-if="data">
        <RunResult :detail="data" />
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
