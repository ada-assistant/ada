<script setup lang="ts">
import { computed, onMounted } from 'vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import Select from '@/components/ui/Select.vue'
import SwitchField from '@/components/ui/SwitchField.vue'
import Textarea from '@/components/ui/Textarea.vue'
import { guarded } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { asObject, parseJsonObject, toJson, useAdminConfigStore, type ConfigObject } from '@/stores/adminConfig'
import ConfigEntries from './ConfigEntries.vue'
import { toModes, toReasoning, type ReasoningMode } from './reasoning'
import ReasoningModes from './ReasoningModes.vue'

// '': the model's profile decides
type Choice = '' | 'yes' | 'no'
type Draft = {
  platform: string
  model: string
  privacy: string
  profile: string
  output: string
  vision: boolean
  options: string
  reasoning: ReasoningMode[]
  context_budget_tokens: string
  inline_memory: Choice
  tool_disclosure: string
  compact_prompt: Choice
  // the profile's own exclusions, or a list that replaces them
  own_exclusions: boolean
  exclude_tools: string[]
  path: string
  quota_cost: string
  quota_multiplier: string
  price_input: string
  price_output: string
  price_cached_input: string
  price_unit: string
  // the keys no field edits, written back as they came
  rest: ConfigObject
}
const FIELDS = ['platform', 'model', 'privacy', 'profile', 'modalities', 'options', 'reasoning', 'context_budget_tokens', 'inline_memory', 'tool_disclosure', 'compact_prompt', 'exclude_tools', 'path', 'quota_cost', 'quota_multiplier', 'price']
const PATHS = { image: '/v1/images/generations', audio: '/v1/audio/speech', video: '/v1/videos', transcription: '/v1/audio/transcriptions' } as Record<string, string>

const { t } = useTrans()
const store = useAdminConfigStore()
const platforms = computed(() => Object.keys(store.section('platforms')))
const knownTools = computed(() => store.config?.report.known_tools ?? [])

onMounted(() => guarded(store.loadProviderTypes))

// the models the provider's type is known to serve: suggestions, a newer one is typed by its name
const suggestions = (draft: Draft) => (draft.output === 'text' ? (store.providerType(draft.platform)?.models ?? []) : [])
const outputs = (draft: Draft) => (store.providerType(draft.platform)?.serves_media === false && draft.output === 'text' ? ['text'] : ['text', 'image', 'audio', 'video', 'transcription'])

// a known model brings what is known of it; what is already written is the administrator's
function applySuggestion(draft: Draft): void {
  const suggestion = suggestions(draft).find((known) => known.model === draft.model.trim())
  if (!suggestion) return
  draft.vision = suggestion.vision
  if (draft.tool_disclosure === '') draft.tool_disclosure = suggestion.tool_disclosure ?? ''
  if (draft.reasoning.length === 0) draft.reasoning = toModes(suggestion.reasoning)
}

const toChoice = (value: unknown): Choice => (value === true ? 'yes' : value === false ? 'no' : '')
const number = (value: unknown): string => (typeof value === 'number' ? String(value) : '')

// a number input hands its value over as a number once it was typed in
function numeric(draft: Draft, key: 'context_budget_tokens' | 'quota_cost' | 'quota_multiplier'): ConfigObject {
  const value = String(draft[key]).trim()
  return value === '' ? {} : { [key]: Number(value) }
}

function toDraft(entry: ConfigObject): Draft {
  const modalities = asObject(entry.modalities)
  const outputs = Array.isArray(modalities.output) ? modalities.output : []
  // a model that reads audio transcribes: it is listed with what a model makes, though it is written as an input
  const transcribes = Array.isArray(modalities.input) && modalities.input.includes('audio')
  return {
    platform: String(entry.platform ?? platforms.value[0] ?? ''),
    model: String(entry.model ?? ''),
    privacy: String(entry.privacy ?? 'public'),
    profile: String(entry.profile ?? 'standard'),
    output: transcribes ? 'transcription' : String(outputs[0] ?? 'text'),
    vision: Array.isArray(modalities.input) && modalities.input.includes('image'),
    options: toJson(entry.options),
    reasoning: toModes(entry.reasoning),
    context_budget_tokens: number(entry.context_budget_tokens),
    inline_memory: toChoice(entry.inline_memory),
    tool_disclosure: typeof entry.tool_disclosure === 'string' ? entry.tool_disclosure : '',
    compact_prompt: toChoice(entry.compact_prompt),
    own_exclusions: Array.isArray(entry.exclude_tools),
    exclude_tools: Array.isArray(entry.exclude_tools) ? entry.exclude_tools.map(String) : [],
    path: String(entry.path ?? ''),
    quota_cost: number(entry.quota_cost),
    quota_multiplier: number(entry.quota_multiplier),
    price_input: number(asObject(entry.price).input),
    price_output: number(asObject(entry.price).output),
    price_cached_input: number(asObject(entry.price).cached_input),
    price_unit: number(asObject(entry.price).unit),
    rest: Object.fromEntries(Object.entries(entry).filter(([key]) => !FIELDS.includes(key))),
  }
}

