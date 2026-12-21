<script setup lang="ts">
import { computed } from 'vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import Select from '@/components/ui/Select.vue'
import SwitchField from '@/components/ui/SwitchField.vue'
import Textarea from '@/components/ui/Textarea.vue'
import { useTrans } from '@/composables/useTrans'
import { asObject, parseJsonObject, toJson, useAdminConfigStore, type ConfigObject } from '@/stores/adminConfig'
import ConfigEntries from './ConfigEntries.vue'

// the keys a form field edits; every other key of a model (reasoning modes, exclusions, quotas…) stays in "more"
type Draft = { platform: string; model: string; privacy: string; profile: string; output: string; vision: boolean; options: string; more: string }
const FIELDS = ['platform', 'model', 'privacy', 'profile', 'modalities', 'options']
const EXAMPLES = { options: '{"temperature": 0.3}', more: '{"reasoning": {"off": {"label": "Off", "options": {}}}}' }

const { t } = useTrans()
const store = useAdminConfigStore()
const platforms = computed(() => Object.keys(store.section('platforms')))

function toDraft(entry: ConfigObject): Draft {
  const modalities = asObject(entry.modalities)
  const outputs = Array.isArray(modalities.output) ? modalities.output : []
  return {
    platform: String(entry.platform ?? platforms.value[0] ?? ''),
    model: String(entry.model ?? ''),
    privacy: String(entry.privacy ?? 'public'),
    profile: String(entry.profile ?? 'standard'),
    output: String(outputs[0] ?? 'text'),
    vision: Array.isArray(modalities.input) && modalities.input.includes('image'),
    options: toJson(entry.options),
    more: toJson(Object.fromEntries(Object.entries(entry).filter(([key]) => !FIELDS.includes(key)))),
  }
}

function toEntry(draft: Draft): ConfigObject {
  const options = parseJsonObject(draft.options, t('admin.config.invalid_json', { field: t('admin.models.options') }))
  const more = parseJsonObject(draft.more, t('admin.config.invalid_json', { field: t('admin.models.more') }))
  const modalities = { ...(draft.vision ? { input: ['text', 'image'] } : {}), ...(draft.output !== 'text' ? { output: [draft.output] } : {}) }
  return {
    platform: draft.platform,
    model: draft.model.trim(),
    privacy: draft.privacy,
    ...(draft.profile !== 'standard' ? { profile: draft.profile } : {}),
    ...(Object.keys(modalities).length > 0 ? { modalities } : {}),
    ...(Object.keys(options).length > 0 ? { options } : {}),
    ...more,
  }
}

const summary = (entry: ConfigObject) => [entry.platform, entry.model, t(`enum.privacy.${entry.privacy === 'private' ? 'private' : 'public'}`)].join(' · ')
</script>

<template>
  <ConfigEntries
    section="models"
    icon="lucide:cpu"
    :title="t('admin.tab.models')"
    :description="t('admin.models.help')"
    :add-label="t('admin.models.add')"
    :empty-label="t('admin.models.empty')"
    :to-draft="toDraft"
    :to-entry="toEntry"
    :summary="summary"
  >
    <template #form="{ draft, entryName: name }">
      <div class="field-grid">
        <Field :label="t('admin.models.platform')" :for="`platform-${name}`" required>
          <Select :id="`platform-${name}`" v-model="draft.platform" required>
            <option v-for="platform in platforms" :key="platform" :value="platform">{{ platform }}</option>
          </Select>
        </Field>
        <Field :label="t('admin.models.model')" :for="`model-${name}`" required :help="t('admin.models.model_help')">
          <Input :id="`model-${name}`" v-model="draft.model" required autocomplete="off" spellcheck="false" />
        </Field>
      </div>
      <div class="field-grid">
        <Field :label="t('admin.models.privacy')" :for="`privacy-${name}`" :help="t('admin.models.privacy_help')">
          <Select :id="`privacy-${name}`" v-model="draft.privacy">
            <option value="public">{{ t('enum.privacy.public') }}</option>
            <option value="private">{{ t('enum.privacy.private') }}</option>
          </Select>
        </Field>
        <Field :label="t('admin.models.output')" :for="`output-${name}`" :help="t('admin.models.output_help')">
          <Select :id="`output-${name}`" v-model="draft.output">
            <option v-for="output in ['text', 'image', 'audio', 'video']" :key="output" :value="output">{{ t(`admin.models.output_kind.${output}`) }}</option>
          </Select>
        </Field>
      </div>
      <Field :label="t('admin.models.profile')" :for="`profile-${name}`" :help="t('admin.models.profile_help')">
        <Select :id="`profile-${name}`" v-model="draft.profile">
          <option value="standard">{{ t('admin.models.profile_kind.standard') }}</option>
          <option value="small">{{ t('admin.models.profile_kind.small') }}</option>
        </Select>
      </Field>
      <Field :label="t('admin.models.vision')" :for="`vision-${name}`" inline :help="t('admin.models.vision_help')">
        <SwitchField :id="`vision-${name}`" v-model="draft.vision" />
      </Field>
      <Field :label="t('admin.models.options')" :for="`options-${name}`" :help="t('admin.models.options_help')">
        <Textarea :id="`options-${name}`" v-model="draft.options" rows="3" class="font-mono" spellcheck="false" :placeholder="EXAMPLES.options" />
      </Field>
      <Field :label="t('admin.models.more')" :for="`more-${name}`" :help="t('admin.models.more_help')">
        <Textarea :id="`more-${name}`" v-model="draft.more" rows="4" class="font-mono" spellcheck="false" :placeholder="EXAMPLES.more" />
      </Field>
    </template>
  </ConfigEntries>
</template>
