<script setup lang="ts">
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import SectionHeading from './SectionHeading.vue'
import SkeletonText from './SkeletonText.vue'

// loading: the label and the action are the page's own, the body is lines of what is still to come
withDefaults(defineProps<{ label: string; actionLabel?: string | null; actionTo?: RouteLocationRaw | null; empty?: boolean; loading?: boolean; lines?: number }>(), { lines: 2 })
</script>

<template>
  <div :class="['flex flex-col gap-2 rounded-xl p-4 ring-1 ring-line', !empty && 'bg-field shadow-xs']">
    <div class="flex items-center justify-between gap-2">
      <SectionHeading>{{ label }}</SectionHeading>
      <RouterLink v-if="actionLabel && actionTo" :to="actionTo" class="shrink-0 text-xs font-medium text-brand-ink hover:underline">{{ actionLabel }}</RouterLink>
    </div>
    <div v-if="loading" class="text-meta leading-relaxed" aria-hidden="true">
      <SkeletonText v-for="i in lines" :key="i" data-skeleton-line :width="i === lines ? 'w-2/3' : 'w-full'" />
    </div>
    <div v-else :class="['text-meta leading-relaxed', empty ? 'text-ink-tertiary' : 'text-ink-secondary']"><slot /></div>
  </div>
</template>
