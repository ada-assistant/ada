<script setup lang="ts">
import { computed, ref, watch } from 'vue'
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
import ArchiveList from './ArchiveList.vue'
import FactRow from './FactRow.vue'

const props = defineProps<{ theme: MemoryTheme; onlyPrivate: boolean }>()
const emit = defineEmits<{ deleted: [] }>()
const { t, locale } = useTrans()
const store = useMemoryStore()
const toasts = useToastStore()

const facts = computed(() => (props.onlyPrivate ? props.theme.facts.filter((f) => f.privacy === 'private') : props.theme.facts))
const privateCount = computed(() => store.privateCount([props.theme]))
const updated = computed(() => (props.theme.updated_at ? formatDate(props.theme.updated_at, locale.value) : null))
const written = computed(() => (props.theme.synthesis_updated_at ? formatDate(props.theme.synthesis_updated_at, locale.value) : null))

// the facts sit under the note, folded; open from the start when there is no note to read instead, or
// when the filter asks for private facts (which a note does not list)
const expanded = ref<boolean | null>(null)
const detailsVisible = computed(() => expanded.value ?? (!props.theme.synthesis || props.onlyPrivate))
// a note that arrives must not fold the list away under the one editing it
watch(
  () => !!props.theme.synthesis,
  (written) => {
    if (written) expanded.value ??= true
  },
)
const showsPublicNote = computed(() => !!props.theme.public_synthesis && props.theme.public_synthesis !== props.theme.synthesis)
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
      <template v-else-if="theme.synthesis">
        <p class="whitespace-pre-line text-body leading-[1.6] text-ink">{{ theme.synthesis }}</p>
        <p v-if="written" class="mt-2 text-caption text-ink-secondary">{{ t('memory.synthesis.written', { date: written }) }}</p>
        <p v-if="showsPublicNote" class="mt-3 rounded-lg bg-field px-3 py-2 text-body-sm text-ink-secondary ring-1 ring-line"><span class="font-medium text-ink">{{ t('memory.synthesis.public_label') }}</span> {{ theme.public_synthesis }}</p>
      </template>
      <template v-else>
        <p v-if="theme.summary" class="mb-2 text-body-sm text-ink">{{ theme.summary }}</p>
        <p v-if="theme.synthesis_stale" class="mb-4 text-caption text-ink-secondary">{{ t('memory.synthesis.updating') }}</p>
        <p v-else-if="!theme.summary && theme.facts.length > 0" class="mb-4 text-caption text-ink-tertiary">{{ t('memory.theme.summary_pending') }}</p>
      </template>

      <button
        v-if="theme.synthesis && !theme.catch_all"
        type="button"
        class="mt-4 mb-2 flex items-center gap-1.5 text-meta font-medium text-ink-secondary hover:text-ink focus:outline-none focus-visible:ring-2 focus-visible:ring-brand"
        :aria-expanded="detailsVisible"
        @click="expanded = !detailsVisible"
      >
        <Icon :name="detailsVisible ? 'lucide:chevron-down' : 'lucide:chevron-right'" class="h-4 w-4 shrink-0" />{{ t('memory.details', { count: theme.facts.length }) }}
      </button>

      <ul v-if="detailsVisible || !theme.synthesis" class="divide-y divide-line overflow-hidden rounded-xl bg-field shadow-xs ring-1 ring-line">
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
    </template>
  </div>
</template>
