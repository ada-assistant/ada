<script setup lang="ts">
import FormSection from '@/components/ui/FormSection.vue'
import SwitchField from '@/components/ui/SwitchField.vue'
import Textarea from '@/components/ui/Textarea.vue'
import { usePreferencesForm } from '@/composables/usePreferencesForm'
import { useTrans } from '@/composables/useTrans'
import { useAuthStore } from '@/stores/auth'

const { t } = useTrans()
const user = useAuthStore().session!.user
const INSTRUCTIONS_MAX = 2000

const { values, save } = usePreferencesForm({
  instructions: user.instructions ?? '',
  memory_generation: user.memory_generation,
  web_access: user.web_access,
  conversation_search: user.conversation_search,
})

// each switch is saved the moment it is flipped
const switches = [
  { id: 'memory_generation', label: 'profile.assistant.memory.label', help: 'profile.assistant.memory.help' },
  { id: 'web_access', label: 'profile.assistant.web.label', help: 'profile.assistant.web.help' },
  { id: 'conversation_search', label: 'profile.assistant.search.label', help: 'profile.assistant.search.help' },
] as const

const row = 'grid items-center gap-x-6 gap-y-2 py-3.5 [grid-template-columns:1fr_auto] shadow-[0_-1px_0_var(--color-line)]'
</script>

<template>
  <FormSection id="assistant" :title="t('profile.tab.assistant')" :description="t('profile.assistant.help')">
    <div class="pb-3.5">
      <label for="instructions" class="text-sm font-medium text-ink">{{ t('profile.assistant.instructions.label') }}</label>
      <p class="text-caption text-ink-secondary">{{ t('profile.assistant.instructions.help') }}</p>
      <Textarea id="instructions" v-model="values.instructions" class="mt-2" rows="4" :maxlength="INSTRUCTIONS_MAX" :placeholder="t('profile.assistant.instructions.placeholder')" aria-describedby="instructions-count" @change="save" />
      <p id="instructions-count" class="mt-1 text-right text-caption text-ink-secondary tabular-nums">{{ values.instructions.length }} / {{ INSTRUCTIONS_MAX }}</p>
    </div>

    <div v-for="item in switches" :key="item.id" :class="row">
      <div>
        <label :for="item.id" class="text-sm font-medium text-ink">{{ t(item.label) }}</label>
        <p class="text-caption text-ink-secondary">{{ t(item.help) }}</p>
      </div>
      <SwitchField :id="item.id" v-model="values[item.id]" @update:model-value="save" />
    </div>
  </FormSection>
</template>
