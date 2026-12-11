<script setup lang="ts">
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ApiError, api, call } from '@/api/client'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Icon from '@/components/ui/Icon.vue'
import Select from '@/components/ui/Select.vue'
import SwitchField from '@/components/ui/SwitchField.vue'
import InlineEdit from '@/components/ui/InlineEdit.vue'
import ItemList from '@/components/ui/ItemList.vue'
import ItemRow from '@/components/ui/ItemRow.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import { confirm } from '@/composables/useConfirm'
import { guarded, useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { formatDate } from '@/lib/dates'
import { timeAgo } from '@/lib/timeAgo'
import { useToastStore } from '@/stores/toasts'

type Device = { id?: number | null; name: string; platform: string; last_seen_at?: string | null; revoked_at?: string | null; trust: string; allow_public_tiers: boolean }
type Settings = { trust: 'read_only' | 'always_ask' | null; allow_public_tiers: boolean | null }

const { t, locale } = useTrans()
const toasts = useToastStore()
const { data, loading, reload } = useRequest(() => call(api.GET('/api/web/devices')))
const router = useRouter()
const route = useRoute()
const editing = ref<number | null>(null)
const configuring = ref<number | null>(null)
const draft = ref('')
const fmt = (iso: string) => formatDate(iso, locale.value, { dateStyle: 'long' })
const path = (id: number) => ({ params: { path: { id: String(id) } } })

const icon = (device: Device) => (device.platform.toLowerCase().startsWith('linux') ? 'lucide:server' : 'lucide:laptop')
const meta = (device: Device) =>
  [
    device.platform,
    device.last_seen_at ? t('profile.device.last_active', { when: timeAgo(device.last_seen_at) }) : '',
    device.revoked_at ? t('profile.device.revoked_at', { date: fmt(device.revoked_at) }) : '',
  ]
    .filter(Boolean)
    .join(' · ')

function startRename(device: Device): void {
  editing.value = device.id as number
  draft.value = device.name
}

async function rename(id: number): Promise<void> {
  const name = draft.value.trim()
  if (!name) return
  if (await guarded(() => call(api.PATCH('/api/web/devices/{id}', { ...path(id), body: { name } })))) {
    editing.value = null
    toasts.success(t('profile.device.flash.renamed'))
    await reload()
  }
}

// widening what a device may do needs a recent login: bounce to the form once, then straight back here
async function saveSettings(id: number, body: Settings): Promise<void> {
  try {
    await call(api.PATCH('/api/web/devices/{id}/settings', { ...path(id), body }))
  } catch (e) {
    if (!(e instanceof ApiError)) throw e
    if (e.status === 403 && e.code === 'reauth_required') {
      await router.push({ name: 'login', query: { reauth: '1', redirect: route.fullPath.split('#')[0] + '#devices' } })
      return
    }
    toasts.error(e.message)
    await reload()
    return
  }
  toasts.success(t('profile.device.flash.saved'))
  await reload()
}

async function revoke(id: number): Promise<void> {
  if (!(await confirm(t('profile.device.revoke_confirm')))) return
  if (await guarded(() => call(api.POST('/api/web/devices/{id}/revoke', path(id))))) {
    toasts.success(t('profile.device.flash.revoked'))
    await reload()
  }
}

async function remove(id: number): Promise<void> {
  if (!(await confirm(t('profile.device.delete_confirm')))) return
  if (await guarded(() => call(api.DELETE('/api/web/devices/{id}', path(id))))) {
    toasts.success(t('profile.device.flash.deleted'))
    await reload()
  }
}
</script>

<template>
  <FormSection id="devices" :title="t('profile.section.devices')" :description="t('profile.devices.help')">
    <RowListSkeleton v-if="loading" :count="2" :actions="2" />
    <EmptyState v-else-if="data?.devices.length === 0" :title="t('profile.device.empty')" />
    <ItemList v-else-if="data">
      <template v-for="device in data.devices" :key="device.id ?? 0">
        <li v-if="editing === device.id" class="px-4 py-2.5">
          <InlineEdit v-model="draft" :label="t('profile.device.name_field')" @save="rename(device.id as number)" @cancel="editing = null" />
        </li>
        <ItemRow v-else :icon="icon(device)" :title="device.name" :meta="meta(device)" :muted="!!device.revoked_at">
          <template #actions>
            <template v-if="device.revoked_at">
              <Button variant="ghost" size="icon" :aria-label="t('common.delete')" @click="remove(device.id as number)"><Icon name="lucide:trash-2" class="h-4 w-4" /></Button>
            </template>
            <template v-else>
              <Button variant="ghost" size="icon" :aria-label="t('profile.device.settings')" :aria-expanded="configuring === device.id" @click="configuring = configuring === device.id ? null : (device.id as number)"><Icon name="lucide:sliders-horizontal" class="h-4 w-4" /></Button>
              <Button variant="ghost" size="icon" :aria-label="t('common.rename')" @click="startRename(device)"><Icon name="lucide:pencil" class="h-4 w-4" /></Button>
              <Button variant="ghost" size="sm" @click="revoke(device.id as number)"><Icon name="lucide:shield-off" class="h-3.5 w-3.5" />{{ t('profile.device.revoke') }}</Button>
            </template>
          </template>
        </ItemRow>
        <li v-if="configuring === device.id && !device.revoked_at" class="grid gap-4 px-4 py-3" :data-testid="`device-settings-${device.id}`">
          <div class="field-row">
            <label :for="`trust-${device.id}`" class="text-sm font-medium text-ink">{{ t('profile.device.trust_label') }}</label>
            <Select :id="`trust-${device.id}`" compact :model-value="device.trust" @update:model-value="saveSettings(device.id as number, { trust: $event as 'read_only' | 'always_ask', allow_public_tiers: null })">
              <option value="read_only">{{ t('profile.device.trust.read_only') }}</option>
              <option value="always_ask">{{ t('profile.device.trust.always_ask') }}</option>
            </Select>
            <p class="text-caption text-ink-secondary">{{ t('profile.device.trust_help') }}</p>
          </div>
          <div class="flex items-start justify-between gap-4">
            <div>
              <label :for="`public-${device.id}`" class="text-sm font-medium text-ink">{{ t('profile.device.public_tiers') }}</label>
              <p class="text-caption text-ink-secondary">{{ t('profile.device.public_tiers_help') }}</p>
            </div>
            <SwitchField :id="`public-${device.id}`" :model-value="device.allow_public_tiers" @update:model-value="saveSettings(device.id as number, { trust: null, allow_public_tiers: $event })" />
          </div>
        </li>
      </template>
    </ItemList>
  </FormSection>
</template>
