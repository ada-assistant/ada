<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue'
import Markdown from '@/components/Markdown.vue'
import type { SlideTheme } from '@/lib/slides'

/**
 * One slide, drawn on a 1280 by 720 stage and scaled to the box it is given: the same slide as a thumbnail,
 * in the panel and full screen. A slide that holds too much shrinks its text rather than losing its end.
 */
const props = defineProps<{ markdown: string; theme: SlideTheme; title?: boolean; number?: number }>()

const WIDTH = 1280
const SMALLEST = 0.5

const box = useTemplateRef<HTMLElement>('box')
const stage = useTemplateRef<HTMLElement>('stage')
const scale = ref(1)
let observer: ResizeObserver | null = null

function measure(): void {
  const width = box.value?.clientWidth ?? 0
  if (width > 0) scale.value = width / WIDTH
}

// layout sizes ignore the scale, so the stage is always measured as 1280 by 720
function fitText(): void {
  const el = stage.value
  const prose = el?.querySelector<HTMLElement>('.slide-prose')
  if (!el || !prose) return
  let fit = 1
  el.style.setProperty('--slide-fit', '1')
  while (prose.scrollHeight > prose.clientHeight + 1 && fit > SMALLEST) {
    fit = Math.round((fit - 0.05) * 100) / 100
    el.style.setProperty('--slide-fit', String(fit))
  }
}

onMounted(() => {
  measure()
  fitText()
  if (typeof ResizeObserver === 'function' && box.value) {
    observer = new ResizeObserver(measure)
    observer.observe(box.value)
  }
})
onBeforeUnmount(() => observer?.disconnect())
watch(() => [props.markdown, props.title], () => void nextTick(fitText), { flush: 'post' })
</script>

<template>
  <div ref="box" class="slide-frame" :data-theme="theme">
    <div ref="stage" :class="['slide-stage', title && 'slide-stage--title']" :style="{ transform: `scale(${scale})` }">
      <Markdown :source="markdown" class="slide-prose" />
      <span v-if="number && !title" class="slide-number" aria-hidden="true">{{ number }}</span>
    </div>
  </div>
</template>
