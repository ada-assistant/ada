<script setup lang="ts">
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, call } from '@/api/client'
import FormPage from '@/components/layout/FormPage.vue'
import Field from '@/components/ui/Field.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import { useForm } from '@/composables/useForm'
import { useTrans } from '@/composables/useTrans'
import { syncReason } from '@/lib/sourceSync'
import { useToastStore } from '@/stores/toasts'

const { t } = useTrans()
const route = useRoute()
const router = useRouter()
const toasts = useToastStore()
const form = useForm()
const id = computed(() => (typeof route.params.id === 'string' ? route.params.id : null))
const values = reactive({ label: '', url: '' })
const loading = ref(id.value !== null)
const providers = ['google', 'icloud', 'office365', 'nextcloud', 'generic']
const openProvider = ref<string | null>('google')
// each provider's steps are one translated line per step
const detailRoute = (target: string) => ({ name: 'calendar', params: { id: target } })
const cancelTo = computed(() => (id.value ? detailRoute(id.value) : { name: 'customize', query: { tab: 'calendars' } }))
const steps = (provider: string) => t(`calendar.provider.${provider}.steps`).split('\n')

// the link is checked 600 ms after the last keystroke; a slower answer to an older link is dropped
const check = ref<{ valid: boolean; count: number; reason: string } | null>(null)
let debounce: ReturnType<typeof setTimeout> | undefined
let latest = 0

watch(
  () => values.url,
  (url) => {
    clearTimeout(debounce)
    latest++
    check.value = null
    if (!url.trim()) return
    const current = latest
    debounce = setTimeout(async () => {
      try {
        const result = await call(api.POST('/api/web/calendars/validate', { body: { url } }))
        if (current === latest) check.value = { valid: result.valid, count: result.upcoming_count, reason: syncReason(result.error) }
      } catch {
        // a 422 (malformed URL) or a throttled call: the submit reports it, the hint just stays quiet
      }
    }, 600)
  },
)
onUnmounted(() => clearTimeout(debounce))

// an unreadable link reads as the field's own error, capitalised like the server's
const urlErrors = computed(() => {
  const reason = check.value && !check.value.valid ? check.value.reason : null
  return [...form.fieldErrors('url'), ...(reason ? [reason.charAt(0).toUpperCase() + reason.slice(1)] : [])]
})

onMounted(async () => {
  if (!id.value) return
  try {
    const { calendars } = await call(api.GET('/api/web/calendars'))
    values.label = calendars.find((c) => String(c.id) === id.value)?.label ?? ''
  } finally {
    loading.value = false
  }
})

async function submit(): Promise<void> {
  // the feed URL is a capability secret: the API never returns it, so a blank field on edit keeps the stored one
  const body = { label: values.label, url: values.url || null }
  let target = id.value
  const ok = await form.submit(async () => {
    if (id.value) {
      await call(api.PUT('/api/web/calendars/{id}', { params: { path: { id: id.value } }, body }))
    } else {
      target = String((await call(api.POST('/api/web/calendars', { body }))).id ?? '')
    }
  })
  if (!ok) return
  toasts.success(t(id.value ? 'calendar.flash.updated' : 'calendar.flash.created'))
  await router.push(target ? detailRoute(target) : { name: 'customize', query: { tab: 'calendars' } })
}
</script>

<template>
  <FormPage
    form-id="calendar-form"
    :parent-label="t('sidebar.section.customize')"
    :parent-to="{ name: 'customize', query: { tab: 'calendars' } }"
    :current="id ? t('calendar.edit') : t('calendar.new')"
    :title="id ? t('calendar.edit') : t('calendar.new')"
    :description="t('calendar.form.intro')"
    :cancel-to="cancelTo"
    :submit-label="id ? t('common.save') : t('common.add')"
    :submitting="form.submitting"
    :loading="loading"
    :form-error="form.formError"
    @submit="submit"
  >
    <FormSection :title="t('calendar.form.section_connection')" :description="t('calendar.form.section_connection_help')">
      <Field :label="t('calendar.form.label')" for="label" required :help="t('calendar.form.label_help')" :errors="form.fieldErrors('label')">
        <Input id="label" v-model="values.label" required maxlength="255" :invalid="form.fieldErrors('label').length > 0" />
      </Field>
      <Field :label="t('calendar.form.url')" for="url" skeleton="none" :required="!id" :help="t('calendar.form.url_help')" :errors="urlErrors">
        <Input id="url" v-model="values.url" type="url" :required="!id" autocomplete="off" :invalid="urlErrors.length > 0" />
      </Field>
      <p v-if="check?.valid" role="status" class="flex items-center gap-1.5 text-meta text-success-ink"><Icon name="lucide:circle-check" class="h-4 w-4 shrink-0" />{{ t('calendar.valid', { count: check.count }) }}</p>
    </FormSection>

    <FormSection :title="t('calendar.form.where')" :description="t('calendar.form.provider_hint')">
      <div class="flex flex-col gap-1">
        <div v-for="provider in providers" :key="provider" :class="['rounded-lg', openProvider === provider && 'bg-fill']">
          <button
            type="button"
            class="flex h-9 w-full items-center justify-between gap-3 rounded-lg px-3 text-left text-body-sm font-medium text-ink transition-colors hover:bg-hover"
            :aria-expanded="openProvider === provider"
            :aria-controls="`provider-${provider}`"
            @click="openProvider = openProvider === provider ? null : provider"
          >
            {{ t(`calendar.provider.${provider}.name`) }}
            <Icon name="lucide:chevron-down" :class="['h-4 w-4 shrink-0 text-ink-tertiary transition-transform', openProvider === provider && 'rotate-180']" />
          </button>
          <ol v-show="openProvider === provider" :id="`provider-${provider}`" class="list-decimal space-y-1 pr-3 pb-3 pl-8 text-meta leading-relaxed text-ink-secondary">
            <li v-for="step in steps(provider)" :key="step">{{ step }}</li>
          </ol>
        </div>
      </div>
    </FormSection>
  </FormPage>
</template>