// what a model that answers in a conversation carries, and one that generates media does not
function chatKeys(draft: Draft): ConfigObject {
  const reasoning = toReasoning(
    draft.reasoning,
    (mode) => t('admin.config.invalid_json', { field: `${t('admin.models.reasoning.options')} (${mode})` }),
    (mode) => t('admin.models.reasoning.duplicate', { name: mode }),
  )
  return {
    ...(draft.profile !== 'standard' ? { profile: draft.profile } : {}),
    ...(draft.vision ? { modalities: { input: ['text', 'image'] } } : {}),
    ...(Object.keys(reasoning).length > 0 ? { reasoning } : {}),
    ...numeric(draft, 'context_budget_tokens'),
    ...(draft.inline_memory !== '' ? { inline_memory: draft.inline_memory === 'yes' } : {}),
    ...(draft.tool_disclosure !== '' ? { tool_disclosure: draft.tool_disclosure } : {}),
    ...(draft.compact_prompt !== '' ? { compact_prompt: draft.compact_prompt === 'yes' } : {}),
    ...(draft.own_exclusions ? { exclude_tools: [...draft.exclude_tools].sort() } : {}),
  }
}

function mediaKeys(draft: Draft): ConfigObject {
  return {
    modalities: draft.output === 'transcription' ? { input: ['audio'] } : { output: [draft.output] },
    ...(draft.path.trim() !== '' ? { path: draft.path.trim() } : {}),
    ...numeric(draft, 'quota_cost'),
    ...numeric(draft, 'quota_multiplier'),
  }
}

// the server says which of them a price needs
function priceKeys(draft: Draft): ConfigObject {
  const fields = draft.output === 'text' ? (['input', 'output', 'cached_input'] as const) : (['unit'] as const)
  const price = Object.fromEntries(fields.flatMap((key) => (String(draft[`price_${key}`]).trim() === '' ? [] : [[key, Number(draft[`price_${key}`])]])))
  return Object.keys(price).length > 0 ? { price } : {}
}

function toEntry(draft: Draft): ConfigObject {
  const options = parseJsonObject(draft.options, t('admin.config.invalid_json', { field: t('admin.models.options') }))
  return {
    ...draft.rest,
    platform: draft.platform,
    model: draft.model.trim(),
    privacy: draft.privacy,
    ...(Object.keys(options).length > 0 ? { options } : {}),
    ...(draft.output === 'text' ? chatKeys(draft) : mediaKeys(draft)),
    ...priceKeys(draft),
  }
}

// a name the stored list carries and this version does not know stays listed, so it can be unchecked
const tools = (draft: Draft) => [...new Set([...knownTools.value, ...draft.exclude_tools])].sort()

const summary = (entry: ConfigObject) => [entry.platform, entry.model, t(`enum.privacy.${entry.privacy === 'private' ? 'private' : 'public'}`)].join(' · ')
</script>

