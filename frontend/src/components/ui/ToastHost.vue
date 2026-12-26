<script setup lang="ts">
import { defineAsyncComponent } from 'vue'
import UpdatePrompt from '@/components/UpdatePrompt.vue'
import { useUpdatePrompt } from '@/composables/useSwUpdate'
import { installedIos } from '@/lib/installedIos'
import { useAuthStore } from '@/stores/auth'
import { useToastStore } from '@/stores/toasts'
import Toast from './Toast.vue'

// only installed ios needs it, so it stays out of the entry bundle
const MissedNotificationPrompt = defineAsyncComponent(() => import('@/components/prompts/MissedNotificationPrompt.vue'))

const { available } = useUpdatePrompt()
const auth = useAuthStore()
const offersMissed = installedIos()
const toasts = useToastStore()
</script>

<template>
  <div class="pointer-events-none fixed inset-x-0 bottom-0 z-100 flex flex-col items-center gap-2 px-4 pb-[max(1.5rem,env(safe-area-inset-bottom))]">
    <UpdatePrompt v-if="available" />
    <MissedNotificationPrompt v-if="offersMissed && auth.session" />
    <div v-for="toast in toasts.items" :key="toast.id" class="pointer-events-auto w-full max-w-[400px]">
      <Toast :variant="toast.variant" :icon="toast.icon" @dismiss="toasts.dismiss(toast.id)">{{ toast.message }}</Toast>
    </div>
  </div>
</template>
