<script setup lang="ts">
import { computed } from 'vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import Select from '@/components/ui/Select.vue'
import SwitchField from '@/components/ui/SwitchField.vue'
import { useTrans } from '@/composables/useTrans'
import { useAdminConfigStore, type ConfigObject } from '@/stores/adminConfig'
import ConfigEntries from './ConfigEntries.vue'

type Draft = { model: string; label: string; description: string; quota_multiplier: string; default: boolean; web: boolean; cli: boolean }

const { t } = useTrans()
const store = useAdminConfigStore()
const models = computed(() => Object.keys(store.section('models')))

function toDraft(entry: ConfigObject): Draft {
  const surfaces = Array.isArray(entry.surfaces) ? entry.surfaces : ['web', 'cli']
  return {
    model: String(entry.model ?? models.value[0] ?? ''),
    label: String(entry.label ?? ''),
    description: String(entry.description ?? ''),
    quota_multiplier: String(entry.quota_multiplier ?? 1),
    default: entry.default === true,
    web: surfaces.includes('web'),
    cli: surfaces.includes('cli'),
  }
}

function toEntry(draft: Draft): ConfigObject {
  const surfaces = [...(draft.web ? ['web'] : []), ...(draft.cli ? ['cli'] : [])]
  if (surfaces.length === 0) throw new Error(t('admin.tiers.no_surface'))
  return {
    model: draft.model,
    label: draft.label.trim(),
    description: draft.description.trim(),
    quota_multiplier: Number(draft.quota_multiplier),
    ...(draft.default ? { default: true } : {}),
    ...(surfaces.length < 2 ? { surfaces } : {}),
  }
}

const summary = (entry: ConfigObject) => [entry.label, entry.model, entry.default === true ? t('admin.tiers.default_badge') : ''].filter(Boolean).join(' · ')
</script>

<template>
  <ConfigEntries
    section="agents"
    icon="lucide:layers"
    sortable
    :title="t('admin.tab.tiers')"
    :description="t('admin.tiers.help')"
    :add-label="t('admin.tiers.add')"
    :empty-label="t('admin.tiers.empty')"
    :to-draft="toDraft"
    :to-entry="toEntry"
    :summary="summary"
  >
    <template #form="{ draft, entryName: name }">
      <div class="field-grid">
        <Field :label="t('admin.tiers.label')" :for="`label-${name}`" required :help="t('admin.tiers.label_help')">
          <Input :id="`label-${name}`" v-model="draft.label" required maxlength="60" />
        </Field>
        <Field :label="t('admin.tiers.model')" :for="`model-${name}`" required>
          <Select :id="`model-${name}`" v-model="draft.model" required>
            <option v-for="model in models" :key="model" :value="model">{{ model }}</option>
          </Select>
        </Field>
      </div>
      <Field :label="t('admin.tiers.description')" :for="`description-${name}`">
        <Input :id="`description-${name}`" v-model="draft.description" maxlength="160" />
      </Field>
      <Field :label="t('admin.tiers.quota_multiplier')" :for="`quota-${name}`" :help="t('admin.tiers.quota_multiplier_help')">
        <Input :id="`quota-${name}`" v-model="draft.quota_multiplier" type="number" min="0" step="0.1" inputmode="decimal" />
      </Field>
      <Field :label="t('admin.tiers.default')" :for="`default-${name}`" inline :help="t('admin.tiers.default_help')">
        <SwitchField :id="`default-${name}`" v-model="draft.default" />
      </Field>
      <Field :label="t('admin.tiers.web')" :for="`web-${name}`" inline>
        <SwitchField :id="`web-${name}`" v-model="draft.web" />
      </Field>
      <Field :label="t('admin.tiers.cli')" :for="`cli-${name}`" inline>
        <SwitchField :id="`cli-${name}`" v-model="draft.cli" />
      </Field>
    </template>
  </ConfigEntries>
</template>
