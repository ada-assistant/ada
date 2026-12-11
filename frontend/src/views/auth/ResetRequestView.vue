<script setup lang="ts">
import { ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { api, call } from '@/api/client'
import AuthShell from '@/components/auth/AuthShell.vue'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Icon from '@/components/ui/Icon.vue'
import { useForm } from '@/composables/useForm'
import { useTrans } from '@/composables/useTrans'

const { t } = useTrans()
const router = useRouter()
const form = useForm()
const email = ref('')

async function submit(): Promise<void> {
  const ok = await form.submit(() => call(api.POST('/api/web/reset-password/request', { body: { email: email.value } })))
  if (ok) await router.push({ name: 'reset-check-email' })
}
</script>

<template>
  <AuthShell :title="t('reset_password.forgot_password.heading')" :help="t('reset_password.forgot_password.help')">
    <template #icon><Icon name="lucide:key-round" class="h-7 w-7 text-brand" /></template>
    <form class="space-y-5" @submit.prevent="submit">
      <Field :label="t('form.user.email')" for="email" required :errors="form.fieldErrors('email')">
        <input id="email" v-model="email" type="email" required autocomplete="email" class="field-control" />
      </Field>
      <p v-if="form.formError" role="alert" class="text-sm text-danger-ink">{{ form.formError }}</p>
      <Button type="submit" class="w-full" :disabled="form.submitting">{{ t('reset_password.send_link') }}</Button>
    </form>
    <p class="mt-5 text-center text-sm">
      <RouterLink :to="{ name: 'login' }" class="text-brand transition hover:text-brand-hover">{{ t('reset_password.back_to_login') }}</RouterLink>
    </p>
  </AuthShell>
</template>
