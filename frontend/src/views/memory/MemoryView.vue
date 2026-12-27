<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, ApiError, call } from '@/api/client'
import FactRow from '@/components/memory/FactRow.vue'
import MemorySkeleton from '@/components/memory/MemorySkeleton.vue'
import MemoryTransfer from '@/components/memory/MemoryTransfer.vue'
import ThemePanel from '@/components/memory/ThemePanel.vue'
import Breadcrumb from '@/components/ui/Breadcrumb.vue'
import Button from '@/components/ui/Button.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Field from '@/components/ui/Field.vue'
import FormSection from '@/components/ui/FormSection.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import ListingHeader from '@/components/ui/ListingHeader.vue'
import ListingSearch from '@/components/ui/ListingSearch.vue'
import PageBody from '@/components/ui/PageBody.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import SectionHeading from '@/components/ui/SectionHeading.vue'
import SkeletonText from '@/components/ui/SkeletonText.vue'
import Tabs from '@/components/ui/Tabs.vue'
import Textarea from '@/components/ui/Textarea.vue'
import { guarded } from '@/composables/useRequest'
import { useForm } from '@/composables/useForm'
import { useMediaQuery } from '@/composables/useMediaQuery'
import { useMercure } from '@/composables/useMercure'
import { useTrans } from '@/composables/useTrans'
import { cn } from '@/lib/cn'
import { useAuthStore } from '@/stores/auth'
import { type Audience, type FactFilter, matchesFilter, type MemoryFact, useMemoryStore } from '@/stores/memory'
import { useToastStore } from '@/stores/toasts'

const { t } = useTrans()
// switched off in the profile: Ada reads this memory but no longer adds to it
const auth = useAuthStore()
const generating = computed(() => auth.session?.user.memory_generation !== false)
const route = useRoute()
const router = useRouter()
const store = useMemoryStore()
const toasts = useToastStore()
const desktop = useMediaQuery('(min-width: 768px)')

const loadError = ref<ApiError | null>(null)
async function load(): Promise<void> {
  loadError.value = null
  try {
    await store.load()
  } catch (e) {
    if (!(e instanceof ApiError)) throw e
    loadError.value = e
  }
}
onMounted(load)

// a note is written a minute after an edit; a failed re-read is silent, the next load has it
const refreshNotes = () => void store.refreshNotes().catch(() => undefined)
const unsubscribe = useMercure().subscribe((event) => {
  if (event.type === 'memory_theme') refreshNotes()
})
onMounted(() => window.addEventListener('ada:resync', refreshNotes))
onBeforeUnmount(() => {
  unsubscribe()
  window.removeEventListener('ada:resync', refreshNotes)
})

const query = ref('')
const filter = ref<FactFilter>('all')
const audience = ref<Audience>('private')
const searching = computed(() => query.value.trim() !== '')
const results = computed(() => store.search(query.value).filter((m) => matchesFilter(m.fact, filter.value)))
const factTotal = computed(() => store.themes.reduce((n, t) => n + t.facts.length, 0))
const privateTotal = computed(() => store.privateCount())
const filters = computed(() => [
  { value: 'all' as const, label: t('memory.filter_all', { count: store.loaded ? factTotal.value : '…' }) },
  { value: 'private' as const, label: t('memory.filter_private', { count: store.loaded ? privateTotal.value : '…' }) },
  { value: 'new' as const, label: t('memory.filter_new', { count: store.loaded ? store.newCount() : '…' }) },
])

// the URL holds the choice; on a wide screen no choice means the first theme, on a phone it means the list
const selected = computed(() => store.theme(Number(route.query.theme)) ?? (desktop.value && !searching.value ? store.themes[0] : undefined))
const showHeader = computed(() => desktop.value || searching.value || !selected.value)
const showList = computed(() => desktop.value || (!searching.value && !selected.value))
const showPanel = computed(() => desktop.value || searching.value || !!selected.value)
const phoneDetail = computed(() => !desktop.value && !searching.value && !!selected.value)

const select = (id: number | null | undefined) => {
  query.value = ''
  return router[desktop.value ? 'replace' : 'push']({ name: 'memory', query: { theme: String(id) } })
}
const afterDelete = () => router.replace({ name: 'memory' })

const count = (theme: { facts: MemoryFact[] }) => theme.facts.filter((f) => matchesFilter(f, filter.value)).length

const creating = ref(false)
const create = ref({ name: '', content: '' })
const createForm = useForm()
const showCreate = computed(() => creating.value || (store.loaded && store.count === 0))

