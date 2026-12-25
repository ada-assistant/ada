import { defineStore } from 'pinia'
import { ref } from 'vue'
import { ApiError, api, call } from '@/api/client'
import type { components } from '@/api/schema'
import { withReauth } from '@/lib/reauth'
import { useTiersStore } from './tiers'

export type AdminConfig = components['schemas']['AdminConfigResource']
export type ProviderType = components['schemas']['AdminProviderTypeResource']
export type ConfigSection = 'platforms' | 'models' | 'agents' | 'sso' | 'channels' | 'web_search' | 'advanced'
// a section is a JSON object the server validates: the forms know its keys, the types do not need to
export type ConfigObject = Record<string, unknown>

/** The instance configuration as the administration edits it: one document, saved a section at a time. */
export const useAdminConfigStore = defineStore('adminConfig', () => {
  const config = ref<AdminConfig | null>(null)
  const error = ref<ApiError | null>(null)
  // the types a provider can be of and the models each is known to serve: it never changes while the app runs
  const providerTypes = ref<ProviderType[]>([])

  async function load(): Promise<void> {
    try {
      config.value = await call(api.GET('/api/web/admin/config'))
      error.value = null
    } catch (e) {
      if (!(e instanceof ApiError)) throw e
      error.value = e
    }
  }

  async function loadProviderTypes(): Promise<void> {
    if (providerTypes.value.length === 0) providerTypes.value = (await call(api.GET('/api/web/admin/config/provider-catalog'))).types
  }

  /** What is known of the type of a saved provider; one without a type is an OpenAI-compatible server. */
  function providerType(platform: string): ProviderType | undefined {
    const type = asObject(section('platforms')[platform]).type ?? 'generic'
    return providerTypes.value.find((known) => known.type === type)
  }

  // PHP writes an empty object as []: a section is always read as an object
  function section(name: ConfigSection): ConfigObject {
    const value = config.value?.document[name]
    return value && typeof value === 'object' && !Array.isArray(value) ? (value as ConfigObject) : {}
  }

  /** Whether a secret is stored, by its path (`platforms.mistral.api_key`): its value never comes back. */
  const isSet = (path: string): boolean => config.value?.secrets.includes(path) ?? false

  /** Replaces a section. A secret left empty keeps the stored one; the whole configuration is validated. */
  async function save(name: ConfigSection, value: ConfigObject): Promise<void> {
    const revision = config.value?.revision ?? 0
    try {
      config.value = await withReauth(() => call(api.PUT('/api/web/admin/config/{section}', { params: { path: { section: name } }, body: { revision, value } })))
    } catch (e) {
      // someone else saved in the meantime: what is shown is stale, read it again before the person retries
      if (e instanceof ApiError && e.status === 409) await load()
      throw e
    }
    // the pickers of the chat read the tiers once: let them read the new ones
    useTiersStore().loaded = false
  }

  return { config, error, providerTypes, load, loadProviderTypes, providerType, section, isSet, save }
})

/** `{}` for anything that is not a JSON object, an empty one written by PHP as [] included. */
export const asObject = (value: unknown): ConfigObject => (value && typeof value === 'object' && !Array.isArray(value) ? (value as ConfigObject) : {})

/** Parses what was typed in a JSON field: an empty field is an empty object. */
export function parseJsonObject(text: string, label: string): ConfigObject {
  if (text.trim() === '') return {}
  let value: unknown
  try {
    value = JSON.parse(text)
  } catch {
    throw new Error(label)
  }
  if (!value || typeof value !== 'object' || Array.isArray(value)) throw new Error(label)
  return value as ConfigObject
}

export const toJson = (value: unknown): string => (Object.keys(asObject(value)).length === 0 ? '' : JSON.stringify(value, null, 2))
