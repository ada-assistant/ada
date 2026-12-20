<script setup lang="ts">
import { ref } from 'vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import { frameUrl } from '@/lib/artifacts'

/**
 * A page artifact in its isolated frame, at the width of a screen, a tablet or a phone. The frame has
 * scripts and nothing else of the app: no origin, no cookie, no network.
 */
defineProps<{ id: string; title: string; version: number; dark: boolean }>()
const { t } = useTrans()

const DEVICES = [
  { value: 'full', icon: 'lucide:monitor', width: null, height: null },
  { value: 'tablet', icon: 'lucide:tablet', width: 768, height: 1024 },
  { value: 'mobile', icon: 'lucide:smartphone', width: 390, height: 844 },
] as const

const device = ref<(typeof DEVICES)[number]>(DEVICES[0])
// a page keeps its state (a form half filled, a game going): starting over is asked for
const run = ref(0)
</script>

<template>
  <div class="artifact-stage relative flex min-h-0 flex-1 flex-col">
    <div :class="['page-stage', device.width && 'page-stage--device']">
      <div :class="['page-device', device.width && `page-device--${device.value}`]" :style="device.width ? { width: `${device.width}px`, height: `${device.height}px` } : undefined">
        <iframe
          :key="`${id}:${version}:${dark}:${run}`"
          :src="frameUrl(id, version, dark)"
          :title="t('artifact.frame_title', { title })"
          sandbox="allow-scripts"
          referrerpolicy="no-referrer"
          loading="eager"
          class="artifact-frame block h-full w-full border-0"
        />
      </div>
    </div>
    <div class="artifact-bar justify-center" role="toolbar" :aria-label="t('artifact.viewport.label')">
      <Button
        v-for="option in DEVICES"
        :key="option.value"
        variant="ghost"
        size="icon"
        :aria-pressed="device.value === option.value"
        :aria-label="t(`artifact.viewport.${option.value}`)"
        :title="t(`artifact.viewport.${option.value}`)"
        :class="['artifact-bar__device', device.value === option.value && 'bg-selected text-ink']"
        @click="device = option"
      >
        <Icon :name="option.icon" class="h-[18px] w-[18px]" />
      </Button>
      <span class="canvas-tools__rule artifact-bar__device" aria-hidden="true" />
      <Button variant="ghost" size="icon" :aria-label="t('artifact.reload')" :title="t('artifact.reload')" @click="run++">
        <Icon name="lucide:rotate-cw" class="h-[18px] w-[18px]" />
      </Button>
    </div>
  </div>
</template>
