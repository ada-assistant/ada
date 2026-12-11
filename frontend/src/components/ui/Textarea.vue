<script setup lang="ts">
import { useAttrs } from 'vue'
import { cn } from '@/lib/cn'

defineOptions({ inheritAttrs: false })
defineProps<{ invalid?: boolean; compact?: boolean }>()
const model = defineModel<string>()
const attrs = useAttrs()
// attrs is not reactive: read it at render, never cache it
const inputAttrs = () => ({ ...attrs, class: undefined })
</script>

<template>
  <textarea
    v-bind="inputAttrs()"
    v-model="model"
    :aria-invalid="invalid || undefined"
    :class="cn('field-control', compact && 'field-control--compact', invalid && 'field-control--invalid', attrs.class as string)"
  />
</template>
