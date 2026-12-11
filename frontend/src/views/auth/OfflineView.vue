<script setup lang="ts">
import { onMounted, onBeforeUnmount } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Button from '@/components/ui/Button.vue'
import { useTrans } from '@/composables/useTrans'
import { safeRedirect } from '@/lib/redirect'

const { t } = useTrans()
const route = useRoute()
const router = useRouter()

// back to where the user was going, as soon as the network answers again
const reload = () => void router.replace(safeRedirect(route.query.redirect) ?? '/')
onMounted(() => window.addEventListener('online', reload))
onBeforeUnmount(() => window.removeEventListener('online', reload))
</script>

<template>
  <div class="flex h-app items-center justify-center bg-surface p-8 text-center">
    <div class="max-w-100">
      <svg class="mx-auto mb-6 h-16 w-16 opacity-50" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M3 3l18 18M8.458 3.458A9 9 0 0121 12a8.93 8.93 0 01-.928 3.985M6.228 6.228A8.966 8.966 0 003 12c0 4.97 4.03 9 9 9a8.966 8.966 0 005.772-2.228" />
      </svg>
      <h1 class="mb-3 text-2xl font-semibold text-brand">{{ t('pwa.offline.heading') }}</h1>
      <p class="mb-8 text-body leading-relaxed text-ink-secondary">{{ t('pwa.offline.message') }}</p>
      <Button @click="reload">{{ t('pwa.offline.retry') }}</Button>
    </div>
  </div>
</template>

