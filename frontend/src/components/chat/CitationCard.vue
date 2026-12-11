<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted } from 'vue'
import type { Source } from '@/lib/events'
import { hostOf } from '@/lib/url'

const props = defineProps<{ source: Source; anchor: DOMRect }>()
const emit = defineEmits<{ close: [] }>()

const WIDTH = 288
const GAP = 6
const EDGE = 8

// under the token, or above it when the lower half of the window has no room left
const style = computed(() => {
  const left = Math.max(EDGE, Math.min(props.anchor.left, window.innerWidth - WIDTH - EDGE))
  const below = props.anchor.bottom < window.innerHeight / 2
  return { width: `${WIDTH}px`, left: `${left}px`, ...(below ? { top: `${props.anchor.bottom + GAP}px` } : { bottom: `${window.innerHeight - props.anchor.top + GAP}px` }) }
})

// fixed to where the token was: any scroll would leave it pointing at nothing
const close = () => emit('close')
onMounted(() => window.addEventListener('scroll', close, { capture: true, passive: true }))
onBeforeUnmount(() => window.removeEventListener('scroll', close, { capture: true }))
</script>

<template>
  <div role="tooltip" class="pointer-events-none fixed z-50 rounded-[10px] bg-field p-3 shadow-2" :style="style">
    <p class="truncate text-xs text-ink-secondary">{{ source.host || hostOf(source.reference) }}</p>
    <p class="line-clamp-2 text-body-sm font-medium text-ink">{{ source.name || source.reference }}</p>
    <p v-if="source.snippet?.trim()" class="mt-0.5 line-clamp-3 text-caption leading-[1.45] text-ink-secondary">{{ source.snippet }}</p>
  </div>
</template>
