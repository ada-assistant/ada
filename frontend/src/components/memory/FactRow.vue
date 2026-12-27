<script setup lang="ts">
import { ref } from 'vue'
import CardMenu from '@/components/ui/CardMenu.vue'
import Icon from '@/components/ui/Icon.vue'
import InlineEdit from '@/components/ui/InlineEdit.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import Badge from '@/components/ui/Badge.vue'
import MenuSeparator from '@/components/ui/menu/MenuSeparator.vue'
import PrivacyBadge from '@/components/ui/PrivacyBadge.vue'
import { useTrans } from '@/composables/useTrans'
import { formatDate } from '@/lib/dates'
import { isNew, type MemoryFact } from '@/stores/memory'

const props = defineProps<{ fact: MemoryFact; themeName?: string }>()
const emit = defineEmits<{ toggle: []; save: [content: string]; remove: [] }>()
const { t, locale } = useTrans()
const editing = ref(false)
const draft = ref('')
const isPrivate = () => props.fact.privacy === 'private'

function edit(): void {
  draft.value = props.fact.content
  editing.value = true
}

function save(): void {
  const content = draft.value.trim()
  editing.value = false
  if (content !== '' && content !== props.fact.content) emit('save', content)
}
</script>

<template>
  <li class="flex items-start gap-3 px-4 py-3">
    <InlineEdit v-if="editing" v-model="draft" class="flex-1" :label="t('memory.fact.edit_label')" :maxlength="1000" @save="save" @cancel="editing = false" />
    <template v-else>
      <div class="min-w-0 flex-1">
        <p class="text-sm leading-[1.55] text-ink">{{ fact.content }}</p>
        <p v-if="themeName" class="text-xs text-ink-secondary">{{ themeName }}</p>
        <Badge v-if="fact.derived" class="mt-1" :title="t('memory.fact.derived_hint')">{{ t('memory.fact.derived') }}</Badge>
      </div>
      <Badge v-if="isNew(fact)" variant="brand" class="mt-0.5" :title="t('memory.fact.new_hint', { date: formatDate(fact.learned_at!, locale) })">{{ t('memory.fact.new') }}</Badge>
      <PrivacyBadge class="mt-0.5" toggle :level="isPrivate() ? 'private' : 'public'" :toggle-label="isPrivate() ? t('memory.privacy.make_public') : t('memory.privacy.make_private')" @toggle="emit('toggle')" />
      <CardMenu :title="t('memory.fact.options')">
        <MenuItem @click="edit"><Icon name="lucide:pencil" class="h-4 w-4 shrink-0" />{{ t('memory.action.edit') }}</MenuItem>
        <MenuItem @click="emit('toggle')">
          <Icon :name="isPrivate() ? 'lucide:globe' : 'lucide:lock'" class="h-4 w-4 shrink-0" />{{ isPrivate() ? t('memory.privacy.make_public') : t('memory.privacy.make_private') }}
        </MenuItem>
        <MenuSeparator />
        <MenuItem destructive @click="emit('remove')"><Icon name="lucide:trash-2" class="h-4 w-4 shrink-0" />{{ t('memory.action.delete') }}</MenuItem>
      </CardMenu>
    </template>
  </li>
</template>
