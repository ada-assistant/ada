<script setup lang="ts">
import { api, call } from '@/api/client'
import ErrorState from '@/components/ui/ErrorState.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import UsageRows from '@/components/usage/UsageRows.vue'
import { useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { formatCost, formatUsageMonth, type UsageRow } from '@/lib/usage'

const { t, locale } = useTrans()
const { data, loading, error, retry } = useRequest(() => call(api.GET('/api/web/me/usage/history')))
const name = (row: UsageRow) => [row.label, row.model].filter(Boolean).join(' · ') || t('usage.no_model')
</script>

<template>
  <RowListSkeleton v-if="loading" :count="3" :actions="1" />
  <ErrorState v-else-if="error" :error="error" @retry="retry" />
  <p v-else-if="data && data.months.length === 0" class="text-meta text-ink-secondary">{{ t('usage.empty') }}</p>
  <template v-else-if="data">
    <section v-for="month in data.months" :key="month.month" class="grid gap-2">
      <h3 class="flex justify-between gap-4 text-sm font-medium text-ink">
        <span class="first-letter:uppercase">{{ formatUsageMonth(month.month, locale) }}</span>
        <span class="tabular-nums">{{ formatCost(month.total.cost, data.currency, locale) }}</span>
      </h3>
      <UsageRows :rows="month.rows" :currency="data.currency" :name="name" />
    </section>
    <p class="text-caption text-ink-secondary">{{ t('usage.estimate') }}</p>
  </template>
</template>
