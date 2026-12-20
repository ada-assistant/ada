<script setup lang="ts">
import { onMounted, ref } from 'vue'
import FormSection from '@/components/ui/FormSection.vue'
import Select from '@/components/ui/Select.vue'
import SkeletonText from '@/components/ui/SkeletonText.vue'
import SwitchField from '@/components/ui/SwitchField.vue'
import { usePreferencesForm } from '@/composables/usePreferencesForm'
import { usePush } from '@/composables/usePush'
import { useTrans } from '@/composables/useTrans'
import { useAuthStore } from '@/stores/auth'
import { useToastStore } from '@/stores/toasts'

const { t } = useTrans()
const toasts = useToastStore()
const push = usePush()
const pushBusy = ref(false)
const session = useAuthStore().session!
const vapidKey = session.vapid_public_key

const { values, save } = usePreferencesForm({ notification_email: session.user.notification_email })
const emailChoices = ['never', 'fallback', 'always'] as const

onMounted(() => void push.refresh())

async function togglePush(enable: boolean): Promise<void> {
  pushBusy.value = true
  try {
    if (enable) await push.subscribe(vapidKey!)
    else await push.unsubscribe()
    if (push.subscribed.value === enable) toasts.success(t(enable ? 'toast.push_on' : 'toast.push_off'))
  } catch (e) {
    toasts.error(e instanceof Error ? e.message : String(e))
  } finally {
    pushBusy.value = false
  }
}

const row = 'grid items-center gap-x-6 gap-y-2 py-3.5 [grid-template-columns:repeat(auto-fit,minmax(220px,1fr))] shadow-[0_-1px_0_var(--color-line)] first:shadow-none first:pt-0'
</script>

<template>
  <FormSection id="notifications" :title="t('profile.tab.notifications')" :description="t('profile.notifications.help')">
    <div :class="row">
      <div>
        <label for="notification_email" class="text-sm font-medium text-ink">{{ t('form.user.notification_email') }}</label>
        <p class="text-caption text-ink-secondary">{{ t('profile.preferences.notification_email_help') }}</p>
      </div>
      <Select id="notification_email" v-model="values.notification_email" @change="save">
        <option v-for="choice in emailChoices" :key="choice" :value="choice">{{ t(`enum.notification_email.${choice}`) }}</option>
      </Select>
    </div>

    <div :class="[row, '[grid-template-columns:1fr_auto]!']">
      <div>
        <label for="push" class="text-sm font-medium text-ink">{{ t('profile.section.push_notifications') }}</label>
        <SkeletonText v-if="vapidKey && !push.ready.value" class="text-caption" width="w-40" />
        <p v-else class="text-caption text-ink-secondary">
          {{ !vapidKey ? t('profile.section.push_not_configured') : push.subscribed.value ? t('profile.preferences.push_on') : t('profile.preferences.push_off') }}
        </p>
      </div>
      <SwitchField id="push" :model-value="push.subscribed.value" :disabled="!vapidKey || !push.ready.value || pushBusy || push.permission.value === 'unsupported'" @update:model-value="togglePush" />
    </div>
  </FormSection>
</template>
