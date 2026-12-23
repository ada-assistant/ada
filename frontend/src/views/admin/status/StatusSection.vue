<script setup lang="ts">
import { computed, ref } from 'vue'
import { api, call } from '@/api/client'
import type { components } from '@/api/schema'
import Badge from '@/components/ui/Badge.vue'
import Banner from '@/components/ui/Banner.vue'
import Button from '@/components/ui/Button.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import FormSection from '@/components/ui/FormSection.vue'
import ItemList from '@/components/ui/ItemList.vue'
import ItemRow from '@/components/ui/ItemRow.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import { confirm } from '@/composables/useConfirm'
import { guarded, useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { formatDateTime, formatDuration } from '@/lib/dates'
import { withReauth } from '@/lib/reauth'
import { useToastStore } from '@/stores/toasts'

type Failed = components['schemas']['AdminFailedMessageResource']

const { t, locale } = useTrans()
const toasts = useToastStore()

const status = useRequest(() => call(api.GET('/api/web/admin/status')))
const failed = useRequest(() => call(api.GET('/api/web/admin/failed-messages')))
const busy = ref<string | null>(null)

const data = computed(() => status.data.value)
const ago = (seconds: number) => t('admin.status.ago', { duration: formatDuration(seconds * 1000, locale.value) })

const failedMeta = (message: Failed) =>
  [
    message.failed_at ? formatDateTime(message.failed_at, locale.value) : null,
    message.transport,
    message.error_class?.split('\\').pop(),
    message.conversation_id ? t('admin.status.failed.conversation', { id: String(message.conversation_id) }) : null,
    message.task_id ? t('admin.status.failed.task', { id: String(message.task_id) }) : null,
  ]
    .filter(Boolean)
    .join(' · ')

const refresh = () => Promise.all([status.reload(), failed.reload()])

async function act(message: Failed, action: () => Promise<unknown>, done: string): Promise<void> {
  busy.value = message.id
  if (await guarded(() => withReauth(action))) toasts.success(done)
  // read again whatever happened: the message may be gone already
  await refresh()
  busy.value = null
}

const retry = (message: Failed) => act(message, () => call(api.POST('/api/web/admin/failed-messages/{id}/retry', { params: { path: { id: message.id } } })), t('admin.status.failed.retried'))

async function remove(message: Failed): Promise<void> {
  if (!(await confirm(t('admin.status.failed.delete_confirm')))) return
  await act(message, () => call(api.DELETE('/api/web/admin/failed-messages/{id}', { params: { path: { id: message.id } } })), t('admin.status.failed.deleted'))
}
</script>

<template>
  <ErrorState v-if="status.error.value && !data" :error="status.error.value" @retry="status.retry" />
  <RowListSkeleton v-else-if="!data" :count="6" />
  <template v-else>
    <Banner :tone="data.ok ? 'success' : 'danger'" :icon="data.ok ? 'lucide:circle-check' : 'lucide:triangle-alert'">
      {{ t(data.ok ? 'admin.status.healthy' : 'admin.status.unhealthy', { version: data.version }) }}
    </Banner>
    <Banner v-if="data.late_tasks > 0" tone="warning" icon="lucide:clock">{{ t('admin.status.late_tasks', { count: data.late_tasks }) }}</Banner>

    <FormSection :title="t('admin.status.checks')">
      <template #aside><Button variant="ghost" size="sm" data-refresh @click="refresh">{{ t('admin.status.refresh') }}</Button></template>
      <ItemList>
        <ItemRow v-for="check in data.checks" :key="check.name" :title="check.label" :meta="check.detail || null">
          <template #actions><Badge :variant="check.ok ? 'success' : 'danger'">{{ t(check.ok ? 'admin.status.ok' : 'admin.status.failing') }}</Badge></template>
        </ItemRow>
      </ItemList>
    </FormSection>

    <FormSection :title="t('admin.status.processes')">
      <ItemList v-if="data.processes.length">
        <ItemRow
          v-for="process in data.processes"
          :key="`${process.kind}:${process.host}:${process.serves}`"
          :title="process.serves"
          :meta="[process.host, ago(process.beat_seconds_ago), process.busy_for_seconds == null ? null : t('admin.status.busy', { duration: formatDuration(process.busy_for_seconds * 1000, locale) })].filter(Boolean).join(' · ')"
          :icon="process.kind === 'worker' ? 'lucide:cog' : 'lucide:radio'"
        >
          <template #actions><Badge :variant="process.alive ? 'success' : 'danger'">{{ t(process.alive ? 'admin.status.alive' : 'admin.status.dead') }}</Badge></template>
        </ItemRow>
      </ItemList>
      <p v-else class="text-sm text-ink-secondary">{{ t('admin.status.no_processes') }}</p>
    </FormSection>

    <FormSection :title="t('admin.status.queues')">
      <ItemList v-if="data.queues.length">
        <ItemRow v-for="queue in data.queues" :key="queue.name" :title="queue.name" :meta="t('admin.status.messages', { count: queue.messages })" />
      </ItemList>
      <p v-else class="text-sm text-ink-secondary">{{ t('admin.status.queues_empty') }}</p>
    </FormSection>

    <FormSection v-if="data.jobs.length" :title="t('admin.status.jobs')">
      <ItemList>
        <ItemRow v-for="job in data.jobs" :key="job.name" :title="job.name" :meta="ago(job.last_run_seconds_ago)">
          <template #actions>
            <Badge v-if="job.last_failure" variant="danger">{{ t('admin.status.job_failed', { date: formatDateTime(job.last_failure, locale) }) }}</Badge>
          </template>
        </ItemRow>
      </ItemList>
    </FormSection>
  </template>

  <FormSection :title="t('admin.status.failed.title')" :description="t('admin.status.failed.help')">
    <ErrorState v-if="failed.error.value && !failed.data.value" :error="failed.error.value" @retry="failed.retry" />
    <RowListSkeleton v-else-if="!failed.data.value" :count="3" :actions="2" />
    <p v-else-if="failed.data.value.messages.length === 0" class="text-sm text-ink-secondary">{{ t('admin.status.failed.empty') }}</p>
    <template v-else>
      <ItemList>
        <ItemRow v-for="message in failed.data.value.messages" :key="message.id" :title="message.message" :meta="failedMeta(message)" :data-failed="message.id">
          <template #actions>
            <Button v-if="message.replayable" variant="ghost" size="sm" data-retry :disabled="busy !== null" @click="retry(message)">{{ t('admin.status.failed.retry') }}</Button>
            <Button variant="ghost" size="sm" data-delete :disabled="busy !== null" @click="remove(message)">{{ t('common.delete') }}</Button>
          </template>
        </ItemRow>
      </ItemList>
      <p v-if="failed.data.value.total > failed.data.value.messages.length" class="text-sm text-ink-secondary">
        {{ t('admin.status.failed.truncated', { shown: failed.data.value.messages.length, total: failed.data.value.total }) }}
      </p>
    </template>
  </FormSection>
</template>
