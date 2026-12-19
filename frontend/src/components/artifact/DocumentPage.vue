<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue'
import Markdown from '@/components/Markdown.vue'
import { headingsOf, wordCount } from '@/lib/documentText'
import DocumentStatus from './DocumentStatus.vue'

/**
 * A document artifact as a page: a sheet on a desk, with the outline and the length a word processor
 * shows under it. The text is Markdown through the app's pipeline: nothing a model wrote is markup here.
 */
const props = defineProps<{ content: string }>()

const sheet = useTemplateRef<HTMLElement>('sheet')
const zoom = ref(1)
const headings = computed(() => headingsOf(props.content))
const words = computed(() => wordCount(props.content))

function go(index: number): void {
  sheet.value?.querySelectorAll('h1, h2, h3')[index]?.scrollIntoView({ block: 'start', behavior: 'smooth' })
}
</script>

<template>
  <div class="flex min-h-0 flex-1 flex-col">
    <div class="doc-stage min-h-0 flex-1 overflow-auto" tabindex="-1">
      <article ref="sheet" class="doc-sheet" :style="{ zoom }">
        <Markdown :source="content" class="doc-prose" />
      </article>
    </div>
    <DocumentStatus v-model:zoom="zoom" :words="words" :headings="headings" @go="go" />
  </div>
</template>
