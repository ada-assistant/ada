<script setup lang="ts">
import { WebAuthnError } from '@simplewebauthn/browser'
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, ApiError, call } from '@/api/client'
import { isCeremonyAborted, registerPasskey } from '@/api/passkeys'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Icon from '@/components/ui/Icon.vue'
import InlineEdit from '@/components/ui/InlineEdit.vue'
import Input from '@/components/ui/Input.vue'
import ItemList from '@/components/ui/ItemList.vue'
import ItemRow from '@/components/ui/ItemRow.vue'
import RowListSkeleton from '@/components/ui/skeleton/RowListSkeleton.vue'
import { confirm } from '@/composables/useConfirm'
import { useForm } from '@/composables/useForm'
import { guarded, useRequest } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { formatDate } from '@/lib/dates'
import { log } from '@/lib/log'
import { keepScroll } from '@/lib/pageScroll'
import { ReauthCancelled, withReauth } from '@/lib/reauth'
import { knownSsoError } from '@/lib/sso'
import { timeAgo } from '@/lib/timeAgo'
import { useAuthStore } from '@/stores/auth'
import { useToastStore } from '@/stores/toasts'
import DeleteAccount from './DeleteAccount.vue'
import SessionsSection from './SessionsSection.vue'
import TotpSection from './TotpSection.vue'

const { t, locale } = useTrans()
const auth = useAuthStore()
const toasts = useToastStore()
const router = useRouter()
const route = useRoute()
const form = useForm()
const fmt = (iso: string) => formatDate(iso, locale.value, { dateStyle: 'long' })

// only an explicit false: a session loaded before the flag existed has a password
const hasPassword = computed(() => auth.session?.user.has_password !== false)
const changed = computed(() => {
  if (!hasPassword.value) return t('profile.security.password_none')
  const at = auth.session?.user.password_changed_at
  return at ? t('profile.security.password_changed', { date: fmt(at) }) : t('profile.security.password_never')
})
const open = ref(false)
const password = reactive({ current_password: '', password: '', confirmation: '' })
const mismatch = computed(() => password.confirmation !== '' && password.confirmation !== password.password)

function closePassword(): void {
  open.value = false
  form.reset()
  Object.assign(password, { current_password: '', password: '', confirmation: '' })
}

// a way to sign in is only added or removed by someone who just proved who they are
const staleSession = (e: unknown): boolean => e instanceof ApiError && e.status === 403 && e.code === 'reauth_required'
const reauthenticate = () => router.push({ name: 'login', query: { reauth: '1', redirect: '/profile#security' } })

async function changePassword(): Promise<void> {
  if (mismatch.value) return
  let reauth = false
  const done = await form.submit(async () => {
    try {
      await call(api.POST('/api/web/me/password', { body: { current_password: password.current_password, password: password.password } }))
    } catch (e) {
      // a first password has no current one to check: a recent sign-in stands in for it
      if (!staleSession(e)) throw e
      reauth = true
    }
  })
  if (reauth) {
    await reauthenticate()
    return
  }
  if (!done) return
  closePassword()
  toasts.success(t('toast.password_saved'))
  await auth.load()
}

const { data, loading, reload } = useRequest(() => call(api.GET('/api/web/passkeys')))
const { data: identities, reload: reloadIdentities } = useRequest(() => call(api.GET('/api/web/me/identities')))

const { data: providers } = useRequest(() => call(api.GET('/api/web/login/sso')))
// one identity per provider: what is left to attach
const linkable = computed(() => (providers.value?.providers ?? []).filter((p) => !(identities.value?.identities ?? []).some((i) => i.provider === p.id)))

// the person signs in at the provider and comes back here: a full navigation, like the login page's
async function link(provider: string): Promise<void> {
  let reauth = false
  let url: string | null = null
  await guarded(async () => {
    try {
      url = (await call(api.POST('/api/web/me/identities/{provider}/link', { params: { path: { provider } } }))).authorization_url
    } catch (e) {
      if (!staleSession(e)) throw e
      reauth = true
    }
  })
  if (reauth) await reauthenticate()
  else if (url) window.location.assign(url)
}

