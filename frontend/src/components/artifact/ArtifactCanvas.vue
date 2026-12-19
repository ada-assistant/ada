<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import { centered, fit, keepInStage, stepScale, zoomAt, type Point, type Size, type View } from '@/lib/panZoom'

/**
 * A stage a drawing is dragged and zoomed on. The content is given its natural size times the scale rather
 * than a CSS scale, so a vector stays sharp at any zoom; it never receives a pointer, the stage does.
 */
const props = withDefaults(defineProps<{ size: Size | null; label: string; maxFit?: number }>(), { maxFit: Infinity })
const { t } = useTrans()

// the floating tools take the bottom of the stage: a drawing shown whole stays clear of them
const TOOLS = 48

const stage = useTemplateRef<HTMLElement>('stage')
const room = ref<Size>({ width: 0, height: 0 })
const view = ref<View>({ x: 0, y: 0, scale: 1 })
// until the user moves it, the content follows the stage: it stays whole when the panel is resized
const fitted = ref(true)
const dragging = ref(false)

const percent = computed(() => Math.round(view.value.scale * 100))
const box = computed(() => {
  if (!props.size) return undefined
  return {
    width: `${props.size.width * view.value.scale}px`,
    height: `${props.size.height * view.value.scale}px`,
    transform: `translate(${view.value.x}px, ${view.value.y}px)`,
  }
})

const centre = (): Point => ({ x: room.value.width / 2, y: room.value.height / 2 })

function set(next: View): void {
  if (!props.size) return
  view.value = keepInStage(next, props.size, room.value)
  fitted.value = false
}

function fitToStage(): void {
  if (!props.size) return
  view.value = fit(props.size, { width: room.value.width, height: room.value.height - TOOLS }, 32, props.maxFit)
  fitted.value = true
}

function zoomTo(scale: number, point: Point = centre()): void {
  if (props.size) set(zoomAt(view.value, scale, point, props.size))
}

function actualSize(): void {
  if (props.size) set(centered(props.size, room.value, 1))
}

const local = (event: { clientX: number; clientY: number }): Point => {
  const rect = stage.value!.getBoundingClientRect()
  return { x: event.clientX - rect.left, y: event.clientY - rect.top }
}

// a wheel that turns in notches zooms, a trackpad scrolls the canvas and pinches to zoom (ctrlKey)
function onWheel(event: WheelEvent): void {
  const notched = event.deltaMode !== 0 || (event.deltaX === 0 && Math.abs(event.deltaY) >= 50 && Number.isInteger(event.deltaY))
  if (event.ctrlKey || event.metaKey || notched) {
    const delta = event.deltaMode !== 0 ? event.deltaY * 33 : event.deltaY
    zoomTo(view.value.scale * Math.exp(-delta * (notched && !event.ctrlKey ? 0.002 : 0.01)), local(event))
  } else {
    set({ ...view.value, x: view.value.x - event.deltaX, y: view.value.y - event.deltaY })
  }
}

const pointers = new Map<number, Point>()
let pinch: { distance: number; scale: number } | null = null

const spread = (): number => {
  const [a, b] = [...pointers.values()]
  return Math.hypot(a.x - b.x, a.y - b.y)
}
const middle = (): Point => {
  const [a, b] = [...pointers.values()]
  return { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 }
}

function onPointerDown(event: PointerEvent): void {
  if (event.pointerType === 'mouse' && event.button !== 0) return
  stage.value?.setPointerCapture?.(event.pointerId)
  pointers.set(event.pointerId, local(event))
  dragging.value = true
  pinch = pointers.size === 2 ? { distance: spread(), scale: view.value.scale } : null
}

function onPointerMove(event: PointerEvent): void {
  const last = pointers.get(event.pointerId)
  if (!last) return
  const now = local(event)
  pointers.set(event.pointerId, now)
  if (pointers.size === 2 && pinch && pinch.distance > 0) {
    zoomTo(pinch.scale * (spread() / pinch.distance), middle())
  } else if (pointers.size === 1) {
    set({ ...view.value, x: view.value.x + now.x - last.x, y: view.value.y + now.y - last.y })
  }
}

