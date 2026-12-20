<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import type { Deck } from '@/lib/slides'
import SlideFrame from './SlideFrame.vue'

/**
 * A deck being presented: one slide over the whole screen, moved with the keyboard, a click or a swipe.
 * Full screen where the browser grants it; elsewhere (an iPhone) the same layer over the app.
 */
const props = defineProps<{ deck: Deck }>()
const emit = defineEmits<{ close: [] }>()
const index = defineModel<number>('index', { required: true })
const { t } = useTrans()

const root = useTemplateRef<HTMLElement>('root')
const total = computed(() => props.deck.slides.length)
const slide = computed(() => props.deck.slides[index.value])
const idle = ref(false)
let idleTimer: ReturnType<typeof setTimeout> | undefined
let wentFullscreen = false

// past the last slide the show is over, as in any slide show
function go(step: number): void {
  if (step > 0 && index.value >= total.value - 1) return close()
  index.value = Math.max(0, Math.min(total.value - 1, index.value + step))
}

function close(): void {
  if (document.fullscreenElement === root.value) void document.exitFullscreen?.().catch(() => undefined)
  emit('close')
}

function onKey(event: KeyboardEvent): void {
  if (event.metaKey || event.ctrlKey || event.altKey) return
  const step = { ArrowRight: 1, ArrowDown: 1, PageDown: 1, ' ': 1, Enter: 1, ArrowLeft: -1, ArrowUp: -1, PageUp: -1, Backspace: -1 }[event.key]
  if (step) go(step)
  else if (event.key === 'Home') index.value = 0
  else if (event.key === 'End') index.value = total.value - 1
  else if (event.key === 'Escape') close()
  else return
  event.preventDefault()
  event.stopPropagation()
}

function wake(): void {
  idle.value = false
  clearTimeout(idleTimer)
  idleTimer = setTimeout(() => (idle.value = true), 2500)
}

// a tap moves on, a swipe goes the way the finger does; a touch fires no pointermove, so the press itself brings the controls back
let pressedAt: number | null = null
function onPointerDown(event: PointerEvent): void {
  pressedAt = event.clientX
  wake()
}
function onPointerUp(event: PointerEvent): void {
  if (pressedAt === null || (event.target as HTMLElement).closest('button')) return
  const travelled = event.clientX - pressedAt
  pressedAt = null
  if (Math.abs(travelled) < 40) go(1)
  else go(travelled < 0 ? 1 : -1)
}

const onFullscreen = (): void => {
  if (document.fullscreenElement === root.value) wentFullscreen = true
  else if (wentFullscreen) emit('close')
}

onMounted(() => {
  document.addEventListener('fullscreenchange', onFullscreen)
  root.value?.focus()
  void root.value?.requestFullscreen?.().catch(() => undefined)
  wake()
})
onBeforeUnmount(() => {
  document.removeEventListener('fullscreenchange', onFullscreen)
  clearTimeout(idleTimer)
})
</script>

<template>
  <Teleport to="body">
    <div
      ref="root"
      tabindex="-1"
      role="dialog"
      aria-modal="true"
      :aria-label="t('slides.presenting')"
      :class="['slide-show', idle && 'is-idle']"
      @keydown="onKey"
      @pointermove="wake"
      @pointerdown="onPointerDown"
      @pointerup="onPointerUp"
    >
      <div v-if="slide" class="slide-show__slide">
        <SlideFrame :markdown="slide.markdown" :theme="deck.theme" :title="index === 0" :number="index + 1" />
      </div>
      <div class="slide-show__progress" aria-hidden="true"><span :style="{ width: `${((index + 1) / total) * 100}%` }" /></div>
      <div class="slide-show__bar">
        <button type="button" :disabled="index === 0" :aria-label="t('slides.previous')" :title="t('slides.previous')" @click="go(-1)"><Icon name="lucide:chevron-left" class="h-5 w-5" /></button>
        <span class="slide-show__position" aria-live="polite">{{ t('slides.position', { current: index + 1, total }) }}</span>
        <button type="button" :aria-label="t('slides.next')" :title="t('slides.next')" @click="go(1)"><Icon name="lucide:chevron-right" class="h-5 w-5" /></button>
        <span class="slide-show__rule" aria-hidden="true" />
        <button type="button" :aria-label="t('slides.exit')" :title="t('slides.exit')" @click="close"><Icon name="lucide:x" class="h-5 w-5" /></button>
      </div>
    </div>
  </Teleport>
</template>