<template>
  <ConfigEntries
    section="models"
    icon="lucide:cpu"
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
        <Field :label="t('admin.models.model')" :for="`model-${name}`" required :help="t(suggestions(draft).length > 0 ? 'admin.models.model_known_help' : 'admin.models.model_help')">
          <Input :id="`model-${name}`" v-model="draft.model" required autocomplete="off" spellcheck="false" :list="`model-known-${name}`" @change="applySuggestion(draft)" />
          <datalist :id="`model-known-${name}`">
            <option v-for="known in suggestions(draft)" :key="known.model" :value="known.model" />
          </datalist>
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
            <option v-for="output in outputs(draft)" :key="output" :value="output">{{ t(`admin.models.output_kind.${output}`) }}</option>
          </Select>
        </Field>
      </div>
      <fieldset class="grid gap-4">
        <legend class="field-row-label">{{ t('admin.models.price') }}</legend>
        <p class="text-caption text-ink-secondary">{{ t(draft.output === 'text' ? 'admin.models.price_help' : 'admin.models.price_unit_help') }}</p>
        <div v-if="draft.output === 'text'" class="field-grid">
          <Field :label="t('admin.models.price_input')" :for="`price-input-${name}`">
            <Input :id="`price-input-${name}`" v-model="draft.price_input" type="number" min="0" step="any" inputmode="decimal" />
          </Field>
          <Field :label="t('admin.models.price_output')" :for="`price-output-${name}`">
            <Input :id="`price-output-${name}`" v-model="draft.price_output" type="number" min="0" step="any" inputmode="decimal" />
          </Field>
        </div>
        <Field v-if="draft.output === 'text'" :label="t('admin.models.price_cached_input')" :for="`price-cached-${name}`" :help="t('admin.models.price_cached_input_help')">
          <Input :id="`price-cached-${name}`" v-model="draft.price_cached_input" type="number" min="0" step="any" inputmode="decimal" />
        </Field>
        <Field v-else :label="t('admin.models.price_per_unit')" :for="`price-unit-${name}`">
          <Input :id="`price-unit-${name}`" v-model="draft.price_unit" type="number" min="0" step="any" inputmode="decimal" />
        </Field>
      </fieldset>

      <Field :label="t('admin.models.options')" :for="`options-${name}`" :help="t('admin.models.options_help')">
        <Textarea :id="`options-${name}`" v-model="draft.options" rows="3" class="font-mono" spellcheck="false" placeholder='{"temperature": 0.3}' />
      </Field>

      <template v-if="draft.output === 'text'">
        <Field :label="t('admin.models.vision')" :for="`vision-${name}`" inline :help="t('admin.models.vision_help')">
          <SwitchField :id="`vision-${name}`" v-model="draft.vision" />
        </Field>
        <ReasoningModes :id="`reasoning-${name}`" v-model="draft.reasoning" />

        <fieldset class="grid gap-4">
          <legend class="field-row-label">{{ t('admin.models.behaviour') }}</legend>
          <div class="field-grid">
            <Field :label="t('admin.models.profile')" :for="`profile-${name}`" :help="t('admin.models.profile_help')">
              <Select :id="`profile-${name}`" v-model="draft.profile">
                <option value="standard">{{ t('admin.models.profile_kind.standard') }}</option>
                <option value="small">{{ t('admin.models.profile_kind.small') }}</option>
              </Select>
            </Field>
            <Field :label="t('admin.models.context_budget')" :for="`context-budget-${name}`" :help="t('admin.models.context_budget_help')">
              <Input :id="`context-budget-${name}`" v-model="draft.context_budget_tokens" type="number" min="0" step="1" inputmode="numeric" />
            </Field>
          </div>
          <div class="field-grid">
            <Field :label="t('admin.models.inline_memory')" :for="`inline-memory-${name}`" :help="t('admin.models.inline_memory_help')">
              <Select :id="`inline-memory-${name}`" v-model="draft.inline_memory">
                <option value="">{{ t('admin.models.by_profile') }}</option>
                <option value="yes">{{ t('admin.models.inline_memory_kind.yes') }}</option>
                <option value="no">{{ t('admin.models.inline_memory_kind.no') }}</option>
              </Select>
            </Field>
            <Field :label="t('admin.models.compact_prompt')" :for="`compact-prompt-${name}`" :help="t('admin.models.compact_prompt_help')">
              <Select :id="`compact-prompt-${name}`" v-model="draft.compact_prompt">
                <option value="">{{ t('admin.models.by_profile') }}</option>
                <option value="no">{{ t('admin.models.compact_prompt_kind.no') }}</option>
                <option value="yes">{{ t('admin.models.compact_prompt_kind.yes') }}</option>
              </Select>
            </Field>
          </div>
          <Field :label="t('admin.models.tool_disclosure')" :for="`tool-disclosure-${name}`" :help="t('admin.models.tool_disclosure_help')">
            <Select :id="`tool-disclosure-${name}`" v-model="draft.tool_disclosure">
              <option value="">{{ t('admin.models.by_profile') }}</option>
              <option value="progressive">{{ t('admin.models.tool_disclosure_kind.progressive') }}</option>
              <option value="static">{{ t('admin.models.tool_disclosure_kind.static') }}</option>
            </Select>
          </Field>
          <Field :label="t('admin.models.own_exclusions')" :for="`own-exclusions-${name}`" inline :help="t('admin.models.own_exclusions_help')">
            <SwitchField :id="`own-exclusions-${name}`" v-model="draft.own_exclusions" />
          </Field>
          <ul v-if="draft.own_exclusions" class="grid max-h-56 gap-x-4 gap-y-1 overflow-y-auto rounded-lg border border-line p-3 sm:grid-cols-2" :data-testid="`exclude-tools-${name}`">
            <li v-for="tool in tools(draft)" :key="tool">
              <label class="flex cursor-pointer items-center gap-2 font-mono text-meta">
                <input v-model="draft.exclude_tools" type="checkbox" class="h-4 w-4 cursor-pointer" :value="tool" />{{ tool }}
              </label>
            </li>
          </ul>
        </fieldset>
      </template>

      <template v-else>
        <Field :label="t('admin.models.path')" :for="`path-${name}`" :help="t('admin.models.path_help')">
          <Input :id="`path-${name}`" v-model="draft.path" pattern="/[A-Za-z0-9._~/\-]*" autocomplete="off" spellcheck="false" :placeholder="PATHS[draft.output]" />
        </Field>
        <div class="field-grid">
          <Field :label="t('admin.models.quota_cost')" :for="`quota-cost-${name}`" :help="t('admin.models.quota_cost_help')">
            <Input :id="`quota-cost-${name}`" v-model="draft.quota_cost" type="number" min="0" step="1" inputmode="numeric" />
          </Field>
          <Field :label="t('admin.models.quota_multiplier')" :for="`quota-multiplier-${name}`" :help="t('admin.models.quota_multiplier_help')">
            <Input :id="`quota-multiplier-${name}`" v-model="draft.quota_multiplier" type="number" min="0" step="any" inputmode="decimal" />
          </Field>
        </div>
      </template>
    </template>
  </ConfigEntries>
</template>
