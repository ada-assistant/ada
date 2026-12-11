<script setup lang="ts">
import { cva } from 'class-variance-authority'
import { useAttrs } from 'vue'
import { cn } from '@/lib/cn'
import Icon from './Icon.vue'

defineOptions({ inheritAttrs: false })
defineProps<{ icon?: string; status?: 'running' | 'error' | 'pending'; description?: string; spin?: boolean }>()
const attrs = useAttrs()

const style = cva('flex min-w-0 items-center gap-2 text-meta leading-[18px] transition-colors', {
  variants: {
    status: {
      done: 'text-ink-secondary group-hover/trace:text-ink',
      running: 'text-ink-secondary group-hover/trace:text-ink',
      error: 'text-danger-ink',
      pending: 'text-ink-secondary opacity-60',
    },
  },
})
</script>

<template>
  <span v-bind="{ ...attrs, class: undefined }" :class="cn(style({ status: status ?? 'done' }), attrs.class as string)" :data-status="status">
    <Icon v-if="icon" :name="icon" :class="['h-3.5 w-3.5 shrink-0', spin && 'animate-spin motion-reduce:animate-none']" />
    <span :class="['min-w-0 truncate', status === 'running' && 'shimmer']"><slot /></span>
    <span v-if="description" class="shrink-0 tabular-nums">{{ description }}</span>
  </span>
</template>
