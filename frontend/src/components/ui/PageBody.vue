<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useScrollEdge } from '@/composables/useScrollEdge'
import { registerScroller } from '@/lib/pageScroll'

const props = withDefaults(defineProps<{ width?: 'narrow' | 'wide' | 'split' | '2xl' | '3xl' | '4xl' | '5xl'; description?: string | null }>(), { width: '3xl' })
const maxWidth = computed(() => ({ narrow: 'max-w-2xl', wide: 'max-w-5xl', split: 'max-w-6xl', '2xl': 'max-w-2xl', '3xl': 'max-w-3xl', '4xl': 'max-w-4xl', '5xl': 'max-w-5xl' })[props.width])
const el = ref<HTMLElement | null>(null)
useScrollEdge(el)
let unregister: (() => void) | undefined
onMounted(() => {
  if (el.value) unregister = registerScroller(el.value)
})
onBeforeUnmount(() => unregister?.())
// the scroll container, for views that follow or drive its scroll position
defineExpose({ el })
</script>

<template>
  <!-- overflow-x-clip is load-bearing: `overflow-y: auto` alone makes the computed overflow-x auto too -->
  <div ref="el" class="app-scroll-top flex-1 overflow-y-auto overflow-x-clip">
    <div :class="['mx-auto px-4 pt-6 pb-16 sm:px-6 sm:pt-8 sm:pb-20', maxWidth]">
      <p v-if="description" class="mb-6 text-sm text-ink-secondary">{{ description }}</p>
      <slot />
    </div>
  </div>
</template>
