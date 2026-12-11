<script setup lang="ts">
import { computed } from 'vue'
import { useTrans } from '@/composables/useTrans'
import { formatCompact } from '@/lib/numbers'

const props = defineProps<{ used: number; budget: number }>()
const { t, locale } = useTrans()

const RADIUS = 6
const LENGTH = 2 * Math.PI * RADIUS

const percent = computed(() => Math.round((props.used / props.budget) * 100))
const tone = computed(() => (percent.value >= 100 ? 'text-danger-ink' : percent.value >= 80 ? 'text-warning-ink' : 'text-ink-secondary'))
const label = computed(() => t('chat.composer.context', { percent: percent.value, used: formatCompact(props.used, locale.value), budget: formatCompact(props.budget, locale.value) }))
</script>

<template>
  <span role="img" :aria-label="label" :title="label" :class="['inline-flex shrink-0 items-center gap-1 text-xs font-medium tabular-nums', tone]">
    <svg viewBox="0 0 16 16" class="h-[18px] w-[18px] -rotate-90" fill="none" stroke-width="2" aria-hidden="true">
      <circle cx="8" cy="8" :r="RADIUS" class="stroke-line-strong" />
      <circle cx="8" cy="8" :r="RADIUS" stroke="currentColor" stroke-linecap="round" :stroke-dasharray="LENGTH" :stroke-dashoffset="LENGTH * (1 - Math.min(1, used / budget))" />
    </svg>
    <!-- the figure only once it matters: a ring is enough while there is room -->
    <span v-if="percent >= 80">{{ percent }}%</span>
  </span>
</template>
