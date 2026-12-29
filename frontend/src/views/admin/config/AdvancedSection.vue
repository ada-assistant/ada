<script setup lang="ts">
import { computed, reactive, ref, watchEffect } from 'vue'
import Banner from '@/components/ui/Banner.vue'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Input from '@/components/ui/Input.vue'
import Select from '@/components/ui/Select.vue'
import SwitchField from '@/components/ui/SwitchField.vue'
import Textarea from '@/components/ui/Textarea.vue'
import { useForm } from '@/composables/useForm'
import { useTrans } from '@/composables/useTrans'
import { asObject, parseJsonObject, toJson, useAdminConfigStore, type ConfigObject } from '@/stores/adminConfig'
import { useToastStore } from '@/stores/toasts'

// a number of "advanced", by its path: what it defaults to, its bounds, and whether a line of help explains it
type NumberField = { path: string; default: number; min?: number; max?: number; step?: string; help?: boolean }
const n = (path: string, value: number, more: Omit<NumberField, 'path' | 'default'> = {}): NumberField => ({ path, default: value, ...more })

const GROUPS: Array<{ id: string; fields: NumberField[] }> = [
  {
    id: 'limits',
    fields: [
      n('max_tool_calls', 20, { min: 1, help: true }),
      n('max_output_tokens', 8192, { min: 1 }),
      n('context_budget_tokens', 128000, { help: true }),
      n('context_keep_tool_results', 3),
      n('http_timeout', 90, { min: 1 }),
      n('streaming_flush_interval', 0.08, { step: 'any' }),
      n('triggers.max_runs_per_day', 24, { min: 1, max: 1000, help: true }),
    ],
  },
  {
    id: 'subagent',
    fields: [
      n('subagent.max_delegations', 3, { min: 1, max: 10 }),
      n('subagent.max_tool_calls', 10, { min: 1, max: 20 }),
      n('subagent.max_output_tokens', 4096, { min: 1 }),
      n('subagent.direct_reads', 3, { max: 20, help: true }),
      n('subagent.max_duration', 600, { min: 1, max: 900 }),
    ],
  },
  {
    id: 'working_memory',
    fields: [n('memory.keep_recent', 5), n('memory.buffer_threshold', 10), n('memory.buffer_tokens', 0, { help: true }), n('memory.fold_chars', 40000, { min: 1000, help: true })],
  },
  {
    id: 'memory',
    fields: [
      n('memory.max_chars', 4000),
      n('memory.inline_summary_chars', 300, { help: true }),
      n('memory.max_souvenirs', 40),
      n('memory.max_themes', 30, { help: true }),
      n('memory.min_facts_per_theme', 2),
      n('memory.min_facts_per_subject', 3),
      n('memory.min_days_per_subject', 2),
      n('memory.subject_labels_per_pass', 60),
      n('memory.extractions_per_night', 5, { help: true }),
      n('memory.archive_days', 30),
      n('memory.synthesis_chars', 1500),
    ],
  },
  { id: 'dream', fields: [n('memory.dream.every_days', 7, { min: 1 }), n('memory.dream.conversations', 15, { min: 1 })] },
  {
    id: 'attachments',
    fields: [
      n('attachments.max_file_size_mb', 10, { min: 1, max: 12 }),
      n('attachments.max_per_message', 5, { min: 1, max: 10 }),
      n('attachments.max_total_mb', 30, { min: 1, max: 40 }),
      n('attachments.max_extracted_chars', 24000, { min: 1 }),
    ],
  },
  { id: 'artifacts', fields: [n('artifacts.max_content_kb', 512, { min: 1 }), n('artifacts.max_versions', 50, { min: 1 }), n('artifacts.max_file_chars', 400000, { min: 1000, max: 2000000 }), n('artifacts.max_storage_mb', 500, { min: 1 })] },
  { id: 'device', fields: [n('device.call_timeout', 60, { min: 1 }), n('device.turn_budget', 900, { min: 1 }), n('device.online_grace', 45, { min: 1 }), n('device.max_tool_calls', 60, { min: 1 }), n('device.subtask_tool_calls', 30, { min: 1 }), n('device.conversation_retention_days', 30, { min: 1, help: true })] },
  { id: 'backup', fields: [n('backup.keep', 7, { min: 1, max: 365 })] },
  { id: 'usage', fields: [n('usage.alert_threshold', 80, { max: 100, help: true }), n('usage.retention_months', 24, { min: 3, max: 120 })] },
  { id: 'quota', fields: [n('quota.default_input', 5000000, { max: 2147483647 }), n('quota.default_output', 1000000, { max: 2147483647 })] },
  { id: 'audit', fields: [n('audit.retention_days', 365, { min: 30, max: 3650, help: true })] },
  { id: 'voice', fields: [n('voice.max_seconds', 120, { min: 5, max: 600, help: true }), n('voice.read_aloud_max_chars', 4000, { min: 200, max: 20000, help: true })] },
]
const NUMBERS = GROUPS.flatMap((group) => group.fields.map((field) => field.path))
const TEXTS = ['memory.model', 'subagent.tier', 'backup.schedule', 'usage.currency']
const OTHERS = ['memory.dream.enabled', 'memory.options', 'audit.store_ip', 'voice.read_aloud']

