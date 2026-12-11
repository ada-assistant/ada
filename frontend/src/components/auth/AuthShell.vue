<script setup lang="ts">
import ThemeToggle from './ThemeToggle.vue'

defineProps<{ title: string; help?: string }>()
</script>

<template>
  <div class="app-bg-auth relative h-app overflow-y-auto">
    <div class="absolute right-4 top-4 z-10 pt-safe"><ThemeToggle /></div>
    <div class="flex min-h-full items-center justify-center px-4 py-12">
      <div class="w-full max-w-md">
        <div class="mb-8 flex flex-col items-center gap-4">
          <div class="flex h-14 w-14 items-center justify-center rounded-xl ring-1 ring-brand/30 bg-brand/10">
            <slot name="icon" />
          </div>
          <div class="text-center">
            <h1 class="text-2xl font-semibold text-ink">{{ title }}</h1>
            <p v-if="help" class="mt-1 text-sm text-ink-secondary">{{ help }}</p>
          </div>
        </div>
        <div class="rounded-xl ring-1 ring-line bg-field p-8"><slot /></div>
      </div>
    </div>
  </div>
</template>
