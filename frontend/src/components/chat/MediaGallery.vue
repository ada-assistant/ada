<script setup lang="ts">
import { computed, reactive } from 'vue'
import { useTrans } from '@/composables/useTrans'
import type { GeneratedMedia } from '@/lib/events'
import { pauseOthers } from '@/lib/playback'
import AudioPlayer from './AudioPlayer.vue'
import FileAttachment from './FileAttachment.vue'
import GeneratedImages from './GeneratedImages.vue'
import MediaUnavailable from './MediaUnavailable.vue'

const props = defineProps<{ media: GeneratedMedia[] }>()
const { t } = useTrans()
const failedVideos = reactive(new Set<string>())

const images = computed(() => props.media.filter((m) => m.kind === 'image'))
</script>

<template>
  <div>
    <GeneratedImages v-if="images.length > 0" :images="images" />
    <template v-for="item in media" :key="item.id">
      <div v-if="item.kind === 'audio'" class="mt-3"><AudioPlayer :src="item.url" /></div>
      <div v-else-if="item.kind === 'video'" class="mt-3">
        <MediaUnavailable v-if="failedVideos.has(item.id)" icon="lucide:video-off" :label="t('chat.assistant.video_unavailable')" />
        <!-- the fragment makes iOS paint the first frame as the poster -->
        <video
          v-else
          :src="`${item.url}#t=0.001`"
          :aria-label="t('chat.assistant.video_label')"
          controls
          playsinline
          preload="metadata"
          class="block max-h-96 max-w-full rounded-lg bg-field ring-1 ring-line-strong"
          @play="pauseOthers($event.target as HTMLMediaElement)"
          @error="failedVideos.add(item.id)"
        />
      </div>
      <div v-else-if="item.kind === 'file'" class="mt-3"><FileAttachment :file="item" /></div>
    </template>
  </div>
</template>
