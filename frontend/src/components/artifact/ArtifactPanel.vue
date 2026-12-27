<script setup lang="ts">
import { computed, defineAsyncComponent, onBeforeUnmount, ref, useTemplateRef, watch, watchEffect } from 'vue'
import { ApiError, api, call } from '@/api/client'
import type { components } from '@/api/schema'
import RenameDialog from '@/components/chat/RenameDialog.vue'
import Banner from '@/components/ui/Banner.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Icon from '@/components/ui/Icon.vue'
import Menu from '@/components/ui/Menu.vue'
import SegmentedControl from '@/components/ui/SegmentedControl.vue'
import SegmentedOption from '@/components/ui/SegmentedOption.vue'
import MenuItem from '@/components/ui/menu/MenuItem.vue'
import MenuOption from '@/components/ui/menu/MenuOption.vue'
import MenuSeparator from '@/components/ui/menu/MenuSeparator.vue'
import MenuTrigger from '@/components/ui/menu/MenuTrigger.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import { unsavedEdit } from '@/composables/useArtifactPanel'
import { confirm } from '@/composables/useConfirm'
import { useMediaQuery } from '@/composables/useMediaQuery'
import { guarded } from '@/composables/useRequest'
import { useTrans } from '@/composables/useTrans'
import { artifactIcon, downloadUrl, exportFormats, exportUrl } from '@/lib/artifacts'
import { formatDayTime } from '@/lib/dates'
import { log } from '@/lib/log'
import { parseDeck, serializeDeck, serializeSlides, SLIDE_THEMES, type SlideTheme } from '@/lib/slides'
import { useThemeStore } from '@/stores/theme'
import { useToastStore } from '@/stores/toasts'
import ArtifactView from './ArtifactView.vue'

type Artifact = components['schemas']['ArtifactResource']
type Version = components['schemas']['ArtifactVersionResource']

/**
 * An artifact with its versions, beside a conversation or on its own page. `revision` is the newest version
 * the surroundings know of: when it moves, the panel follows it.
 */
const props = defineProps<{ id: string; revision?: number | null; closable?: boolean; expandable?: boolean; expanded?: boolean }>()
const emit = defineEmits<{ close: []; deleted: []; expand: [expanded: boolean] }>()

const { t, locale } = useTrans()
const toasts = useToastStore()
const theme = useThemeStore()
const systemDark = useMediaQuery('(prefers-color-scheme: dark)', false)
const dark = computed(() => theme.mode === 'dark' || (theme.mode === 'system' && systemDark.value))

const artifact = ref<Artifact | null>(null)
const versions = ref<Version[]>([])
const failed = ref(false)
const mode = ref<'preview' | 'source'>('preview')
const MODES = [
  { value: 'preview', icon: 'lucide:eye' },
  { value: 'source', icon: 'lucide:code' },
] as const

const outdated = computed(() => artifact.value !== null && artifact.value.version !== artifact.value.current_version)
// an imported document is the text of its file: one version, nothing to edit, and the download is the file
const imported = computed(() => artifact.value?.type === 'upload')

// ---- editing by hand ----
// each editor is its own chunk: reading an artifact loads neither
const RichEditor = defineAsyncComponent(() => import('./RichEditor.vue').then((module) => module.default))
const CodeEditor = defineAsyncComponent(() => import('./CodeEditor.vue').then((module) => module.default))
const rich = useTemplateRef<{ markdown: () => string }>('rich')
const code = useTemplateRef<{ value: () => string }>('code')
const editing = ref(false)
const dirty = ref(false)
const saving = ref(false)
const renaming = ref(false)
const isRich = computed(() => artifact.value?.type === 'document' || artifact.value?.type === 'slides')
const deck = computed(() => (artifact.value?.type === 'slides' ? parseDeck(artifact.value.content) : null))
// a deck's settings stay out of the rich editor, which would read them as a heading
const editable = computed(() => (deck.value ? serializeSlides(deck.value.slides) : (artifact.value?.content ?? '')))

function edited(): string {
  if (!isRich.value) return code.value?.value() ?? artifact.value?.content ?? ''
  const markdown = rich.value?.markdown() ?? editable.value
  return deck.value ? serializeDeck({ theme: deck.value.theme, slides: parseDeck(markdown).slides }) : markdown
}

