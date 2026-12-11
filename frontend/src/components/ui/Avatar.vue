<script setup lang="ts">
import { useAttrs } from 'vue'
import { cn } from '@/lib/cn'

defineOptions({ inheritAttrs: false })
withDefaults(defineProps<{ initials: string; size?: 'sm' | 'md' }>(), { size: 'md' })
const attrs = useAttrs()
</script>

<template>
  <span
    v-bind="{ ...attrs, class: undefined }"
    :class="cn('flex shrink-0 items-center justify-center rounded-full bg-brand font-semibold text-on-brand select-none', size === 'sm' ? 'h-7 w-7 text-2xs' : 'h-9 w-9 text-meta', attrs.class as string)"
  >{{ initials }}</span>
</template>
