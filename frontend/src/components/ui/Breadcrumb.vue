<script setup lang="ts">
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import { computed } from 'vue'
import { useShell } from '@/composables/useShell'
import SkeletonText from './SkeletonText.vue'

// the title area of a detail or form page: the listing it came from, then where you are
// loading: the tail is a title still on its way
// below sm only the tail shows: the back arrow of PageHeader already stands for the parent. There it would repeat the
// page's own heading right under it, so it waits for that heading to scroll under the bar (PageHeader's threshold)
defineProps<{ parentLabel: string; parentTo: RouteLocationRaw; current: string; loading?: boolean }>()
const shell = useShell()
const headingGone = computed(() => shell.scrollTop.value > 40)
</script>

<template>
  <nav :aria-label="parentLabel" class="flex min-w-0 items-center gap-1.5 text-meta">
    <RouterLink :to="parentTo" class="hidden shrink-0 text-ink-secondary hover:text-ink sm:inline">{{ parentLabel }}</RouterLink>
    <span aria-hidden="true" class="hidden shrink-0 text-ink-tertiary sm:inline">/</span>
    <SkeletonText v-if="loading" data-skeleton-current class="min-w-0 flex-1" width="w-32" />
    <span v-else :class="['truncate font-medium text-ink transition-opacity', !headingGone && 'max-sm:opacity-0']" data-current>{{ current }}</span>
  </nav>
</template>
