<script setup lang="ts">
import { computed } from 'vue'

const props = withDefaults(defineProps<{ percent: number; size?: 'sm' | 'md' }>(), { size: 'md' })
const tone = computed(() => (props.percent >= 100 ? 'bg-danger' : props.percent >= 80 ? 'bg-warning' : 'bg-brand'))
const width = computed(() => Math.max(0, Math.min(100, props.percent)))
</script>

<template>
  <div :class="['progress-track overflow-hidden w-full', size === 'sm' ? 'h-1' : 'h-1.5']" role="progressbar" :aria-valuenow="width" aria-valuemin="0" aria-valuemax="100">
    <div :class="['progress-fill transition-all', tone]" :style="{ width: `${width}%` }" />
  </div>
</template>
