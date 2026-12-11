<script setup lang="ts">
import { useAttrs } from 'vue'
import { cn } from '@/lib/cn'
import Icon from './Icon.vue'

defineOptions({ inheritAttrs: false })
defineProps<{ invalid?: boolean; leadingIcon?: string; trailingIcon?: string; compact?: boolean }>()
const model = defineModel<string | number>()
const attrs = useAttrs()
// attrs is not reactive: read it at render, never cache it
const inputAttrs = () => ({ ...attrs, class: undefined })
</script>

<template>
  <div :class="cn('relative w-full', attrs.class as string)">
    <Icon v-if="leadingIcon" :name="leadingIcon" class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink-tertiary" />
    <input
      v-bind="inputAttrs()"
      v-model="model"
      :aria-invalid="invalid || undefined"
      :class="['field-control', leadingIcon && 'field-control--leading-icon', trailingIcon && 'field-control--trailing-icon', compact && 'field-control--compact', invalid && 'field-control--invalid']"
    />
    <Icon v-if="trailingIcon" :name="trailingIcon" class="pointer-events-none absolute right-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ink-tertiary" />
  </div>
</template>
