<script setup lang="ts">
import { computed, ref } from 'vue'
import { ApiError, api, call } from '@/api/client'
import Banner from '@/components/ui/Banner.vue'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import QrCode from '@/components/ui/QrCode.vue'
import { confirm } from '@/composables/useConfirm'
import { useForm } from '@/composables/useForm'
import { useReauth } from '@/composables/useReauth'
import { useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { formatDate } from '@/lib/dates'
import { useToastStore } from '@/stores/toasts'

const { t, locale } = useTrans()
const toasts = useToastStore()
const form = useForm()
const reauth = useReauth('/profile#security')
const { data: status, reload } = useRequest(() => call(api.GET('/api/web/me/totp')))

const setup = ref<{ secret: string; otpauth_uri: string } | null>(null)
const code = ref('')
// readable once: the API only keeps their hashes
const recoveryCodes = ref<string[] | null>(null)
const copied = ref(false)

const summary = computed(() => {
  if (!status.value?.enabled) return t('profile.totp.help')
  return t('profile.totp.enabled', { date: status.value.enabled_at ? formatDate(status.value.enabled_at, locale.value, { dateStyle: 'long' }) : '', count: status.value.recovery_codes_left })
})

// every change needs a recent sign-in: through the login form once, then straight back here
async function fresh<T>(action: () => Promise<T>): Promise<T | undefined> {
  try {
    return await action()
  } catch (e) {
    if (await reauth(e)) return undefined
    if (!(e instanceof ApiError)) throw e
    toasts.error(e.message)
    return undefined
  }
}

async function start(): Promise<void> {
  setup.value = (await fresh(() => call(api.POST('/api/web/me/totp/setup')))) ?? null
}

function cancel(): void {
  setup.value = null
  code.value = ''
  form.reset()
}

async function enable(): Promise<void> {
  let codes: string[] | undefined
  const done = await form.submit(async () => {
    try {
      codes = (await call(api.POST('/api/web/me/totp/enable', { body: { code: code.value } }))).recovery_codes
    } catch (e) {
      if (!(await reauth(e))) throw e
    }
  })
  if (!done || !codes) return
  cancel()
  recoveryCodes.value = codes
  await reload()
}

async function regenerate(): Promise<void> {
  if (!(await confirm(t('profile.totp.regenerate_confirm'), { label: t('profile.totp.regenerate') }))) return
  const result = await fresh(() => call(api.POST('/api/web/me/totp/recovery-codes')))
  if (!result) return
  recoveryCodes.value = result.recovery_codes
  await reload()
}

async function disable(): Promise<void> {
  if (!(await confirm(t('profile.totp.disable_confirm'), { variant: 'danger', label: t('profile.totp.disable') }))) return
  if ((await fresh(() => call(api.DELETE('/api/web/me/totp')).then(() => true))) !== true) return
  recoveryCodes.value = null
  toasts.success(t('profile.totp.flash.disabled'))
  await reload()
}

async function copy(): Promise<void> {
  try {
    await navigator.clipboard.writeText((recoveryCodes.value ?? []).join('\n'))
  } catch {
    return
  }
  copied.value = true
}

function dismissCodes(): void {
  recoveryCodes.value = null
  copied.value = false
}
</script>

<template>
  <div class="flex items-center justify-between gap-4 pt-4 shadow-[0_-1px_0_var(--color-line)]">
    <div>
      <p class="text-sm font-medium text-ink">{{ t('profile.totp.title') }}</p>
      <p class="text-caption text-ink-secondary">{{ summary }}</p>
    </div>
    <div v-if="status && !setup" class="flex shrink-0 items-center gap-2">
      <template v-if="status.enabled">
        <Button variant="ghost" size="sm" @click="regenerate">{{ t('profile.totp.regenerate') }}</Button>
        <Button variant="secondary" @click="disable">{{ t('profile.totp.disable') }}</Button>
      </template>
      <Button v-else variant="secondary" @click="start">{{ t('profile.totp.setup') }}</Button>
    </div>
  </div>

  <form v-if="setup" class="flex flex-col gap-4 rounded-lg bg-fill p-4" data-totp-setup @submit.prevent="enable">
    <p class="text-sm text-ink-secondary">{{ t('profile.totp.scan') }}</p>
    <div class="flex flex-wrap items-center gap-4">
      <QrCode :value="setup.otpauth_uri" :label="t('profile.totp.qr_label')" class="h-40 w-40 shrink-0" />
      <div class="min-w-0 flex-1">
        <p class="text-caption text-ink-secondary">{{ t('profile.totp.manual') }}</p>
        <code class="mt-1 block break-all font-mono text-sm text-ink select-all" data-totp-secret>{{ setup.secret }}</code>
      </div>
    </div>
    <Field :label="t('profile.totp.code')" for="totp_code" required :errors="form.fieldErrors('code')">
      <Input id="totp_code" v-model="code" required inputmode="numeric" autocomplete="one-time-code" class="max-w-40" />
    </Field>
    <p v-if="form.formError" role="alert" class="text-sm text-danger-ink">{{ form.formError }}</p>
    <div class="flex justify-end gap-2">
      <Button type="button" variant="ghost" @click="cancel">{{ t('common.cancel') }}</Button>
      <Button type="submit" :disabled="form.submitting">{{ t('profile.totp.enable') }}</Button>
    </div>
  </form>

  <div v-if="recoveryCodes" class="flex flex-col gap-4 rounded-lg bg-fill p-4" data-totp-recovery>
    <Banner tone="warning" icon="lucide:triangle-alert">{{ t('profile.totp.recovery_notice') }}</Banner>
    <ul class="grid grid-cols-2 gap-x-6 gap-y-1 font-mono text-sm text-ink select-all">
      <li v-for="recoveryCode in recoveryCodes" :key="recoveryCode">{{ recoveryCode }}</li>
    </ul>
    <div class="flex justify-end gap-2">
      <Button type="button" variant="ghost" @click="copy"><Icon :name="copied ? 'lucide:check' : 'lucide:copy'" />{{ t('profile.totp.copy') }}</Button>
      <Button type="button" @click="dismissCodes">{{ t('profile.totp.saved') }}</Button>
    </div>
  </div>
</template>