const { t } = useTrans()
const store = useAdminConfigStore()
const toasts = useToastStore()
const form = useForm()

const models = computed(() => Object.keys(store.section('models')))
const tiers = computed(() => Object.keys(store.section('agents')))
// a number input hands a number back once it was typed in
const values = reactive({} as Record<string, string | number>)
const dream = ref(false)
const storeIp = ref(true)
const readAloud = ref(false)
const memoryOptions = ref('')
// the keys no field edits, written back as they came
let rest: ConfigObject = {}

const id = (path: string) => path.replaceAll('.', '_')
const help = (field: NumberField) => [field.help ? t(`admin.advanced.help.${field.path}`) : '', t('admin.advanced.default', { value: field.default })].filter(Boolean).join(' ')
// two fields a row: a grid of fields spreads all of its children over one
const rows = (fields: NumberField[]) => fields.reduce<NumberField[][]>((all, field, index) => (index % 2 === 0 ? [...all, [field]] : [...all.slice(0, -1), [...all[all.length - 1], field]]), [])

const read = (object: ConfigObject, path: string): unknown => path.split('.').reduce<unknown>((value, key) => asObject(value)[key], object)

function write(object: ConfigObject, path: string, value: unknown): void {
  const keys = path.split('.')
  const last = keys.pop() as string
  const parents = [object]
  for (const key of keys) parents.push((parents[parents.length - 1][key] = { ...asObject(parents[parents.length - 1][key]) }) as ConfigObject)
  if (value === undefined) delete parents[parents.length - 1][last]
  else parents[parents.length - 1][last] = value
  // a group emptied of its last key is not written as {}
  for (let depth = keys.length; depth > 0; depth--) if (Object.keys(parents[depth]).length === 0) delete parents[depth - 1][keys[depth - 1]]
}

watchEffect(() => {
  const advanced = store.section('advanced')
  // a plain copy: the store hands out a reactive proxy
  const others = JSON.parse(JSON.stringify(advanced)) as ConfigObject
  for (const path of [...NUMBERS, ...TEXTS]) values[path] = String(read(advanced, path) ?? '')
  dream.value = read(advanced, 'memory.dream.enabled') === true
  storeIp.value = read(advanced, 'audit.store_ip') !== false
  readAloud.value = read(advanced, 'voice.read_aloud') === true
  memoryOptions.value = toJson(read(advanced, 'memory.options'))
  for (const path of [...NUMBERS, ...TEXTS, ...OTHERS]) write(others, path, undefined)
  rest = others
})

async function save(): Promise<void> {
  const next = JSON.parse(JSON.stringify(rest)) as ConfigObject
  try {
    const options = parseJsonObject(memoryOptions.value, t('admin.config.invalid_json', { field: t('admin.advanced.memory_options') }))
    if (Object.keys(options).length > 0) write(next, 'memory.options', options)
  } catch (e) {
    form.formError = (e as Error).message
    return
  }
  for (const path of NUMBERS) if (String(values[path]).trim() !== '') write(next, path, Number(values[path]))
  for (const path of TEXTS) if (String(values[path]).trim() !== '') write(next, path, String(values[path]).trim())
  if (dream.value) write(next, 'memory.dream.enabled', true)
  if (!storeIp.value) write(next, 'audit.store_ip', false)
  if (readAloud.value) write(next, 'voice.read_aloud', true)
  if (await form.submit(() => store.save('advanced', next))) toasts.success(t('admin.config.flash.saved'))
}
</script>

