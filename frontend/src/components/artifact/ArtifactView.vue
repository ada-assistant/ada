<script setup lang="ts">
import { computed } from 'vue'
import Markdown from '@/components/Markdown.vue'
import { useTrans } from '@/composables/useTrans'
import SlideDeck from './SlideDeck.vue'
import { fenced, frameUrl, isFramed, sourceLanguage, sourceUrl } from '@/lib/artifacts'

/**
 * One version of an artifact, as itself or as its source. What a model wrote as markup never touches the
 * app's own document: html and diagrams run in a sandboxed frame with an opaque origin, an svg is an image.
 */
const props = defineProps<{ id: string; type: string; title: string; version: number; content: string; mode: 'preview' | 'source'; dark: boolean; viewport?: number | null }>()
const { t } = useTrans()

const framed = computed(() => isFramed(props.type))
const code = computed(() => fenced(props.content, sourceLanguage(props.type)))
</script>

<template>
  <div v-if="mode === 'source'" class="artifact-source min-h-0 flex-1 overflow-auto px-4 py-4 sm:px-6">
    <Markdown :source="code" />
  </div>
  <div v-else-if="framed" class="artifact-stage flex min-h-0 flex-1 justify-center overflow-auto">
    <iframe
      :key="`${id}:${version}:${dark}`"
      :src="frameUrl(id, version, dark)"
      :title="t('artifact.frame_title', { title })"
      sandbox="allow-scripts"
      referrerpolicy="no-referrer"
      loading="eager"
      class="artifact-frame h-full w-full border-0"
      :style="viewport ? { maxWidth: `${viewport}px` } : undefined"
    />
  </div>
  <div v-else-if="type === 'svg'" class="artifact-stage flex min-h-0 flex-1 items-center justify-center overflow-auto p-6">
    <img :key="version" :src="sourceUrl(id, version)" :alt="title" class="max-h-full max-w-full" />
  </div>
  <SlideDeck v-else-if="type === 'slides'" :content="content" />
  <div v-else class="min-h-0 flex-1 overflow-auto px-5 py-6 sm:px-8">
    <Markdown :source="content" class="mx-auto max-w-3xl" />
  </div>
</template>
