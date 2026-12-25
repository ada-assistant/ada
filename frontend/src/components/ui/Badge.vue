<script setup lang="ts">
import { cva } from 'class-variance-authority'
import { useAttrs } from 'vue'
import { cn } from '@/lib/cn'

defineOptions({ inheritAttrs: false })
withDefaults(defineProps<{ variant?: 'brand' | 'neutral' | 'success' | 'warning' | 'danger'; dot?: boolean; pulse?: boolean }>(), {
  variant: 'neutral',
  dot: false,
  pulse: false,
})
const attrs = useAttrs()

const style = cva('inline-flex shrink-0 items-center h-5 gap-[5px] rounded-md px-[7px] text-xs font-medium', {
  variants: {
    variant: {
      brand: 'bg-brand-soft text-brand-ink ring-1 ring-inset ring-brand-soft-hover',
      neutral: 'bg-fill text-ink-secondary',
      success: 'bg-success-soft text-success-ink',
      warning: 'bg-warning-soft text-warning-ink',
      danger: 'bg-danger-soft text-danger-ink',
    },
  },
})
</script>

<template>
  <span v-bind="{ ...attrs, class: undefined }" :class="cn(style({ variant }), attrs.class as string)">
    <span v-if="dot" :class="['h-1.5 w-1.5 rounded-full bg-current', pulse && 'animate-pulse']" />
    <slot />
  </span>
</template>
