<script setup lang="ts">
import { defineAsyncComponent } from 'vue'
import DocumentPage from './DocumentPage.vue'
import DrawingView from './DrawingView.vue'
import PageView from './PageView.vue'
import SlideDeck from './SlideDeck.vue'
import '@/styles/artifact.css'

/**
 * One version of an artifact, as itself or as its source, which is all there is to show of code and of the
 * text read from an imported document. What a model
 * wrote as markup never touches the app's own document: a page and a diagram run in a sandboxed frame with an opaque origin, an svg is an image.
 */
defineProps<{ id: string; type: string; title: string; version: number; content: string; mode: 'preview' | 'source'; dark: boolean }>()

// the editor is its own chunk: an artifact that is only looked at never loads it
const CodeEditor = defineAsyncComponent(() => import('./CodeEditor.vue').then((module) => module.default))
</script>

<template>
  <CodeEditor v-if="mode === 'source' || type === 'code' || type === 'upload'" :key="`${id}:${type}`" :content="content" :type="type" :name="title" readonly />
  <PageView v-else-if="type === 'html'" :id="id" :title="title" :version="version" :dark="dark" />
  <DrawingView v-else-if="type === 'svg' || type === 'diagram'" :id="id" :type="type" :title="title" :version="version" :content="content" :dark="dark" />
  <SlideDeck v-else-if="type === 'slides'" :content="content" />
  <DocumentPage v-else :content="content" />
</template>
