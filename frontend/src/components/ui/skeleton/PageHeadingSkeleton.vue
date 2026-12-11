<script setup lang="ts">
import Icon from '../Icon.vue'
import Skeleton from '../Skeleton.vue'
import SkeletonGroup from '../SkeletonGroup.vue'
import SkeletonText from '../SkeletonText.vue'

// icon: the tile is already known from the route; bar: the card under the heading
defineProps<{ icon?: string | null; bar?: boolean }>()
</script>

<template>
  <SkeletonGroup class="mb-6">
    <div class="flex items-start gap-5">
      <span v-if="icon" class="flex h-11 w-11 shrink-0 items-center justify-center rounded-[10px] bg-fill ring-1 ring-line">
        <Icon :name="icon" class="h-5 w-5 text-ink-secondary" />
      </span>
      <Skeleton v-else class="h-11 w-11 shrink-0 rounded-[10px]" />
      <div class="min-w-0 flex-1">
        <SkeletonText class="text-2xl font-semibold tracking-tight" width="w-1/3" />
        <SkeletonText class="mt-1 text-body-sm" width="w-2/3" />
      </div>
    </div>
    <!-- the bar's own box when the page says what is in it, a block of its height when it does not -->
    <div v-if="$slots.bar" class="mt-5 flex flex-wrap items-center justify-between gap-x-3 gap-y-2 rounded-xl bg-field py-3 pr-3 pl-4 text-meta text-ink-secondary shadow-xs ring-1 ring-line"><slot name="bar" /></div>
    <Skeleton v-else-if="bar" data-skeleton-bar class="mt-5 h-[54px] w-full rounded-xl" />
  </SkeletonGroup>
</template>
