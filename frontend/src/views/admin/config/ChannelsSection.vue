<script setup lang="ts">
import { computed, reactive, watchEffect } from 'vue'
import Banner from '@/components/ui/Banner.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Field from '@/components/ui/Field.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Input from '@/components/ui/Input.vue'
import Select from '@/components/ui/Select.vue'
import SwitchField from '@/components/ui/SwitchField.vue'
import { useForm } from '@/composables/useForm'
import { useTrans } from '@/composables/useTrans'
import { asObject, useAdminConfigStore, type ConfigObject } from '@/stores/adminConfig'
import { useToastStore } from '@/stores/toasts'
import SecretInput from './SecretInput.vue'

// what each messaging app is set up with; a list is typed as comma-separated ids
const FIELDS: Record<string, { key: string; kind: 'text' | 'secret' | 'list'; required?: boolean }[]> = {
  mattermost: [
    { key: 'base_url', kind: 'text', required: true },
    { key: 'bot_token', kind: 'secret', required: true },
    { key: 'allowed_channels', kind: 'list' },
  ],
  telegram: [{ key: 'bot_token', kind: 'secret', required: true }],
  slack: [
    { key: 'bot_token', kind: 'secret', required: true },
    { key: 'app_token', kind: 'secret', required: true },
    { key: 'team_id', kind: 'text' },
    { key: 'allowed_channels', kind: 'list' },
  ],
}

type Draft = { enabled: boolean; privacy: string; values: Record<string, string> }

const { t } = useTrans()
const store = useAdminConfigStore()
const toasts = useToastStore()
const form = useForm()

// the apps this version knows, plus any the configuration names that it does not (shown so it can be removed)
const names = computed(() => [...new Set([...(store.config?.report.known_channels ?? []), ...Object.keys(store.section('channels'))])])
const drafts = reactive<Record<string, Draft>>({})

// an app this version does not know has no name of its own: its key stands in
function label(name: string): string {
  const key = `admin.channels.app.${name}`
  const translated = t(key)
  return translated === key ? name : translated
}

watchEffect(() => {
  const stored = store.section('channels')
  for (const name of names.value) {
    const entry = asObject(stored[name])
    drafts[name] = {
      enabled: name in stored,
      privacy: String(entry.privacy ?? 'public'),
      values: Object.fromEntries((FIELDS[name] ?? []).map(({ key, kind }) => [key, kind === 'secret' ? '' : kind === 'list' && Array.isArray(entry[key]) ? entry[key].join(', ') : String(entry[key] ?? '')])),
    }
  }
})

async function save(): Promise<void> {
  const stored = store.section('channels')
  const next: ConfigObject = {}
  for (const name of names.value) {
    const draft = drafts[name]
    if (!draft.enabled) continue
    // a key no field edits is kept as it is stored
    const entry: ConfigObject = { ...asObject(stored[name]), privacy: draft.privacy }
    for (const { key, kind } of FIELDS[name] ?? []) {
      const value = draft.values[key].trim()
      if (kind === 'list') {
        const items = value.split(',').map((item) => item.trim()).filter(Boolean)
        if (items.length > 0) entry[key] = items
        else delete entry[key]
      } else if (kind === 'secret' || value !== '') entry[key] = value
      else delete entry[key]
    }
    next[name] = entry
  }
  if (await form.submit(() => store.save('channels', next))) toasts.success(t('admin.config.flash.saved'))
}
</script>

<template>
  <form class="contents" @submit.prevent="save">
    <p class="max-w-[56ch] text-ui text-ink-secondary text-pretty">{{ t('admin.channels.help') }}</p>
    <Banner v-if="form.formError" tone="danger" icon="lucide:triangle-alert">{{ form.formError }}</Banner>
    <EmptyState v-if="names.length === 0" :title="t('admin.channels.empty')" />

    <FormSection v-for="name in names" :key="name" :title="label(name)">
      <template #aside><SwitchField :id="`enabled-${name}`" v-model="drafts[name].enabled" :aria-label="t('admin.channels.enabled')" /></template>
      <template v-if="drafts[name].enabled">
        <Field v-for="field in FIELDS[name] ?? []" :key="field.key" :label="t(`admin.channels.field.${field.key}`)" :for="`${name}-${field.key}`" :required="field.required && field.kind !== 'secret'" :help="field.kind === 'secret' ? t('admin.config.secret_help') : field.kind === 'list' ? t('admin.channels.list_help') : null">
          <SecretInput v-if="field.kind === 'secret'" :id="`${name}-${field.key}`" v-model="drafts[name].values[field.key]" :path="`channels.${name}.${field.key}`" />
          <Input v-else :id="`${name}-${field.key}`" v-model="drafts[name].values[field.key]" :required="field.required" autocomplete="off" spellcheck="false" />
        </Field>
        <Field :label="t('admin.channels.privacy')" :for="`${name}-privacy`" :help="t('admin.channels.privacy_help')">
          <Select :id="`${name}-privacy`" v-model="drafts[name].privacy">
            <option value="public">{{ t('enum.privacy.public') }}</option>
            <option value="private">{{ t('enum.privacy.private') }}</option>
          </Select>
        </Field>
      </template>
    </FormSection>

    <div v-if="names.length > 0" class="flex justify-end"><Button type="submit" :disabled="form.submitting">{{ t('common.save') }}</Button></div>
  </form>
</template>
