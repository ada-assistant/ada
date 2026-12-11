<script setup lang="ts">
import { computed } from 'vue'
import { useTrans } from '@/composables/useTrans'
import type { Source } from '@/lib/events'
import { siteOf } from '@/lib/url'
import SourceMark from './SourceMark.vue'

const props = defineProps<{ sources: Source[] }>()
const emit = defineEmits<{ open: [] }>()
const { t } = useTrans()

// one mark per site: three links to the same host would read as one source
const shown = computed(() => {
  const seen = new Set<string>()
  return props.sources.filter((s) => !seen.has(siteOf(s)) && seen.add(siteOf(s))).slice(0, 3)
})
</script>

<template>
  <button type="button" data-haptic class="ada-inline-action ml-1 gap-2 pr-2 pl-1" @click="emit('open')">
    <span class="flex items-center">
      <SourceMark v-for="(s, i) in shown" :key="siteOf(s)" :source="s" :overlap="i > 0" />
    </span>
    <span>{{ t('chat.assistant.sources_count', { count: sources.length }) }}</span>
  </button>
</template>