<template>
  <form class="contents" @submit.prevent="save">
    <Banner v-if="form.formError" tone="danger" icon="lucide:triangle-alert">{{ form.formError }}</Banner>

    <FormSection v-for="group in GROUPS" :key="group.id" :title="t(`admin.advanced.group.${group.id}`)" :description="t(`admin.advanced.group_help.${group.id}`)">
      <Field v-if="group.id === 'subagent'" :label="t('admin.advanced.subagent_tier')" for="subagent_tier" :help="t('admin.advanced.subagent_tier_help')">
        <Select id="subagent_tier" v-model="values['subagent.tier']">
          <option value="">{{ t('admin.advanced.subagent_tier_default') }}</option>
          <option v-for="tier in tiers" :key="tier" :value="tier">{{ tier }}</option>
        </Select>
      </Field>
      <Field v-if="group.id === 'memory'" :label="t('admin.advanced.memory_model')" for="memory_model" :help="t('admin.advanced.memory_model_help')">
        <Select id="memory_model" v-model="values['memory.model']">
          <option value="">{{ t('admin.advanced.memory_model_default') }}</option>
          <option v-for="model in models" :key="model" :value="model">{{ model }}</option>
        </Select>
      </Field>
      <Field v-if="group.id === 'dream'" :label="t('admin.advanced.dream_enabled')" for="memory_dream_enabled" inline :help="t('admin.advanced.dream_enabled_help')">
        <SwitchField id="memory_dream_enabled" v-model="dream" />
      </Field>
      <Field v-if="group.id === 'backup'" :label="t('admin.advanced.backup_schedule')" for="backup_schedule" :help="t('admin.advanced.backup_schedule_help')">
        <Input id="backup_schedule" v-model="values['backup.schedule']" placeholder="0 2 * * *" autocomplete="off" spellcheck="false" />
      </Field>

      <Field v-if="group.id === 'usage'" :label="t('admin.advanced.usage_currency')" for="usage_currency" :help="t('admin.advanced.usage_currency_help')">
        <Input id="usage_currency" v-model="values['usage.currency']" placeholder="EUR" maxlength="3" pattern="[A-Z]{3}" autocomplete="off" spellcheck="false" />
      </Field>

      <Field v-if="group.id === 'audit'" :label="t('admin.advanced.audit_store_ip')" for="audit_store_ip" inline :help="t('admin.advanced.audit_store_ip_help')">
        <SwitchField id="audit_store_ip" v-model="storeIp" />
      </Field>
      <Field v-if="group.id === 'voice'" :label="t('admin.advanced.voice_read_aloud')" for="voice_read_aloud" inline :help="t('admin.advanced.voice_read_aloud_help')">
        <SwitchField id="voice_read_aloud" v-model="readAloud" />
      </Field>

      <div v-for="(row, index) in rows(group.fields)" :key="index" class="field-grid">
        <Field v-for="field in row" :key="field.path" :label="t(`admin.advanced.field.${field.path}`)" :for="id(field.path)" :help="help(field)">
          <Input :id="id(field.path)" v-model="values[field.path]" type="number" :min="field.min ?? 0" :max="field.max" :step="field.step ?? 1" :inputmode="field.step ? 'decimal' : 'numeric'" />
        </Field>
      </div>

      <Field v-if="group.id === 'memory'" :label="t('admin.advanced.memory_options')" for="memory_options" :help="t('admin.advanced.memory_options_help')">
        <Textarea id="memory_options" v-model="memoryOptions" rows="2" class="font-mono" spellcheck="false" placeholder='{"temperature": 0.1}' />
      </Field>
    </FormSection>

    <div class="flex justify-end"><Button type="submit" :disabled="form.submitting">{{ t('common.save') }}</Button></div>
  </form>
</template>
