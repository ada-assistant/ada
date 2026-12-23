<script setup lang="ts">
import { computed, defineAsyncComponent, onMounted, watchEffect, type Component } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Banner from '@/components/ui/Banner.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import SkeletonGroup from '@/components/ui/SkeletonGroup.vue'
import SkeletonText from '@/components/ui/SkeletonText.vue'
import { useTrans } from '@/composables/useTrans'
import { useAdminConfigStore } from '@/stores/adminConfig'
import type { AdminSectionId } from './sections'

// one route for every page of the administration: the page is picked here, inside the lazy chunk,
// so the entry bundle carries one route and not nine
const pages: Record<AdminSectionId, Component> = {
  users: defineAsyncComponent(() => import('./users/UsersSection.vue')),
  platforms: defineAsyncComponent(() => import('./config/PlatformsSection.vue')),
  models: defineAsyncComponent(() => import('./config/ModelsSection.vue')),
  tiers: defineAsyncComponent(() => import('./config/TiersSection.vue')),
  'web-search': defineAsyncComponent(() => import('./config/WebSearchSection.vue')),
  sso: defineAsyncComponent(() => import('./config/SsoSection.vue')),
  channels: defineAsyncComponent(() => import('./config/ChannelsSection.vue')),
  usage: defineAsyncComponent(() => import('./usage/UsageSection.vue')),
  status: defineAsyncComponent(() => import('./status/StatusSection.vue')),
  diagnostics: defineAsyncComponent(() => import('./status/DiagnosticsSection.vue')),
  audit: defineAsyncComponent(() => import('./audit/AuditSection.vue')),
  advanced: defineAsyncComponent(() => import('./config/AdvancedSection.vue')),
}

const { t } = useTrans()
const route = useRoute()
const router = useRouter()
const store = useAdminConfigStore()

const id = computed(() => String(route.params.section))
const page = computed(() => pages[id.value as AdminSectionId])
const needsConfig = computed(() => !['users', 'usage', 'status', 'diagnostics', 'audit'].includes(id.value))

watchEffect(() => {
  if (!page.value) void router.replace({ name: 'admin' })
})
// read again on every visit: another administrator may have saved since
onMounted(store.load)
</script>

<template>
  <template v-if="page">
    <template v-if="needsConfig && store.config">
      <Banner v-if="store.config.report.error" tone="danger" icon="lucide:triangle-alert">{{ t('admin.config.stored_invalid', { error: store.config.report.error }) }}</Banner>
      <Banner v-else-if="store.config.report.tiers.length === 0" tone="warning" icon="lucide:circle-alert">{{ t('admin.config.no_tier') }}</Banner>
    </template>
    <ErrorState v-if="needsConfig && store.error && !store.config" :error="store.error" @retry="store.load" />
    <SkeletonGroup v-else-if="needsConfig && !store.config" class="grid gap-3"><SkeletonText width="w-1/3" /><SkeletonText width="w-2/3" /><SkeletonText width="w-1/2" /></SkeletonGroup>
    <component :is="page" v-else />
  </template>
</template>