// the return of an attachment the provider or Ada refused: say why once
onMounted(() => {
  const code = route.query.sso_error
  if (typeof code !== 'string') return
  toasts.error(t(`login.sso.error.${knownSsoError(code)}`))
  const query = { ...route.query }
  delete query.sso_error
  keepScroll()
  void router.replace({ query, hash: route.hash })
})

async function detach(id: number): Promise<void> {
  if (!(await confirm(t('profile.sso.detach_confirm')))) return
  let kept = false
  let reauth = false
  const done = await guarded(async () => {
    try {
      await call(api.DELETE('/api/web/me/identities/{id}', { params: { path: { id: String(id) } } }))
    } catch (e) {
      // the server's wording is English: the SPA says it in the person's language
      if (e instanceof ApiError && e.code === 'last_login_method') kept = true
      else if (staleSession(e)) reauth = true
      else throw e
    }
  })
  if (reauth) await reauthenticate()
  else if (kept) toasts.error(t('profile.sso.last_method'))
  else if (done) {
    toasts.success(t('profile.sso.flash.detached'))
    await reloadIdentities()
  }
}

function identityMeta(identity: { email?: string | null; last_used_at?: string | null }): string {
  return [identity.email, identity.last_used_at ? t('profile.passkey.last_used', { when: timeAgo(identity.last_used_at) }) : '']
    .filter(Boolean)
    .join(' · ')
}
const editing = ref<number | null>(null)
const draft = ref('')
const passkeyError = ref(false)

function startRename(id: number, label: string | null | undefined): void {
  editing.value = id
  draft.value = label ?? ''
}

async function rename(id: number): Promise<void> {
  if (await guarded(() => call(api.PATCH('/api/web/passkeys/{id}', { params: { path: { id: String(id) } }, body: { label: draft.value.trim() } })))) {
    editing.value = null
    toasts.success(t('profile.passkey.flash.renamed'))
    await reload()
  }
}

async function remove(id: number): Promise<void> {
  if (!(await confirm(t('profile.passkey.delete_confirm')))) return
  let kept = false
  let reauth = false
  const done = await guarded(async () => {
    try {
      await call(api.DELETE('/api/web/passkeys/{id}', { params: { path: { id: String(id) } } }))
    } catch (e) {
      if (e instanceof ApiError && e.code === 'last_login_method') kept = true
      else if (staleSession(e)) reauth = true
      else throw e
    }
  })
  if (reauth) await reauthenticate()
  else if (kept) toasts.error(t('profile.sso.last_method'))
  else if (done) {
    toasts.success(t('profile.passkey.flash.deleted'))
    await reload()
  }
}

async function add(): Promise<void> {
  passkeyError.value = false
  try {
    // a new way to sign in is only taken from somebody who signed in a moment ago
    await withReauth(registerPasskey)
    await reload()
  } catch (e) {
    if (isCeremonyAborted(e) || e instanceof ReauthCancelled) return
    passkeyError.value = true
    // the browser's own refusal (relying party, no authenticator, a dismissed sheet) never reaches the API
    log.warn('Adding a passkey failed', { name: e instanceof Error ? e.name : typeof e, code: e instanceof WebAuthnError ? e.code : undefined, status: e instanceof ApiError ? e.status : undefined }, e)
  }
}

function meta(passkey: { created_at?: string | null; last_used_at?: string | null }): string {
  return [
    passkey.created_at ? t('profile.passkey.created_at', { date: fmt(passkey.created_at) }) : '',
    passkey.last_used_at ? t('profile.passkey.last_used', { when: timeAgo(passkey.last_used_at) }) : '',
  ]
    .filter(Boolean)
    .join(' · ')
}
</script>

