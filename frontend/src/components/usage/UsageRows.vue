<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import { useTrans } from '@/composables/useTrans'
import { formatCost, usageFigures, usageWeight, type UsageRow } from '@/lib/usage'

const props = defineProps<{ rows: UsageRow[]; currency: string; name: (row: UsageRow) => string; to?: (row: UsageRow) => RouteLocationRaw | null }>()

const { t, locale } = useTrans()
const max = computed(() => Math.max(1, ...props.rows.map(usageWeight)))
const share = (row: UsageRow) => `${Math.round((usageWeight(row) / max.value) * 100)}%`
</script>

<template>
  <ul class="grid gap-3">
    <li v-for="row in rows" :key="`${row.key}|${row.model}`" class="grid gap-1" data-usage-row>
      <div class="flex flex-wrap items-baseline justify-between gap-x-4 text-meta">
        <RouterLink v-if="to?.(row)" :to="to(row)!" class="min-w-0 truncate font-medium text-ink underline-offset-2 hover:underline">{{ name(row) }}</RouterLink>
        <span v-else class="min-w-0 truncate font-medium text-ink">{{ name(row) }}</span>
        <span class="text-ink-secondary tabular-nums">{{ t('usage.figures', usageFigures(row, locale)) }} · {{ formatCost(row.cost, currency, locale) }}</span>
      </div>
      <div class="progress-track h-1 w-full overflow-hidden" aria-hidden="true">
        <div class="progress-fill bg-brand" :style="{ width: share(row) }" />
      </div>
    </li>
  </ul>
</template>
