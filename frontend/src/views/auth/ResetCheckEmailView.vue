<script setup lang="ts">
import { RouterLink } from 'vue-router'
import AuthShell from '@/components/auth/AuthShell.vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'

const { t } = useTrans()
</script>

<template>
  <AuthShell :title="t('reset_password.check_email.heading')" :help="t('reset_password.check_email.body')">
    <template #icon><Icon name="lucide:mail-check" class="h-7 w-7 text-brand" /></template>
    <div class="text-center">
      <p class="text-sm text-ink-secondary">{{ t('reset_password.check_email.help', { time: '1 hour' }) }}</p>
      <RouterLink :to="{ name: 'login' }" class="mt-6 inline-block text-sm text-brand transition hover:text-brand-hover">{{ t('reset_password.back_to_login') }}</RouterLink>
    </div>
  </AuthShell>
</template>
