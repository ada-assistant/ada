<script setup lang="ts">
import { reactive } from 'vue'
import { useRouter } from 'vue-router'
import { api, call } from '@/api/client'
import FormPage from '@/components/layout/FormPage.vue'
import Field from '@/components/ui/Field.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Input from '@/components/ui/Input.vue'
import SwitchField from '@/components/ui/SwitchField.vue'
import { useForm } from '@/composables/useForm'
import { useTrans } from '@/composables/useTrans'
import { withReauth } from '@/lib/reauth'
import { useToastStore } from '@/stores/toasts'

const { t } = useTrans()
const router = useRouter()
const toasts = useToastStore()
const form = useForm()
// the quotas are left to the instance's defaults unless typed
const values = reactive({ email: '', first_name: '', last_name: '', is_admin: false, input_quota: '', output_quota: '' })

const quota = (value: string): number | null => (value.trim() === '' ? null : Number(value))

async function submit(): Promise<void> {
  let id: number | null = null
  let emailSent = true
  const ok = await form.submit(async () => {
    const created = await withReauth(() =>
      call(
        api.POST('/api/web/admin/users', {
          body: { email: values.email.trim(), first_name: values.first_name.trim() || null, last_name: values.last_name.trim() || null, is_admin: values.is_admin, input_quota: quota(values.input_quota), output_quota: quota(values.output_quota) },
        }),
      ),
    )
    id = created.user.id
    emailSent = created.email_sent
  })
  if (!ok || id === null) return
  if (emailSent) toasts.success(t('admin.users.flash.created'))
  else toasts.error(t('admin.users.flash.created_without_email'))
  await router.push({ name: 'admin-user', params: { id } })
}
</script>

<template>
  <FormPage
    form-id="admin-user-form"
    :parent-label="t('admin.tab.users')"
    :parent-to="{ name: 'admin-section', params: { section: 'users' } }"
    :current="t('admin.users.new')"
    :title="t('admin.users.new')"
    :description="t('admin.users.new_help')"
    :cancel-to="{ name: 'admin-section', params: { section: 'users' } }"
    :submit-label="t('admin.users.create')"
    :submitting="form.submitting"
    :form-error="form.formError"
    @submit="submit"
  >
    <FormSection :title="t('admin.users.identity')">
      <Field :label="t('form.user.email')" for="email" required :errors="form.fieldErrors('email')">
        <Input id="email" v-model="values.email" type="email" required maxlength="180" autocomplete="off" :invalid="form.fieldErrors('email').length > 0" />
      </Field>
      <div class="field-grid">
        <Field :label="t('form.user.first_name')" for="first_name" :errors="form.fieldErrors('first_name')">
          <Input id="first_name" v-model="values.first_name" maxlength="100" autocomplete="off" />
        </Field>
        <Field :label="t('form.user.last_name')" for="last_name" :errors="form.fieldErrors('last_name')">
          <Input id="last_name" v-model="values.last_name" maxlength="100" autocomplete="off" />
        </Field>
      </div>
      <Field :label="t('admin.users.is_admin')" for="is_admin" inline :help="t('admin.users.is_admin_help')">
        <SwitchField id="is_admin" v-model="values.is_admin" />
      </Field>
    </FormSection>
    <FormSection :title="t('admin.users.quotas')" :description="t('admin.users.quotas_help')">
      <div class="field-grid">
        <Field :label="t('profile.quota.input')" for="input_quota" :errors="form.fieldErrors('input_quota')">
          <Input id="input_quota" v-model="values.input_quota" type="number" min="0" step="1" inputmode="numeric" :placeholder="t('admin.users.quota_default')" />
        </Field>
        <Field :label="t('profile.quota.output')" for="output_quota" :errors="form.fieldErrors('output_quota')">
          <Input id="output_quota" v-model="values.output_quota" type="number" min="0" step="1" inputmode="numeric" :placeholder="t('admin.users.quota_default')" />
        </Field>
      </div>
    </FormSection>
  </FormPage>
</template>
