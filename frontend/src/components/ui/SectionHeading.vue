<script setup lang="ts">
import { useAttrs } from 'vue'
import { cn } from '@/lib/cn'

defineOptions({ inheritAttrs: false })
withDefaults(defineProps<{ as?: string }>(), { as: 'p' })
const attrs = useAttrs()
</script>

<template>
  <component :is="as" v-bind="{ ...attrs, class: undefined }" :class="cn('text-2xs font-medium tracking-[0.06em] text-ink-secondary uppercase', attrs.class as string)"><slot /></component>
</template>
