<script setup lang="ts">
import Icon from './Icon.vue'

defineProps<{ title: string; description?: string | null; monogram?: string | null; icon?: string | null }>()
</script>

<template>
  <header class="mb-6">
    <div :class="['flex gap-5', description ? 'items-start' : 'items-center']">
      <span
        v-if="icon"
        class="flex h-11 w-11 shrink-0 items-center justify-center rounded-[10px] bg-fill ring-1 ring-line"
      >
        <Icon :name="icon" class="h-5 w-5 text-ink-secondary" />
      </span>
      <span
        v-else-if="monogram"
        class="flex h-11 w-11 shrink-0 items-center justify-center rounded-[10px] bg-brand-soft text-body font-semibold text-brand-ink ring-1 ring-brand-soft-hover"
      >{{ monogram }}</span>
      <div class="min-w-0 flex-1">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
          <h1 class="text-2xl font-semibold tracking-tight text-ink">{{ title }}</h1>
          <slot name="badge" />
        </div>
        <p v-if="description" class="mt-1 max-w-[68ch] text-body-sm text-ink-secondary">{{ description }}</p>
      </div>
    </div>
    <div v-if="$slots.bar" class="mt-5 flex flex-wrap items-center justify-between gap-x-3 gap-y-2 rounded-xl bg-field py-3 pr-3 pl-4 text-meta text-ink-secondary shadow-xs ring-1 ring-line"><slot name="bar" /></div>
  </header>
</template>
