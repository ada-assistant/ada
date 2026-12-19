<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import { frameUrl, sourceUrl } from '@/lib/artifacts'
import { svgSize, type Size } from '@/lib/panZoom'
import ArtifactCanvas from './ArtifactCanvas.vue'

/**
 * A drawing on the canvas: an svg as an image, a diagram in its isolated frame. Neither is ever markup of
 * the app, and neither receives a pointer: the canvas moves them. A diagram says how large it came out
 * through a message, which is read as two numbers and nothing else.
 */
const props = defineProps<{ id: string; type: 'svg' | 'diagram'; title: string; version: number; content: string; dark: boolean }>()
const { t } = useTrans()

// a frame needs a size to lay its diagram out in before it can say which one it wants
const PROVISIONAL: Size = { width: 800, height: 600 }
const FAILED: Size = { width: 640, height: 320 }
const MAX_SIDE = 20000

const frame = useTemplateRef<HTMLIFrameElement>('frame')
const measured = ref<Size | null>(null)
const failed = ref(false)
const ground = ref<'light' | 'dark'>('light')

const declared = computed(() => (props.type === 'svg' ? svgSize(props.content) : null))
const ready = computed(() => props.type === 'svg' || measured.value !== null)
const size = computed<Size | null>(() => {
  if (props.type === 'svg') return declared.value ?? measured.value
  return measured.value ?? PROVISIONAL
})

const side = (value: unknown): number | null => (typeof value === 'number' && Number.isFinite(value) && value > 0 ? Math.min(MAX_SIDE, value) : null)

function onMessage(event: MessageEvent): void {
  if (!frame.value || event.source !== frame.value.contentWindow) return
  const data = event.data as { ada?: unknown; width?: unknown; height?: unknown; error?: unknown } | null
  if (!data || data.ada !== 'diagram') return
  const width = side(data.width)
  const height = side(data.height)
  failed.value = data.error === true || !width || !height
  measured.value = width && height && !failed.value ? { width, height } : FAILED
}

// an svg that declares no size has the one the browser gives its image
function onImage(event: Event): void {
  const image = event.target as HTMLImageElement
  if (image.naturalWidth > 0 && image.naturalHeight > 0) measured.value = { width: image.naturalWidth, height: image.naturalHeight }
}

watch(
  () => `${props.id}:${props.version}:${props.dark}`,
  () => {
    measured.value = null
    failed.value = false
  },
)

onMounted(() => window.addEventListener('message', onMessage))
onBeforeUnmount(() => window.removeEventListener('message', onMessage))
</script>

<template>
  <ArtifactCanvas :size="size" :label="t('canvas.label', { title })" :max-fit="type === 'diagram' ? (failed ? 1 : 1.5) : undefined">
    <div v-if="type === 'svg'" class="canvas-artboard canvas-artboard--checker" :data-ground="ground">
      <img :key="version" :src="sourceUrl(id, version)" :alt="title" draggable="false" class="block h-full w-full" @load="onImage" />
    </div>
    <div v-else :class="['canvas-artboard', !ready && 'opacity-0']">
      <iframe
        ref="frame"
        :key="`${id}:${version}:${dark}`"
        :src="frameUrl(id, version, dark)"
        :title="t('artifact.frame_title', { title })"
        sandbox="allow-scripts"
        referrerpolicy="no-referrer"
        loading="eager"
        tabindex="-1"
        class="pointer-events-none block h-full w-full border-0"
      />
    </div>
    <template v-if="type === 'svg'" #tools>
      <Button variant="ghost" size="icon" compact :aria-pressed="ground === 'dark'" :aria-label="t('canvas.ground')" :title="t('canvas.ground')" @click="ground = ground === 'light' ? 'dark' : 'light'">
        <Icon name="lucide:contrast" class="h-4 w-4" />
      </Button>
      <span class="canvas-tools__rule" aria-hidden="true" />
    </template>
  </ArtifactCanvas>
</template>
