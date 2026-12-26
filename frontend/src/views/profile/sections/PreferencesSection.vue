<script setup lang="ts">
import { onMounted } from 'vue'
import FormSection from '@/components/ui/FormSection.vue'
import SegmentedControl from '@/components/ui/SegmentedControl.vue'
import SegmentedOption from '@/components/ui/SegmentedOption.vue'
import Select from '@/components/ui/Select.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import SwitchField from '@/components/ui/SwitchField.vue'
import { usePreferencesForm } from '@/composables/usePreferencesForm'
import { useShortcuts } from '@/composables/useShortcuts'
import { useTrans } from '@/composables/useTrans'
import { refreshStatusBarTint } from '@/lib/statusBarTint'
import { useAuthStore } from '@/stores/auth'
import { type ThemeMode, useThemeStore } from '@/stores/theme'
import { useTiersStore } from '@/stores/tiers'

const { t } = useTrans()
const theme = useThemeStore()
const tiers = useTiersStore()
// this device's keyboard, not the account: kept in localStorage
const shortcuts = useShortcuts()
const user = useAuthStore().session!.user

// the theme belongs to this device first: what is applied now, not what the account last saved
const { values, save } = usePreferencesForm(
  { theme: theme.mode, locale: user.locale ?? '', timezone: user.timezone ?? '', default_tier: user.default_tier ?? '' },
  (previous) => theme.set(previous.theme),
)
// each language named in itself, so it stays readable whatever the current locale is
const locales = Object.keys(import.meta.glob('../../../locales/*.json')).map((path) => /\/(\w+)\.json$/.exec(path)![1])
const nameOf = (code: string) => {
  const name = new Intl.DisplayNames([code], { type: 'language' }).of(code) ?? code
  return name.charAt(0).toLocaleUpperCase(code) + name.slice(1)
}

// the current value stays selectable even when this engine's list does not know it (e.g. a legacy alias)
const timezones = [...new Set(['UTC', ...(Intl.supportedValuesOf?.('timeZone') ?? []), ...(user.timezone ? [user.timezone] : [])])].sort()

onMounted(() => void tiers.load())

// the theme applies the moment it is picked, and is saved with the rest
async function pickTheme(mode: ThemeMode): Promise<void> {
  values.theme = mode
  theme.set(mode)
  const result = await save()
  // a reload would cut a save still on its way
  if ((result === 'saved' || result === 'unchanged') && theme.mode === mode) refreshStatusBarTint()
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
      <SegmentedControl>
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

    <div :class="[row, '[grid-template-columns:1fr_auto]!', 'pointer-coarse:hidden']">
      <div>
        <label for="single_key_shortcuts" class="text-sm font-medium text-ink">{{ t('shortcuts.single_key.label') }}</label>
        <p class="text-caption text-ink-secondary">{{ t('shortcuts.single_key.help') }}</p>
      </div>
      <SwitchField id="single_key_shortcuts" :model-value="shortcuts.singleKeyEnabled.value" @update:model-value="shortcuts.setSingleKeyEnabled" />
    </div>
  </FormSection>
</template>
