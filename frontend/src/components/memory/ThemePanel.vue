<script setup lang="ts">
import { computed, ref } from 'vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import CardMenu from '@/components/ui/CardMenu.vue'
import Icon from '@/components/ui/Icon.vue'
import InlineEdit from '@/components/ui/InlineEdit.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import MenuSeparator from '@/components/ui/menu/MenuSeparator.vue'
import { confirm } from '@/composables/useConfirm'
import { guarded } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { formatDate } from '@/lib/dates'
import { type MemoryTheme, useMemoryStore } from '@/stores/memory'
import { useToastStore } from '@/stores/toasts'
import FactRow from './FactRow.vue'

const props = defineProps<{ theme: MemoryTheme; onlyPrivate: boolean }>()
const emit = defineEmits<{ deleted: [] }>()
const { t, locale } = useTrans()
const store = useMemoryStore()
const toasts = useToastStore()

const facts = computed(() => (props.onlyPrivate ? props.theme.facts.filter((f) => f.privacy === 'private') : props.theme.facts))
const privateCount = computed(() => store.privateCount([props.theme]))
const updated = computed(() => (props.theme.updated_at ? formatDate(props.theme.updated_at, locale.value) : null))

const renaming = ref(false)
const name = ref('')
const newFact = ref('')
const adding = ref(false)

function startRename(): void {
  name.value = props.theme.name
  renaming.value = true
}

async function rename(): Promise<void> {
  const next = name.value.trim()
  renaming.value = false
  if (next === '' || next === props.theme.name) return
  if (await guarded(() => store.renameTheme(props.theme.id as number, next))) toasts.success(t('memory.flash.theme_renamed'))
}

async function remove(): Promise<void> {
  if (!(await confirm(t('js.confirm.delete_theme')))) return
  if (await guarded(() => store.deleteTheme(props.theme.id as number))) {
    toasts.success(t('memory.flash.theme_deleted'))
    emit('deleted')
  }
}

async function addFact(): Promise<void> {
  const content = newFact.value.trim()
  if (content === '' || adding.value) return
  adding.value = true
  try {
    if (await guarded(() => store.addFact(props.theme.id as number, content))) newFact.value = ''
  } finally {
    adding.value = false
  }
}
</script>

<template>
  <div>
    <header class="mb-3 flex items-center gap-3">
      <div class="min-w-0 flex-1">
        <InlineEdit v-if="renaming" v-model="name" :label="t('memory.add.name_label')" :maxlength="100" @save="rename" @cancel="renaming = false" />
        <template v-else>
          <h2 class="truncate font-semibold text-xl text-ink tracking-[-0.015em]">{{ theme.name }}</h2>
          <p class="text-caption text-ink-secondary">{{ t('memory.theme.meta', { count: theme.facts.length, private: privateCount }) }}<template v-if="updated"> · {{ t('memory.theme.updated', { date: updated }) }}</template></p>
          <Badge v-if="theme.subject" variant="brand" class="mt-1">{{ t('memory.theme.subject') }}</Badge>
        </template>
      </div>
      <CardMenu v-if="!renaming" :title="t('memory.theme.options')">
        <MenuItem v-if="!theme.catch_all" @click="startRename"><Icon name="lucide:pencil" class="h-4 w-4 shrink-0" />{{ t('common.rename') }}</MenuItem>
        <MenuItem @click="guarded(() => store.setThemePrivacy(theme.id as number, 'private'))"><Icon name="lucide:lock" class="h-4 w-4 shrink-0" />{{ t('memory.make_all_private') }}</MenuItem>
        <MenuItem @click="guarded(() => store.setThemePrivacy(theme.id as number, 'public'))"><Icon name="lucide:lock-open" class="h-4 w-4 shrink-0" />{{ t('memory.make_all_public') }}</MenuItem>
        <template v-if="!theme.catch_all">
          <MenuSeparator />
          <MenuItem destructive @click="remove"><Icon name="lucide:trash-2" class="h-4 w-4 shrink-0" />{{ t('memory.theme.delete') }}</MenuItem>
        </template>
      </CardMenu>
    </header>

    <p v-if="theme.catch_all" class="mb-3 text-body-sm text-ink-secondary">{{ t('memory.catch_all_hint') }}</p>
    <p v-else-if="theme.summary" class="mb-4 text-body-sm text-ink">{{ theme.summary }}</p>
    <p v-else-if="theme.facts.length > 0" class="mb-4 text-caption text-ink-tertiary">{{ t('memory.theme.summary_pending') }}</p>

    <ul class="divide-y divide-line overflow-hidden rounded-xl bg-field shadow-xs ring-1 ring-line">
      <li v-if="facts.length === 0 && onlyPrivate" class="px-4 py-6 text-center text-sm text-ink-secondary">{{ t('memory.no_private') }}</li>
      <FactRow
        v-for="fact in facts"
        :key="fact.id ?? fact.content"
        :fact="fact"
        @toggle="guarded(() => store.toggleFactPrivacy(fact.id as number))"
        @save="(content) => guarded(() => store.updateFact(fact.id as number, content))"
        @remove="guarded(() => store.deleteFact(fact.id as number))"
      />
      <li v-if="!onlyPrivate" class="bg-surface">
        <form class="flex items-center gap-2 px-4 py-2.5" @submit.prevent="addFact">
          <Icon name="lucide:plus" class="h-4 w-4 shrink-0 text-ink-tertiary" />
          <input v-model="newFact" type="text" maxlength="1000" :placeholder="t('memory.add_fact', { theme: theme.name })" :aria-label="t('memory.add_fact', { theme: theme.name })" class="min-w-0 flex-1 bg-transparent py-1 text-sm text-ink outline-none placeholder:text-ink-tertiary" />
          <Button v-if="newFact.trim() !== ''" type="submit" :disabled="adding">{{ t('common.add') }}</Button>
        </form>
      </li>
    </ul>
    <p class="mt-3 text-caption text-ink-secondary">{{ t('memory.lock_hint') }}</p>
  </div>
</template>
