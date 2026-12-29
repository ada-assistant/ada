<script setup lang="ts">
import { cn } from '@/lib/cn'

// a list beside what it leads to; the caller says when there is room for both, else they stack
withDefaults(defineProps<{ split: boolean; listAs?: string; listLabel?: string }>(), { listAs: 'div', listLabel: undefined })
</script>

<template>
  <div :class="cn('items-start gap-8', split && $slots.list && 'grid [grid-template-columns:240px_minmax(0,1fr)]')">
    <component :is="listAs" v-if="$slots.list" :aria-label="listLabel" data-split-list :class="cn('flex flex-col gap-6', split && 'sticky top-6')">
      <slot name="list" />
    </component>
    <slot />
  </div>
</template>
