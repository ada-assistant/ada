<script setup lang="ts">
import { computed, reactive, ref, watchEffect } from 'vue'
import Banner from '@/components/ui/Banner.vue'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Input from '@/components/ui/Input.vue'
import Select from '@/components/ui/Select.vue'
import Textarea from '@/components/ui/Textarea.vue'
import { useForm } from '@/composables/useForm'
import { useTrans } from '@/composables/useTrans'
import { asObject, parseJsonObject, toJson, useAdminConfigStore, type ConfigObject } from '@/stores/adminConfig'
import { useToastStore } from '@/stores/toasts'

// the limits most installations touch, by path in "advanced"; every other key stays in the JSON field below
const NUMBERS = ['max_tool_calls', 'max_output_tokens', 'http_timeout', 'context_budget_tokens', 'triggers.max_runs_per_day', 'backup.keep'] as const
const TEXTS = ['memory.model', 'subagent.tier', 'backup.schedule'] as const
const PATHS = [...NUMBERS, ...TEXTS]
type Path = (typeof PATHS)[number]
const EXAMPLE = '{"memory": {"keep_recent": 5}}'

const { t } = useTrans()
const store = useAdminConfigStore()
const toasts = useToastStore()
const form = useForm()

const models = computed(() => Object.keys(store.section('models')))
const tiers = computed(() => Object.keys(store.section('agents')))
const values = reactive({} as Record<Path, string>)
const rest = ref('')

const read = (object: ConfigObject, path: string): unknown => path.split('.').reduce<unknown>((value, key) => asObject(value)[key], object)

function write(object: ConfigObject, path: string, value: unknown): void {
  const keys = path.split('.')
  const last = keys.pop() as string
  const parent = keys.reduce<ConfigObject>((node, key) => (node[key] = { ...asObject(node[key]) }) as ConfigObject, object)
  if (value === undefined) delete parent[last]
  else parent[last] = value
  // a group emptied of its last key is not written as {}
  if (keys.length === 1 && Object.keys(parent).length === 0) delete object[keys[0]]
}

watchEffect(() => {
  const advanced = store.section('advanced')
  // a plain copy: the store hands out a reactive proxy
  const others = JSON.parse(JSON.stringify(advanced)) as ConfigObject
  for (const path of PATHS) {
    values[path] = String(read(advanced, path) ?? '')
    write(others, path, undefined)
  }
  rest.value = toJson(others)
})

async function save(): Promise<void> {
  let next: ConfigObject
  try {
    next = parseJsonObject(rest.value, t('admin.config.invalid_json', { field: t('admin.advanced.more') }))
  } catch (e) {
    form.formError = (e as Error).message
    return
  }
  for (const path of NUMBERS) if (values[path].trim() !== '') write(next, path, Number(values[path]))
  for (const path of TEXTS) if (values[path].trim() !== '') write(next, path, values[path].trim())
  if (await form.submit(() => store.save('advanced', next))) toasts.success(t('admin.config.flash.saved'))
}
</script>

<template>
  <form class="contents" @submit.prevent="save">
    <Banner v-if="form.formError" tone="danger" icon="lucide:triangle-alert">{{ form.formError }}</Banner>

    <FormSection :title="t('admin.advanced.limits')" :description="t('admin.advanced.limits_help')">
      <div class="field-grid">
        <Field :label="t('admin.advanced.max_tool_calls')" for="max_tool_calls" :help="t('admin.advanced.default', { value: 10 })">
          <Input id="max_tool_calls" v-model="values.max_tool_calls" type="number" min="1" step="1" inputmode="numeric" />
        </Field>
        <Field :label="t('admin.advanced.max_output_tokens')" for="max_output_tokens" :help="t('admin.advanced.default', { value: 4096 })">
          <Input id="max_output_tokens" v-model="values.max_output_tokens" type="number" min="1" step="1" inputmode="numeric" />
        </Field>
      </div>
      <div class="field-grid">
        <Field :label="t('admin.advanced.context_budget_tokens')" for="context_budget_tokens" :help="t('admin.advanced.context_budget_tokens_help')">
          <Input id="context_budget_tokens" v-model="values.context_budget_tokens" type="number" min="0" step="1" inputmode="numeric" />
        </Field>
        <Field :label="t('admin.advanced.http_timeout')" for="http_timeout" :help="t('admin.advanced.default', { value: 90 })">
          <Input id="http_timeout" v-model="values.http_timeout" type="number" min="1" step="1" inputmode="numeric" />
        </Field>
      </div>
      <Field :label="t('admin.advanced.triggers_max_runs')" for="triggers_max_runs" :help="t('admin.advanced.default', { value: 24 })">
        <Input id="triggers_max_runs" v-model="values['triggers.max_runs_per_day']" type="number" min="1" max="1000" step="1" inputmode="numeric" />
      </Field>
    </FormSection>

    <FormSection :title="t('admin.advanced.models')">
      <Field :label="t('admin.advanced.memory_model')" for="memory_model" :help="t('admin.advanced.memory_model_help')">
        <Select id="memory_model" v-model="values['memory.model']">
          <option value="">{{ t('admin.advanced.memory_model_default') }}</option>
          <option v-for="model in models" :key="model" :value="model">{{ model }}</option>
        </Select>
      </Field>
      <Field :label="t('admin.advanced.subagent_tier')" for="subagent_tier" :help="t('admin.advanced.subagent_tier_help')">
        <Select id="subagent_tier" v-model="values['subagent.tier']">
          <option value="">{{ t('admin.advanced.subagent_tier_default') }}</option>
          <option v-for="tier in tiers" :key="tier" :value="tier">{{ tier }}</option>
        </Select>
      </Field>
    </FormSection>

    <FormSection :title="t('admin.advanced.backup')" :description="t('admin.advanced.backup_help')">
      <div class="field-grid">
        <Field :label="t('admin.advanced.backup_schedule')" for="backup_schedule" :help="t('admin.advanced.backup_schedule_help')">
          <Input id="backup_schedule" v-model="values['backup.schedule']" placeholder="0 2 * * *" autocomplete="off" spellcheck="false" />
        </Field>
        <Field :label="t('admin.advanced.backup_keep')" for="backup_keep" :help="t('admin.advanced.default', { value: 7 })">
          <Input id="backup_keep" v-model="values['backup.keep']" type="number" min="1" max="365" step="1" inputmode="numeric" />
        </Field>
      </div>
    </FormSection>

    <FormSection :title="t('admin.advanced.more')" :description="t('admin.advanced.more_help')">
      <Textarea id="advanced_more" v-model="rest" rows="10" class="font-mono" spellcheck="false" :aria-label="t('admin.advanced.more')" :placeholder="EXAMPLE" />
    </FormSection>

    <div class="flex justify-end"><Button type="submit" :disabled="form.submitting">{{ t('common.save') }}</Button></div>
  </form>
</template>
