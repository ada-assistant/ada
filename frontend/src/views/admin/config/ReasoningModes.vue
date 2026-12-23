<script setup lang="ts">
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import SwitchField from '@/components/ui/SwitchField.vue'
import Textarea from '@/components/ui/Textarea.vue'
import { useTrans } from '@/composables/useTrans'
import type { ReasoningMode } from './reasoning'

// the reasoning levels of one model, in the order the picker shows them
defineProps<{ id: string }>()
const modes = defineModel<ReasoningMode[]>({ required: true })
const { t } = useTrans()

function add(): void {
  modes.value.push({ name: '', label: '', description: '', options: '', default: false, internal: false, rest: {} })
}

function move(index: number, by: number): void {
  const [moved] = modes.value.splice(index, 1)
  modes.value.splice(index + by, 0, moved)
}

// at most one level is the default, and one runs the internal tasks
function only(flag: 'default' | 'internal', index: number, on: boolean): void {
  modes.value.forEach((mode, i) => (mode[flag] = on && i === index))
}
</script>

<template>
  <fieldset class="grid gap-3" :data-testid="`reasoning-${id}`">
    <legend class="field-row-label">{{ t('admin.models.reasoning.title') }}</legend>
    <p class="text-meta text-ink-secondary">{{ t('admin.models.reasoning.help') }}</p>

    <div v-for="(mode, index) in modes" :key="index" class="grid gap-3 rounded-lg border border-line p-3">
      <div class="flex items-end gap-2">
        <Field class="min-w-0 flex-1" :label="t('admin.models.reasoning.name')" :for="`${id}-mode-${index}-name`" required>
          <Input :id="`${id}-mode-${index}-name`" v-model="mode.name" required pattern="[a-z0-9][a-z0-9\-]*" maxlength="60" autocomplete="off" autocapitalize="none" spellcheck="false" />
        </Field>
        <Button type="button" variant="ghost" size="icon" :aria-label="t('admin.config.move_up')" :disabled="index === 0" @click="move(index, -1)"><Icon name="lucide:arrow-up" class="h-4 w-4" /></Button>
        <Button type="button" variant="ghost" size="icon" :aria-label="t('admin.config.move_down')" :disabled="index === modes.length - 1" @click="move(index, 1)"><Icon name="lucide:arrow-down" class="h-4 w-4" /></Button>
        <Button type="button" variant="ghost" size="icon" :aria-label="t('admin.models.reasoning.remove')" @click="modes.splice(index, 1)"><Icon name="lucide:trash-2" class="h-4 w-4" /></Button>
      </div>
      <div class="field-grid">
        <Field :label="t('admin.models.reasoning.label')" :for="`${id}-mode-${index}-label`" :help="t('admin.models.reasoning.label_help')">
          <Input :id="`${id}-mode-${index}-label`" v-model="mode.label" maxlength="60" />
        </Field>
        <Field :label="t('admin.models.reasoning.description')" :for="`${id}-mode-${index}-description`">
          <Input :id="`${id}-mode-${index}-description`" v-model="mode.description" maxlength="120" />
        </Field>
      </div>
      <Field :label="t('admin.models.reasoning.options')" :for="`${id}-mode-${index}-options`" :help="t('admin.models.reasoning.options_help')">
        <Textarea :id="`${id}-mode-${index}-options`" v-model="mode.options" rows="2" class="font-mono" spellcheck="false" placeholder='{"reasoning_effort": "high"}' />
      </Field>
      <Field :label="t('admin.models.reasoning.default')" :for="`${id}-mode-${index}-default`" inline :help="t('admin.models.reasoning.default_help')">
        <SwitchField :id="`${id}-mode-${index}-default`" :model-value="mode.default" @update:model-value="only('default', index, $event)" />
      </Field>
      <Field :label="t('admin.models.reasoning.internal')" :for="`${id}-mode-${index}-internal`" inline :help="t('admin.models.reasoning.internal_help')">
        <SwitchField :id="`${id}-mode-${index}-internal`" :model-value="mode.internal" @update:model-value="only('internal', index, $event)" />
      </Field>
    </div>

    <div>
      <Button type="button" variant="ghost" @click="add"><Icon name="lucide:plus" />{{ t('admin.models.reasoning.add') }}</Button>
    </div>
  </fieldset>
</template>
