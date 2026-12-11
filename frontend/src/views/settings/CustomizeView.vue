<script setup lang="ts">
import { computed, onMounted, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, call } from '@/api/client'
import ListingPage from '@/components/layout/ListingPage.vue'
import Button from '@/components/ui/Button.vue'
import CardMenu from '@/components/ui/CardMenu.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Icon from '@/components/ui/Icon.vue'
import ListingSearch from '@/components/ui/ListingSearch.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import MenuSeparator from '@/components/ui/menu/MenuSeparator.vue'
import Badge from '@/components/ui/Badge.vue'
import ResourceCard from '@/components/ui/ResourceCard.vue'
import Tabs from '@/components/ui/Tabs.vue'
import { useConnectorActions } from '@/composables/useConnectorActions'
import { useListFilter } from '@/composables/useListFilter'
import { useRequest } from '@/composables/useRequest'
import { useSourceActions } from '@/composables/useSourceActions'
import { useTrans } from '@/composables/useTrans'
import { knownOauthError } from '@/lib/connectors'
import { keepScroll } from '@/lib/pageScroll'
import { timeAgo } from '@/lib/timeAgo'
import { feedHost } from '@/lib/url'
import { useToastStore } from '@/stores/toasts'

type Tab = 'calendars' | 'feeds' | 'connectors'
type Sync = { status: string; checked_at?: string | null; item_count?: number | null }
type Row = { id: number; label: string; host: string; sync: Sync; signedOut?: boolean }

// everything that differs from one tab to the next
const TABS: Record<Tab, { icon: string; detail: string; edit: string; create: string; add: string; search: string; emptyTitle: string; emptyHelp: string; items: string }> = {
  calendars: { icon: 'lucide:calendar', detail: 'calendar', edit: 'calendar-edit', create: 'calendar-new', add: 'calendar.new', search: 'customize.search_calendars', emptyTitle: 'calendar.empty.title', emptyHelp: 'calendar.empty.help', items: 'source.items_calendar' },
  feeds: { icon: 'lucide:rss', detail: 'feed', edit: 'feed-edit', create: 'feed-new', add: 'feed.new', search: 'customize.search_feeds', emptyTitle: 'feed.empty.title', emptyHelp: 'feed.empty.help', items: 'source.items_feed' },
  connectors: { icon: 'lucide:plug', detail: 'connector', edit: 'connector-edit', create: 'connector-new', add: 'connector.new', search: 'customize.search_connectors', emptyTitle: 'connector.empty.title', emptyHelp: 'connector.empty.help', items: 'connector.tools_count' },
}

const { t } = useTrans()
const route = useRoute()
const router = useRouter()
const toasts = useToastStore()
const calendars = useRequest(() => call(api.GET('/api/web/calendars')))
const feeds = useRequest(() => call(api.GET('/api/web/feeds')))
const connectors = useRequest(() => call(api.GET('/api/web/connectors')))

// `?tab=` is the whole state; anything but "feeds" or "connectors" is the calendars
const tab = computed<Tab>(() => (route.query.tab === 'feeds' || route.query.tab === 'connectors' ? route.query.tab : 'calendars'))
const meta = computed(() => TABS[tab.value])
const current = computed(() => ({ calendars, feeds, connectors })[tab.value])

const sourceActions = useSourceActions(() => (tab.value === 'feeds' ? 'feed' : 'calendar'))
const connectorActions = useConnectorActions()
const calendarRows = computed<Row[]>(() => (calendars.data.value?.calendars ?? []).map((c) => ({ id: c.id as number, label: c.label, host: c.url_host ?? '', sync: c.sync })))
const feedRows = computed<Row[]>(() => (feeds.data.value?.feeds ?? []).map((f) => ({ id: f.id as number, label: f.label, host: feedHost(f.url), sync: f.sync })))
const connectorRows = computed<Row[]>(() => (connectors.data.value?.connectors ?? []).map((c) => ({ id: c.id as number, label: c.label, host: c.url_host ?? '', sync: c.sync, signedOut: c.connection === 'disconnected' })))
const rows = computed(() => ({ calendars: calendarRows, feeds: feedRows, connectors: connectorRows })[tab.value].value)
const { query, filtered } = useListFilter(rows, (row) => `${row.label} ${row.host}`)
watch(tab, () => (query.value = ''))

