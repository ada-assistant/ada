<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, call } from '@/api/client'
import type { components } from '@/api/schema'
import ListingPage from '@/components/layout/ListingPage.vue'
import Button from '@/components/ui/Button.vue'
import CardMenu from '@/components/ui/CardMenu.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Icon from '@/components/ui/Icon.vue'
import ItemRow from '@/components/ui/ItemRow.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import Tabs from '@/components/ui/Tabs.vue'
import { useMercure } from '@/composables/useMercure'
import { guarded, useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { keepScroll } from '@/lib/pageScroll'
import { safeRedirect } from '@/lib/redirect'
import { timeAgo } from '@/lib/timeAgo'
import { useInboxStore } from '@/stores/inbox'

type Notification = components['schemas']['NotificationResource']

const ICONS: Record<string, string> = {
  task_result: 'lucide:calendar-check',
  task_failure: 'lucide:triangle-alert',
  agent_notice: 'lucide:bell',
  system: 'lucide:shield-check',
  security: 'lucide:shield-alert',
}

const { t } = useTrans()
const router = useRouter()
const route = useRoute()
const inbox = useInboxStore()
const { subscribe } = useMercure()

// the unread ones by default; the choice rides in the URL so a way back keeps it
const filter = computed<'all' | 'unread'>({
  get: () => (route.query.filter === 'all' ? 'all' : 'unread'),
  set: (value) => {
    keepScroll()
    void router.replace({ query: value === 'all' ? { filter: 'all' } : {} })
  },
})
const filters = computed(() => [
  { value: 'unread' as const, label: t('inbox.filter.unread') },
  { value: 'all' as const, label: t('inbox.filter.all') },
])
const rows = ref<Notification[]>([])
const hasMore = ref(false)
const loadingMore = ref(false)

const page = (before?: number) => call(api.GET('/api/web/notifications', { params: { query: { ...(filter.value === 'unread' ? { unread: true } : {}), ...(before ? { before } : {}) } } }))
const { data, loading, error, reload, retry } = useRequest(() => page())

watch(data, (first) => {
  if (!first) return
  rows.value = first.notifications
  hasMore.value = first.has_more
  inbox.set(first.unread)
})
watch(filter, () => void retry())

// a notification that arrives, or one read from another tab, lands without a refresh
let unsubscribe = () => {}
onMounted(() => {
  unsubscribe = subscribe((event) => {
    if (event.type === 'notification') void reload()
  })
})
onBeforeUnmount(() => unsubscribe())

async function loadMore(): Promise<void> {
  const last = rows.value.at(-1)
  if (!last || loadingMore.value) return
  loadingMore.value = true
  await guarded(async () => {
    const next = await page(last.id)
    rows.value = [...rows.value, ...next.notifications]
    hasMore.value = next.has_more
  })
  loadingMore.value = false
}

// optimistic: the row and the counter move at once, and come back if the server refuses
async function markRead(notification: Notification): Promise<void> {
  if (notification.read) return
  notification.read = true
  inbox.set(inbox.unread - 1)
  const ok = await guarded(() => call(api.POST('/api/web/notifications/{id}/read', { params: { path: { id: String(notification.id) } } })))
  if (ok) return
  notification.read = false
  inbox.set(inbox.unread + 1)
}

function open(notification: Notification): void {
  void markRead(notification)
  // the path is the server's, but the title beside it is the model's: only an in-app path is followed
  const target = safeRedirect(notification.url)
  if (target) void router.push(target)
}

async function readAll(): Promise<void> {
  if (!(await guarded(() => call(api.POST('/api/web/notifications/read-all'))))) return
  rows.value.forEach((row) => (row.read = true))
  inbox.set(0)
}

async function remove(notification: Notification): Promise<void> {
  if (!(await guarded(() => call(api.DELETE('/api/web/notifications/{id}', { params: { path: { id: String(notification.id) } } }))))) return
  rows.value = rows.value.filter((row) => row.id !== notification.id)
  if (!notification.read) inbox.set(inbox.unread - 1)
}
</script>

<template>
  <ListingPage
    list
    tools-when-empty
    :title="t('inbox.heading')"
    :loading="loading"
    :error="data ? null : error"
    :empty="rows.length === 0"
    @retry="retry"
  >
    <template #tabs><Tabs v-model="filter" :label="t('common.filter')" :options="filters" /></template>
    <template v-if="inbox.unread > 0" #action>
      <Button variant="secondary" @click="readAll"><Icon name="lucide:check-check" />{{ t('inbox.read_all') }}</Button>
    </template>
    <template #empty>
      <EmptyState icon="lucide:inbox" :title="t(filter === 'unread' ? 'inbox.empty.unread' : 'inbox.empty.title')" :description="filter === 'unread' ? null : t('inbox.empty.help')" />
    </template>

    <ItemRow
      v-for="notification in rows"
      :key="notification.id"
      as="button"
      type="button"
      class="text-left"
      :icon="ICONS[notification.kind] ?? 'lucide:bell'"
      :title="notification.title"
      :muted="notification.read"
      :data-unread="!notification.read || undefined"
      @click="open(notification)"
    >
      <template #meta>
        <time :datetime="notification.created_at">{{ timeAgo(notification.created_at) }}</time>
        <template v-if="notification.body"> · {{ notification.body }}</template>
      </template>
      <template #actions>
        <span v-if="!notification.read" class="mr-1 h-1.5 w-1.5 shrink-0 rounded-full bg-brand" :aria-label="t('inbox.unread')" role="img" />
        <CardMenu :title="t('inbox.options')" class="mr-0 mt-0">
          <MenuItem v-if="!notification.read" @click="markRead(notification)"><Icon name="lucide:check" class="h-4 w-4 shrink-0" />{{ t('inbox.mark_read') }}</MenuItem>
          <MenuItem destructive @click="remove(notification)"><Icon name="lucide:trash-2" class="h-4 w-4 shrink-0" />{{ t('common.delete') }}</MenuItem>
        </CardMenu>
      </template>
    </ItemRow>
    <li v-if="hasMore" class="flex justify-center p-2">
      <Button variant="ghost" size="sm" :disabled="loadingMore" @click="loadMore">{{ t('inbox.load_more') }}</Button>
    </li>
  </ListingPage>
</template>
