<script setup lang="ts">
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, call } from '@/api/client'
import type { components } from '@/api/schema'
import FormPage from '@/components/layout/FormPage.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import Select from '@/components/ui/Select.vue'
import { useConnectorActions } from '@/composables/useConnectorActions'
import { useForm } from '@/composables/useForm'
import { useTrans } from '@/composables/useTrans'
import { headersPayload } from '@/lib/connectors'
import { useToastStore } from '@/stores/toasts'

type AuthMode = components['schemas']['McpAuthMode']
type ClientMode = components['schemas']['McpOAuthClientMode']
type Probe = components['schemas']['McpProbeResource']

const MAX_HEADERS = 4
// vue-tsc 3.3.14 misreads a `//` inside a template attribute
const URL_PLACEHOLDER = 'https://example.com/mcp'
// the callback an OAuth client registered by hand has to allow
const origin = window.location.origin

const { t } = useTrans()
const route = useRoute()
const router = useRouter()
const toasts = useToastStore()
const form = useForm()
const actions = useConnectorActions()
const id = computed(() => (typeof route.params.id === 'string' ? route.params.id : null))
const loading = ref(id.value !== null)

const values = reactive<{ label: string; url: string; authMode: AuthMode; privacy: 'public' | 'private'; clientMode: ClientMode; clientId: string; clientSecret: string }>({
  label: '',
  url: '',
  authMode: 'none',
  privacy: 'private',
  clientMode: 'dynamic',
  clientId: '',
  clientSecret: '',
})
// a value is never shown again: a stored header comes back as its name alone, and an empty value keeps it
const headers = ref<{ name: string; value: string; stored: boolean }[]>([])

const detailRoute = (target: string) => ({ name: 'connector', params: { id: target } })
const listRoute = { name: 'customize', query: { tab: 'connectors' } }
const cancelTo = computed(() => (id.value ? detailRoute(id.value) : listRoute))
const usesOauth = computed(() => values.authMode !== 'none')

// what the server asks for, found 600 ms after the last keystroke; a slower answer to an older URL is dropped
const probe = ref<Probe | null>(null)
const probeFailed = ref(false)
let authTouched = id.value !== null
let debounce: ReturnType<typeof setTimeout> | undefined
let latest = 0

watch(
  () => values.url,
  (url) => {
    clearTimeout(debounce)
    latest++
    probe.value = null
    probeFailed.value = false
    if (!url.trim()) return
    const current = latest
    debounce = setTimeout(async () => {
      try {
        const result = await call(api.POST('/api/web/connectors/probe', { body: { url } }))
        if (current !== latest) return
        probe.value = result
        // the detected way is the one proposed, until the user picks another
        if (!authTouched) values.authMode = result.auth === 'oauth' ? 'oauth_now' : 'none'
        if (result.registration === 'manual') values.clientMode = 'manual'
      } catch {
        if (current === latest) probeFailed.value = true
      }
    }, 600)
  },
)
onUnmounted(() => clearTimeout(debounce))

const pickAuth = (mode: AuthMode): void => {
  authTouched = true
  values.authMode = mode
}

const detected = (mode: AuthMode): boolean => probe.value !== null && mode === (probe.value.auth === 'oauth' ? 'oauth_now' : 'none')
const manualOnly = computed(() => probe.value?.registration === 'manual')

const addHeader = (): void => {
  if (headers.value.length < MAX_HEADERS) headers.value.push({ name: '', value: '', stored: false })
}
const removeHeader = (index: number): void => {
  headers.value.splice(index, 1)
}

onMounted(async () => {
  if (!id.value) return
  try {
    const { connector } = await call(api.GET('/api/web/connectors/{id}', { params: { path: { id: id.value } } }))
    values.label = connector.label
    values.authMode = connector.auth_mode as AuthMode
    values.privacy = connector.privacy as 'public' | 'private'
    values.clientMode = (connector.oauth_client_mode as ClientMode | null) ?? 'dynamic'
    values.clientId = connector.oauth_client_id ?? ''
    headers.value = connector.header_names.map((name) => ({ name, value: '', stored: true }))
  } finally {
    loading.value = false
  }
})

