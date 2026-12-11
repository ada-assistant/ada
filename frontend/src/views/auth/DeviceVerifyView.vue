<script setup lang="ts">
import { ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { ApiError, api, call } from '@/api/client'
import type { components } from '@/api/schema'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Field from '@/components/ui/Field.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Icon from '@/components/ui/Icon.vue'
import ListingHeader from '@/components/ui/ListingHeader.vue'
import PageBody from '@/components/ui/PageBody.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import { useForm } from '@/composables/useForm'
import { useTrans } from '@/composables/useTrans'
import { formatDateTime } from '@/lib/dates'

type Verification = components['schemas']['DeviceVerificationResource']

const { t, locale } = useTrans()
const route = useRoute()
const router = useRouter()
const form = useForm()

const code = ref(String(route.query.user_code ?? ''))
const request = ref<Verification | null>(null)
const outcome = ref<'approved' | 'denied' | null>(null)
const deviceName = ref('')
const acting = ref(false)

// a login older than 15 minutes is bounced to the form once, then straight back here
async function reauth(e: unknown): Promise<boolean> {
  if (e instanceof ApiError && e.status === 403 && e.code === 'reauth_required') {
    const back = router.resolve({ query: { ...route.query, ...(code.value !== '' && { user_code: code.value }) } }).fullPath
    await router.push({ name: 'login', query: { reauth: '1', redirect: back } })
    return true
  }
  return false
}

async function submit(): Promise<void> {
  // useForm swallows an ApiError, so the reauth check lives inside the action
  const ok = await form.submit(async () => {
    try {
      request.value = await call(api.POST('/api/web/devices/verify', { body: { user_code: code.value } }))
    } catch (e) {
      if (!(await reauth(e))) throw e
    }
  })
  if (!ok && form.formError === null && form.errors.user_code === undefined) form.formError = t('device_verify.flash.invalid_code')
}

async function decide(approve: boolean): Promise<void> {
  if (!request.value) return
  acting.value = true
  try {
    const id = String(request.value.id)
    if (approve) {
      const device = await call(api.POST('/api/web/devices/verify/{id}/approve', { params: { path: { id } } }))
      deviceName.value = device.name
    } else {
      await call(api.POST('/api/web/devices/verify/{id}/deny', { params: { path: { id } } }))
    }
    outcome.value = approve ? 'approved' : 'denied'
  } catch (e) {
    if (await reauth(e)) return
    if (e instanceof ApiError && e.status === 409) {
      // not typed in this session, or already decided: start over from the code form
      request.value = null
      form.formError = t('device_verify.flash.invalid_code')
      return
    }
    throw e
  } finally {
    acting.value = false
  }
}
</script>

<template>
  <PageHeader />
  <PageBody>
    <template v-if="outcome">
      <EmptyState
        :icon="outcome === 'approved' ? 'lucide:check-circle-2' : 'lucide:circle-x'"
        :title="t(`device_verify.${outcome}.title`)"
        :description="t(`device_verify.${outcome}.help`, { name: deviceName })"
      />
      <div v-if="outcome === 'approved'" class="mt-6 flex justify-center">
        <Button :as="RouterLink" :to="{ name: 'profile', hash: '#devices' }" variant="secondary">{{ t('device_verify.approved.manage_devices') }}</Button>
      </div>
    </template>

    <template v-else-if="request">
      <ListingHeader :title="t('device_verify.confirm.title')" :description="t('device_verify.confirm.help')" />
      <FormSection :title="request.device_name">
        <dl class="grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2">
          <div>
            <dt class="text-xs text-ink-tertiary">{{ t('device_verify.confirm.field.platform') }}</dt>
            <dd class="text-sm text-ink">{{ request.platform }}</dd>
          </div>
          <div>
            <dt class="text-xs text-ink-tertiary">{{ t('device_verify.confirm.field.ip') }}</dt>
            <dd class="text-sm text-ink">{{ request.ip ?? '—' }}</dd>
          </div>
          <div>
            <dt class="text-xs text-ink-tertiary">{{ t('device_verify.confirm.field.requested_at') }}</dt>
            <dd class="text-sm text-ink">{{ request.created_at ? formatDateTime(request.created_at, locale) : '—' }}</dd>
          </div>
        </dl>
        <template #footer>
          <div class="flex items-center gap-3">
            <Button :disabled="acting" @click="decide(true)"><Icon name="lucide:check" class="h-4 w-4" />{{ t('device_verify.confirm.approve') }}</Button>
            <Button variant="ghost" :disabled="acting" @click="decide(false)">{{ t('device_verify.confirm.deny') }}</Button>
          </div>
        </template>
      </FormSection>
    </template>

    <template v-else>
      <ListingHeader :title="t('device_verify.form.title')" :description="t('device_verify.form.help')" />
      <FormSection>
        <form class="space-y-5" @submit.prevent="submit">
          <Field :label="t('device_verify.form.field.code')" for="userCode" required :errors="form.fieldErrors('user_code')">
            <input
              id="userCode"
              v-model="code"
              type="text"
              required
              autofocus
              autocapitalize="characters"
              autocomplete="off"
              placeholder="XXXX-XXXX"
              maxlength="9"
              class="field-control text-center text-lg font-mono tracking-widest"
            />
          </Field>
          <p v-if="form.formError" role="alert" class="text-sm text-danger-ink">{{ form.formError }}</p>
          <Button type="submit" class="w-full" :disabled="form.submitting">{{ t('device_verify.form.submit') }}</Button>
        </form>
      </FormSection>
    </template>
  </PageBody>
</template>
