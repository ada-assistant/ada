<script setup lang="ts">
import { computed, ref } from 'vue'
import { api, call } from '@/api/client'
import type { components } from '@/api/schema'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import FormSection from '@/components/ui/FormSection.vue'
import ItemList from '@/components/ui/ItemList.vue'
import ItemRow from '@/components/ui/ItemRow.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import { guarded, useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { withReauth } from '@/lib/reauth'
import { useToastStore } from '@/stores/toasts'

type Outcome = components['schemas']['AdminDiagnosticResultResource']
type Level = components['schemas']['AdminDiagnosticFindingResource']['level']

const variants = { ok: 'success', info: 'neutral', warning: 'warning', error: 'danger' } as const satisfies Record<Level, string>

const { t } = useTrans()
const toasts = useToastStore()
const diagnostics = useRequest(() => call(api.GET('/api/web/admin/diagnostics')))
const data = computed(() => diagnostics.data.value)
const busy = ref<string | null>(null)

const tries = computed(() => [
  { id: 'mail', label: t('admin.diagnostics.try_mail'), run: () => call(api.POST('/api/web/admin/diagnostics/mail')) },
  { id: 'push', label: t('admin.diagnostics.try_push'), run: () => call(api.POST('/api/web/admin/diagnostics/push')) },
  ...(data.value?.models ?? []).map((name) => ({
    id: `model:${name}`,
    label: t('admin.diagnostics.try_model', { name }),
    run: () => call(api.POST('/api/web/admin/diagnostics/models/{name}', { params: { path: { name } } })),
  })),
])

async function attempt(id: string, run: () => Promise<Outcome>): Promise<void> {
  busy.value = id
  await guarded(async () => {
    const outcome = await withReauth(run)
    if (outcome.ok) toasts.success(t('admin.diagnostics.succeeded', { ms: outcome.duration_ms }))
    else if (id === 'push' && data.value?.push_subscriptions === 0) toasts.error(t('admin.diagnostics.no_subscription'))
    else toasts.error(t('admin.diagnostics.failed', { error: outcome.error_class ?? t('admin.diagnostics.refused') }))
  })
  busy.value = null
}
</script>

<template>
  <ErrorState v-if="diagnostics.error.value && !data" :error="diagnostics.error.value" @retry="diagnostics.retry" />
  <RowListSkeleton v-else-if="!data" :count="6" />
  <template v-else>
    <FormSection :title="t('admin.diagnostics.findings')">
      <ItemList>
        <!-- the sentence is the point: it wraps, so it is not an ItemRow title that truncates -->
        <li v-for="(finding, index) in data.findings" :key="index" :data-finding="finding.id" class="flex items-start gap-3 px-3 py-2.5 text-sm text-ink">
          <Badge :variant="variants[finding.level]">{{ t(`admin.diagnostics.level.${finding.level}`) }}</Badge>
          <span class="min-w-0 flex-1 text-pretty">{{ finding.label }}</span>
        </li>
      </ItemList>
    </FormSection>

    <FormSection :title="t('admin.diagnostics.tries')" :description="t('admin.diagnostics.tries_help')">
      <ItemList>
        <ItemRow v-for="entry in tries" :key="entry.id" :title="entry.label">
          <template #actions><Button variant="ghost" size="sm" :data-try="entry.id" :disabled="busy !== null" @click="attempt(entry.id, entry.run)">{{ t('admin.diagnostics.try') }}</Button></template>
        </ItemRow>
      </ItemList>
    </FormSection>
  </template>
</template>
