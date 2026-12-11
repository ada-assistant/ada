<script setup lang="ts">
import MenuOption from '@/components/ui/menu/MenuOption.vue'
import MenuSeparator from '@/components/ui/menu/MenuSeparator.vue'
import Icon from '@/components/ui/Icon.vue'
import PrivacyBadge from '@/components/ui/PrivacyBadge.vue'
import SectionHeading from '@/components/ui/SectionHeading.vue'
import SegmentedControl from '@/components/ui/SegmentedControl.vue'
import SegmentedOption from '@/components/ui/SegmentedOption.vue'
import { useTrans } from '@/composables/useTrans'
import { defaultMode, useTiersStore } from '@/stores/tiers'
import { computed } from 'vue'

// `menu` renders inside a Menu (its options inject the menu); `sheet` is plain radios for the bottom sheet
const props = defineProps<{ variant: 'menu' | 'sheet'; tier: string | null; reasoning: string | null }>()
const emit = defineEmits<{ 'update:tier': [name: string]; 'update:reasoning': [name: string] }>()

const { t } = useTrans()
const tiers = useTiersStore()

const currentTier = computed(() => tiers.byName(props.tier))
const modes = computed(() => currentTier.value?.reasoning ?? [])
const hasReasoningChoice = computed(() => modes.value.length > 1)
const hasTierChoice = computed(() => tiers.tiers.length > 1)
const currentMode = computed(() => modes.value.find((m) => m.name === props.reasoning) ?? defaultMode(modes.value))
const itemRole = computed(() => (props.variant === 'menu' ? 'menuitemradio' : 'radio'))
</script>

<template>
  <template v-if="hasTierChoice">
    <SectionHeading :class="variant === 'sheet' ? 'px-5 pt-2 pb-2' : 'px-3 pt-2.5 pb-1'">{{ t('chat.composer.model') }}</SectionHeading>
    <template v-if="variant === 'menu'">
      <MenuOption
        v-for="option in tiers.tiers"
        :key="option.name"
        :label="option.label"
        :description="option.description || null"
        :privacy="option.privacy === 'private' ? 'private' : 'public'"
        :selected="option.name === currentTier?.name"
        @click="emit('update:tier', option.name)"
      />
    </template>
    <div v-else role="radiogroup" :aria-label="t('chat.composer.model')" class="surface-card mx-3 divide-y divide-line overflow-hidden">
      <button
        v-for="option in tiers.tiers"
        :key="option.name"
        type="button"
        role="radio"
        data-haptic="selection"
        :aria-checked="option.name === currentTier?.name"
        class="press flex min-h-14 w-full items-center justify-between gap-3 px-4 py-3 text-left text-body text-ink hover:bg-hover"
        @click="emit('update:tier', option.name)"
      >
        <span class="flex min-w-0 flex-col items-start gap-1">
          <span class="flex items-center gap-1.5">
            <span class="font-medium">{{ option.label }}</span>
            <PrivacyBadge :level="option.privacy === 'private' ? 'private' : 'public'" />
          </span>
          <span v-if="option.description" class="text-meta text-ink-secondary">{{ option.description }}</span>
        </span>
        <Icon v-if="option.name === currentTier?.name" name="lucide:check" class="h-5 w-5 shrink-0 text-brand-ink" />
      </button>
    </div>
  </template>

  <template v-if="hasReasoningChoice">
    <MenuSeparator v-if="hasTierChoice && variant === 'menu'" />
    <div :role="variant === 'menu' ? 'none' : undefined" :class="variant === 'sheet' ? 'px-5 pt-5 pb-2' : 'px-3 pt-2 pb-3'">
      <SectionHeading class="pb-2">{{ t('chat.composer.reasoning') }}</SectionHeading>
      <SegmentedControl class="segmented-track--wrap" role="radiogroup" :aria-label="t('chat.composer.reasoning')">
        <SegmentedOption
          v-for="mode in modes"
          :key="mode.name"
          :role="itemRole"
          :aria-checked="mode.name === currentMode?.name"
          :active="mode.name === currentMode?.name"
          data-haptic="selection"
          @click="emit('update:reasoning', mode.name)"
        >
          {{ mode.label }}
        </SegmentedOption>
      </SegmentedControl>
      <p class="mt-2 text-xs leading-[1.45] text-ink-secondary">
        {{ t('chat.composer.mode_help', { description: currentMode?.description ?? '', isDefault: currentMode?.name === modes[0]?.name ? 'yes' : 'no' }) }}
      </p>
    </div>
  </template>
</template>
