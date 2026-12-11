<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useTrans } from '@/composables/useTrans'
import { cycleDuration, locate, opacityAt, scenes, stateAt, visibleText } from '@/lib/loginShowcase'
import Icon from '../ui/Icon.vue'

const { t } = useTrans()

const reduced = typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches
// reduced motion shows the finished chat scene and never starts a clock
const elapsed = ref(reduced ? scenes[0]!.duration - 1 : 0)
let frame = 0
let last: number | null = null

const current = computed(() => locate(elapsed.value))
const state = computed(() => stateAt(current.value.scene, current.value.local))
const opacity = computed(() => (reduced ? 1 : opacityAt(current.value.scene, current.value.local)))
const scene = computed(() => current.value.scene)
const prompt = computed(() => visibleText(t(scene.value.prompt.key), state.value.prompt))
const reply = computed(() => (scene.value.reply ? visibleText(t(scene.value.reply.key), state.value.reply) : ''))
const typingPrompt = computed(() => state.value.prompt > 0 && state.value.prompt < 1)
const streamingReply = computed(() => state.value.reply > 0 && state.value.reply < 1)

function tick(now: number): void {
  frame = 0
  if (document.hidden) {
    last = null
    return
  }
  // the first frame after a pause only restarts the clock
  if (last !== null) elapsed.value = (elapsed.value + Math.min(now - last, 100)) % cycleDuration
  last = now
  frame = requestAnimationFrame(tick)
}

function start(): void {
  if (reduced || frame !== 0 || document.hidden) return
  last = null
  frame = requestAnimationFrame(tick)
}

function onVisibility(): void {
  if (document.hidden) {
    if (frame !== 0) cancelAnimationFrame(frame)
    frame = 0
    last = null
  } else {
    start()
  }
}

onMounted(() => {
  document.addEventListener('visibilitychange', onVisibility)
  start()
})

onBeforeUnmount(() => {
  document.removeEventListener('visibilitychange', onVisibility)
  if (frame !== 0) cancelAnimationFrame(frame)
})
</script>

<template>
  <div class="relative flex w-full max-w-md flex-col items-stretch gap-6" aria-hidden="true" data-showcase>
    <div class="flex justify-center gap-2">
      <span
        v-for="item in scenes"
        :key="item.id"
        class="rounded-full px-3 py-1 text-caption font-medium transition-colors"
        :class="item.id === scene.id ? 'bg-brand-soft text-brand-ink' : 'text-ink-tertiary'"
      >
        {{ t(item.label) }}
      </span>
    </div>

    <div class="relative h-80 rounded-xl bg-surface p-5 shadow-xs ring-1 ring-line" :style="{ opacity }">
      <div
        v-if="scene.id === 'task' && state.final"
        class="showcase-notify absolute inset-x-4 top-4 z-10 flex items-start gap-3 rounded-lg bg-field p-3 shadow-3"
      >
        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-brand-soft text-brand-ink">
          <Icon name="lucide:bell" class="h-4 w-4" />
        </span>
        <div class="min-w-0">
          <p class="text-meta font-semibold text-ink">{{ t('login.showcase.task.notification.title') }}</p>
          <p class="text-meta text-ink-secondary">{{ t('login.showcase.task.notification.body') }}</p>
        </div>
      </div>

      <div v-if="scene.id === 'cli'" class="font-mono text-meta text-ink">
        <p class="mb-3">
          <span class="text-brand-ink">$</span> ada -p "{{ prompt }}<span v-if="typingPrompt" class="typing-cursor" />"
        </p>
        <ul class="space-y-1.5 text-ink-secondary">
          <template v-for="(step, i) in scene.steps" :key="i">
            <li v-if="state.steps[i] !== 'hidden'" class="flex items-center gap-2">
              <Icon v-if="state.steps[i] === 'running'" name="lucide:loader-circle" class="h-3.5 w-3.5 animate-spin" />
              <Icon v-else name="lucide:check" class="h-3.5 w-3.5 text-brand-ink" />
              {{ step.text }}
            </li>
          </template>
        </ul>
        <p v-if="state.reply > 0" class="mt-4 text-brand-ink">{{ reply }}<span v-if="streamingReply" class="typing-cursor" /></p>
      </div>

      <div v-else class="flex h-full flex-col gap-4">
        <div v-if="scene.id === 'chat'" class="flex justify-end">
          <p v-if="state.prompt > 0" class="max-w-[85%] rounded-xl bg-brand-soft px-3 py-2 text-body text-ink">
            {{ prompt }}<span v-if="typingPrompt" class="typing-cursor" />
          </p>
        </div>
        <div v-else class="flex items-center gap-2 rounded-lg bg-fill px-3 py-2 text-meta text-ink-secondary">
          <Icon name="lucide:clock" class="h-4 w-4 shrink-0 text-brand-ink" />
          <span>{{ prompt }}<span v-if="typingPrompt" class="typing-cursor" /></span>
        </div>

        <ul class="space-y-2">
          <template v-for="(step, i) in scene.steps" :key="i">
            <li v-if="state.steps[i] !== 'hidden'" class="flex items-center gap-2 text-meta text-ink-secondary">
              <Icon v-if="state.steps[i] === 'running'" name="lucide:loader-circle" class="h-3.5 w-3.5 animate-spin" />
              <Icon v-else name="lucide:check" class="h-3.5 w-3.5 text-brand-ink" />
              <Icon :name="step.icon" class="h-3.5 w-3.5 text-ink-tertiary" />
              {{ step.key ? t(step.key) : step.text }}
            </li>
          </template>
        </ul>

        <p v-if="state.reply > 0" class="text-body text-ink">{{ reply }}<span v-if="streamingReply" class="typing-cursor" /></p>
      </div>
    </div>
  </div>
</template>