// what would take the editor away (another artifact, another page, the tab closing) asks first
watchEffect(() => (unsavedEdit.value = editing.value && dirty.value))
onBeforeUnmount(() => (unsavedEdit.value = false))

// only what is given changes: a null field is left as it is. `base` is the version an edit started from
async function patch(change: { title?: string; content?: string; privacy?: 'public' | 'private' }, base: number | null = null): Promise<boolean> {
  const send = (base_version: number | null) =>
    call(api.PATCH('/api/web/artifacts/{uuid}', { params: { path: { uuid: props.id } }, body: { title: change.title ?? null, content: change.content ?? null, privacy: change.privacy ?? null, base_version } }))
  return guarded(async () => {
    try {
      artifact.value = await send(base)
    } catch (e) {
      // the assistant wrote meanwhile; its version stays in the history, so writing on top of it is a choice
      if (!(e instanceof ApiError) || e.code !== 'artifact_conflict' || !(await confirm(t('artifact.conflict_confirm'), { label: t('artifact.conflict_overwrite') }))) throw e
      artifact.value = await send(null)
    }
  })
}

async function save(): Promise<void> {
  saving.value = true
  const ok = await patch({ content: edited() }, artifact.value?.current_version ?? null)
  saving.value = false
  if (!ok || !artifact.value) return
  editing.value = dirty.value = false
  versions.value = []
  toasts.success(t('artifact.saved', { number: artifact.value.version }))
}

// true once nothing unsaved is left behind
async function settle(): Promise<boolean> {
  if (editing.value && dirty.value && !(await confirm(t('artifact.discard_confirm'), { label: t('artifact.discard') }))) return false
  editing.value = dirty.value = false
  return true
}

async function close(): Promise<void> {
  if (await settle()) emit('close')
}

async function setTheme(theme: SlideTheme): Promise<void> {
  if (deck.value && (await patch({ content: serializeDeck({ theme, slides: deck.value.slides }) }))) versions.value = []
}

let request = 0
async function load(version?: number): Promise<void> {
  const mine = ++request
  try {
    const loaded = await call(api.GET('/api/web/artifacts/{uuid}', { params: { path: { uuid: props.id }, query: version ? { version } : {} } }))
    if (mine !== request) return
    artifact.value = loaded
    failed.value = false
  } catch (e) {
    if (mine !== request) return
    if (!(e instanceof ApiError)) log.error('Loading an artifact failed with something other than an API error', {}, e)
    failed.value = true
  }
}

async function loadVersions(): Promise<void> {
  await guarded(async () => {
    versions.value = (await call(api.GET('/api/web/artifacts/{uuid}/versions', { params: { path: { uuid: props.id } } }))).versions
  })
}

watch(
  () => props.id,
  () => {
    artifact.value = null
    versions.value = []
    mode.value = 'preview'
    editing.value = dirty.value = false
    void load()
  },
  { immediate: true },
)
// the conversation just wrote a newer version: show it, unless the user is reading an older one on purpose
watch(
  () => props.revision,
  (revision) => {
    if (revision && artifact.value && revision > artifact.value.current_version && !outdated.value && !editing.value) void load()
  },
)

async function restore(): Promise<void> {
  const current = artifact.value
  if (!current) return
  const ok = await guarded(async () => {
    artifact.value = await call(api.POST('/api/web/artifacts/{uuid}/restore', { params: { path: { uuid: props.id } }, body: { version: current.version } }))
  })
  if (ok) {
    versions.value = []
    toasts.success(t('artifact.restored'))
  }
}

async function remove(): Promise<void> {
  if (!(await confirm(t('artifact.delete_confirm')))) return
  const ok = await guarded(() => call(api.DELETE('/api/web/artifacts/{uuid}', { params: { path: { uuid: props.id } } })))
  if (!ok) return
  toasts.success(t('artifact.deleted'))
  emit('deleted')
}

function copy(): void {
  void navigator.clipboard.writeText(artifact.value?.content ?? '').then(
    () => toasts.success(t('artifact.copied')),
    () => undefined,
  )
}

defineExpose({ reload: () => load() })
</script>

