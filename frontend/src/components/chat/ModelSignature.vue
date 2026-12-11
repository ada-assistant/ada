<script setup lang="ts">
import Icon from '@/components/ui/Icon.vue'

defineProps<{ label: string; mode?: string | null; chevron?: boolean }>()
</script>

<template>
  <span class="truncate font-medium text-ink">{{ label }}</span>
  <span v-if="mode" class="truncate text-ink-secondary">{{ mode }}</span>
  <Icon v-if="chevron" name="lucide:chevron-down" class="h-3 w-3 shrink-0 text-ink-tertiary" />
</template>
