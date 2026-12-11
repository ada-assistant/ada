<script setup lang="ts">
import Skeleton from './Skeleton.vue'

// a null value is one still on its way: the label is real, the figure a bar
defineProps<{ items: { label: string; value: string | number | null }[] }>()
</script>

<template>
  <dl class="flex flex-col gap-2 px-1 text-xs">
    <div v-for="item in items" :key="item.label" class="flex items-baseline justify-between gap-4">
      <dt class="text-ink-secondary">{{ item.label }}</dt>
      <dd v-if="item.value !== null" class="min-w-0 truncate text-right tabular-nums text-ink">{{ item.value }}</dd>
      <dd v-else class="flex h-4 items-center" aria-hidden="true"><Skeleton data-skeleton-stat class="h-2.5 w-16" /></dd>
    </div>
  </dl>
</template>
