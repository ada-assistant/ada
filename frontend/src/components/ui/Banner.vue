<script setup lang="ts">
import { cva } from 'class-variance-authority'
import { useAttrs } from 'vue'
import { cn } from '@/lib/cn'
import Icon from './Icon.vue'

defineOptions({ inheritAttrs: false })
const props = withDefaults(defineProps<{ tone?: 'neutral' | 'info' | 'success' | 'warning' | 'danger'; icon?: string | null }>(), { tone: 'neutral' })
const attrs = useAttrs()

const style = cva('flex flex-wrap items-center gap-x-3 gap-y-2 rounded-lg px-3.5 py-2.5 text-sm ring-1', {
  variants: {
    tone: {
      neutral: 'bg-fill text-ink ring-line',
      info: 'bg-info-soft text-info-ink ring-info-line',
      success: 'bg-success-soft text-success-ink ring-success-line',
      warning: 'bg-warning-soft text-warning-ink ring-warning-line',
      danger: 'bg-danger-soft text-danger-ink ring-danger-line',
    },
  },
})
</script>

<template>
  <div v-bind="{ ...attrs, class: undefined }" :class="cn(style({ tone: props.tone }), attrs.class as string)" role="status">
    <Icon v-if="icon" :name="icon" class="h-4 w-4 shrink-0" />
    <div class="min-w-[min(100%,14rem)] flex-1"><slot /></div>
    <div v-if="$slots.action" class="max-w-full"><slot name="action" /></div>
  </div>
</template>
