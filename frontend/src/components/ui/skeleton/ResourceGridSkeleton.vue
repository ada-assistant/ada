<script setup lang="ts">
import Icon from '../Icon.vue'
import Skeleton from '../Skeleton.vue'
import SkeletonGroup from '../SkeletonGroup.vue'
import SkeletonText from '../SkeletonText.vue'

// meta: text is a line, badges two pills; icon: a name when the tile is known, else a bar
withDefaults(defineProps<{ count?: number; meta?: 'text' | 'badges' | boolean; icon?: string | null }>(), { count: 4, meta: false, icon: null })
</script>

<template>
  <SkeletonGroup class="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
    <div v-for="i in count" :key="i" data-skeleton-card class="flex items-start gap-3 rounded-xl bg-field py-3 pr-2.5 pl-3.5 shadow-xs ring-1 ring-line">
      <span v-if="icon" class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-fill ring-1 ring-line">
        <Icon :name="icon" class="h-[18px] w-[18px] text-ink-secondary" />
      </span>
      <Skeleton v-else class="h-9 w-9 shrink-0" />
      <div class="min-w-0 flex-1">
        <SkeletonText class="text-ui font-semibold" width="w-2/5" />
        <SkeletonText class="text-meta leading-[1.45]" width="w-4/5" />
        <div v-if="meta" data-skeleton-meta class="mt-1.5 flex min-w-0 items-center gap-2 text-xs">
          <template v-if="meta === 'badges'">
            <Skeleton class="h-5 w-16 rounded-md" />
            <Skeleton class="h-5 w-12 rounded-md" />
          </template>
          <SkeletonText v-else class="min-w-0 flex-1" width="w-1/3" />
        </div>
      </div>
    </div>
  </SkeletonGroup>
</template>
