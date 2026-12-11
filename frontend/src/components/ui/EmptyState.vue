<script setup lang="ts">
import Icon from './Icon.vue'

defineProps<{ icon?: string; title: string; description?: string | null }>()
</script>

<template>
  <div class="flex flex-col items-center gap-4 px-4 py-16 text-center">
    <Icon v-if="icon" :name="icon" class="h-6 w-6 text-ink-tertiary" />
    <div>
      <p class="text-body font-semibold text-ink">{{ title }}</p>
      <p v-if="description" class="mx-auto mt-1 max-w-[40ch] text-meta text-ink-secondary">{{ description }}</p>
    </div>
    <slot name="action" />
  </div>
</template>