<template>
  <section class="artifact-panel flex min-h-0 min-w-0 flex-col bg-surface text-ink" :aria-label="artifact?.title ?? t('artifact.options')">
    <header class="artifact-panel__bar flex shrink-0 items-center gap-1 border-b border-line px-3">
      <slot name="leading" />
      <template v-if="artifact">
        <Icon :name="artifactIcon(artifact.type)" class="artifact-panel__wide ml-1 h-[18px] w-[18px] shrink-0 text-brand" />
        <h2 class="min-w-10 flex-1 truncate px-1.5 text-sm font-semibold">{{ artifact.title }}</h2>

        <template v-if="editing">
          <Button variant="ghost" size="sm" :disabled="saving" @click="settle">{{ t('common.cancel') }}</Button>
          <Button :disabled="saving || !dirty" @click="save">{{ t('common.save') }}</Button>
        </template>
        <template v-else>
        <Menu v-if="!imported" :label="t('artifact.versions')" panel-width="w-[260px]">
          <template #trigger>
            <MenuTrigger class="flex h-8 shrink-0 items-center gap-1 rounded-lg px-2 text-meta font-medium whitespace-nowrap text-ink-secondary transition-colors hover:bg-hover hover:text-ink pointer-coarse:h-11" @click="versions.length === 0 && loadVersions()">
              <span class="artifact-panel__wide">{{ t('artifact.version', { number: artifact.version }) }}</span>
              <span class="artifact-panel__narrow" aria-hidden="true">{{ t('artifact.version_short', { number: artifact.version }) }}</span>
              <Icon name="lucide:chevron-down" class="h-3.5 w-3.5" />
            </MenuTrigger>
          </template>
          <MenuOption
            v-for="version in versions"
            :key="version.number"
            :label="t('artifact.version', { number: version.number })"
            :description="`${formatDayTime(version.created_at, locale)} · ${t(`artifact.author.${version.author}`)}`"
            :selected="version.number === artifact.version"
            @click="load(version.number)"
          />
          <div v-if="versions.length === 0" class="px-2 py-2"><Skeleton class="h-4 w-32" /></div>
        </Menu>

        <SegmentedControl v-if="artifact.type !== 'code' && !imported" inline class="mx-1 shrink-0" role="group" :aria-label="t('artifact.view.label')">
          <SegmentedOption v-for="option in MODES" :key="option.value" :active="mode === option.value" :aria-pressed="mode === option.value" :title="t(`artifact.view.${option.value}`)" :aria-label="t(`artifact.view.${option.value}`)" class="px-2.5" @click="mode = option.value">
            <Icon :name="option.icon" class="h-4 w-4" />
          </SegmentedOption>
        </SegmentedControl>
        <div class="flex shrink-0 items-center">
          <Button v-if="!outdated && !imported" variant="ghost" size="icon" :title="t('common.edit')" :aria-label="t('common.edit')" @click="editing = true">
            <Icon name="lucide:pencil" class="h-[18px] w-[18px]" />
          </Button>
        </div>

        <Menu :label="t('artifact.options')">
          <template #trigger>
            <MenuTrigger :aria-label="t('artifact.options')" class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-ink-secondary transition-colors hover:bg-hover hover:text-ink pointer-coarse:h-11 pointer-coarse:w-11">
              <Icon name="lucide:ellipsis" class="h-[18px] w-[18px]" />
            </MenuTrigger>
          </template>
          <template v-if="deck && !outdated">
            <MenuItem v-for="look in SLIDE_THEMES" :key="look" role="menuitemradio" :aria-checked="deck.theme === look" @click="setTheme(look)">
              <span :class="['slide-swatch', `slide-swatch--${look}`]" aria-hidden="true" />
              <span class="flex-1 text-left">{{ t(`slides.theme.${look}`) }}</span>
              <Icon v-if="deck.theme === look" name="lucide:check" class="h-4 w-4 text-brand-ink" />
            </MenuItem>
            <MenuSeparator />
          </template>
          <MenuItem @click="renaming = true"><Icon name="lucide:text-cursor-input" class="h-4 w-4 text-ink-secondary" />{{ t('common.rename') }}</MenuItem>
          <MenuItem @click="patch({ privacy: artifact.privacy === 'private' ? 'public' : 'private' })">
            <Icon :name="artifact.privacy === 'private' ? 'lucide:lock-open' : 'lucide:lock'" class="h-4 w-4 text-ink-secondary" />{{ t(artifact.privacy === 'private' ? 'artifact.privacy.make_public' : 'artifact.privacy.make_private') }}
          </MenuItem>
          <MenuItem @click="copy"><Icon name="lucide:copy" class="h-4 w-4 text-ink-secondary" />{{ t('artifact.copy') }}</MenuItem>
          <MenuItem as="a" :href="downloadUrl(artifact)" download><Icon name="lucide:download" class="h-4 w-4 text-ink-secondary" />{{ t('artifact.download') }}</MenuItem>
          <MenuItem v-for="format in exportFormats(artifact.type)" :key="format" as="a" :href="exportUrl(artifact.id, artifact.version, format)" download>
            <Icon name="lucide:file-output" class="h-4 w-4 text-ink-secondary" />{{ t(`artifact.export.${format}`) }}
          </MenuItem>
          <MenuSeparator />
          <MenuItem destructive @click="remove"><Icon name="lucide:trash-2" class="h-4 w-4" />{{ t('artifact.delete') }}</MenuItem>
        </Menu>
        </template>
      </template>
      <div v-else class="flex-1 px-2"><Skeleton v-if="!failed" class="h-4 w-40" /></div>

      <Button v-if="expandable" variant="ghost" size="icon" class="shrink-0" :aria-pressed="expanded" :aria-label="t(expanded ? 'artifact.collapse' : 'artifact.expand')" :title="t(expanded ? 'artifact.collapse' : 'artifact.expand')" @click="emit('expand', !expanded)">
        <Icon :name="expanded ? 'lucide:minimize-2' : 'lucide:maximize-2'" class="h-[18px] w-[18px]" />
      </Button>
      <Button v-if="closable" variant="ghost" size="icon" class="shrink-0" :aria-label="t('artifact.close')" :title="t('artifact.close')" @click="close">
        <Icon name="lucide:x" class="h-[18px] w-[18px]" />
      </Button>
    </header>

    <Banner v-if="artifact && outdated" tone="info" icon="lucide:history" class="mx-3 mt-3 shrink-0 text-meta">
      {{ t('artifact.old_version', { number: artifact.version }) }}
      <template #action>
        <span class="flex flex-wrap items-center gap-1">
          <Button variant="ghost" size="sm" :title="t('artifact.back_to_current')" @click="load()"><span class="artifact-panel__wide">{{ t('artifact.back_to_current') }}</span><span class="artifact-panel__narrow">{{ t('artifact.current_short') }}</span></Button>
          <Button variant="ghost" size="sm" :title="t('artifact.restore')" @click="restore"><span class="artifact-panel__wide">{{ t('artifact.restore') }}</span><span class="artifact-panel__narrow">{{ t('artifact.restore_short') }}</span></Button>
        </span>
      </template>
    </Banner>

    <Banner v-if="artifact?.truncated" tone="info" icon="lucide:scissors" class="mx-3 mt-3 shrink-0 text-meta">{{ t('artifact.upload.truncated') }}</Banner>

    <template v-if="artifact && editing">
      <RichEditor v-if="isRich" ref="rich" :content="editable" :slides="artifact.type === 'slides'" @change="dirty = true" />
      <CodeEditor v-else ref="code" :content="artifact.content" :type="artifact.type" :name="artifact.title" @change="dirty = true" />
    </template>
    <ArtifactView
      v-else-if="artifact"
      :id="artifact.id"
      :type="artifact.type"
      :title="artifact.title"
      :version="artifact.version"
      :content="artifact.content"
      :mode="mode"
      :dark="dark"
    />
    <EmptyState v-else-if="failed" class="flex-1" icon="lucide:file-x" :title="t('artifact.unavailable')" />
    <div v-else class="flex-1 space-y-3 px-6 py-6"><Skeleton class="h-5 w-2/3" /><Skeleton class="h-4 w-full" /><Skeleton class="h-4 w-5/6" /></div>
    <RenameDialog v-if="artifact" v-model:open="renaming" :title="artifact.title" @save="(title) => patch({ title })" />
  </section>
</template>
