<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, call } from '@/api/client'
import AuthShell from '@/components/auth/AuthShell.vue'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Icon from '@/components/ui/Icon.vue'
import { useForm } from '@/composables/useForm'
import { useTrans } from '@/composables/useTrans'
import { useToastStore } from '@/stores/toasts'

const { t } = useTrans()
const route = useRoute()
const router = useRouter()
const toasts = useToastStore()
const form = useForm()

// the token is read once, then dropped from the URL so it cannot leak through history or a Referer
const token = ref(String(route.params.token ?? ''))
const password = ref('')
const confirmation = ref('')
const mismatch = computed(() => confirmation.value !== '' && confirmation.value !== password.value)

onMounted(() => void router.replace({ name: 'reset-password' }))

async function submit(): Promise<void> {
  if (mismatch.value) return
  const ok = await form.submit(() => call(api.POST('/api/web/reset-password/reset', { body: { token: token.value, password: password.value } })))
  if (ok) {
    toasts.success(t('reset_password.save_password'))
    await router.push({ name: 'login' })
  }
}
</script>

<template>
  <AuthShell :title="t('reset_password.new_password.heading')" :help="t('reset_password.new_password.help')">
    <template #icon><Icon name="lucide:shield-check" class="h-7 w-7 text-brand" /></template>
    <form class="space-y-5" @submit.prevent="submit">
      <Field :label="t('form.user.password.new')" for="password" required :errors="[...form.fieldErrors('password'), ...form.fieldErrors('token')]">
        <input id="password" v-model="password" type="password" required autocomplete="new-password" class="field-control" />
      </Field>
      <Field :label="t('form.user.password.confirm')" for="confirmation" required :errors="mismatch ? [t('form.user.password.mismatch')] : []">
        <input id="confirmation" v-model="confirmation" type="password" required autocomplete="new-password" class="field-control" />
      </Field>
      <p v-if="form.formError" role="alert" class="text-sm text-danger-ink">{{ form.formError }}</p>
      <Button type="submit" class="w-full" :disabled="form.submitting">{{ t('reset_password.save_password') }}</Button>
    </form>
  </AuthShell>
</template>
