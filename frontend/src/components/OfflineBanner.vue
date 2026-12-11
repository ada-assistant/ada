<script setup lang="ts">
import { useOnline } from '@/composables/useOnline'
import { useTrans } from '@/composables/useTrans'
import Banner from '@/components/ui/Banner.vue'

const { t } = useTrans()
const online = useOnline()
</script>

<template>
  <!-- at the bottom on purpose: nothing may sit in the rows iOS samples at y=0 for the status bar tint -->
  <div v-if="!online" class="pointer-events-none fixed inset-x-0 bottom-0 z-40 flex justify-center px-4 pb-safe">
    <Banner tone="warning" icon="lucide:wifi-off" class="pointer-events-auto mb-3 shadow-2">{{ t('pwa.offline.banner') }}</Banner>
  </div>
</template>
