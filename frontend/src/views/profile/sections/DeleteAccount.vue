<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { api, ApiError, call } from '@/api/client'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import { useForm } from '@/composables/useForm'
import { useTrans } from '@/composables/useTrans'
import { useAuthStore } from '@/stores/auth'

const { t } = useTrans()
const auth = useAuthStore()
const router = useRouter()
const form = useForm()
const open = ref(false)
const values = reactive({ email: '', password: '' })
const email = auth.session!.user.email ?? ''
// an account with no password proves itself with a recent sign-in, which the server checks
const hasPassword = auth.session!.user.has_password !== false
// typing the address is the "are you sure": the password (or the recent sign-in) is what the server checks
const confirmed = computed(() => values.email.trim().toLowerCase() === email.toLowerCase())

function close(): void {
  open.value = false
  form.reset()
  Object.assign(values, { email: '', password: '' })
}

async function remove(): Promise<void> {
  if (!confirmed.value) return
  let reauth = false
  const done = await form.submit(async () => {
    try {
      await call(api.DELETE('/api/web/me', { body: { password: values.password } }))
    } catch (e) {
      if (!(e instanceof ApiError && e.status === 403 && e.code === 'reauth_required')) throw e
      reauth = true
    }
  })
  if (reauth) {
    await router.push({ name: 'login', query: { reauth: '1', redirect: '/profile#security' } })
  } else if (done) {
    auth.clear()
    await router.push({ name: 'login' })
  }
}
</script>

<template>
  <div class="flex items-center justify-between gap-4 pt-4 shadow-[0_-1px_0_var(--color-line)]">
    <div>
      <p class="text-sm font-medium text-ink">{{ t('profile.delete_account.label') }}</p>
      <p class="text-caption text-ink-secondary">{{ t('profile.delete_account.help') }}</p>
    </div>
    <Button v-if="!open" variant="danger" @click="open = true">{{ t('common.delete') }}</Button>
  </div>

  <form v-if="open" class="flex flex-col gap-4 rounded-lg bg-fill p-4" @submit.prevent="remove">
    <p class="text-sm text-ink">{{ t('profile.delete_account.warning') }}</p>
    <Field :label="t('profile.delete_account.email', { email })" for="delete_account_email" required>
      <Input id="delete_account_email" v-model="values.email" type="email" required autocomplete="off" />
    </Field>
    <Field v-if="hasPassword" :label="t('form.user.password.current')" for="delete_account_password" required :errors="form.fieldErrors('password')">
      <Input id="delete_account_password" v-model="values.password" type="password" required autocomplete="current-password" />
    </Field>
    <p v-if="form.formError" role="alert" class="text-sm text-danger-ink">{{ form.formError }}</p>
    <div class="flex justify-end gap-2">
      <Button type="button" variant="ghost" @click="close">{{ t('common.cancel') }}</Button>
      <Button type="submit" variant="danger" :disabled="!confirmed || form.submitting">{{ t('profile.delete_account.submit') }}</Button>
    </div>
  </form>
</template>
