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
import { type Audience, type FactFilter, matchesFilter, type MemoryTheme, useMemoryStore } from '@/stores/memory'
import { useToastStore } from '@/stores/toasts'
import ArchiveList from './ArchiveList.vue'
import FactRow from './FactRow.vue'
import ThemeSummary from './ThemeSummary.vue'

const props = defineProps<{ theme: MemoryTheme; filter: FactFilter }>()
const audience = defineModel<Audience>('audience', { default: 'private' })
const emit = defineEmits<{ deleted: [] }>()
const { t, locale } = useTrans()
const store = useMemoryStore()
const toasts = useToastStore()

const learned = (value: string | null | undefined) => (value ? Date.parse(value) : 0)
const facts = computed(() =>
  props.theme.facts.filter((f) => matchesFilter(f, props.filter)).sort((a, b) => learned(b.learned_at) - learned(a.learned_at) || (b.id ?? 0) - (a.id ?? 0)),
)
const privateCount = computed(() => store.privateCount([props.theme]))
const newCount = computed(() => store.newCount([props.theme]))
const updated = computed(() => (props.theme.updated_at ? formatDate(props.theme.updated_at, locale.value) : null))
const viewing = ref<'facts' | 'archive'>('facts')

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
        <MenuItem v-if="theme.archived_count > 0" @click="viewing = 'archive'"><Icon name="lucide:history" class="h-4 w-4 shrink-0" />{{ t('memory.archive.open', { count: theme.archived_count }) }}</MenuItem>
        <template v-if="!theme.catch_all">
          <MenuSeparator />
          <MenuItem destructive @click="remove"><Icon name="lucide:trash-2" class="h-4 w-4 shrink-0" />{{ t('memory.theme.delete') }}</MenuItem>
        </template>
      </CardMenu>
    </header>

    <template v-if="viewing === 'archive'">
      <Button variant="ghost" size="sm" class="mb-3" @click="viewing = 'facts'"><Icon name="lucide:arrow-left" class="h-4 w-4" />{{ t('memory.archive.back') }}</Button>
      <ArchiveList :theme-id="theme.id as number" @restored="viewing = 'facts'" />
    </template>
    <template v-else>
      <p v-if="theme.catch_all" class="mb-3 text-body-sm text-ink-secondary">{{ t('memory.catch_all_hint') }}</p>
      <ThemeSummary v-else-if="theme.facts.length > 0" v-model:audience="audience" class="mb-6" :theme="theme" />

      <h3 class="text-body-sm font-semibold text-ink">
        {{ t('memory.details', { count: theme.facts.length }) }}<span v-if="newCount > 0" class="font-medium text-brand-ink"> · {{ t('memory.facts_new', { count: newCount }) }}</span>
      </h3>
      <p class="mt-1 mb-3 text-caption text-ink-secondary">{{ t('memory.lock_hint') }}</p>

      <ul class="divide-y divide-line overflow-hidden rounded-xl bg-field shadow-xs ring-1 ring-line">
        <li v-if="filter === 'all'" class="bg-surface">
          <form class="flex items-center gap-2 px-4 py-2.5" @submit.prevent="addFact">
            <Icon name="lucide:plus" class="h-4 w-4 shrink-0 text-ink-tertiary" />
            <input v-model="newFact" type="text" maxlength="1000" :placeholder="t('memory.add_fact', { theme: theme.name })" :aria-label="t('memory.add_fact', { theme: theme.name })" class="min-w-0 flex-1 bg-transparent py-1 text-sm text-ink outline-none placeholder:text-ink-tertiary" />
            <Button v-if="newFact.trim() !== ''" type="submit" :disabled="adding">{{ t('common.add') }}</Button>
          </form>
        </li>
        <li v-if="facts.length === 0 && filter !== 'all'" class="px-4 py-6 text-center text-sm text-ink-secondary">{{ filter === 'private' ? t('memory.no_private') : t('memory.no_new') }}</li>
        <FactRow
          v-for="fact in facts"
          :key="fact.id ?? fact.content"
          :fact="fact"
          @toggle="guarded(() => store.toggleFactPrivacy(fact.id as number))"
          @save="(content) => guarded(() => store.updateFact(fact.id as number, content))"
          @remove="guarded(() => store.deleteFact(fact.id as number))"
        />
      </ul>
    </template>
  </div>
</template>
