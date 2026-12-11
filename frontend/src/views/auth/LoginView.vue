<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, call } from '@/api/client'
import { authenticateWithPasskey, forgetPasskeySignIn, isCeremonyAborted, lastSignInUsedPasskey } from '@/api/passkeys'
import LoginShowcase from '@/components/auth/LoginShowcase.vue'
import ThemeToggle from '@/components/auth/ThemeToggle.vue'
import AdaLogo from '@/components/ui/AdaLogo.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import { knownSsoError } from '@/lib/sso'
import { safeRedirect } from '@/lib/redirect'
import { type LoginOutcome, useAuthStore } from '@/stores/auth'

const { t } = useTrans()
const auth = useAuthStore()
const route = useRoute()
const router = useRouter()

const username = ref('')
const password = ref('')
const remember = ref(false)
const error = ref<string | null>(null)
const passkeyError = ref(false)
const submitting = ref(false)
// set once the password was accepted for an account with an authenticator app
const totp = ref(false)
const recovery = ref(false)
const code = ref('')
const reauth = route.query.reauth === '1'
const providers = ref<{ id: string; label: string; icon: string }[]>([])

async function done(): Promise<void> {
  await auth.load()
  await router.push(safeRedirect(route.query.redirect) ?? { name: 'new' })
}

async function settle(attempt: () => Promise<LoginOutcome>): Promise<void> {
  error.value = null
  submitting.value = true
  try {
    const outcome = await attempt()
    if (outcome.status !== 'error') forgetPasskeySignIn()
    if (outcome.status === 'error') error.value = outcome.message
    else if (outcome.status === 'totp') totp.value = true
    else await router.push(safeRedirect(route.query.redirect) ?? { name: 'new' })
  } finally {
    submitting.value = false
  }
}

const submit = () => settle(() => auth.login(username.value, password.value, remember.value))
const submitCode = () => settle(() => auth.verifyTotp(code.value, remember.value))

function backToPassword(): void {
  totp.value = false
  recovery.value = false
  code.value = ''
  password.value = ''
  error.value = null
}

async function passkey(conditional: boolean): Promise<void> {
  passkeyError.value = false
  try {
    await authenticateWithPasskey(conditional)
    await done()
  } catch (e) {
    // an abandoned ceremony (or the conditional prompt superseded by a click) is not an error
    if (!isCeremonyAborted(e) && !conditional) passkeyError.value = true
  }
}

// opens the prompt on arrival; Safari refuses it without a gesture and the person may dismiss it:
// either way fall back to the autofill, silently
async function autoPasskey(): Promise<void> {
  try {
    await authenticateWithPasskey(false)
  } catch {
    void passkey(true)
    return
  }
  await done()
}

// a full navigation, not a fetch: the provider answers with redirects the browser has to follow
function sso(id: string): void {
  forgetPasskeySignIn()
  const query = new URLSearchParams()
  const redirect = safeRedirect(route.query.redirect)
  if (typeof redirect === 'string') query.set('redirect', redirect)
  if (remember.value) query.set('remember', '1')
  if (reauth) query.set('reauth', '1')
  window.location.assign(`/api/web/login/sso/${encodeURIComponent(id)}${query.size > 0 ? `?${query}` : ''}`)
}

async function loadProviders(): Promise<void> {
  try {
    providers.value = (await call(api.GET('/api/web/login/sso'))).providers
  } catch {
    // the password and the passkey stay: a login page does not depend on the optional buttons
  }
}

// the return of a failed SSO sign-in: say why once, and keep what the person was doing in the address
function showSsoError(): void {
  const code = route.query.sso_error
  if (typeof code !== 'string') return
  error.value = t(`login.sso.error.${knownSsoError(code)}`)
  const query = { ...route.query }
  delete query.sso_error
  void router.replace({ query })
}

onMounted(() => {
  showSsoError()
  void loadProviders()
  // conditional UI: the browser offers the account's passkeys from the email field's autofill
  void (lastSignInUsedPasskey() ? autoPasskey() : passkey(true))
})
</script>