async function openCreate(): Promise<void> {
  creating.value = true
  await nextTick()
  document.getElementById('memory_name')?.focus()
}

async function submitCreate(): Promise<void> {
  let created: Awaited<ReturnType<typeof store.createTheme>> | undefined
  const ok = await createForm.submit(async () => (created = await store.createTheme(create.value.name.trim(), create.value.content)))
  if (!ok || !created) return
  toasts.success(t('memory.flash.created'))
  create.value = { name: '', content: '' }
  creating.value = false
  await select(created.id)
}

async function startInterview(): Promise<void> {
  const ref = await call(api.POST('/api/web/memory/interview')).catch((e) => {
    toasts.error(e.message)
    return null
  })
  if (ref) await router.push({ name: 'chat', params: { uuid: ref.uuid } })
}

// a theme that vanished from the store (deleted, or a stale link) must not leave a blank panel
watch(
  () => store.themes.length,
  () => {
    if (route.query.theme !== undefined && !store.theme(Number(route.query.theme)) && store.loaded) void router.replace({ name: 'memory' })
  },
)
</script>

<template>
  <PageHeader v-if="phoneDetail" leading="back" :back-to="{ name: 'memory' }">
    <template #title><Breadcrumb :parent-label="t('memory.heading')" :parent-to="{ name: 'memory' }" :current="selected!.name" /></template>
  </PageHeader>
  <PageHeader v-else leading="menu" :title="t('memory.heading')" title-on-scroll />

  <PageBody width="wide">
    <ErrorState v-if="loadError" :error="loadError" @retry="load" />
    <template v-else-if="!store.loaded">
      <!-- the page's own header is static: only the figures and the two columns' content are still on their way -->
      <ListingHeader :title="t('memory.heading')">
        <template #tabs><Tabs v-model="filter" :label="t('common.filter')" :options="filters" /></template>
        <template #tools><ListingSearch v-model="query" :placeholder="t('memory.search')" /></template>
        <template #action>
          <Button disabled :aria-label="t('memory.new')"><Icon name="lucide:plus" class="max-sm:hidden" />{{ t('common.add') }}</Button>
        </template>
      </ListingHeader>
      <p class="-mt-2 mb-6 flex items-start gap-1.5 text-caption text-ink-secondary">
        <Icon name="lucide:lock" class="h-lh w-3.5 shrink-0 text-warning-ink" />
        <SkeletonText class="min-w-0 flex-1" width="w-3/4" />
      </p>
      <MemorySkeleton :desktop="desktop" />
    </template>
    <template v-else>
      <template v-if="showHeader">
        <ListingHeader :title="t('memory.heading')">
          <template #tabs><Tabs v-model="filter" :label="t('common.filter')" :options="filters" /></template>
          <template #tools>
            <ListingSearch v-model="query" :placeholder="t('memory.search')" />
            <MemoryTransfer @imported="load" />
          </template>
          <template #action>
            <Button :disabled="showCreate" :aria-label="t('memory.new')" @click="openCreate"><Icon name="lucide:plus" class="max-sm:hidden" />{{ t('common.add') }}</Button>
          </template>
        </ListingHeader>
        <p class="-mt-2 mb-6 flex items-start gap-1.5 text-caption text-ink-secondary">
          <Icon name="lucide:lock" class="h-lh w-3.5 shrink-0 text-warning-ink" />
          <span><template v-if="privateTotal > 0">{{ t('memory.privacy_note', { count: privateTotal }) }}{{ ' ' }}</template>{{ t('memory.memory_disclosure', { level: t(`enum.privacy.${store.memoryPrivacy}`) }) }}</span>
        </p>
      </template>

      <FormSection v-if="showCreate && showHeader" as="form" accent class="mb-6" :title="t('memory.new')" :description="t('memory.add.description')" @submit.prevent="submitCreate">
        <Field :label="t('memory.add.name_label')" for="memory_name" required :errors="createForm.fieldErrors('name')">
          <Input id="memory_name" v-model="create.name" type="text" maxlength="100" required :placeholder="t('memory.add.name_placeholder')" />
        </Field>
        <Field :label="t('memory.add.content_label')" for="memory_content" required :errors="createForm.fieldErrors('content')">
          <Textarea id="memory_content" v-model="create.content" rows="3" required :placeholder="t('memory.add.content_placeholder')" />
        </Field>
        <p v-if="createForm.formError" role="alert" class="text-sm text-danger-ink">{{ createForm.formError }}</p>
        <template #footer>
          <Button v-if="store.count > 0" type="button" variant="ghost" @click="creating = false">{{ t('memory.action.cancel') }}</Button>
          <Button type="submit" :disabled="createForm.submitting || create.name.trim() === ''">{{ t('memory.add.submit') }}</Button>
        </template>
      </FormSection>

      <!-- with no theme yet there is no second column to keep room for -->
      <div :class="cn('items-start gap-8', desktop && store.themes.length > 0 && 'grid [grid-template-columns:240px_minmax(0,1fr)]')">
        <aside v-if="showList" class="flex flex-col gap-6 md:sticky md:top-[calc(var(--app-header-h)+1.5rem)]">
          <div v-if="store.themes.length > 0">
            <SectionHeading class="mb-2 px-2.5">{{ t('memory.themes') }}</SectionHeading>
            <ul class="flex flex-col gap-0.5">
              <li v-for="theme in store.themes" :key="theme.id ?? theme.name">
                <button
                  type="button"
                  :aria-current="selected?.id === theme.id ? 'true' : undefined"
                  :class="cn('flex h-11 w-full items-center gap-2 rounded-md px-2.5 text-left text-sm transition-colors hover:bg-hover md:h-8.5', selected?.id === theme.id ? 'bg-selected font-medium text-ink' : 'text-ink')"
                  @click="select(theme.id)"
                >
                  <span class="min-w-0 flex-1 truncate">{{ theme.name }}</span>
                  <span v-if="filter !== 'new' && store.newCount([theme]) > 0" class="shrink-0 text-xs font-medium text-brand-ink tabular-nums" :title="t('memory.new_facts_title', { count: store.newCount([theme]) })">+{{ store.newCount([theme]) }}</span>
                  <span v-if="filter !== 'private' && store.privateCount([theme]) > 0" class="flex shrink-0 items-center gap-0.5 text-xs text-warning-ink" :title="t('memory.private_facts_title', { count: store.privateCount([theme]) })">
                    <Icon name="lucide:lock" class="h-3 w-3" />{{ store.privateCount([theme]) }}
                  </span>
                  <span class="shrink-0 text-xs text-ink-secondary tabular-nums">{{ count(theme) }}</span>
                </button>
              </li>
            </ul>
          </div>

          <div class="rounded-xl bg-fill p-3.5" data-interview>
            <p class="text-body-sm font-semibold text-ink">{{ t('memory.interview.title') }}</p>
            <template v-if="generating">
              <p class="mt-1 mb-3 text-caption text-ink-secondary">{{ t('memory.interview.help') }}</p>
              <Button variant="secondary" @click="startInterview">
                <Icon name="lucide:sparkles" class="h-3.5 w-3.5 shrink-0" />{{ t('memory.interview.start') }}
              </Button>
            </template>
            <template v-else>
              <p class="mt-1 mb-3 text-caption text-ink-secondary">{{ t('memory.generation_off.help') }}</p>
              <Button :as="RouterLink" :to="{ name: 'profile-assistant' }" variant="secondary">{{ t('memory.generation_off.action') }}</Button>
            </template>
          </div>
        </aside>

        <section v-if="showPanel" class="min-w-0">
          <template v-if="searching">
            <h2 class="font-semibold text-xl text-ink tracking-[-0.015em]">{{ t('memory.results', { count: results.length }) }}</h2>
            <p class="mb-3 text-caption text-ink-secondary">{{ t('memory.results_scope', { query: query.trim() }) }}</p>
            <ul v-if="results.length > 0" class="divide-y divide-line overflow-hidden rounded-xl bg-field shadow-xs ring-1 ring-line">
              <FactRow
                v-for="m in results"
                :key="m.fact.id ?? m.fact.content"
                :fact="m.fact"
                :theme-name="m.theme.name"
                @toggle="guarded(() => store.toggleFactPrivacy(m.fact.id as number))"
                @save="(content) => guarded(() => store.updateFact(m.fact.id as number, content))"
                @remove="guarded(() => store.deleteFact(m.fact.id as number))"
              />
            </ul>
            <p v-else class="py-10 text-center text-sm text-ink-secondary">{{ t('memory.no_results') }}</p>
          </template>
          <ThemePanel v-else-if="selected" :key="selected.id ?? 0" :theme="selected" v-model:audience="audience" :filter="filter" @deleted="afterDelete" />
        </section>
      </div>
    </template>
  </PageBody>
</template>
