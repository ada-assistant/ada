<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue'
import Markdown from '@/components/Markdown.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import { parseDeck } from '@/lib/slides'

/**
 * A slides artifact as a deck: one slide at a time on a 16:9 stage, in the deck's own theme. The slides are
 * Markdown through the app's pipeline: nothing a model wrote is markup here.
 */
const props = defineProps<{ content: string }>()
const { t } = useTrans()

const deck = computed(() => parseDeck(props.content))
const index = ref(0)
const total = computed(() => deck.value.slides.length)
const slide = computed(() => deck.value.slides[index.value] ?? null)
const notesOpen = ref(false)
const stage = useTemplateRef<HTMLElement>('stage')
const canPresent = ref(false)
const presenting = ref(false)

// an edit may remove the slide being shown
watch(total, (count) => (index.value = Math.max(0, Math.min(index.value, count - 1))))

function go(step: number): void {
  index.value = Math.max(0, Math.min(total.value - 1, index.value + step))
}

function onKey(event: KeyboardEvent): void {
  const step = { ArrowRight: 1, ArrowDown: 1, PageDown: 1, ' ': 1, ArrowLeft: -1, ArrowUp: -1, PageUp: -1 }[event.key]
  if (step) {
    event.preventDefault()
    go(step)
  } else if (event.key === 'Home' || event.key === 'End') {
    event.preventDefault()
    index.value = event.key === 'Home' ? 0 : total.value - 1
  }
}

function present(): void {
  void stage.value?.requestFullscreen?.().then(() => stage.value?.focus(), () => undefined)
}

const onFullscreen = () => (presenting.value = document.fullscreenElement === stage.value)
onMounted(() => {
  canPresent.value = document.fullscreenEnabled === true
  document.addEventListener('fullscreenchange', onFullscreen)
})
onBeforeUnmount(() => document.removeEventListener('fullscreenchange', onFullscreen))
</script>

<template>
  <div class="artifact-stage flex min-h-0 flex-1 flex-col">
    <p v-if="!slide" class="m-auto px-6 text-center text-sm text-ink-secondary">{{ t('slides.empty') }}</p>
    <template v-else>
      <div class="flex min-h-0 flex-1 items-center justify-center p-4 sm:p-6">
        <div
          ref="stage"
          tabindex="0"
          role="group"
          aria-roledescription="slide"
          :aria-label="t('slides.position', { current: index + 1, total })"
          :data-theme="deck.theme"
          :class="['slide-stage', index === 0 && 'slide-stage--title', presenting && 'slide-stage--presenting']"
          @keydown="onKey"
          @click="presenting && go(1)"
        >
          <Markdown :key="index" :source="slide.markdown" class="slide-prose" />
        </div>
      </div>
      <div v-if="notesOpen && slide.notes" class="mx-4 mb-2 max-h-32 shrink-0 overflow-auto rounded-lg bg-field px-3.5 py-2.5 text-meta leading-[1.5] whitespace-pre-wrap text-ink-secondary ring-1 ring-line sm:mx-6">{{ slide.notes }}</div>
      <div class="flex shrink-0 items-center justify-center gap-1 border-t border-line bg-surface px-3 py-1.5 pb-safe">
        <Button variant="ghost" size="icon" :disabled="index === 0" :aria-label="t('slides.previous')" :title="t('slides.previous')" @click="go(-1)">
          <Icon name="lucide:chevron-left" class="h-[18px] w-[18px]" />
        </Button>
        <span class="min-w-14 text-center text-meta tabular-nums text-ink-secondary" aria-live="polite">{{ t('slides.position', { current: index + 1, total }) }}</span>
        <Button variant="ghost" size="icon" :disabled="index >= total - 1" :aria-label="t('slides.next')" :title="t('slides.next')" @click="go(1)">
          <Icon name="lucide:chevron-right" class="h-[18px] w-[18px]" />
        </Button>
        <Button v-if="slide.notes" variant="ghost" size="icon" :aria-pressed="notesOpen" :aria-label="t('slides.notes')" :title="t('slides.notes')" :class="notesOpen && 'bg-selected text-ink'" @click="notesOpen = !notesOpen">
          <Icon name="lucide:sticky-note" class="h-[18px] w-[18px]" />
        </Button>
        <Button v-if="canPresent" variant="ghost" size="icon" :aria-label="t('slides.fullscreen')" :title="t('slides.fullscreen')" @click="present">
          <Icon name="lucide:maximize" class="h-[18px] w-[18px]" />
        </Button>
      </div>
    </template>
  </div>
</template>
