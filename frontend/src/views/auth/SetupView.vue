<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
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

// the token is the fragment, which no server ever receives; read once, then dropped from the history
const token = ref(new URLSearchParams(route.hash.slice(1)).get('token') ?? '')
const values = reactive({ email: '', first_name: '', last_name: '', password: '' })
const confirmation = ref('')
const mismatch = computed(() => confirmation.value !== '' && confirmation.value !== values.password)

onMounted(async () => {
  void router.replace({ name: 'setup' })
  // set up already, by this form or from the console: nothing to do here
  try {
    if (!(await call(api.GET('/api/web/setup'))).required) await router.replace({ name: 'login' })
  } catch {
    // the form says what is wrong when it is sent
  }
})

async function submit(): Promise<void> {
  if (mismatch.value) return
  const ok = await form.submit(() => call(api.POST('/api/web/setup', { body: { ...values, token: token.value } })))
  if (ok) {
    toasts.success(t('setup.done'))
    await router.push({ name: 'login' })
  }
}
</script>

<template>
  <AuthShell :title="t('setup.heading')" :help="t('setup.help')">
    <template #icon><Icon name="lucide:shield-check" class="h-7 w-7 text-brand" /></template>
    <p v-if="!token" data-no-token class="text-sm text-ink-secondary text-pretty">{{ t('setup.no_token') }}</p>
    <form v-else class="space-y-5" @submit.prevent="submit">
      <Field :label="t('form.user.email')" for="email" required :errors="form.fieldErrors('email')">
        <input id="email" v-model="values.email" type="email" required autocomplete="username" class="field-control" />
      </Field>
      <Field :label="t('form.user.first_name')" for="first_name" :errors="form.fieldErrors('first_name')">
        <input id="first_name" v-model="values.first_name" autocomplete="given-name" class="field-control" />
      </Field>
      <Field :label="t('form.user.last_name')" for="last_name" :errors="form.fieldErrors('last_name')">
        <input id="last_name" v-model="values.last_name" autocomplete="family-name" class="field-control" />
      </Field>
      <Field :label="t('form.user.password.new')" for="password" required :errors="form.fieldErrors('password')">
        <input id="password" v-model="values.password" type="password" required autocomplete="new-password" class="field-control" />
      </Field>
      <Field :label="t('form.user.password.confirm')" for="confirmation" required :errors="mismatch ? [t('form.user.password.mismatch')] : []">
        <input id="confirmation" v-model="confirmation" type="password" required autocomplete="new-password" class="field-control" />
      </Field>
      <p v-if="form.formError" role="alert" class="text-sm text-danger-ink">{{ form.formError }}</p>
      <Button type="submit" class="w-full" :disabled="form.submitting">{{ t('setup.submit') }}</Button>
    </form>
  </AuthShell>
</template>
