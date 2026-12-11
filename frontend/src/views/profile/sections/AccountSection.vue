<script setup lang="ts">
import { reactive } from 'vue'
import { api, call } from '@/api/client'
import Field from '@/components/ui/Field.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Input from '@/components/ui/Input.vue'
import { useAutosave } from '@/composables/useAutosave'
import { useForm } from '@/composables/useForm'
import { useReauth } from '@/composables/useReauth'
import { useTrans } from '@/composables/useTrans'
import { useAuthStore } from '@/stores/auth'

const { t } = useTrans()
const auth = useAuthStore()
const form = useForm()
const reauth = useReauth('/profile')
const user = auth.session!.user
const values = reactive({ first_name: user.first_name ?? '', last_name: user.last_name ?? '', email: user.email ?? '' })
type Name = keyof typeof values

const autosaves = Object.fromEntries(
  (Object.keys(values) as Name[]).map((name) => [
    name,
    useAutosave<string>({
      initial: values[name],
      success: t('toast.profile_saved'),
      save: async (value) => {
        try {
          await call(api.PATCH('/api/web/me', { body: { [name]: value } as never }))
        } catch (e) {
          // a new e-mail address needs a recent sign-in: the field goes back to the saved one meanwhile
          await reauth(e)
          throw e
        }
        await auth.load()
      },
      onInvalid: (violations) => (form.errors = violations),
      onRevert: (previous) => (values[name] = previous),
    }),
  ]),
) as Record<Name, ReturnType<typeof useAutosave<string>>>

function save(name: Name): void {
  form.reset()
  void autosaves[name].commit(values[name].trim())
}
</script>

<template>
  <FormSection id="account" :title="t('profile.section.personal_info')" :description="t('profile.account.help')">
    <div class="field-grid">
      <Field :label="t('form.user.first_name')" for="first_name" :errors="form.fieldErrors('first_name')">
        <Input id="first_name" v-model="values.first_name" type="text" autocomplete="given-name" :invalid="form.fieldErrors('first_name').length > 0" @blur="save('first_name')" />
      </Field>
      <Field :label="t('form.user.last_name')" for="last_name" :errors="form.fieldErrors('last_name')">
        <Input id="last_name" v-model="values.last_name" type="text" autocomplete="family-name" :invalid="form.fieldErrors('last_name').length > 0" @blur="save('last_name')" />
      </Field>
    </div>
    <Field :label="t('form.user.email')" for="email" required :errors="form.fieldErrors('email')">
      <Input id="email" v-model="values.email" type="email" required autocomplete="email" :invalid="form.fieldErrors('email').length > 0" @blur="save('email')" />
    </Field>
  </FormSection>
</template>
