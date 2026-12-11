<script setup lang="ts">
import Icon from '@/components/ui/Icon.vue'

defineProps<{ icon: string; label: string }>()
</script>

<template>
  <!-- a file removed behind the app's back answers 404: say so instead of a broken player -->
  <div class="flex h-24 w-40 items-center justify-center gap-2 rounded-lg bg-field px-3 text-xs text-ink-secondary ring-1 ring-line-strong">
    <Icon :name="icon" class="h-4 w-4 shrink-0" />
    {{ label }}
  </div>
</template>
