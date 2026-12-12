<script setup lang="ts">
import { computed, defineAsyncComponent } from 'vue'
import { RouterView, useRoute } from 'vue-router'
import AppShell from '@/components/AppShell.vue'
import AppSplash from '@/components/AppSplash.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import ToastHost from '@/components/ui/ToastHost.vue'
import { useDocumentTitle } from '@/composables/useDocumentTitle'
import { reauthState } from '@/lib/reauth'

// pulls in the WebAuthn client: loaded the first time an action asks for a recent sign-in
const ReauthDialog = defineAsyncComponent(() => import('@/components/auth/ReauthDialog.vue'))
const route = useRoute()
useDocumentTitle()
const resolved = computed(() => route.matched.length > 0)
const bare = computed(() => route.meta.public === true)
</script>

<template>
  <ToastHost />
  <ConfirmDialog />
  <ReauthDialog v-if="reauthState.mounted" />
  <RouterView v-if="bare" />
  <AppShell v-else-if="resolved"><RouterView /></AppShell>
  <AppSplash v-else />
</template>
