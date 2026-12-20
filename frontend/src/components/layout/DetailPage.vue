<script setup lang="ts">
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import type { ApiError } from '@/api/client'
import { useTrans } from '@/composables/useTrans'
import Breadcrumb from '@/components/ui/Breadcrumb.vue'
import Button from '@/components/ui/Button.vue'
import DetailHeader from '@/components/ui/DetailHeader.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Icon from '@/components/ui/Icon.vue'
import PageBody from '@/components/ui/PageBody.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import PageHeadingSkeleton from '@/components/ui/skeleton/PageHeadingSkeleton.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import Skeleton from '@/components/ui/Skeleton.vue'

defineProps<{
  parentLabel: string
  parentTo: RouteLocationRaw
  // a page with no edit of its own leaves it out
  editTo?: RouteLocationRaw
  // null while loading
  title: string | null
  description?: string | null
  monogram?: string | null
  icon?: string | null
  loading?: boolean
  error?: ApiError | null
}>()
defineEmits<{ retry: [] }>()
const { t } = useTrans()
</script>

<template>
  <PageHeader :back-to="parentTo">
    <template #title><Breadcrumb :parent-label="parentLabel" :parent-to="parentTo" :current="title ?? ''" :loading="title === null && loading" /></template>
    <template #actions>
      <Button v-if="editTo" :as="RouterLink" :to="editTo" variant="ghost" size="sm" collapse :aria-label="t('common.edit')">
        <Icon name="lucide:square-pen" class="h-4 w-4" />
        <span class="hidden sm:inline">{{ t('common.edit') }}</span>
      </Button>
      <slot name="menu" />
    </template>
  </PageHeader>
  <PageBody v-if="title !== null" width="wide">
    <DetailHeader :title="title" :description="description" :monogram="monogram" :icon="icon">
      <template v-if="$slots.bar" #bar><slot name="bar" /></template>
      <template v-if="$slots.badge" #badge><slot name="badge" /></template>
    </DetailHeader>
    <div v-if="$slots.before" class="mb-7"><slot name="before" /></div>
    <div class="grid grid-cols-1 items-start gap-6 md:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
      <div class="flex min-w-0 flex-col gap-6"><slot name="main" /></div>
      <div class="flex min-w-0 flex-col gap-3.5"><slot name="aside" /></div>
    </div>
  </PageBody>
  <!-- the page says, per slot, what is already known: its own headings and panels stay real and only the data behind them is a placeholder -->
  <PageBody v-else-if="loading" width="wide">
    <PageHeadingSkeleton :icon="icon" :bar="!!$slots['loading-bar']">
      <template v-if="$slots['loading-bar']" #bar><slot name="loading-bar" /></template>
    </PageHeadingSkeleton>
    <div v-if="$slots.before" class="mb-7"><slot name="before" /></div>
    <div class="grid grid-cols-1 items-start gap-6 md:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
      <div class="flex min-w-0 flex-col gap-6">
        <slot name="loading-main"><RowListSkeleton :count="4" :icon="false" /></slot>
      </div>
      <div class="flex min-w-0 flex-col gap-3.5">
        <slot name="loading-aside">
          <Skeleton class="h-24 w-full rounded-xl" />
          <Skeleton class="h-24 w-full rounded-xl" />
        </slot>
      </div>
    </div>
  </PageBody>
  <PageBody v-else-if="error" width="wide"><ErrorState :error="error" @retry="$emit('retry')" /></PageBody>
</template>
