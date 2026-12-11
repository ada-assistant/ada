<script setup lang="ts">
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import Icon from './Icon.vue'

defineProps<{ links: { key: string | number; to: RouteLocationRaw; icon: string; label: string; meta?: string | null; error?: boolean }[] }>()
</script>

<template>
  <ul class="-mx-2 flex flex-col">
    <li v-for="link in links" :key="link.key">
      <RouterLink :to="link.to" class="flex min-h-8 items-center gap-2 rounded-md px-2 py-1 transition-colors hover:bg-hover">
        <Icon :name="link.icon" class="h-3.5 w-3.5 shrink-0 text-ink-secondary" />
        <span class="min-w-0 flex-1 truncate text-body-sm text-ink">{{ link.label }}</span>
        <span v-if="link.meta" :class="['shrink-0 text-xs', link.error ? 'text-danger-ink' : 'text-ink-secondary']">{{ link.meta }}</span>
      </RouterLink>
    </li>
  </ul>
</template>
