<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, call } from '@/api/client'
import type { components } from '@/api/schema'
import FormPage from '@/components/layout/FormPage.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Input from '@/components/ui/Input.vue'
import Progress from '@/components/ui/Progress.vue'
import UsageRows from '@/components/usage/UsageRows.vue'
import SwitchField from '@/components/ui/SwitchField.vue'
import { confirm } from '@/composables/useConfirm'
import { useForm } from '@/composables/useForm'
import { guarded } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { formatDate, formatNumber } from '@/lib/dates'
import { formatUsageMonth } from '@/lib/usage'
import { withReauth } from '@/lib/reauth'
import { timeAgo } from '@/lib/timeAgo'
import { useAuthStore } from '@/stores/auth'
import { useToastStore } from '@/stores/toasts'

type AdminUser = components['schemas']['AdminUserResource']

const { t, locale } = useTrans()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const toasts = useToastStore()
const form = useForm()

const id = computed(() => String(route.params.id))
const path = computed(() => ({ params: { path: { id: id.value } } }))
const user = ref<AdminUser | null>(null)
const loading = ref(true)
const values = reactive({ email: '', first_name: '', last_name: '', is_admin: false, input_quota: '', output_quota: '' })
const deleting = ref('')
const months = ref<components['schemas']['AdminUsageResource'] | null>(null)

// the last six months, this one included
async function loadMonths(): Promise<void> {
  const now = new Date()
  const from = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() - 5, 1)).toISOString().slice(0, 10)
  await guarded(async () => {
    months.value = await call(api.GET('/api/web/admin/usage', { params: { query: { from, group_by: 'month', user: Number(id.value) } } }))
  })
}

const isSelf = computed(() => user.value?.id === auth.session?.user.id)
const nf = (value: number) => formatNumber(value, locale.value)
const usage = computed(() => {
  const u = user.value
  if (!u) return []
  const row = (label: string, used: number, quota: number) => ({ label, used, quota, percent: quota > 0 ? Math.min(100, Math.round((used / quota) * 100)) : 100 })
  return [row(t('profile.quota.input'), u.input_used, u.input_quota), row(t('profile.quota.output'), u.output_used, u.output_quota)]
})
const signIn = computed(() => {
  const methods = user.value?.sign_in
  if (!methods) return []
  return [
    methods.has_password ? t('admin.users.sign_in.password') : '',
    methods.passkeys > 0 ? t('admin.users.sign_in.passkeys', { count: methods.passkeys }) : '',
    methods.totp ? t('admin.users.sign_in.totp') : '',
    ...methods.sso.map((provider) => t('admin.users.sign_in.sso', { provider })),
  ].filter(Boolean)
})

function show(loaded: AdminUser): void {
  user.value = loaded
  Object.assign(values, {
    email: loaded.email,
    first_name: loaded.first_name ?? '',
    last_name: loaded.last_name ?? '',
    is_admin: loaded.is_admin,
    input_quota: String(loaded.input_quota),
    output_quota: String(loaded.output_quota),
  })
}

onMounted(async () => {
  try {
    show(await call(api.GET('/api/web/admin/users/{id}', path.value)))
    void loadMonths()
  } catch {
    toasts.error(t('admin.users.not_found'))
    await router.replace({ name: 'admin-section', params: { section: 'users' } })
  } finally {
    loading.value = false
  }
})

async function submit(): Promise<void> {
  const ok = await form.submit(async () => {
    const body = {
      email: values.email.trim(),
      first_name: values.first_name.trim(),
      last_name: values.last_name.trim(),
      // its own role is not offered: the server would refuse it
      is_admin: isSelf.value ? null : values.is_admin,
      input_quota: Number(values.input_quota),
      output_quota: Number(values.output_quota),
    }
    show(await withReauth(() => call(api.PATCH('/api/web/admin/users/{id}', { ...path.value, body }))))
  })
  if (ok) toasts.success(t('admin.users.flash.saved'))
}

// the question is confirmed with the name of the act: nothing here deletes anything
async function act(action: () => Promise<AdminUser>, flash: string, question?: { message: string; label: string }): Promise<void> {
  if (question && !(await confirm(question.message, { label: question.label }))) return
  if (await guarded(async () => show(await withReauth(action)))) toasts.success(flash)
}

const block = () => act(() => call(api.POST('/api/web/admin/users/{id}/block', path.value)), t('admin.users.flash.blocked'), { message: t('admin.users.block_confirm'), label: t('admin.users.block') })
const unblock = () => act(() => call(api.POST('/api/web/admin/users/{id}/unblock', path.value)), t('admin.users.flash.unblocked'))
const resetQuota = () =>
  act(() => call(api.POST('/api/web/admin/users/{id}/reset-quota', path.value)), t('admin.users.flash.quota_reset'), { message: t('admin.users.reset_quota_confirm'), label: t('admin.users.reset_quota') })
const disableTotp = () =>
  act(() => call(api.DELETE('/api/web/admin/users/{id}/totp', path.value)), t('admin.users.flash.totp_removed'), { message: t('admin.users.totp_confirm'), label: t('admin.users.totp_remove') })