function onPointerUp(event: PointerEvent): void {
  pointers.delete(event.pointerId)
  pinch = null
  dragging.value = pointers.size > 0
}

function onKey(event: KeyboardEvent): void {
  if (event.metaKey || event.ctrlKey || event.altKey) return
  const stride = event.shiftKey ? 200 : 40
  const moves: Record<string, () => void> = {
    '+': () => zoomTo(stepScale(view.value.scale, 1)),
    '=': () => zoomTo(stepScale(view.value.scale, 1)),
    '-': () => zoomTo(stepScale(view.value.scale, -1)),
    '0': fitToStage,
    '1': actualSize,
    ArrowLeft: () => set({ ...view.value, x: view.value.x + stride }),
    ArrowRight: () => set({ ...view.value, x: view.value.x - stride }),
    ArrowUp: () => set({ ...view.value, y: view.value.y + stride }),
    ArrowDown: () => set({ ...view.value, y: view.value.y - stride }),
  }
  const move = moves[event.key]
  if (!move) return
  event.preventDefault()
  move()
}

let observer: ResizeObserver | null = null
function measure(): void {
  if (!stage.value) return
  room.value = { width: stage.value.clientWidth, height: stage.value.clientHeight }
  if (fitted.value) fitToStage()
  else if (props.size) view.value = keepInStage(view.value, props.size, room.value)
}

onMounted(() => {
  measure()
  if (typeof ResizeObserver === 'function' && stage.value) {
    observer = new ResizeObserver(measure)
    observer.observe(stage.value)
  }
})
onBeforeUnmount(() => observer?.disconnect())

// another drawing, or the same one at another size: start again from the whole of it
watch(
  () => (props.size ? `${props.size.width}x${props.size.height}` : null),
  () => fitToStage(),
)
</script>

<template>
  <div class="artifact-canvas relative min-h-0 flex-1">
    <div
      ref="stage"
      tabindex="0"
      role="application"
      :aria-label="label"
      :class="['artifact-canvas__stage', dragging && 'is-dragging']"
      @wheel.prevent="onWheel"
      @pointerdown="onPointerDown"
      @pointermove="onPointerMove"
      @pointerup="onPointerUp"
      @pointercancel="onPointerUp"
      @dblclick="zoomTo(stepScale(view.scale, 1), local($event))"
      @keydown="onKey"
    >
      <div v-show="size" class="artifact-canvas__content" :style="box"><slot /></div>
    </div>

    <div class="canvas-tools" role="toolbar" :aria-label="t('canvas.toolbar')">
      <slot name="tools" />
      <Button variant="ghost" size="icon" compact :disabled="!size" :aria-label="t('canvas.zoom_out')" :title="t('canvas.zoom_out')" @click="zoomTo(stepScale(view.scale, -1))">
        <Icon name="lucide:minus" class="h-4 w-4" />
      </Button>
      <button type="button" class="canvas-tools__scale" :disabled="!size" :aria-label="t('canvas.actual_size')" :title="t('canvas.actual_size')" @click="actualSize">{{ t('canvas.percent', { value: percent }) }}</button>
      <Button variant="ghost" size="icon" compact :disabled="!size" :aria-label="t('canvas.zoom_in')" :title="t('canvas.zoom_in')" @click="zoomTo(stepScale(view.scale, 1))">
        <Icon name="lucide:plus" class="h-4 w-4" />
      </Button>
      <span class="canvas-tools__rule" aria-hidden="true" />
      <Button variant="ghost" size="icon" compact :disabled="!size" :aria-pressed="fitted" :aria-label="t('canvas.fit')" :title="t('canvas.fit')" @click="fitToStage">
        <Icon name="lucide:scan" class="h-4 w-4" />
      </Button>
    </div>
  </div>
</template>
