<script setup lang="ts">
import { ref } from 'vue'
import { api, call } from '@/api/client'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import { guarded } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { withReauth } from '@/lib/reauth'
import type { ConfigObject } from '@/stores/adminConfig'
import { useToastStore } from '@/stores/toasts'
import ConfigEntries from './ConfigEntries.vue'
import SecretInput from './SecretInput.vue'

type Draft = { base_url: string; api_key: string }

const { t } = useTrans()
const toasts = useToastStore()
const testing = ref<string | null>(null)

const toDraft = (entry: ConfigObject): Draft => ({ base_url: String(entry.base_url ?? ''), api_key: '' })
const toEntry = (draft: Draft): ConfigObject => ({ base_url: draft.base_url.trim(), api_key: draft.api_key })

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
    :title="t('admin.tab.platforms')"
    :description="t('admin.platforms.help')"
    :add-label="t('admin.platforms.add')"
    :empty-label="t('admin.platforms.empty')"
    :to-draft="toDraft"
    :to-entry="toEntry"
    :summary="(entry) => String(entry.base_url ?? '')"
  >
    <template #row-actions="{ entryName: name }">
      <Button variant="ghost" size="sm" :disabled="testing !== null" @click="test(name)">{{ t('admin.platforms.test.action') }}</Button>
    </template>
    <template #form="{ draft, entryName: name, isNew }">
      <Field :label="t('admin.platforms.base_url')" :for="`base_url-${name}`" required :help="t('admin.platforms.base_url_help')">
        <Input :id="`base_url-${name}`" v-model="draft.base_url" type="url" required placeholder="https://api.example.com" autocomplete="off" />
      </Field>
      <Field :label="t('admin.platforms.api_key')" :for="`api_key-${name}`" :help="t('admin.config.secret_help')">
        <SecretInput :id="`api_key-${name}`" v-model="draft.api_key" :path="isNew ? null : `platforms.${name}.api_key`" />
      </Field>
    </template>
  </ConfigEntries>
</template>