<template>
  <FormSection id="security" :title="t('profile.tab.security')">
    <div class="flex items-center justify-between gap-4">
      <div>
        <p class="text-sm font-medium text-ink">{{ t('profile.security.password') }}</p>
        <p class="text-caption text-ink-secondary">{{ changed }}</p>
      </div>
      <Button v-if="!open" variant="secondary" @click="open = true">{{ hasPassword ? t('common.edit') : t('profile.security.password_set') }}</Button>
    </div>

    <form v-if="open" class="flex flex-col gap-4 rounded-lg bg-fill p-4" @submit.prevent="changePassword">
      <Field v-if="hasPassword" :label="t('form.user.password.current')" for="current_password" required :errors="form.fieldErrors('current_password')">
        <Input id="current_password" v-model="password.current_password" type="password" required autocomplete="current-password" />
      </Field>
      <div class="field-grid">
        <Field :label="t('form.user.password.new')" for="new_password" required :errors="form.fieldErrors('password')">
          <Input id="new_password" v-model="password.password" type="password" required autocomplete="new-password" />
        </Field>
        <Field :label="t('form.user.password.confirm')" for="confirm_password" required :errors="mismatch ? [t('form.user.password.mismatch')] : []">
          <Input id="confirm_password" v-model="password.confirmation" type="password" required autocomplete="new-password" />
        </Field>
      </div>
      <p v-if="form.formError" role="alert" class="text-sm text-danger-ink">{{ form.formError }}</p>
      <div class="flex justify-end gap-2">
        <Button type="button" variant="ghost" @click="closePassword">{{ t('common.cancel') }}</Button>
        <Button type="submit" :disabled="form.submitting">{{ hasPassword ? t('profile.security.password_submit') : t('profile.security.password_set') }}</Button>
      </div>
    </form>

    <TotpSection />

    <div class="flex items-center justify-between gap-4 pt-4 shadow-[0_-1px_0_var(--color-line)]">
      <div>
        <p class="text-sm font-medium text-ink">{{ t('profile.section.passkeys') }}</p>
        <p class="text-caption text-ink-secondary">{{ t('profile.security.passkeys_help') }}</p>
      </div>
      <Button variant="secondary" @click="add"><Icon name="lucide:plus" />{{ t('common.add') }}</Button>
    </div>
    <p v-if="passkeyError" role="alert" class="text-xs text-danger-ink">{{ t('profile.passkey.add_error') }}</p>

    <RowListSkeleton v-if="loading" :count="2" :actions="2" />
    <ItemList v-else-if="data && data.passkeys.length > 0">
      <template v-for="passkey in data.passkeys" :key="passkey.id ?? 0">
        <li v-if="editing === passkey.id" class="px-4 py-2.5">
          <InlineEdit v-model="draft" :label="t('profile.passkey.label_field')" @save="rename(passkey.id as number)" @cancel="editing = null" />
        </li>
        <ItemRow v-else icon="lucide:fingerprint" :title="passkey.label || t('profile.passkey.default_label')" :meta="meta(passkey)">
          <template #actions>
            <Button variant="ghost" size="icon" :aria-label="t('common.rename')" @click="startRename(passkey.id as number, passkey.label)"><Icon name="lucide:pencil" class="h-4 w-4" /></Button>
            <Button variant="ghost" size="icon" :aria-label="t('common.delete')" @click="remove(passkey.id as number)"><Icon name="lucide:trash-2" class="h-4 w-4" /></Button>
          </template>
        </ItemRow>
      </template>
    </ItemList>

    <template v-if="(identities && identities.identities.length > 0) || linkable.length > 0">
      <div class="pt-4 shadow-[0_-1px_0_var(--color-line)]">
        <p class="text-sm font-medium text-ink">{{ t('profile.section.sso') }}</p>
        <p class="text-caption text-ink-secondary">{{ t('profile.security.sso_help') }}</p>
      </div>
      <ItemList>
        <ItemRow v-for="identity in identities?.identities ?? []" :key="identity.id" icon="lucide:log-in" :title="identity.provider_label" :meta="identityMeta(identity)">
          <template #actions>
            <Button variant="ghost" size="icon" :aria-label="t('profile.sso.detach')" @click="detach(identity.id)"><Icon name="lucide:unlink" class="h-4 w-4" /></Button>
          </template>
        </ItemRow>
        <ItemRow v-for="provider in linkable" :key="provider.id" :icon="provider.icon" :title="provider.label" muted>
          <template #actions>
            <Button variant="secondary" @click="link(provider.id)">{{ t('profile.sso.link') }}</Button>
          </template>
        </ItemRow>
      </ItemList>
    </template>

    <SessionsSection />

    <DeleteAccount />
  </FormSection>
</template>
