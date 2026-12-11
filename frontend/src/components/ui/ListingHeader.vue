<script setup lang="ts">
// with no tabs to hold the left of the toolbar, it joins the title's row wherever there is room for both
defineProps<{ title: string; description?: string | null }>()
</script>

<template>
  <div :class="['mb-5 flex flex-col gap-3', !$slots.tabs && 'sm:flex-row sm:items-center sm:justify-between']">
    <div class="flex min-w-0 flex-col gap-1.5">
      <h1 class="text-title font-semibold leading-tight tracking-[-0.025em] text-ink">{{ title }}</h1>
      <p v-if="description" class="max-w-[56ch] text-sm text-ink-secondary text-pretty">{{ description }}</p>
    </div>
    <!-- one row that never wraps: the view on the left, icon tools then the one labelled action on the right -->
    <div v-if="$slots.tabs || $slots.tools || $slots.action" class="relative flex min-h-9 items-center justify-end gap-2 pointer-coarse:min-h-11">
      <div v-if="$slots.tabs" class="flex min-w-0 flex-1 items-center"><slot name="tabs" /></div>
      <div v-if="$slots.tools" class="flex shrink-0 items-center gap-0.5"><slot name="tools" /></div>
      <slot name="action" />
    </div>
  </div>
</template>