async function remove(): Promise<void> {
  if (deleting.value.trim().toLowerCase() !== user.value?.email.toLowerCase()) return
  if (!(await guarded(() => withReauth(() => call(api.DELETE('/api/web/admin/users/{id}', path.value)))))) return
  toasts.success(t('admin.users.flash.deleted'))
  await router.push({ name: 'admin-section', params: { section: 'users' } })
}
</script>

<template>
  <FormPage
    form-id="admin-user-form"
    :parent-label="t('admin.tab.users')"
    :parent-to="{ name: 'admin-section', params: { section: 'users' } }"
    :current="user?.name || user?.email || ''"
    :title="user?.name || user?.email || ''"
    :description="user ? t('admin.users.created_at', { date: user.created_at ? formatDate(user.created_at, locale, { dateStyle: 'long' }) : '—' }) : null"
    :cancel-to="{ name: 'admin-section', params: { section: 'users' } }"
    :submit-label="t('common.save')"
    :submitting="form.submitting"
    :loading="loading"
    :form-error="form.formError"
    @submit="submit"
  >
    <FormSection :title="t('admin.users.identity')">
      <template v-if="user" #aside>
        <Badge v-if="user.is_blocked" variant="danger">{{ t('admin.users.badge.blocked') }}</Badge>
        <Badge v-else-if="user.is_admin" variant="brand">{{ t('admin.users.badge.admin') }}</Badge>
      </template>
      <Field :label="t('form.user.email')" for="email" required :help="t('admin.users.email_help')" :errors="form.fieldErrors('email')">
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
      <Field :label="t('admin.users.is_admin')" for="is_admin" inline :help="isSelf ? t('admin.users.is_admin_self') : t('admin.users.is_admin_help')">
        <SwitchField id="is_admin" v-model="values.is_admin" :disabled="isSelf" />
      </Field>
    </FormSection>

    <FormSection :title="t('admin.users.quotas')" :description="t('admin.users.quotas_help')">
      <div class="field-grid">
        <Field :label="t('profile.quota.input')" for="input_quota" required :errors="form.fieldErrors('input_quota')">
          <Input id="input_quota" v-model="values.input_quota" type="number" min="0" step="1" required inputmode="numeric" />
        </Field>
        <Field :label="t('profile.quota.output')" for="output_quota" required :errors="form.fieldErrors('output_quota')">
          <Input id="output_quota" v-model="values.output_quota" type="number" min="0" step="1" required inputmode="numeric" />
        </Field>
      </div>
      <div v-for="row in usage" :key="row.label">
        <div class="mb-1.5 flex items-center justify-between text-meta">
          <span class="text-ink-secondary">{{ row.label }}</span>
          <span class="font-medium text-ink tabular-nums">{{ nf(row.used) }} / {{ nf(row.quota) }}</span>
        </div>
        <Progress :percent="row.percent" />
      </div>
      <template #footer>
        <Button type="button" variant="secondary" @click="resetQuota">{{ t('admin.users.reset_quota') }}</Button>
      </template>
    </FormSection>

    <FormSection v-if="months && months.rows.length > 0" :title="t('admin.users.usage_months')">
      <UsageRows :rows="months.rows" :currency="months.currency" :name="(row) => formatUsageMonth(row.key, locale)" />
    </FormSection>

    <FormSection v-if="user" :title="t('admin.users.access')" :description="user.last_seen_at ? t('admin.users.last_seen', { when: timeAgo(user.last_seen_at) }) : t('admin.users.never_seen')">
      <p class="text-sm text-ink">{{ signIn.length > 0 ? signIn.join(' · ') : t('admin.users.sign_in.none') }}</p>
      <div v-if="user.sign_in?.totp" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
        <div class="min-w-0 flex-1 basis-56">
          <p class="text-sm font-medium text-ink">{{ t('admin.users.totp') }}</p>
          <p class="text-caption text-ink-secondary">{{ t('admin.users.totp_help') }}</p>
        </div>
        <Button type="button" variant="secondary" @click="disableTotp">{{ t('admin.users.totp_remove') }}</Button>
      </div>
      <div v-if="!isSelf" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
        <div class="min-w-0 flex-1 basis-56">
          <p class="text-sm font-medium text-ink">{{ t(user.is_blocked ? 'admin.users.unblock' : 'admin.users.block') }}</p>
          <p class="text-caption text-ink-secondary">{{ t(user.is_blocked ? 'admin.users.unblock_help' : 'admin.users.block_help') }}</p>
        </div>
        <Button v-if="user.is_blocked" type="button" variant="secondary" @click="unblock">{{ t('admin.users.unblock') }}</Button>
        <Button v-else type="button" variant="secondary" @click="block">{{ t('admin.users.block') }}</Button>
      </div>
    </FormSection>

    <FormSection v-if="user && !isSelf" :title="t('admin.users.delete')" :description="t('admin.users.delete_help')">
      <Field :label="t('profile.delete_account.email', { email: user.email })" for="delete_email">
        <Input id="delete_email" v-model="deleting" type="email" autocomplete="off" />
      </Field>
      <template #footer>
        <Button type="button" variant="danger" :disabled="deleting.trim().toLowerCase() !== user.email.toLowerCase()" @click="remove">{{ t('admin.users.delete') }}</Button>
      </template>
    </FormSection>
  </FormPage>
</template>