<template>
  <div class="app-bg-auth relative h-app overflow-y-auto">
    <div class="absolute right-4 top-4 z-10 pt-safe"><ThemeToggle /></div>
    <div class="grid min-h-full grid-cols-1 lg:grid-cols-[1.2fr_1fr]">
      <div class="m-3 hidden flex-col overflow-hidden rounded-[14px] bg-surface-2 ring-1 ring-line lg:flex">
        <div class="flex flex-1 items-center justify-center px-8"><LoginShowcase /></div>
        <div class="px-10 pb-10">
          <h2 class="mb-1.5 text-2xl font-semibold tracking-tight text-ink">{{ t('login.tagline') }}</h2>
          <p class="max-w-md text-body text-ink-secondary">{{ t('login.description') }}</p>
        </div>
      </div>

      <div class="flex items-center justify-center px-6 py-12 lg:px-16">
        <div class="w-full max-w-sm">
          <AdaLogo class="mb-8 text-xl" />
          <div class="mb-6">
            <h1 class="text-2xl font-semibold text-ink">{{ t('login.heading') }}</h1>
            <p class="mt-1 text-sm text-ink-secondary">{{ t('login.welcome_back') }}</p>
          </div>

          <div v-if="reauth" class="mb-5 flex items-start gap-3 rounded-lg ring-1 ring-brand/20 bg-brand/10 px-4 py-3 text-sm text-ink">
            <Icon name="lucide:shield-check" class="mt-0.5 h-4 w-4 shrink-0 text-brand" />
            <span>{{ t('login.reauth_notice') }}</span>
          </div>
          <div v-if="error" role="alert" class="mb-5 rounded-lg ring-1 ring-danger-line bg-danger-soft px-4 py-3 text-sm text-danger-ink">{{ error }}</div>

          <form v-if="totp" class="space-y-5" data-totp @submit.prevent="submitCode">
            <p class="text-sm text-ink-secondary">{{ t(recovery ? 'login.totp.recovery_notice' : 'login.totp.notice') }}</p>
            <div class="field-row">
              <label for="inputTotp" class="field-row-label required">{{ t(recovery ? 'login.totp.recovery_field' : 'login.totp.field') }}</label>
              <div class="field-row-control">
                <!-- keyed: the browser keeps the numeric keypad of an input it already focused -->
                <input id="inputTotp" :key="String(recovery)" v-model="code" type="text" required autofocus autocomplete="one-time-code" :inputmode="recovery ? 'text' : 'numeric'" autocapitalize="none" spellcheck="false" class="field-control" />
              </div>
            </div>
            <Button type="submit" class="w-full" :disabled="submitting">{{ t('login.totp.submit') }}</Button>
            <div class="flex items-center justify-between text-sm">
              <Button type="button" variant="ghost" size="sm" data-totp-back @click="backToPassword">{{ t('common.back') }}</Button>
              <Button type="button" variant="ghost" size="sm" data-totp-switch @click="((recovery = !recovery), (code = ''))">{{ t(recovery ? 'login.totp.use_app' : 'login.totp.use_recovery') }}</Button>
            </div>
          </form>

          <template v-else>
            <form class="space-y-5" @submit.prevent="submit">
              <div class="field-row">
                <label for="inputEmail" class="field-row-label required">{{ t('login.field.email') }}</label>
                <div class="field-row-control">
                  <input id="inputEmail" v-model="username" type="email" required autofocus autocomplete="username webauthn" class="field-control" />
                </div>
              </div>
              <div class="field-row">
                <label for="inputPassword" class="field-row-label required">{{ t('login.field.password') }}</label>
                <div class="field-row-control">
                  <input id="inputPassword" v-model="password" type="password" required autocomplete="current-password" class="field-control" />
                </div>
              </div>
              <div class="flex items-center gap-2">
                <input id="rememberMe" v-model="remember" type="checkbox" class="h-4 w-4 cursor-pointer" />
                <label for="rememberMe" class="text-sm text-ink-secondary cursor-pointer">{{ t('login.remember_me') }}</label>
              </div>
              <Button type="submit" class="w-full" :disabled="submitting">{{ t('login.submit') }}</Button>
            </form>

            <div class="my-5 flex items-center gap-3 text-xs text-ink-tertiary">
              <span class="flex-1 h-px bg-line" />
              {{ t('login.or') }}
              <span class="flex-1 h-px bg-line" />
            </div>

            <Button v-for="provider in providers" :key="provider.id" variant="secondary" class="mb-2 w-full" @click="sso(provider.id)">
              <Icon :name="provider.icon" class="h-4 w-4" />
              {{ t('login.sso.submit', { provider: provider.label }) }}
            </Button>

            <!-- outside the password form on purpose: its `required` fields would block the ceremony -->
            <Button variant="secondary" class="w-full" @click="passkey(false)">
              <Icon name="lucide:fingerprint" class="h-4 w-4" />
              {{ t('login.passkey.submit') }}
            </Button>
            <p v-if="passkeyError" class="mt-2 text-center text-xs text-danger-ink">{{ t('login.passkey.error') }}</p>

            <p class="mt-5 text-center text-sm">
              <RouterLink :to="{ name: 'reset-request' }" class="text-brand transition hover:text-brand-hover">{{ t('login.forgot_password') }}</RouterLink>
            </p>
          </template>
        </div>
      </div>
    </div>
  </div>
</template>
