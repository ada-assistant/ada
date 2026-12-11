<script setup lang="ts">
import Skeleton from '../Skeleton.vue'
import SkeletonGroup from '../SkeletonGroup.vue'
import SkeletonText from '../SkeletonText.vue'

withDefaults(defineProps<{ count?: number; icon?: boolean; actions?: number; meta?: boolean }>(), { count: 3, icon: true, actions: 0, meta: true })
</script>

<template>
  <SkeletonGroup class="overflow-hidden rounded-xl bg-field p-1 shadow-xs ring-1 ring-line">
    <div v-for="i in count" :key="i" data-skeleton-row class="relative flex min-h-[52px] items-center not-first:before:absolute not-first:before:inset-x-3 not-first:before:top-0 not-first:before:h-px not-first:before:bg-line">
      <div class="flex min-h-[52px] min-w-0 flex-1 items-center gap-3 py-2 pr-2 pl-3">
        <Skeleton v-if="icon" data-skeleton-icon class="h-[18px] w-[18px] shrink-0" />
        <span class="min-w-0 flex-1">
          <SkeletonText class="text-sm font-medium" :width="i % 2 ? 'w-2/5' : 'w-1/3'" />
          <SkeletonText v-if="meta" class="text-xs" :width="i % 2 ? 'w-3/5' : 'w-1/2'" />
        </span>
      </div>
      <span v-if="actions > 0" class="flex shrink-0 items-center gap-0.5 pr-2">
        <Skeleton v-for="a in actions" :key="a" data-skeleton-action class="h-8 w-8" />
      </span>
    </div>
  </SkeletonGroup>
</template>
