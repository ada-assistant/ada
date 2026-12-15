<script setup lang="ts">
import { ApiError, api, call } from '@/api/client'
import type { components } from '@/api/schema'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import FormSection from '@/components/ui/FormSection.vue'
import ItemList from '@/components/ui/ItemList.vue'
import ItemRow from '@/components/ui/ItemRow.vue'
import SwitchField from '@/components/ui/SwitchField.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import { confirm } from '@/composables/useConfirm'
import { useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { appName } from '@/lib/conversationSurface'
import { formatDate } from '@/lib/dates'
import { useToastStore } from '@/stores/toasts'

type Account = components['schemas']['ChannelAccountResource']

const { t, locale } = useTrans()
const toasts = useToastStore()
const { data, loading, reload } = useRequest(() => call(api.GET('/api/web/channels/accounts')))

const title = (account: Account) => [appName(account.channel), account.display_name].filter(Boolean).join(' · ')

async function setNotifications(account: Account, notifications: boolean): Promise<void> {
  try {
    await call(api.PATCH('/api/web/channels/accounts/{id}', { params: { path: { id: String(account.id) } }, body: { notifications } }))
  } catch (e) {
    if (!(e instanceof ApiError)) throw e
    toasts.error(e.message)
  }
  await reload()
}

async function unlink(account: Account): Promise<void> {
  if (!(await confirm(t('profile.channels.unlink_confirm', { app: appName(account.channel) }), { label: t('profile.channels.unlink') }))) return
  try {
    await call(api.DELETE('/api/web/channels/accounts/{id}', { params: { path: { id: String(account.id) } } }))
  } catch (e) {
    if (!(e instanceof ApiError)) throw e
    toasts.error(e.message)
    return
  }
  toasts.success(t('profile.channels.flash.unlinked'))
  await reload()
}
</script>

<template>
  <FormSection id="channels" :title="t('profile.section.channels')" :description="t('profile.channels.help')">
    <RowListSkeleton v-if="loading" :count="1" :actions="1" />
    <EmptyState v-else-if="data?.items.length === 0" :title="t('profile.channels.empty')" />
    <ItemList v-else-if="data" data-channel-accounts>
      <ItemRow v-for="account in data.items" :key="account.id" icon="lucide:messages-square" :title="title(account)">
        <template #meta>
          <Badge v-if="!account.active" class="mr-1.5">{{ t('profile.channels.inactive') }}</Badge>{{ t('profile.channels.linked_at', { date: formatDate(account.linked_at, locale) }) }}
        </template>
        <template #actions>
          <label :for="`channel-notifications-${account.id}`" class="text-caption text-ink-secondary">{{ t('profile.channels.notifications') }}</label>
          <SwitchField :id="`channel-notifications-${account.id}`" class="mr-2" :model-value="account.notifications" :disabled="!account.active" @update:model-value="setNotifications(account, $event)" />
          <Button variant="ghost" size="sm" @click="unlink(account)">{{ t('profile.channels.unlink') }}</Button>
        </template>
      </ItemRow>
    </ItemList>
  </FormSection>
</template>
