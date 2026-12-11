<script setup lang="ts">
import Skeleton from './Skeleton.vue'

// the caller sets the real text size and leading on this element: 1lh then gives the very line box the text will take
withDefaults(defineProps<{ width?: string }>(), { width: 'w-1/2' })
</script>

<template>
  <span class="flex h-[1lh] items-center" aria-hidden="true">
    <Skeleton :class="['h-[0.7em] max-w-full', width]" />
  </span>
</template>
