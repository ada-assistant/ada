<script setup lang="ts">
import { computed } from 'vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import type { GeneratedMedia } from '@/lib/events'
import { formatBytes } from '@/lib/playback'

const props = defineProps<{ file: GeneratedMedia }>()
const { t } = useTrans()

const name = computed(() => props.file.filename ?? 'file')
const icon = computed(() => (/\.(csv|tsv|xlsx|ods)$/i.test(name.value) ? 'lucide:table' : /\.(pdf|docx|odt)$/i.test(name.value) ? 'lucide:file-text' : 'lucide:file-code'))
</script>

<template>
  <a :href="file.url" :download="name" :aria-label="t('chat.file.download', { name })" class="surface-card press state-layer flex w-full max-w-md items-center gap-3 px-3 py-2 text-ink">
    <Icon :name="icon" class="h-5 w-5 shrink-0 text-brand" />
    <span class="min-w-0 flex-1 truncate text-body">{{ name }}</span>
    <span v-if="file.size" class="shrink-0 text-2xs text-ink-secondary tabular-nums">{{ formatBytes(file.size) }}</span>
    <Icon name="lucide:download" class="h-4 w-4 shrink-0 text-ink-secondary" />
  </a>
</template>
