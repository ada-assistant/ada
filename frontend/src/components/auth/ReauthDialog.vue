<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue'
import { useRoute } from 'vue-router'
import { authenticateWithPasskey, isCeremonyAborted } from '@/api/passkeys'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import { answerReauth, reauthState } from '@/lib/reauth'
import { type LoginOutcome, useAuthStore } from '@/stores/auth'
import TotpStep from './TotpStep.vue'

const { t } = useTrans()
const auth = useAuthStore()
const route = useRoute()
const dialog = useTemplateRef<HTMLDialogElement>('dialog')

const email = computed(() => auth.session?.user.email ?? '')
const methods = computed(() => auth.session?.sign_in_methods ?? { password: true, passkey: false, sso: [] })
const ssoOnly = computed(() => !methods.value.password && !methods.value.passkey)

const password = ref('')
const error = ref<string | null>(null)
const submitting = ref(false)
const totp = ref(false)

function reset(): void {
  password.value = ''
  error.value = null
  submitting.value = false
  totp.value = false
}

watch(
  () => reauthState.open,
  async (open) => {
    await nextTick()
    if (open && !dialog.value?.open) dialog.value?.showModal()
    if (!open && dialog.value?.open) dialog.value.close()
  },
  { immediate: true },
)

function close(): void {
  reset()
  answerReauth(false)
}

async function settle(attempt: () => Promise<LoginOutcome>): Promise<void> {
  error.value = null
  submitting.value = true
  try {
    const outcome = await attempt()
    if (outcome.status === 'error') error.value = outcome.message
    else if (outcome.status === 'totp') totp.value = true
    else {
      reset()
      answerReauth(true)
    }
  } finally {
    submitting.value = false
  }
}

const submit = () => settle(() => auth.login(email.value, password.value, false, { reauth: true }))
const submitCode = (code: string) => settle(() => auth.verifyTotp(code, false, { reauth: true }))

function backToPassword(): void {
  totp.value = false
  password.value = ''
  error.value = null
}

async function passkey(): Promise<void> {
  error.value = null
  try {
    await authenticateWithPasskey(false, { username: email.value })
    await auth.load()
    reset()
    answerReauth(true)
  } catch (e) {
    if (!isCeremonyAborted(e)) error.value = t('login.passkey.error')
  }
}

// a full navigation: the provider answers with redirects. The action is not replayed, the page comes back here
function sso(id: string): void {
  const query = new URLSearchParams({ reauth: '1', redirect: route.fullPath })
  window.location.assign(`/api/web/login/sso/${encodeURIComponent(id)}?${query}`)
}
</script>

<template>
  <dialog ref="dialog" class="modal reauth-dialog" @cancel.prevent="close" @click.self="close">
    <div class="modal-panel reauth-dialog-panel">
      <h2 class="text-lg font-semibold text-ink">{{ t('reauth.title') }}</h2>
      <p class="mt-1 text-sm text-ink-secondary">{{ t(ssoOnly ? 'reauth.sso_notice' : 'reauth.notice') }}</p>
      <p class="mt-3 text-sm font-medium text-ink" data-reauth-email>{{ email }}</p>
      <div v-if="error" role="alert" class="mt-3 rounded-lg ring-1 ring-danger-line bg-danger-soft px-4 py-3 text-sm text-danger-ink">{{ error }}</div>

      <div class="mt-4">
        <TotpStep v-if="totp" :submitting="submitting" @submit="submitCode" @back="backToPassword" />
        <template v-else>
          <form v-if="methods.password" class="space-y-4" @submit.prevent="submit">
            <input type="text" :value="email" autocomplete="username" class="sr-only" tabindex="-1" aria-hidden="true" readonly />
            <div class="field-row">
              <label for="reauthPassword" class="field-row-label required">{{ t('login.field.password') }}</label>
              <div class="field-row-control">
                <input id="reauthPassword" v-model="password" type="password" required autofocus autocomplete="current-password" class="field-control" />
              </div>
            </div>
            <Button type="submit" class="w-full" :disabled="submitting">{{ t('reauth.submit') }}</Button>
          </form>
          <div class="mt-3 flex flex-col gap-2">
            <Button v-if="methods.passkey" variant="secondary" class="w-full" data-reauth-passkey @click="passkey">
              <Icon name="lucide:fingerprint" class="h-4 w-4" />
              {{ t('login.passkey.submit') }}
            </Button>
            <Button v-for="provider in methods.sso" :key="provider.id" variant="secondary" class="w-full" @click="sso(provider.id)">
              <Icon :name="provider.icon" class="h-4 w-4" />
              {{ t('login.sso.submit', { provider: provider.label }) }}
            </Button>
          </div>
        </template>
      </div>

      <div v-if="!totp" class="mt-4 flex justify-end">
        <Button type="button" variant="ghost" data-reauth-cancel @click="close">{{ t('common.cancel') }}</Button>
      </div>
    </div>
  </dialog>
</template>
