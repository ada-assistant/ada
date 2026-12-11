<script setup lang="ts">
import { useAttrs } from 'vue'
import { cn } from '@/lib/cn'

defineOptions({ inheritAttrs: false })
defineProps<{ invalid?: boolean; compact?: boolean }>()
const model = defineModel<string | number | null>()
const attrs = useAttrs()
// the wrapper carries the chevron mask (see .field-row-control in app.css)
// attrs is not reactive: read it at render, never cache it
const inputAttrs = () => ({ ...attrs, class: undefined })
</script>

<template>
  <div :class="cn('field-row-control w-full', attrs.class as string)">
    <select
      v-bind="inputAttrs()"
      v-model="model"
      :aria-invalid="invalid || undefined"
      :class="['field-control', compact && 'field-control--compact', invalid && 'field-control--invalid']"
    >
      <slot />
    </select>
  </div>
</template>
