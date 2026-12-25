<script setup lang="ts">
import { computed } from 'vue'
import { ApiError, api, call } from '@/api/client'
import type { components } from '@/api/schema'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import ItemList from '@/components/ui/ItemList.vue'
import ItemRow from '@/components/ui/ItemRow.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import { confirm } from '@/composables/useConfirm'
import { useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { ReauthCancelled, withReauth } from '@/lib/reauth'
import { timeAgo } from '@/lib/timeAgo'
import { useToastStore } from '@/stores/toasts'

type WebSession = components['schemas']['WebSessionResource']

const { t } = useTrans()
const toasts = useToastStore()
const { data, loading, reload } = useRequest(() => call(api.GET('/api/web/me/sessions')))
const others = computed(() => (data.value?.sessions ?? []).some((session) => !session.current))

const title = (session: WebSession) => [session.browser, session.os].filter(Boolean).join(' · ') || t('profile.sessions.unknown')
const icon = (session: WebSession) => (session.os === 'iPhone' || session.os === 'Android' ? 'lucide:smartphone' : session.os === 'iPad' ? 'lucide:tablet' : 'lucide:monitor')
const meta = (session: WebSession) => [t(`profile.sessions.method.${session.method}`), session.ip, session.current ? '' : t('profile.device.last_active', { when: timeAgo(session.last_seen_at) })].filter(Boolean).join(' · ')

// closing a session needs a recent sign-in: confirmed in a dialog, then the action runs again
async function fresh(action: () => Promise<unknown>, done: string): Promise<void> {
  try {
    await withReauth(action)
  } catch (e) {
    if (e instanceof ReauthCancelled) return
    if (!(e instanceof ApiError)) throw e
    toasts.error(e.message)
    return
  }
  toasts.success(done)
  await reload()
}

async function close(session: WebSession): Promise<void> {
  if (!(await confirm(t('profile.sessions.close_confirm'), { label: t('profile.sessions.close') }))) return
  await fresh(() => call(api.DELETE('/api/web/me/sessions/{id}', { params: { path: { id: String(session.id) } } })), t('profile.sessions.flash.closed'))
}

async function closeOthers(): Promise<void> {
  if (!(await confirm(t('profile.sessions.close_others_confirm'), { label: t('profile.sessions.close_others') }))) return
  await fresh(() => call(api.POST('/api/web/me/sessions/revoke-others')), t('profile.sessions.flash.others_closed'))
}
</script>

<template>
  <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 pt-4 shadow-[0_-1px_0_var(--color-line)]">
    <div class="min-w-0 flex-1 basis-56">
      <p class="text-sm font-medium text-ink">{{ t('profile.sessions.title') }}</p>
      <p class="text-caption text-ink-secondary">{{ t('profile.sessions.help') }}</p>
    </div>
    <Button v-if="others" variant="secondary" @click="closeOthers">{{ t('profile.sessions.close_others') }}</Button>
  </div>

  <RowListSkeleton v-if="loading" :count="1" :actions="1" />
  <ItemList v-else-if="data && data.sessions.length > 0" data-sessions>
    <ItemRow v-for="session in data.sessions" :key="session.id" :icon="icon(session)" :title="title(session)">
      <template #meta>
        <Badge v-if="session.current" variant="brand" class="mr-1.5">{{ t('profile.sessions.current') }}</Badge>{{ meta(session) }}
      </template>
      <template v-if="!session.current" #actions>
        <Button variant="ghost" size="sm" @click="close(session)">{{ t('profile.sessions.close') }}</Button>
      </template>
    </ItemRow>
  </ItemList>
</template>
