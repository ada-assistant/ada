<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import { useAuthStore } from '@/stores/auth'

const FOREVER_KEY = 'ada:passkey-prompt-dismissed'
const SESSION_KEY = 'ada:passkey-prompt-shown'
const { t } = useTrans()
const auth = useAuthStore()
const closed = ref(false)

// storage can be blocked (private window): the prompt then simply behaves as "not dismissed yet"
function read(storage: Storage | undefined, key: string): boolean {
  try {
    return storage?.getItem(key) !== null
  } catch {
    return false
  }
}
function write(storage: Storage | undefined, key: string): void {
  try {
    storage?.setItem(key, '1')
  } catch {
    // nothing to remember it with
  }
}

const open = computed(() => !closed.value && auth.session?.passkey_prompt_eligible === true && !read(localStorage, FOREVER_KEY) && !read(sessionStorage, SESSION_KEY))

function dismiss(): void {
  write(sessionStorage, SESSION_KEY)
  closed.value = true
}
function dismissForever(): void {
  write(localStorage, FOREVER_KEY)
  closed.value = true
}

const onKeydown = (event: KeyboardEvent) => event.key === 'Escape' && open.value && dismiss()
onMounted(() => document.addEventListener('keydown', onKeydown))
onBeforeUnmount(() => document.removeEventListener('keydown', onKeydown))
</script>

<template>
  <div v-if="open" class="fixed inset-0 z-50 flex items-end justify-center p-4 pb-safe sm:items-center" role="dialog" aria-modal="true" aria-labelledby="passkey-prompt-title">
    <div class="absolute inset-x-0 bottom-0 top-[var(--status-bar-sampler-h,0px)] bg-scrim" aria-hidden="true" @click="dismiss" />
    <div class="surface-card relative z-10 w-full max-w-sm p-6">
      <div class="mb-4 flex h-10 w-10 items-center justify-center rounded-full bg-brand/10"><Icon name="lucide:key-round" class="h-5 w-5 text-brand" /></div>
      <h2 id="passkey-prompt-title" class="mb-1 text-base font-semibold text-ink">{{ t('passkey.prompt.title') }}</h2>
      <p class="mb-5 text-sm text-ink-secondary">{{ t('passkey.prompt.description') }}</p>
      <div class="flex flex-col gap-2">
        <Button :as="RouterLink" :to="{ name: 'profile', hash: '#security' }" class="w-full" @click="dismiss">{{ t('passkey.prompt.create') }}</Button>
        <div class="flex flex-col gap-2 sm:flex-row">
          <Button variant="secondary" class="w-full sm:flex-1" @click="dismiss">{{ t('passkey.prompt.later') }}</Button>
          <Button variant="ghost" class="w-full sm:flex-1" @click="dismissForever">{{ t('passkey.prompt.never') }}</Button>
        </div>
      </div>
    </div>
  </div>
</template>
