<script setup lang="ts">
import { computed, ref } from 'vue'
import { api, call } from '@/api/client'
import Banner from '@/components/ui/Banner.vue'
import Button from '@/components/ui/Button.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Progress from '@/components/ui/Progress.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import SkeletonText from '@/components/ui/SkeletonText.vue'
import { useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { formatDate, formatNumber } from '@/lib/dates'
import UsageHistory from './UsageHistory.vue'

const { t, locale } = useTrans()
// asked for only once opened
const history = ref(false)
const { data, loading, error, retry } = useRequest(() => call(api.GET('/api/web/me/usage')))
const nf = (value: number) => formatNumber(value, locale.value)
const reset = computed(() => (data.value ? formatDate(data.value.reset_date, locale.value, { dateStyle: 'long' }) : ''))

const rows = computed(() => {
  const u = data.value
  if (!u) return []
  const row = (label: string, used: number, quota: number) => ({
    label,
    used,
    quota,
    percent: quota > 0 ? Math.min(100, Math.round((used / quota) * 100)) : 0,
    left: Math.max(0, quota - used),
  })
  return [row(t('profile.quota.input'), u.input_used, u.input_quota), row(t('profile.quota.output'), u.output_used, u.output_quota)]
})
</script>

<template>
  <FormSection v-if="data" id="usage" :title="t('profile.tab.usage')" :description="t('profile.usage.resets', { date: reset })">
    <Banner v-if="data.is_exhausted" tone="danger" icon="lucide:circle-alert">{{ t('profile.quota.exhausted', { date: reset }) }}</Banner>
    <div v-for="row in rows" :key="row.label">
      <div class="mb-1.5 flex items-center justify-between text-meta">
        <span class="text-ink-secondary">{{ row.label }}</span>
        <span class="font-medium text-ink tabular-nums">{{ nf(row.used) }} / {{ nf(row.quota) }}</span>
      </div>
      <Progress :percent="row.percent" />
      <p class="mt-1 text-xs text-ink-secondary">{{ t('profile.usage.remaining', { percent: row.percent, left: nf(row.left) }) }}</p>
    </div>
    <p class="text-meta text-ink-secondary">{{ t('profile.quota.note') }}</p>
    <div>
      <Button type="button" variant="secondary" :aria-expanded="history" data-history @click="history = !history">{{ t('usage.history') }}</Button>
    </div>
    <UsageHistory v-if="history" />
  </FormSection>
  <!-- the labels, the bars' tracks and the note are static: the figures and the reset date are what is awaited -->
  <FormSection v-else-if="loading" id="usage" :title="t('profile.tab.usage')" aria-busy="true">
    <template #description><SkeletonText class="max-w-[24ch]" width="w-full" /></template>
    <div v-for="label in [t('profile.quota.input'), t('profile.quota.output')]" :key="label">
      <div class="mb-1.5 flex items-center justify-between text-meta">
        <span class="text-ink-secondary">{{ label }}</span>
        <Skeleton data-skeleton-figure class="h-3 w-24" />
      </div>
      <Progress :percent="0" />
      <SkeletonText class="mt-1 text-xs" width="w-1/2" />
    </div>
    <p class="text-meta text-ink-secondary">{{ t('profile.quota.note') }}</p>
  </FormSection>
  <div v-else-if="error" id="usage"><ErrorState :error="error" @retry="retry" /></div>
</template>
