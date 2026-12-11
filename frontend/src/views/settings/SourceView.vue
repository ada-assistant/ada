<script setup lang="ts">
import { computed, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, call } from '@/api/client'
import type { components } from '@/api/schema'
import DetailMenu from '@/components/layout/DetailMenu.vue'
import DetailPage from '@/components/layout/DetailPage.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import ItemList from '@/components/ui/ItemList.vue'
import ItemRow from '@/components/ui/ItemRow.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import MenuSeparator from '@/components/ui/menu/MenuSeparator.vue'
import PanelLinks from '@/components/ui/PanelLinks.vue'
import PanelSection from '@/components/ui/PanelSection.vue'
import SectionHeading from '@/components/ui/SectionHeading.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import SkeletonText from '@/components/ui/SkeletonText.vue'
import StatList from '@/components/ui/StatList.vue'
import { useRequest } from '@/composables/useRequest'
import { useSourceActions } from '@/composables/useSourceActions'
import { useTrans } from '@/composables/useTrans'
import { relativeInSentence, syncReason } from '@/lib/sourceSync'
import { timeAgo } from '@/lib/timeAgo'
import { feedHost } from '@/lib/url'

type Detail = { kind: 'calendar'; data: components['schemas']['CalendarDetailResource'] } | { kind: 'feed'; data: components['schemas']['FeedDetailResource'] }

const { t, locale } = useTrans()
const route = useRoute()
const router = useRouter()
const kind = computed<'calendar' | 'feed'>(() => (route.name === 'feed' ? 'feed' : 'calendar'))
const id = computed(() => String(route.params.id))
const path = computed(() => ({ params: { path: { id: id.value } } }))
const refreshing = ref(false)

const { data, loading, error, retry } = useRequest<Detail>(async () =>
  kind.value === 'feed' ? { kind: 'feed', data: await call(api.GET('/api/web/feeds/{id}', path.value)) } : { kind: 'calendar', data: await call(api.GET('/api/web/calendars/{id}', path.value)) },
)

const source = computed(() => {
  const d = data.value
  if (!d) return null
  const isFeed = d.kind === 'feed'
  const resource = isFeed ? d.data.feed : d.data.calendar
  return {
    label: resource.label,
    sync: resource.sync,
    createdAt: resource.created_at,
    usedBy: d.data.used_by,
    host: isFeed ? feedHost(d.data.feed.url) : (d.data.calendar.url_host ?? ''),
    url: isFeed ? d.data.feed.url : null,
    urlTail: isFeed ? null : (d.data.url_tail ?? null),
    count: isFeed ? d.data.entries.length : d.data.events.length,
    upcoming: isFeed ? (resource.sync.item_count ?? 0) : d.data.upcoming_count,
  }
})
const failed = computed(() => source.value?.sync.status === 'error')

const rows = computed(() => {
  const d = data.value
  if (!d) return []
  if (d.kind === 'feed') return d.data.entries.slice(0, 5).map((e) => ({ title: e.title, meta: e.published ? timeAgo(e.published) : '' }))
  return d.data.events.map((e) => ({ title: e.title, meta: eventRange(e) }))
})

function eventRange(e: components['schemas']['CalendarEventResource']): string {
  if (!e.start) return ''
  const day = new Date(e.start).toLocaleDateString(locale.value, { weekday: 'short', day: 'numeric', month: 'short' })
  if (e.all_day) return `${day} · ${t('source.all_day')}`
  const time = (iso: string) => new Date(iso).toLocaleTimeString(locale.value, { hour: '2-digit', minute: '2-digit' })
  return e.end ? `${day} · ${time(e.start)} – ${time(e.end)}` : `${day} · ${time(e.start)}`
}

const actions = useSourceActions(() => kind.value)

async function refresh(): Promise<void> {
  refreshing.value = true
  try {
    // the refresh answers with the same detail as the GET, read live
    const fresh = await actions.refresh(id.value)
    if (fresh) data.value = 'feed' in fresh ? { kind: 'feed', data: fresh } : { kind: 'calendar', data: fresh }
  } finally {
    refreshing.value = false
  }
}

async function remove(): Promise<void> {
  if (await actions.remove(id.value)) await router.push({ name: 'customize', query: { tab: kind.value === 'feed' ? 'feeds' : 'calendars' } })
}

const usedByLinks = computed(() =>
  (source.value?.usedBy ?? []).map((task) => ({ key: task.id, to: { name: 'scheduled-task', params: { id: task.id } }, icon: 'lucide:calendar-clock', label: task.title, meta: task.schedule_label })),
)

const editTo = computed(() => ({ name: `${kind.value}-edit`, params: { id: id.value } }))
</script>

