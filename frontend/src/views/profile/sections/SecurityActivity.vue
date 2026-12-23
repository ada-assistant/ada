<script setup lang="ts">
import { api, call } from '@/api/client'
import AuditEventList from '@/components/audit/AuditEventList.vue'
import Button from '@/components/ui/Button.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import { useCursorList } from '@/composables/useCursorList'
import { useTrans } from '@/composables/useTrans'

const { t } = useTrans()
const { items, hasMore, loading, error, reload, more } = useCursorList((before) => call(api.GET('/api/web/me/security-events', { params: { query: { before } } })))
</script>

<template>
  <div class="pt-4 shadow-[0_-1px_0_var(--color-line)]">
    <p class="text-sm font-medium text-ink">{{ t('profile.activity.title') }}</p>
    <p class="text-caption text-ink-secondary">{{ t('profile.activity.help') }}</p>
  </div>

  <RowListSkeleton v-if="loading" :count="3" :actions="1" />
  <ErrorState v-else-if="error && items.length === 0" :error="error" @retry="reload" />
  <template v-else-if="items.length > 0">
    <AuditEventList :events="items" />
    <p v-if="error" role="alert" class="text-sm text-danger-ink">{{ error.message }}</p>
    <div v-if="hasMore" class="flex justify-center"><Button variant="secondary" data-more @click="more">{{ t('audit.more') }}</Button></div>
  </template>
</template>
