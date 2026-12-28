<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import { formatDuration, pauseOthers } from '@/lib/playback'
import MediaUnavailable from './MediaUnavailable.vue'

// autoplay: an answer read aloud starts by itself; download: off for what is only kept an hour
const props = withDefaults(defineProps<{ src: string; autoplay?: boolean; download?: boolean }>(), { autoplay: false, download: true })
const { t } = useTrans()

const audio = ref<HTMLAudioElement | null>(null)
const playing = ref(false)
const current = ref(0)
const duration = ref(0)
const failed = ref(false)

// a stream with no length reports Infinity: the bar then stays at rest instead of lying
const seekable = computed(() => Number.isFinite(duration.value) && duration.value > 0)

// a browser that refuses to start a sound by itself (the tap that asked for it is too old) leaves the player ready:
// the next tap plays
function play(el: HTMLAudioElement) {
  void el.play().catch((e: unknown) => {
    if ((e as { name?: string } | null)?.name !== 'NotAllowedError') failed.value = true
  })
}

function toggle() {
  const el = audio.value
  if (!el) return
  if (el.paused) play(el)
  else el.pause()
}

onMounted(() => {
  if (props.autoplay && audio.value) play(audio.value)
})

function onPlay() {
  playing.value = true
  if (audio.value) pauseOthers(audio.value)
}

function onEnded() {
  playing.value = false
  current.value = 0
}

function seek(event: Event) {
  const el = audio.value
  if (el && seekable.value) el.currentTime = Number((event.target as HTMLInputElement).value)
}
</script>

<template>
  <MediaUnavailable v-if="failed" icon="lucide:volume-x" :label="t('chat.assistant.audio_unavailable')" />
  <div v-else class="surface-card flex w-full max-w-md items-center gap-2 py-1.5 pr-1.5 pl-2">
    <audio
      ref="audio"
      :src="props.src"
      preload="metadata"
      @loadedmetadata="duration = audio?.duration ?? 0"
      @durationchange="duration = audio?.duration ?? 0"
      @timeupdate="current = audio?.currentTime ?? 0"
      @play="onPlay"
      @pause="playing = false"
      @ended="onEnded"
      @error="failed = true"
    />
    <Button variant="tinted" size="icon" pill :aria-label="playing ? t('chat.audio.pause') : t('chat.audio.play')" @click="toggle">
      <Icon :name="playing ? 'lucide:pause' : 'lucide:play'" class="h-4 w-4" />
    </Button>
    <input
      type="range"
      min="0"
      step="0.1"
      :max="seekable ? duration : 0"
      :value="current"
      :disabled="!seekable"
      :aria-label="t('chat.audio.seek')"
      class="h-1 min-w-0 flex-1 cursor-pointer accent-brand disabled:cursor-default"
      @input="seek"
    />
    <span class="shrink-0 text-2xs text-ink-secondary tabular-nums">{{ formatDuration(current) }} / {{ formatDuration(duration) }}</span>
    <Button v-if="props.download" as="a" variant="ghost" size="icon" :href="props.src" download :aria-label="t('chat.audio.download')">
      <Icon name="lucide:download" class="h-4 w-4" />
    </Button>
  </div>
</template>
