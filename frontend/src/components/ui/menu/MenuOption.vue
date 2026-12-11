<script setup lang="ts">
import { twMerge } from 'tailwind-merge'
import { useAttrs } from 'vue'
import Badge from '../Badge.vue'
import Icon from '../Icon.vue'
import PrivacyBadge from '../PrivacyBadge.vue'
import MenuItem from './MenuItem.vue'

defineOptions({ inheritAttrs: false })
withDefaults(defineProps<{ label: string; description?: string | null; badge?: string | null; privacy?: 'public' | 'private'; selected?: boolean; closes?: boolean }>(), { closes: true })
const attrs = useAttrs()
</script>

<template>
  <MenuItem
    v-bind="{ ...attrs, class: undefined }"
    :closes="closes"
    :class="twMerge('items-start justify-between gap-3 py-2', attrs.class as string)"
    :aria-current="selected ? 'true' : 'false'"
  >
    <span class="flex min-w-0 flex-col items-start gap-0.5">
      <span class="flex items-center gap-1.5">
        <span class="font-medium">{{ label }}</span>
        <Badge v-if="badge">{{ badge }}</Badge>
        <PrivacyBadge v-if="privacy" :level="privacy" />
      </span>
      <span v-if="description" class="text-left text-xs text-ink-secondary">{{ description }}</span>
    </span>
    <Icon v-if="selected" name="lucide:check" class="mt-0.5 h-4 w-4 shrink-0 text-brand-ink" />
  </MenuItem>
</template>
