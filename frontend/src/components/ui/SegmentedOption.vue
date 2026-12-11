<script setup lang="ts">
import { type Component, useAttrs } from 'vue'
import { cn } from '@/lib/cn'

defineOptions({ inheritAttrs: false })
withDefaults(defineProps<{ as?: string | Component; active?: boolean }>(), { as: 'button', active: false })
const attrs = useAttrs()
</script>

<template>
  <component
    :is="as"
    :type="as === 'button' ? 'button' : undefined"
    v-bind="{ ...attrs, class: undefined }"
    :class="cn('segmented-option flex flex-1 items-center whitespace-nowrap justify-center gap-2 px-3 text-meta font-medium transition-colors', active ? 'is-active text-ink' : 'text-ink-secondary hover:text-ink', attrs.class as string)"
  >
    <slot />
  </component>
</template>
