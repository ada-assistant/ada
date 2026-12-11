<script setup lang="ts">
import { reactive } from 'vue'
import { useTrans } from '@/composables/useTrans'
import type { GeneratedMedia } from '@/lib/events'
import MediaUnavailable from './MediaUnavailable.vue'

defineProps<{ images: GeneratedMedia[] }>()
const { t } = useTrans()
const failed = reactive(new Set<string>())
</script>

<template>
  <div class="mt-3 flex flex-wrap gap-2">
    <template v-for="image in images" :key="image.id">
      <MediaUnavailable v-if="failed.has(image.id)" icon="lucide:image-off" :label="t('chat.assistant.image_unavailable')" />
      <a v-else :href="image.url" target="_blank" rel="noopener noreferrer" class="block max-w-full overflow-hidden rounded-lg ring-1 ring-line-strong">
        <img :src="image.url" :alt="image.filename ?? t('chat.assistant.image_alt')" class="block max-h-96 max-w-full bg-field object-contain" @error="failed.add(image.id)" />
      </a>
    </template>
  </div>
</template>
