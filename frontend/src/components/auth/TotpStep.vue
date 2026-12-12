<script setup lang="ts">
import { ref } from 'vue'
import Button from '@/components/ui/Button.vue'
import { useTrans } from '@/composables/useTrans'

defineProps<{ submitting: boolean }>()
const emit = defineEmits<{ submit: [code: string]; back: [] }>()

const { t } = useTrans()
const recovery = ref(false)
const code = ref('')
</script>

<template>
  <form class="space-y-5" data-totp @submit.prevent="emit('submit', code)">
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
      <Button type="button" variant="ghost" size="sm" data-totp-back @click="emit('back')">{{ t('common.back') }}</Button>
      <Button type="button" variant="ghost" size="sm" data-totp-switch @click="((recovery = !recovery), (code = ''))">{{ t(recovery ? 'login.totp.use_app' : 'login.totp.use_recovery') }}</Button>
    </div>
  </form>
</template>