async function submit(): Promise<void> {
  const manual = usesOauth.value && values.clientMode === 'manual'
  // the URL, the header values and the client secret are secrets the API never returns: left blank on an edit, they are kept
  const body = {
    label: values.label,
    url: values.url || null,
    auth_mode: values.authMode,
    privacy: values.privacy,
    headers: headersPayload(headers.value),
    oauth_client_mode: usesOauth.value ? values.clientMode : null,
    oauth_client_id: manual ? values.clientId || null : null,
    oauth_client_secret: manual ? values.clientSecret || null : null,
  }
  let saved: components['schemas']['McpConnectorResource'] | null = null
  const ok = await form.submit(async () => {
    saved = id.value
      ? await call(api.PUT('/api/web/connectors/{id}', { params: { path: { id: id.value } }, body }))
      : await call(api.POST('/api/web/connectors', { body }))
  })
  if (!ok || !saved) return

  const connector: components['schemas']['McpConnectorResource'] = saved
  toasts.success(t(id.value ? 'connector.flash.updated' : 'connector.flash.created'))
  const target = String(connector.id ?? '')
  // an OAuth connector that is not signed in yet goes straight to the server's sign-in page
  if (connector.connection === 'disconnected' && values.authMode === 'oauth_now' && target && (await actions.connect(target, `/settings/connectors/${target}`))) return
  await router.push(target ? detailRoute(target) : listRoute)
}
</script>

