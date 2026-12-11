<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { usePush } from '@/composables/usePush'
import { useTrans } from '@/composables/useTrans'
import { log } from '@/lib/log'
import { useAuthStore } from '@/stores/auth'

const DISMISSED_KEY = 'ada:push-prompt-dismissed-at'
const SESSION_KEY = 'ada:push-prompt-shown'
const PASSKEY_SESSION_KEY = 'ada:passkey-prompt-shown'
const PASSKEY_FOREVER_KEY = 'ada:passkey-prompt-dismissed'
const SNOOZE_MS = 7 * 24 * 60 * 60 * 1000

const { t } = useTrans()
const auth = useAuthStore()
const push = usePush()
const ready = ref(false)
const closed = ref(false)
const busy = ref(false)

// storage can be blocked (private window): treat it as "nothing remembered"
function read(storage: Storage | undefined, key: string): string | null {
  try {
    return storage?.getItem(key) ?? null
  } catch {
    return null
  }
}
function write(storage: Storage | undefined, key: string, value: string): void {
  try {
    storage?.setItem(key, value)
  } catch {
    // nothing to remember it with
  }
}

// one dialog at a time: wait until the passkey prompt has been answered (or never applies)
const passkeyDone = () => auth.session?.passkey_prompt_eligible !== true || read(localStorage, PASSKEY_FOREVER_KEY) !== null || read(sessionStorage, PASSKEY_SESSION_KEY) !== null

const eligible = computed(() => {
  const key = auth.session?.vapid_public_key
  if (!ready.value || !key || push.permission.value !== 'default') return false
  if (read(sessionStorage, SESSION_KEY) !== null) return false
  const dismissedAt = Number(read(localStorage, DISMISSED_KEY))
  return !(dismissedAt > 0 && Date.now() - dismissedAt < SNOOZE_MS)
})
const open = computed(() => eligible.value && !closed.value && passkeyDone())

function dismiss(): void {
  write(localStorage, DISMISSED_KEY, String(Date.now()))
  closed.value = true
}

async function enable(): Promise<void> {
  const key = auth.session?.vapid_public_key
  if (!key || busy.value) return
  busy.value = true
  try {
    await push.subscribe(key)
  } catch (e) {
    // the profile page offers the same switch and shows errors; this only leaves a trace of why it failed here
    log.warn('Enabling push notifications from the prompt failed', {}, e)
  } finally {
    busy.value = false
    closed.value = true
  }
}

const onKeydown = (event: KeyboardEvent) => event.key === 'Escape' && open.value && dismiss()
onMounted(async () => {
  await push.refresh()
  ready.value = true
  if (eligible.value) write(sessionStorage, SESSION_KEY, '1')
  document.addEventListener('keydown', onKeydown)
})
onBeforeUnmount(() => document.removeEventListener('keydown', onKeydown))
</script>

<template>
  <div v-if="open" class="fixed inset-0 z-50 flex items-end justify-center p-4 pb-safe sm:items-center" role="dialog" aria-modal="true" aria-labelledby="notification-prompt-title">
    <div class="absolute inset-x-0 bottom-0 top-[var(--status-bar-sampler-h,0px)] bg-scrim" aria-hidden="true" @click="dismiss" />
    <div class="surface-card relative z-10 w-full max-w-sm p-6">
      <div class="mb-4 flex h-10 w-10 items-center justify-center rounded-full bg-brand/10"><Icon name="lucide:bell" class="h-5 w-5 text-brand" /></div>
      <h2 id="notification-prompt-title" class="mb-1 text-base font-semibold text-ink">{{ t('notification.prompt.title') }}</h2>
      <p class="mb-5 text-sm text-ink-secondary">{{ t('notification.prompt.description') }}</p>
      <div class="flex flex-col gap-2 sm:flex-row">
        <Button class="w-full sm:flex-1" :disabled="busy" @click="enable">{{ t('notification.prompt.enable') }}</Button>
        <Button variant="secondary" class="w-full sm:flex-1" @click="dismiss">{{ t('notification.prompt.later') }}</Button>
      </div>
    </div>
  </div>
</template>
