<script setup lang="ts">
import { computed } from 'vue'
import { RouterView, useRoute } from 'vue-router'
import AppShell from '@/components/AppShell.vue'
import AppSplash from '@/components/AppSplash.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import ToastHost from '@/components/ui/ToastHost.vue'
import { useDocumentTitle } from '@/composables/useDocumentTitle'

const route = useRoute()
useDocumentTitle()
const resolved = computed(() => route.matched.length > 0)
const bare = computed(() => route.meta.public === true)
</script>

<template>
  <ToastHost />
  <ConfirmDialog />
  <RouterView v-if="bare" />
  <AppShell v-else-if="resolved"><RouterView /></AppShell>
  <AppSplash v-else />
</template>