const setTab = (next: Tab) => {
  keepScroll()
  return router.replace({ query: { tab: next } })
}
const tabs = computed(() => [
  { value: 'calendars' as const, label: t('customize.tab_calendars', { count: calendars.loading.value ? '…' : calendarRows.value.length }) },
  { value: 'feeds' as const, label: t('customize.tab_feeds', { count: feeds.loading.value ? '…' : feedRows.value.length }) },
  { value: 'connectors' as const, label: t('customize.tab_connectors', { count: connectors.loading.value ? '…' : connectorRows.value.length }) },
])
const detailRoute = (row: Row) => ({ name: meta.value.detail, params: { id: row.id } })
const editRoute = (row: Row) => ({ name: meta.value.edit, params: { id: row.id } })
const newRoute = computed(() => ({ name: meta.value.create }))

// back from a server's sign-in page that could not finish: there is no connector page to show it on
onMounted(() => {
  if (route.query.oauth_error === undefined) return
  toasts.error(t(`connector.oauth.error.${knownOauthError(route.query.oauth_error)}`))
  void router.replace({ query: { tab: 'connectors' } })
})

async function refresh(row: Row): Promise<void> {
  const fresh = tab.value === 'connectors' ? await connectorActions.refresh(row.id) : await sourceActions.refresh(row.id)
  if (!fresh) return
  await current.value.reload()
  // a refresh that could not read the source still answers 200: the card badge tells, not a success toast
  if (rows.value.find((r) => r.id === row.id)?.sync.status === 'ok') toasts.success(t('source.flash.refreshed'))
}

async function remove(row: Row): Promise<void> {
  const removed = tab.value === 'connectors' ? await connectorActions.remove(row.id) : await sourceActions.remove(row.id)
  if (removed) await current.value.reload()
}
</script>

<template>
  <ListingPage
    :title="t('sidebar.section.customize')"
    :loading="current.loading.value"
    :error="current.data.value ? null : current.error.value"
    :empty="rows.length === 0"
    :no-results="filtered.length === 0"
    skeleton-meta="badges"
    :skeleton-icon="meta.icon"
    tools-when-empty
    @retry="current.retry"
  >
    <template #tabs><Tabs :model-value="tab" :label="t('sidebar.section.customize')" :options="tabs" @update:model-value="setTab" /></template>
    <template v-if="rows.length > 0 || current.loading.value" #tools><ListingSearch v-model="query" :placeholder="t(meta.search)" /></template>
    <template #action>
      <!-- the tab already names the kind: the full "add a calendar" would not fit beside it on a phone -->
      <Button :as="RouterLink" :to="newRoute" :aria-label="t(meta.add)"><Icon name="lucide:plus" class="max-sm:hidden" />{{ t('common.add') }}</Button>
    </template>
    <template #empty>
      <EmptyState :title="t(meta.emptyTitle)" :description="t(meta.emptyHelp)">
        <template #action><Button :as="RouterLink" :to="newRoute">{{ t(meta.add) }}</Button></template>
      </EmptyState>
    </template>

    <ResourceCard v-for="row in filtered" :key="`${tab}-${row.id}`" :title="row.label" :icon="meta.icon" :description="row.host" :to="router.resolve(detailRoute(row)).fullPath">
      <template #actions>
        <CardMenu :title="t('customize.options')">
          <MenuItem @click="refresh(row)"><Icon name="lucide:refresh-cw" class="h-4 w-4 shrink-0" />{{ t(tab === 'connectors' ? 'connector.refresh' : 'source.refresh') }}</MenuItem>
          <MenuItem :as="RouterLink" :to="editRoute(row)"><Icon name="lucide:pencil" class="h-4 w-4 shrink-0" />{{ t('common.edit') }}</MenuItem>
          <MenuSeparator />
          <MenuItem destructive @click="remove(row)"><Icon name="lucide:trash-2" class="h-4 w-4 shrink-0" />{{ t('common.delete') }}</MenuItem>
        </CardMenu>
      </template>
      <template #meta>
        <Badge v-if="row.signedOut" variant="warning">{{ t('connector.status.needs_sign_in') }}</Badge>
        <Badge v-else-if="row.sync.status === 'ok'" variant="success" dot>{{ t(tab === 'connectors' ? 'connector.status.ready' : 'source.up_to_date') }}</Badge>
        <Badge v-else-if="row.sync.status === 'error'" variant="danger">{{ t('source.error') }}</Badge>
        <Badge v-else variant="neutral">{{ t('source.pending') }}</Badge>
        <span v-if="row.sync.status !== 'unknown' && row.sync.item_count != null">{{ t(meta.items, { count: row.sync.item_count }) }}</span>
        <template v-if="row.sync.checked_at">
          <span aria-hidden="true">·</span>
          <span>{{ timeAgo(row.sync.checked_at) }}</span>
        </template>
      </template>
    </ResourceCard>
  </ListingPage>
</template>