<template>
  <DetailPage
    :parent-label="t('sidebar.section.customize')"
    :parent-to="{ name: 'customize', query: { tab: kind === 'feed' ? 'feeds' : 'calendars' } }"
    :edit-to="editTo"
    :title="source?.label ?? null"
    :description="source?.host"
    :icon="kind === 'feed' ? 'lucide:rss' : 'lucide:calendar'"
    :loading="loading"
    :error="error"
    @retry="retry"
  >
    <template #menu>
      <DetailMenu :title="t('customize.options')">
        <MenuItem @click="refresh"><Icon name="lucide:refresh-cw" class="h-4 w-4 shrink-0" />{{ t('source.refresh') }}</MenuItem>
        <MenuSeparator />
        <MenuItem destructive @click="remove"><Icon name="lucide:trash-2" class="h-4 w-4 shrink-0" />{{ t('common.delete') }}</MenuItem>
      </DetailMenu>
    </template>

    <template #bar>
      <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-secondary">
        <template v-if="source">
          <Badge v-if="failed" variant="danger"><Icon name="lucide:triangle-alert" class="h-3 w-3" />{{ t('source.unreachable') }}</Badge>
          <Badge v-else-if="source.sync.status === 'ok'" variant="success" dot>{{ t('source.up_to_date') }}</Badge>
          <Badge v-else variant="neutral">{{ t('source.pending') }}</Badge>
          <span v-if="failed">{{ t('source.last_try', { relative: relativeInSentence(source.sync.checked_at), reason: syncReason(source.sync.error) }) }}</span>
          <span v-else-if="source.sync.checked_at">{{ t('source.synced', { relative: relativeInSentence(source.sync.checked_at) }) }}</span>
        </template>
      </div>
      <Button v-if="failed" :as="RouterLink" :to="editTo"><Icon name="lucide:link" />{{ t('source.replace_link') }}</Button>
      <Button v-else variant="secondary" :disabled="refreshing" @click="refresh"><Icon name="lucide:refresh-cw" :class="refreshing && 'animate-spin'" />{{ t('source.refresh') }}</Button>
    </template>

    <template #loading-bar>
      <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-secondary">
        <Skeleton class="h-5 w-24 rounded-md" />
        <SkeletonText class="text-sm" width="w-32" />
      </div>
      <Button variant="secondary" disabled><Icon name="lucide:refresh-cw" />{{ t('source.refresh') }}</Button>
    </template>

    <template #loading-main>
      <div>
        <div class="mb-2 flex items-baseline justify-between px-1">
          <SectionHeading as="h2">{{ t('source.what_ada_sees') }}</SectionHeading>
          <SkeletonText class="text-xs" width="w-20" />
        </div>
        <RowListSkeleton :count="5" :icon="false" />
      </div>
    </template>

    <template #loading-aside>
      <PanelSection :label="t(kind === 'feed' ? 'source.link_feed' : 'source.link_calendar')" :action-label="t('common.edit')" :action-to="editTo" loading />
      <!-- static text: nothing to wait for -->
      <PanelSection :label="t('source.access')">
        <p class="font-medium text-ink">{{ t('source.read_only') }}</p>
        <p class="mt-1 text-caption text-ink-secondary">{{ t(kind === 'feed' ? 'source.read_only_help_feed' : 'source.read_only_help_calendar') }}</p>
      </PanelSection>
      <StatList :items="[{ label: t('source.added_on'), value: null }, { label: t(kind === 'feed' ? 'source.entries_read' : 'source.upcoming_events'), value: null }]" />
    </template>

    <template #main>
      <div v-if="source">
        <div class="mb-2 flex items-baseline justify-between px-1">
          <SectionHeading as="h2">{{ t('source.what_ada_sees') }}</SectionHeading>
          <span v-if="!failed" class="text-xs text-ink-secondary">{{ t(kind === 'calendar' ? 'source.this_week' : 'source.latest_entries', { count: source.count }) }}</span>
        </div>
        <p v-if="failed" class="rounded-xl bg-field p-4 text-body-sm leading-relaxed text-ink-secondary ring-1 ring-line">{{ t(kind === 'feed' ? 'source.unreachable_feed' : 'source.unreachable_calendar') }}</p>
        <div v-else-if="rows.length === 0" class="rounded-xl px-4 py-6 text-center text-sm text-ink-secondary ring-1 ring-line">{{ t(kind === 'feed' ? 'source.no_entries' : 'source.no_events') }}</div>
        <ItemList v-else>
          <ItemRow v-for="(row, index) in rows" :key="index" :title="row.title" :meta="row.meta" />
        </ItemList>
      </div>
    </template>

    <template #aside>
      <template v-if="source">
        <PanelSection :label="t(kind === 'feed' ? 'source.link_feed' : 'source.link_calendar')" :action-label="t('common.edit')" :action-to="editTo">
          <code v-if="source.url" class="block break-all font-mono text-caption">{{ source.url }}</code>
          <template v-else>
            <code v-if="source.urlTail" class="block break-all font-mono text-caption">{{ source.urlTail }}</code>
            <p :class="['text-caption text-ink-secondary', source.urlTail && 'mt-1']">{{ t('source.secret_hint') }}</p>
          </template>
        </PanelSection>
        <PanelSection v-if="source.usedBy.length > 0" :label="t('source.used_by')">
          <p class="mb-1.5 text-caption text-ink-secondary">{{ t('source.used_by_help') }}</p>
          <PanelLinks :links="usedByLinks" />
        </PanelSection>
        <PanelSection :label="t('source.access')">
          <p class="font-medium text-ink">{{ t('source.read_only') }}</p>
          <p class="mt-1 text-caption text-ink-secondary">{{ t(kind === 'feed' ? 'source.read_only_help_feed' : 'source.read_only_help_calendar') }}</p>
        </PanelSection>
        <StatList
          :items="[
            { label: t('source.added_on'), value: new Date(source.createdAt).toLocaleDateString(locale, { dateStyle: 'medium' }) },
            { label: t(kind === 'feed' ? 'source.entries_read' : 'source.upcoming_events'), value: failed ? '—' : source.upcoming },
          ]"
        />
      </template>
    </template>
  </DetailPage>
</template>
