<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { api, call } from '@/api/client'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Icon from '@/components/ui/Icon.vue'
import ItemList from '@/components/ui/ItemList.vue'
import ItemRow from '@/components/ui/ItemRow.vue'
import ListingSearch from '@/components/ui/ListingSearch.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import Tabs from '@/components/ui/Tabs.vue'
import { useListFilter } from '@/composables/useListFilter'
import { useQueryChoice } from '@/composables/useQueryChoice'
import { useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { formatNumber } from '@/lib/dates'
import { timeAgo } from '@/lib/timeAgo'

const { t, locale } = useTrans()
const { data, loading, error, retry } = useRequest(() => call(api.GET('/api/web/admin/users')))

const status = useQueryChoice('status', ['all', 'active', 'blocked', 'admin'])
const statuses = computed(() => (['all', 'active', 'blocked', 'admin'] as const).map((value) => ({ value, label: t(`admin.users.status.${value}`) })))

const inStatus = computed(() =>
  (data.value?.users ?? []).filter((user) => {
    if (status.value === 'active') return !user.is_blocked
    if (status.value === 'blocked') return user.is_blocked
    if (status.value === 'admin') return user.is_admin
    return true
  }),
)
const { query, filtered } = useListFilter(inStatus, (user) => `${user.name} ${user.email}`)

const nf = (value: number) => formatNumber(value, locale.value)
const meta = (user: { email: string; name: string; last_seen_at?: string | null; input_used: number; input_quota: number }) =>
  [
    user.name && user.name !== user.email ? user.email : '',
    user.last_seen_at ? t('admin.users.last_seen', { when: timeAgo(user.last_seen_at) }) : t('admin.users.never_seen'),
    t('admin.users.usage', { used: nf(user.input_used), quota: nf(user.input_quota) }),
  ]
    .filter(Boolean)
    .join(' · ')
</script>

<template>
  <!-- one row that never wraps: the view on the left, the search then the one labelled action on the right -->
  <div class="relative flex min-h-9 items-center justify-end gap-2 pointer-coarse:min-h-11">
    <div class="flex min-w-0 flex-1 items-center"><Tabs v-model="status" :label="t('admin.users.status_label')" :options="statuses" /></div>
    <ListingSearch v-model="query" :placeholder="t('admin.users.search')" />
    <Button :as="RouterLink" :to="{ name: 'admin-user-new' }"><Icon name="lucide:plus" class="max-sm:hidden" />{{ t('admin.users.new') }}</Button>
  </div>

  <RowListSkeleton v-if="loading" :count="4" :actions="0" />
  <ErrorState v-else-if="error && !data" :error="error" @retry="retry" />
  <p v-else-if="filtered.length === 0" class="py-10 text-center text-sm text-ink-secondary">{{ t('common.search_empty') }}</p>
  <ItemList v-else>
    <ItemRow
      v-for="user in filtered"
      :key="user.id"
      :as="RouterLink"
      :to="{ name: 'admin-user', params: { id: user.id } }"
      :icon="user.is_admin ? 'lucide:shield' : 'lucide:user'"
      :title="user.name || user.email"
      :meta="meta(user)"
      :muted="user.is_blocked"
    >
      <template #actions>
        <Badge v-if="user.is_blocked" variant="danger">{{ t('admin.users.badge.blocked') }}</Badge>
        <Badge v-else-if="user.is_admin" variant="brand">{{ t('admin.users.badge.admin') }}</Badge>
        <Icon name="lucide:chevron-right" class="mx-1 h-4 w-4 text-ink-tertiary" />
      </template>
    </ItemRow>
  </ItemList>
</template>
