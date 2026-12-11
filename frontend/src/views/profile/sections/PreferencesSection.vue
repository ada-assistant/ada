<script setup lang="ts">
import { nextTick, onMounted, reactive, ref } from 'vue'
import { api, call } from '@/api/client'
import FormSection from '@/components/ui/FormSection.vue'
import SegmentedControl from '@/components/ui/SegmentedControl.vue'
import SegmentedOption from '@/components/ui/SegmentedOption.vue'
import Select from '@/components/ui/Select.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import SkeletonText from '@/components/ui/SkeletonText.vue'
import SwitchField from '@/components/ui/SwitchField.vue'
import Textarea from '@/components/ui/Textarea.vue'
import { useAutosave } from '@/composables/useAutosave'
import { usePush } from '@/composables/usePush'
import { useShortcuts } from '@/composables/useShortcuts'
import { setLocale, useTrans } from '@/composables/useTrans'
import { useAuthStore } from '@/stores/auth'
import { type ThemeMode, useThemeStore } from '@/stores/theme'
import { useTiersStore } from '@/stores/tiers'
import { useToastStore } from '@/stores/toasts'

const { t } = useTrans()
const auth = useAuthStore()
const theme = useThemeStore()
const tiers = useTiersStore()
const toasts = useToastStore()
const push = usePush()
// this device's keyboard, not the account: kept in localStorage
const shortcuts = useShortcuts()
const pushBusy = ref(false)
const vapidKey = auth.session!.vapid_public_key
const user = auth.session!.user

// the theme belongs to this device first: what is applied now, not what the account last saved
const values = reactive({ theme: theme.mode, locale: user.locale ?? '', timezone: user.timezone ?? '', notification_email: user.notification_email, default_tier: user.default_tier ?? '', instructions: user.instructions ?? '' })
const INSTRUCTIONS_MAX = 2000
// each language named in itself, so it stays readable whatever the current locale is
const locales = Object.keys(import.meta.glob('../../../locales/*.json')).map((path) => /\/(\w+)\.json$/.exec(path)![1])
const nameOf = (code: string) => {
  const name = new Intl.DisplayNames([code], { type: 'language' }).of(code) ?? code
  return name.charAt(0).toLocaleUpperCase(code) + name.slice(1)
}

// the current value stays selectable even when this engine's list does not know it (e.g. a legacy alias)
const emailChoices = ['never', 'fallback', 'always'] as const
const timezones = [...new Set(['UTC', ...(Intl.supportedValuesOf?.('timeZone') ?? []), ...(user.timezone ? [user.timezone] : [])])].sort()

onMounted(() => {
  void tiers.load()
  void push.refresh()
})

const autosave = useAutosave({
  initial: { ...values },
  success: t('toast.preferences_saved'),
  save: async (next) => {
    // '' resets locale / timezone / default_tier to "automatic", and clears the instructions
    await call(api.PATCH('/api/web/me/preferences', { body: next as never }))
    await auth.load()
    await setLocale(auth.session?.user.locale)
  },
  onRevert: (previous) => {
    Object.assign(values, previous)
    theme.set(previous.theme)
  },
})
// after the tick, so a v-model on the same event has already written the new value
const save = () => void nextTick(() => autosave.commit({ ...values }))

// the theme applies the moment it is picked, and is saved with the rest
function pickTheme(mode: ThemeMode): void {
  values.theme = mode
  theme.set(mode)
  save()
}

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
  <FormSection id="preferences" :title="t('profile.section.preferences')" :description="t('profile.preferences.help')">
    <div :class="row">
      <div>
        <p class="text-sm font-medium text-ink">{{ t('form.user.theme') }}</p>
        <p class="text-caption text-ink-secondary">{{ t('profile.preferences.theme_help') }}</p>
      </div>
      <SegmentedControl inline>
        <SegmentedOption v-for="mode in (['system', 'light', 'dark'] as ThemeMode[])" :key="mode" :active="values.theme === mode" @click="pickTheme(mode)">
          {{ t(`enum.theme.${mode}`) }}
        </SegmentedOption>
      </SegmentedControl>
    </div>

    <div :class="row">
      <div>
        <label for="locale" class="text-sm font-medium text-ink">{{ t('form.user.locale') }}</label>
        <p class="text-caption text-ink-secondary">{{ t('profile.preferences.locale_help') }}</p>
      </div>
      <Select id="locale" v-model="values.locale" @change="save">
        <option value="">{{ t('common.default') }}</option>
        <option v-for="code in locales" :key="code" :value="code">{{ nameOf(code) }}</option>
      </Select>
    </div>

    <div :class="row">
      <div>
        <label for="timezone" class="text-sm font-medium text-ink">{{ t('form.user.timezone') }}</label>
        <p class="text-caption text-ink-secondary">{{ t('profile.preferences.timezone_help') }}</p>
      </div>
      <Select id="timezone" v-model="values.timezone" @change="save">
        <option value="">{{ t('common.default') }}</option>
        <option v-for="zone in timezones" :key="zone" :value="zone">{{ zone }}</option>
      </Select>
    </div>

    <div :class="row">
      <div>
        <label for="notification_email" class="text-sm font-medium text-ink">{{ t('form.user.notification_email') }}</label>
        <p class="text-caption text-ink-secondary">{{ t('profile.preferences.notification_email_help') }}</p>
      </div>
      <Select id="notification_email" v-model="values.notification_email" @change="save">
        <option v-for="choice in emailChoices" :key="choice" :value="choice">{{ t(`enum.notification_email.${choice}`) }}</option>
      </Select>
    </div>

    <div v-if="!tiers.loaded || tiers.tiers.length > 1" :class="row">
      <div>
        <label for="default_tier" class="text-sm font-medium text-ink">{{ t('form.user.default_tier') }}</label>
        <p class="text-caption text-ink-secondary">{{ t('profile.preferences.tier_help') }}</p>
      </div>
      <Skeleton v-if="!tiers.loaded" data-skeleton-control class="h-9 w-full pointer-coarse:h-11" />
      <Select v-else id="default_tier" v-model="values.default_tier" @change="save">
        <option value="">{{ t('common.default') }}</option>
        <option v-for="tier in tiers.tiers" :key="tier.name" :value="tier.name">{{ tier.label }}</option>
      </Select>
    </div>

    <div class="py-3.5 shadow-[0_-1px_0_var(--color-line)]">
      <label for="instructions" class="text-sm font-medium text-ink">{{ t('profile.preferences.instructions.label') }}</label>
      <p class="text-caption text-ink-secondary">{{ t('profile.preferences.instructions.help') }}</p>
      <Textarea id="instructions" v-model="values.instructions" class="mt-2" rows="4" :maxlength="INSTRUCTIONS_MAX" :placeholder="t('profile.preferences.instructions.placeholder')" aria-describedby="instructions-count" @change="save" />
      <p id="instructions-count" class="mt-1 text-right text-caption text-ink-secondary tabular-nums">{{ values.instructions.length }} / {{ INSTRUCTIONS_MAX }}</p>
    </div>

    <div :class="[row, '[grid-template-columns:1fr_auto]!', 'pointer-coarse:hidden']">
      <div>
        <label for="single_key_shortcuts" class="text-sm font-medium text-ink">{{ t('shortcuts.single_key.label') }}</label>
        <p class="text-caption text-ink-secondary">{{ t('shortcuts.single_key.help') }}</p>
      </div>
      <SwitchField id="single_key_shortcuts" :model-value="shortcuts.singleKeyEnabled.value" @update:model-value="shortcuts.setSingleKeyEnabled" />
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
