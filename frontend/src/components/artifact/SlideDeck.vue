<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import { parseDeck } from '@/lib/slides'
import SlideFrame from './SlideFrame.vue'
import SlidePresenter from './SlidePresenter.vue'

/**
 * A slides artifact as a deck: the slide on a 16:9 stage, the others in a strip beside it, and a show that
 * takes the screen. The slides are Markdown through the app's pipeline: nothing a model wrote is markup here.
 */
const props = defineProps<{ content: string }>()
const { t } = useTrans()

const deck = computed(() => parseDeck(props.content))
const index = ref(0)
const total = computed(() => deck.value.slides.length)
const slide = computed(() => deck.value.slides[index.value] ?? null)
const notesOpen = ref(false)
const stripOpen = ref(true)
const presenting = ref(false)
const root = useTemplateRef<HTMLElement>('root')
const stage = useTemplateRef<HTMLElement>('stage')
const presentButton = useTemplateRef<{ $el: HTMLElement }>('presentButton')

// an edit may remove the slide being shown
watch(total, (count) => (index.value = Math.max(0, Math.min(index.value, count - 1))))

function show(target: number): void {
  index.value = Math.max(0, Math.min(total.value - 1, target))
}

// the strip follows the slide, without ever scrolling the page around it
watch(index, () => {
  void nextTick(() => root.value?.querySelector('.slide-strip [aria-current="true"]')?.scrollIntoView?.({ block: 'nearest', inline: 'nearest' }))
})

const STEPS: Record<string, number> = { ArrowRight: 1, ArrowDown: 1, PageDown: 1, ArrowLeft: -1, ArrowUp: -1, PageUp: -1 }

function onKey(event: KeyboardEvent): void {
  if (presenting.value || event.metaKey || event.ctrlKey || event.altKey) return
  // a space on a button is that button's
  const step = STEPS[event.key] ?? (event.key === ' ' && !(event.target as HTMLElement).closest('button') ? 1 : undefined)
  if (step) show(index.value + step)
  else if (event.key === 'Home') show(0)
  else if (event.key === 'End') show(total.value - 1)
  else return
  event.preventDefault()
}

const inField = (el: HTMLElement | null): boolean => !!el && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName))

// left and right move the deck from anywhere on the page, as long as nothing else wants them:
// a field being typed in, a menu or a dialog, or the deck itself, which has heard the key already
function onPageKey(event: KeyboardEvent): void {
  if (event.defaultPrevented || presenting.value || event.metaKey || event.ctrlKey || event.altKey || event.shiftKey) return
  if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight' && event.key !== 'PageUp' && event.key !== 'PageDown') return
  const target = event.target instanceof HTMLElement ? event.target : null
  if (inField(target) || root.value?.contains(target) || document.querySelector('dialog[open], .menu-dismiss.is-open, .drawer-panel.drawer-open')) return
  // a deck that is not on screen (its panel covered, its page left) keeps out of it
  if (root.value?.checkVisibility?.() === false) return
  event.preventDefault()
  show(index.value + STEPS[event.key])
}

async function stopPresenting(): Promise<void> {
  presenting.value = false
  await nextTick()
  presentButton.value?.$el.focus()
}

onMounted(() => window.addEventListener('keydown', onPageKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onPageKey))
</script>

<template>
  <div ref="root" class="slide-deck artifact-stage flex min-h-0 flex-1 flex-col" @keydown="onKey">
    <p v-if="!slide" class="m-auto px-6 text-center text-sm text-ink-secondary">{{ t('slides.empty') }}</p>
    <template v-else>
      <div class="slide-deck__body">
        <nav v-if="stripOpen && total > 1" class="slide-strip" :aria-label="t('slides.all')">
          <button
            v-for="(item, at) in deck.slides"
            :key="at"
            type="button"
            class="slide-thumb"
            :aria-current="at === index ? 'true' : 'false'"
            :aria-label="t('slides.go_to', { number: at + 1 })"
            @click="show(at)"
          >
            <span class="slide-thumb__number" aria-hidden="true">{{ at + 1 }}</span>
            <SlideFrame :markdown="item.markdown" :theme="deck.theme" :title="at === 0" class="slide-thumb__frame" inert />
          </button>
        </nav>
        <div class="slide-deck__main">
          <div
            ref="stage"
            tabindex="0"
            role="group"
            aria-roledescription="slide"
            :aria-label="t('slides.position', { current: index + 1, total })"
            class="slide-deck__stage"
          >
            <SlideFrame :key="index" :markdown="slide.markdown" :theme="deck.theme" :title="index === 0" :number="index + 1" />
          </div>
          <div v-if="notesOpen && slide.notes" class="slide-notes">{{ slide.notes }}</div>
        </div>
      </div>
      <div class="artifact-bar">
        <div class="flex flex-1 items-center gap-0.5">
          <Button v-if="total > 1" variant="ghost" size="icon" :aria-pressed="stripOpen" :aria-label="t('slides.all')" :title="t('slides.all')" :class="stripOpen && 'bg-selected text-ink'" @click="stripOpen = !stripOpen">
            <Icon name="lucide:gallery-vertical" class="h-[18px] w-[18px]" />
          </Button>
          <Button v-if="slide.notes" variant="ghost" size="icon" :aria-pressed="notesOpen" :aria-label="t('slides.notes')" :title="t('slides.notes')" :class="notesOpen && 'bg-selected text-ink'" @click="notesOpen = !notesOpen">
            <Icon name="lucide:sticky-note" class="h-[18px] w-[18px]" />
          </Button>
        </div>
        <div class="flex items-center gap-0.5">
          <Button variant="ghost" size="icon" :disabled="index === 0" :aria-label="t('slides.previous')" :title="t('slides.previous')" @click="show(index - 1)">
            <Icon name="lucide:chevron-left" class="h-[18px] w-[18px]" />
          </Button>
          <span class="min-w-14 text-center text-meta tabular-nums text-ink-secondary" aria-live="polite">{{ t('slides.position', { current: index + 1, total }) }}</span>
          <Button variant="ghost" size="icon" :disabled="index >= total - 1" :aria-label="t('slides.next')" :title="t('slides.next')" @click="show(index + 1)">
            <Icon name="lucide:chevron-right" class="h-[18px] w-[18px]" />
          </Button>
        </div>
        <div class="flex flex-1 items-center justify-end">
          <Button ref="presentButton" variant="tinted" :aria-label="t('slides.present')" :title="t('slides.present')" @click="presenting = true">
            <Icon name="lucide:play" />
            <span class="artifact-bar__label">{{ t('slides.present') }}</span>
          </Button>
        </div>
      </div>
      <SlidePresenter v-if="presenting" v-model:index="index" :deck="deck" @close="stopPresenting" />
    </template>
  </div>
</template>
