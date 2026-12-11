<script setup lang="ts">
import type { ApiError } from '@/api/client'
import { useTrans } from '@/composables/useTrans'
import ErrorState from '@/components/ui/ErrorState.vue'
import ItemList from '@/components/ui/ItemList.vue'
import ListingHeader from '@/components/ui/ListingHeader.vue'
import PageBody from '@/components/ui/PageBody.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import ResourceGrid from '@/components/ui/ResourceGrid.vue'
import ResourceGridSkeleton from '@/components/ui/skeleton/ResourceGridSkeleton.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'

const props = withDefaults(
  defineProps<{
    title: string
    loading?: boolean
    error?: ApiError | null
    empty?: boolean
    noResults?: boolean
    // Personnaliser keeps its tabs and tools even with nothing to list
    toolsWhenEmpty?: boolean
    skeletonMeta?: 'text' | 'badges' | boolean
    // the tile of the cards when it is known before the data (a tab's icon)
    skeletonIcon?: string | null
    // rows in an ItemList instead of cards in a grid (the inbox)
    list?: boolean
  }>(),
  { list: false, loading: false, empty: false, noResults: false, toolsWhenEmpty: false, skeletonMeta: 'text', skeletonIcon: null },
)
defineEmits<{ retry: [] }>()
const { t } = useTrans()
// loading counts as non-empty: the tools do not depend on the rows, only on there being a list to come
const showTools = () => props.toolsWhenEmpty || props.loading || !props.empty
</script>

<template>
  <PageHeader :title="title" title-on-scroll />
  <PageBody width="wide">
    <ListingHeader :title="title">
      <template v-if="$slots.tabs && showTools()" #tabs><slot name="tabs" /></template>
      <template v-if="$slots.tools && showTools()" #tools><slot name="tools" /></template>
      <template v-if="$slots.action" #action><slot name="action" /></template>
    </ListingHeader>
    <RowListSkeleton v-if="loading && list" :count="4" :actions="1" />
    <ResourceGridSkeleton v-else-if="loading" :meta="skeletonMeta" :icon="skeletonIcon" />
    <ErrorState v-else-if="error" :error="error" @retry="$emit('retry')" />
    <slot v-else-if="empty" name="empty" />
    <p v-else-if="noResults" class="py-10 text-center text-sm text-ink-secondary">{{ t('common.search_empty') }}</p>
    <ItemList v-else-if="list"><slot /></ItemList>
    <ResourceGrid v-else><slot /></ResourceGrid>
  </PageBody>
</template>