<template>
  <FormPage
    form-id="connector-form"
    :parent-label="t('sidebar.section.customize')"
    :parent-to="listRoute"
    :current="id ? t('connector.edit') : t('connector.new')"
    :title="id ? t('connector.edit') : t('connector.new')"
    :description="t('connector.form.intro')"
    :cancel-to="cancelTo"
    :submit-label="id ? t('common.save') : t('common.add')"
    :submitting="form.submitting"
    :loading="loading"
    :form-error="form.formError"
    @submit="submit"
  >
    <FormSection :title="t('connector.form.section_server')" :description="t('connector.form.section_server_help')">
      <Field :label="t('connector.form.label')" for="label" required :help="t('connector.form.label_help')" :errors="form.fieldErrors('label')">
        <Input id="label" v-model="values.label" required maxlength="100" :invalid="form.fieldErrors('label').length > 0" />
      </Field>
      <Field :label="t('connector.form.url')" for="url" skeleton="none" :required="!id" :help="t('connector.form.url_help')" :errors="form.fieldErrors('url')">
        <Input id="url" v-model="values.url" type="url" :required="!id" autocomplete="off" :placeholder="URL_PLACEHOLDER" :invalid="form.fieldErrors('url').length > 0" />
      </Field>
      <p v-if="probe" role="status" class="flex items-center gap-1.5 text-meta text-success-ink">
        <Icon name="lucide:circle-check" class="h-4 w-4 shrink-0" />{{ t(probe.auth === 'oauth' ? 'connector.form.detected_oauth' : 'connector.form.detected_open') }}
      </p>
      <p v-else-if="probeFailed" role="status" class="flex items-center gap-1.5 text-meta text-ink-secondary">
        <Icon name="lucide:circle-help" class="h-4 w-4 shrink-0" />{{ t('connector.form.detect_failed') }}
      </p>
    </FormSection>

    <FormSection :title="t('connector.form.section_auth')" :description="t('connector.form.section_auth_help')">
      <fieldset class="flex flex-col gap-2">
        <legend class="sr-only">{{ t('connector.form.section_auth') }}</legend>
        <label v-for="mode in (['oauth_now', 'oauth_on_demand', 'none'] as const)" :key="mode" class="flex cursor-pointer items-start gap-3 rounded-lg p-3 ring-1 ring-line has-checked:bg-fill has-checked:ring-line-strong">
          <input type="radio" name="auth_mode" class="mt-1 h-4 w-4 cursor-pointer" :value="mode" :checked="values.authMode === mode" @change="pickAuth(mode)" />
          <span class="min-w-0 flex-1">
            <span class="flex items-center gap-2 text-body-sm font-medium text-ink">
              {{ t(`connector.auth.${mode}`) }}
              <Badge v-if="detected(mode)" variant="brand">{{ t('connector.form.detected') }}</Badge>
            </span>
            <span class="block text-meta text-ink-secondary">{{ t(`connector.auth.${mode}_help`) }}</span>
          </span>
        </label>
      </fieldset>
      <p v-if="values.authMode === 'none'" class="flex items-start gap-2 rounded-lg bg-warning-soft p-3 text-meta text-warning-ink"><Icon name="lucide:triangle-alert" class="mt-0.5 h-4 w-4 shrink-0" />{{ t('connector.form.no_auth_warning') }}</p>
    </FormSection>

    <FormSection v-if="usesOauth" :title="t('connector.form.section_client')" :description="t('connector.form.section_client_help')">
      <fieldset class="flex flex-col gap-2">
        <legend class="sr-only">{{ t('connector.form.section_client') }}</legend>
        <label :class="['flex items-start gap-3 rounded-lg p-3 ring-1 ring-line has-checked:bg-fill has-checked:ring-line-strong', manualOnly ? 'cursor-not-allowed opacity-60' : 'cursor-pointer']">
          <input v-model="values.clientMode" type="radio" name="client_mode" value="dynamic" class="mt-1 h-4 w-4" :disabled="manualOnly" />
          <span class="min-w-0 flex-1">
            <span class="block text-body-sm font-medium text-ink">{{ t('connector.client.dynamic') }}</span>
            <span class="block text-meta text-ink-secondary">{{ t(manualOnly ? 'connector.client.dynamic_unavailable' : 'connector.client.dynamic_help') }}</span>
          </span>
        </label>
        <label class="flex cursor-pointer items-start gap-3 rounded-lg p-3 ring-1 ring-line has-checked:bg-fill has-checked:ring-line-strong">
          <input v-model="values.clientMode" type="radio" name="client_mode" value="manual" class="mt-1 h-4 w-4 cursor-pointer" />
          <span class="min-w-0 flex-1">
            <span class="block text-body-sm font-medium text-ink">{{ t('connector.client.manual') }}</span>
            <span class="block text-meta text-ink-secondary">{{ t('connector.client.manual_help') }}</span>
            <code class="mt-1 block break-all font-mono text-caption text-ink">{{ origin }}/api/web/connectors/oauth/callback</code>
          </span>
        </label>
      </fieldset>
      <template v-if="values.clientMode === 'manual'">
        <Field :label="t('connector.client.id')" for="client_id" required :errors="form.fieldErrors('oauth_client_id')">
          <Input id="client_id" v-model="values.clientId" autocomplete="off" maxlength="255" :invalid="form.fieldErrors('oauth_client_id').length > 0" />
        </Field>
        <Field :label="t('connector.client.secret')" for="client_secret" skeleton="none" :help="t('connector.client.secret_help')" :errors="form.fieldErrors('oauth_client_secret')">
          <Input id="client_secret" v-model="values.clientSecret" type="password" autocomplete="off" maxlength="255" :invalid="form.fieldErrors('oauth_client_secret').length > 0" />
        </Field>
      </template>
    </FormSection>

    <FormSection :title="t('connector.form.section_headers')" :description="t(usesOauth ? 'connector.form.section_headers_oauth_help' : 'connector.form.section_headers_help')">
      <div v-for="(header, index) in headers" :key="index" class="flex items-start gap-2">
        <Input v-model="header.name" class="flex-1" maxlength="64" autocomplete="off" :placeholder="t('connector.form.header_name')" :aria-label="t('connector.form.header_name')" :disabled="header.stored" />
        <Input
          v-model="header.value"
          class="flex-[2]"
          type="password"
          maxlength="2000"
          autocomplete="off"
          :placeholder="header.stored ? t('connector.form.header_kept') : t('connector.form.header_value')"
          :aria-label="t('connector.form.header_value')"
        />
        <Button type="button" variant="ghost" collapse :aria-label="t('connector.form.remove_header')" @click="removeHeader(index)"><Icon name="lucide:trash-2" class="h-4 w-4" /></Button>
      </div>
      <p v-if="form.fieldErrors('headers').length > 0" role="alert" class="text-meta text-danger-ink">{{ form.fieldErrors('headers')[0] }}</p>
      <div>
        <Button type="button" variant="secondary" :disabled="headers.length >= MAX_HEADERS" @click="addHeader"><Icon name="lucide:plus" />{{ t('connector.form.add_header') }}</Button>
      </div>
    </FormSection>

    <FormSection :title="t('connector.form.section_privacy')" :description="t('connector.form.section_privacy_help')">
      <Field :label="t('connector.privacy')" for="privacy" skeleton="input">
        <Select id="privacy" v-model="values.privacy">
          <option value="private">{{ t('enum.privacy.private') }}</option>
          <option value="public">{{ t('enum.privacy.public') }}</option>
        </Select>
      </Field>
      <p class="text-meta text-ink-secondary">{{ t(values.privacy === 'public' ? 'connector.privacy_public_help' : 'connector.privacy_private_help') }}</p>
    </FormSection>
  </FormPage>
</template>
