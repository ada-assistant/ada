<script setup lang="ts">
import { provide, toRef } from 'vue'
import { RouterLink, type RouteLocationRaw } from 'vue-router'
import { useTrans } from '@/composables/useTrans'
import Banner from '@/components/ui/Banner.vue'
import Breadcrumb from '@/components/ui/Breadcrumb.vue'
import Button from '@/components/ui/Button.vue'
import PageBody from '@/components/ui/PageBody.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import { FORM_LOADING } from '@/lib/formLoading'

const props = withDefaults(
  defineProps<{
    parentLabel: string
    parentTo: RouteLocationRaw
    // breadcrumb tail, e.g. "Nouvelle tâche"
    current: string
    title: string
    description?: string | null
    // back / Cancel target: the detail when editing, the listing when creating
    cancelTo: RouteLocationRaw
    submitLabel: string
    formId: string
    submitting?: boolean
    loading?: boolean
    formError?: string | null
  }>(),
  { submitting: false, loading: false },
)
defineEmits<{ submit: [] }>()
const { t } = useTrans()
provide(FORM_LOADING, toRef(props, 'loading'))
</script>

<template>
  <PageHeader :back-to="cancelTo" :pill-actions="false">
    <template #title><Breadcrumb :parent-label="parentLabel" :parent-to="parentTo" :current="current" /></template>
    <template #actions>
      <Button :as="RouterLink" :to="cancelTo" variant="ghost" class="hidden sm:inline-flex">{{ t('common.cancel') }}</Button>
      <Button type="submit" :form="formId" class="hidden sm:inline-flex" :disabled="submitting || loading">{{ submitLabel }}</Button>
    </template>
  </PageHeader>
  <PageBody width="narrow">
    <header class="mb-6">
      <h1 class="text-2xl font-semibold tracking-[-0.025em] text-ink">{{ title }}</h1>
      <p v-if="description" class="mt-1 text-sm text-ink-secondary">{{ description }}</p>
    </header>
    <!-- the sections space themselves with a margin (app.css, unlayered): the gap alone sets the rhythm here -->
    <form :id="formId" class="flex flex-col gap-4 [&>.form-section]:mt-0!" :aria-busy="loading || undefined" @submit.prevent="!loading && $emit('submit')">
      <Banner v-if="formError" tone="danger" icon="lucide:triangle-alert">{{ formError }}</Banner>
      <slot />
    </form>
  </PageBody>
  <div class="form-action-bar">
    <Button :as="RouterLink" :to="cancelTo" variant="secondary" class="flex-1">{{ t('common.cancel') }}</Button>
    <Button type="submit" :form="formId" class="flex-1" :disabled="submitting || loading">{{ submitLabel }}</Button>
  </div>
</template>
