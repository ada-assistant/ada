<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { api, call } from '@/api/client'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import Select from '@/components/ui/Select.vue'
import { guarded } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { withReauth } from '@/lib/reauth'
import { useAdminConfigStore, type ConfigObject } from '@/stores/adminConfig'
import { useToastStore } from '@/stores/toasts'
import ConfigEntries from './ConfigEntries.vue'
import SecretInput from './SecretInput.vue'

type Draft = { type: string; base_url: string; api_key: string; region: string; cache_retention: string }

const { t } = useTrans()
const store = useAdminConfigStore()
const toasts = useToastStore()
const testing = ref<string | null>(null)

onMounted(() => guarded(store.loadProviderTypes))

const known = (type: unknown) => store.providerTypes.find((candidate) => candidate.type === (type ?? 'generic'))
const typeLabel = (type: string) => (type === 'generic' ? t('admin.platforms.type_generic') : (known(type)?.label ?? type))

const toDraft = (entry: ConfigObject): Draft => ({
  type: String(entry.type ?? 'generic'),
  base_url: String(entry.base_url ?? ''),
  api_key: '',
  region: String(entry.region ?? ''),
  cache_retention: String(entry.cache_retention ?? ''),
})
// a provider with a bridge of its own answers at its own address: one is written only to go through a proxy
function toEntry(draft: Draft): ConfigObject {
  const address = known(draft.type)?.accepts_base_url === false ? '' : draft.base_url.trim()
  return {
    ...(draft.type !== 'generic' ? { type: draft.type } : {}),
    ...(address !== '' || draft.type === 'generic' ? { base_url: address } : {}),
    // each belongs to one type: what was picked under another is not carried over
    ...(draft.type === 'openai' && draft.region !== '' ? { region: draft.region } : {}),
    ...(draft.type === 'anthropic' && draft.cache_retention !== '' ? { cache_retention: draft.cache_retention } : {}),
    api_key: draft.api_key,
  }
}
const summary = (entry: ConfigObject) => [entry.type ? typeLabel(String(entry.type)) : null, entry.region ? String(entry.region) : null, entry.base_url ? String(entry.base_url) : null].filter(Boolean).join(' · ')

// the saved provider is what is tested: a change in an open form has to be saved first
async function test(name: string): Promise<void> {
  testing.value = name
  await guarded(async () => {
    const outcome = await withReauth(() => call(api.POST('/api/web/admin/config/platforms/{name}/test', { params: { path: { name } } })))
    if (outcome.ok) toasts.success(t('admin.platforms.test.ok', { name, ms: outcome.duration_ms, models: outcome.models ?? 0 }))
    else toasts.error(outcome.status ? t('admin.platforms.test.refused', { name, status: outcome.status }) : t('admin.platforms.test.unreachable', { name }))
  })
  testing.value = null
}
</script>

<template>
  <ConfigEntries
    section="platforms"
    icon="lucide:server"
    :description="t('admin.platforms.help')"
    :add-label="t('admin.platforms.add')"
    :empty-label="t('admin.platforms.empty')"
    :to-draft="toDraft"
    :to-entry="toEntry"
    :summary="summary"
  >
    <template #row-actions="{ entryName: name }">
      <Button variant="ghost" size="sm" :disabled="testing !== null" @click="test(name)">{{ t('admin.platforms.test.action') }}</Button>
    </template>
    <template #form="{ draft, entryName: name, isNew }">
      <Field :label="t('admin.platforms.type')" :for="`type-${name}`" :help="t('admin.platforms.type_help')">
        <Select :id="`type-${name}`" v-model="draft.type">
          <option v-for="type in store.providerTypes" :key="type.type" :value="type.type">{{ typeLabel(type.type) }}</option>
          <!-- a type this version does not list stays selected rather than silently becoming another -->
          <option v-if="!known(draft.type)" :value="draft.type">{{ draft.type }}</option>
        </Select>
      </Field>
      <Field
        v-if="known(draft.type)?.accepts_base_url !== false"
        :label="t('admin.platforms.base_url')"
        :for="`base_url-${name}`"
        :required="draft.type === 'generic'"
        :help="draft.type === 'generic' ? t('admin.platforms.base_url_help') : t('admin.platforms.base_url_native_help', { address: known(draft.type)?.base_url ?? '' })"
      >
        <Input :id="`base_url-${name}`" v-model="draft.base_url" type="url" :required="draft.type === 'generic'" :placeholder="known(draft.type)?.base_url ?? 'https://api.example.com'" autocomplete="off" />
      </Field>
      <Field v-if="draft.type === 'openai'" :label="t('admin.platforms.region')" :for="`region-${name}`" :help="t('admin.platforms.region_help')">
        <Select :id="`region-${name}`" v-model="draft.region">
          <option value="">{{ t('admin.platforms.region_default') }}</option>
          <option value="EU">{{ t('admin.platforms.region_eu') }}</option>
          <option value="US">{{ t('admin.platforms.region_us') }}</option>
        </Select>
      </Field>
      <Field v-if="draft.type === 'anthropic'" :label="t('admin.platforms.cache_retention')" :for="`cache_retention-${name}`" :help="t('admin.platforms.cache_retention_help')">
        <Select :id="`cache_retention-${name}`" v-model="draft.cache_retention">
          <option value="">{{ t('admin.platforms.cache_retention_short') }}</option>
          <option value="long">{{ t('admin.platforms.cache_retention_long') }}</option>
          <option value="none">{{ t('admin.platforms.cache_retention_none') }}</option>
        </Select>
      </Field>
      <Field :label="t('admin.platforms.api_key')" :for="`api_key-${name}`" :help="t('admin.config.secret_help')">
        <SecretInput :id="`api_key-${name}`" v-model="draft.api_key" :path="isNew ? null : `platforms.${name}.api_key`" />
      </Field>
    </template>
  </ConfigEntries>
</template>
