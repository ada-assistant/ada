<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue'
import ModelPicker from '@/components/chat/ModelPicker.vue'
import ModelSignature from '@/components/chat/ModelSignature.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import Menu from '@/components/ui/Menu.vue'
import MenuTrigger from '@/components/ui/menu/MenuTrigger.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import Sheet from '@/components/ui/Sheet.vue'
import { useDictation } from '@/composables/useDictation'
import { useMediaQuery } from '@/composables/useMediaQuery'
import { useTrans } from '@/composables/useTrans'
import { ACCEPT, addFiles, isImage, type UploadLimits } from '@/lib/attachments'
import { formatBytes, formatDuration } from '@/lib/playback'
import { useAuthStore } from '@/stores/auth'
import { defaultMode, useTiersStore } from '@/stores/tiers'

const props = withDefaults(defineProps<{
  placeholder: string
  busy: boolean
  tier: string | null
  reasoning: string | null
  withheld?: number
  formClass?: string
  hint?: string | null
  menuPlacement?: 'bottom' | 'top'
  rows?: number
  // the conversation is still being fetched: the chrome is real, what depends on it is not
  loading?: boolean
  // rests as one line and opens on focus, with text or files; off, it is always open (the welcome screen, where the model is picked)
  collapsible?: boolean
}>(), { menuPlacement: 'top', rows: 1, loading: false, collapsible: true })
const emit = defineEmits<{
  send: [payload: { message: string; files: File[] }]
  stop: []
  'update:tier': [name: string]
  'update:reasoning': [name: string]
}>()

const { t } = useTrans()
const tiers = useTiersStore()
const auth = useAuthStore()

// the chips' own object URLs: the sent message makes its own, so clearing the composer never blanks its bubble
interface Chip {
  file: File
  preview: string | null
}
const chips = ref<Chip[]>([])
const uploadError = ref<string | null>(null)
// dragenter/dragleave fire for every child crossed, so the bar counts them instead of toggling
const dragDepth = ref(0)
const dragging = computed(() => dragDepth.value > 0)
const picker = useTemplateRef<HTMLInputElement>('picker')

const text = ref('')
const textarea = useTemplateRef<HTMLTextAreaElement>('textarea')
const modelMenu = useTemplateRef<InstanceType<typeof Menu>>('modelMenu')
// a phone gets the picker as a bottom sheet, anywhere else it stays a popover
const narrow = useMediaQuery('(max-width: 767px)', false)
const sheetOpen = ref(false)
const sheet = useTemplateRef<InstanceType<typeof Sheet>>('sheet')
// the sheet takes the keyboard away while it is open, so a person who was typing gets it back on the textarea when it closes
let restoreFocus = false
// focus anywhere in the form counts, the model menu and its sheet included
const focused = ref(false)

// the trigger of the model menu, and its menu-less twin when there is nothing to choose
const signature = 'flex h-7 min-w-0 items-center gap-1.5 rounded-lg px-2 text-meta'

// what was said goes where the caret is, for the user to read and correct: dictating never sends
function insertDictation(spoken: string): void {
  const el = textarea.value
  const start = el?.selectionStart ?? text.value.length
  const before = text.value.slice(0, start)
  const after = text.value.slice(el?.selectionEnd ?? start)
  const inserted = (before !== '' && !/\s$/.test(before) ? ' ' : '') + spoken
  text.value = before + inserted + (after !== '' && !/^\s/.test(after) ? ' ' : '') + after
  const caret = before.length + inserted.length
  void nextTick(() => {
    // a phone whose keyboard is closed keeps it closed: the text is read first
    if (!matchMedia('(pointer: coarse)').matches) el?.focus({ preventScroll: true })
    el?.setSelectionRange(caret, caret)
  })
}
const dictation = useDictation(insertDictation, (reason) => (uploadError.value = reason === null ? null : t(`chat.composer.dictation.error.${reason}`)))
const dictating = computed(() => dictation.state.value !== 'idle')

const hasContent = computed(() => !props.loading && (text.value.trim() !== '' || chips.value.length > 0))
const expanded = computed(() => !props.collapsible || !narrow.value || focused.value || sheetOpen.value || text.value !== '' || chips.value.length > 0 || uploadError.value !== null || dragging.value || dictating.value)
const showStop = computed(() => props.busy)
const showSend = computed(() => !props.busy)

const currentTier = computed(() => tiers.byName(props.tier))
const modes = computed(() => currentTier.value?.reasoning ?? [])
const hasReasoningChoice = computed(() => modes.value.length > 1)
const hasTierChoice = computed(() => tiers.tiers.length > 1)
const currentMode = computed(() => modes.value.find((m) => m.name === props.reasoning) ?? defaultMode(modes.value))

function resize(): void {
  const el = textarea.value
  if (!el) return
  // max-h is the growth cap: this only follows scrollHeight
  el.style.height = 'auto'
  el.style.height = `${el.scrollHeight}px`
}
watch(text, () => void nextTick(resize))

const limits = computed<UploadLimits | null>(() => auth.session?.uploads ?? null)
const canAttach = computed(() => !props.loading && limits.value !== null)

function attach(incoming: File[]): void {
  if (!limits.value || incoming.length === 0) return
  const { files, rejection } = addFiles(chips.value.map((c) => c.file), incoming, limits.value, currentTier.value?.vision ?? false)
  uploadError.value = rejection ? t(rejection.key, rejection.params) : null
  const known = new Set(chips.value.map((c) => c.file))
  chips.value = [...chips.value, ...files.filter((f) => !known.has(f)).map((file) => ({ file, preview: isImage(file) ? URL.createObjectURL(file) : null }))]
}

function release(chip: Chip): void {
  if (chip.preview) URL.revokeObjectURL(chip.preview)
}

function detach(chip: Chip): void {
  release(chip)
  chips.value = chips.value.filter((c) => c !== chip)
  uploadError.value = null
}

function clearFiles(): void {
  chips.value.forEach(release)
  chips.value = []
  uploadError.value = null
}

// the OS picker takes the keyboard away from the textarea on iOS (it closes a couple of seconds in): the focus is handed
// back once the picker answers, picked or cancelled
let refocusAfterPicker = false

function openPicker(): void {
  refocusAfterPicker = document.activeElement === textarea.value
  picker.value?.click()
}

function pickerDone(): void {
  if (!refocusAfterPicker) return
  refocusAfterPicker = false
  textarea.value?.focus({ preventScroll: true })
}

function onPick(event: Event): void {
  const input = event.target as HTMLInputElement
  attach(Array.from(input.files ?? []))
  input.value = ''
  pickerDone()
}

function onDragEnter(): void {
  if (canAttach.value) dragDepth.value++
}

function onDragLeave(): void {
  dragDepth.value = Math.max(0, dragDepth.value - 1)
}

function onDrop(event: DragEvent): void {
  dragDepth.value = 0
  if (canAttach.value) attach(Array.from(event.dataTransfer?.files ?? []))
}

function onPaste(event: ClipboardEvent): void {
  const files = Array.from(event.clipboardData?.files ?? [])
  if (files.length === 0 || !canAttach.value) return
  // a copied file also carries its name as text: the file is what was meant
  event.preventDefault()
  attach(files)
}

// iOS never focuses a tapped <button>: the textarea blurs when the emulated mouse events follow the touch, which closes the
// keyboard and folds the bar before the click lands. A button that must not cost the keyboard is clicked from its touchend
// instead, which cancels the emulated mouse events, so the focus never leaves the textarea
function onTouchEnd(event: TouchEvent): void {
  const button = (event.target as Element).closest<HTMLButtonElement>('button[data-keep-keyboard]')
  if (!button || !event.cancelable || document.activeElement !== textarea.value) return
  const touch = event.changedTouches[0]
  // a finger that slid off the button is a scroll or a cancelled tap
  if (touch && document.elementFromPoint(touch.clientX, touch.clientY)?.closest('button[data-keep-keyboard]') !== button) return
  event.preventDefault()
  button.click()
}

function openSheet(restore = document.activeElement === textarea.value): void {
  restoreFocus = restore
  textarea.value?.blur()
  sheetOpen.value = true
}

watch(
  sheetOpen,
  (open) => {
    if (open || !restoreFocus) return
    restoreFocus = false
    textarea.value?.focus()
  },
  { flush: 'sync' },
)

function onFocusOut(event: FocusEvent): void {
  const next = event.relatedTarget
  if (!(next instanceof Node && (event.currentTarget as HTMLElement).contains(next))) focused.value = false
}

// a tap on the bar's own padding or the folded bar's gaps is a tap on the input
function onBarClick(event: MouseEvent): void {
  if (!(event.target as HTMLElement).closest('button, a, input, textarea, [role="menu"]')) textarea.value?.focus()
}

function submit(): void {
  if (props.busy || !hasContent.value) return
  emit('send', { message: text.value.trim(), files: chips.value.map((c) => c.file) })
  text.value = ''
  clearFiles()
  // on a touch screen the keyboard would hide the answer: it closes on send, a desktop keeps typing
  if (matchMedia('(pointer: coarse)').matches) textarea.value?.blur()
}

function onKeydown(event: KeyboardEvent): void {
  // Enter sends on desktop only: on a phone it is a newline, and the send button is the way out
  if (event.key !== 'Enter' || event.shiftKey || event.isComposing) return
  if (matchMedia('(max-width: 767px)').matches) return
  event.preventDefault()
  submit()
}

function closeModelPicker(): void {
  sheet.value?.close()
  sheetOpen.value = false
  modelMenu.value?.close()
}
function selectTier(name: string): void {
  emit('update:tier', name)
  closeModelPicker()
}
// the sheet stays open on an effort change: it is often tuned together with the tier, and the check moves under the finger
function selectReasoning(name: string): void {
  emit('update:reasoning', name)
  if (!narrow.value) closeModelPicker()
}

onMounted(resize)
onBeforeUnmount(clearFiles)
defineExpose({
  openModelMenu: () => {
    if (!narrow.value) return modelMenu.value?.open()
    openSheet(false)
  },
  focus: () => textarea.value?.focus(),
  // focused with nothing typed: where ↑ recalls the last message instead of moving a caret
  isIdle: () => document.activeElement === textarea.value && text.value === '',
  setText: (value: string) => (text.value = value),
  // a failed send hands back what was attached, as it does what was typed
  setFiles: (files: File[]) => {
    clearFiles()
    attach(files)
  },
})
</script>

<template>
  <form ref="form" :class="formClass ?? 'mx-auto max-w-3xl'" @submit.prevent="submit" @touchend="onTouchEnd" @focusin="focused = true" @focusout="onFocusOut">
    <div
      :class="['composer-bar relative flex flex-wrap items-center gap-x-1.5 gap-y-0.5 bg-field shadow-[0_4px_16px_-6px_rgb(16_24_24/0.1)] ring-1 ring-line-strong transition-all focus-within:ring-2 focus-within:ring-brand', expanded ? 'rounded-3xl px-2.5 pt-2 pb-1.5' : 'rounded-full px-1.5 py-1.5', dragging && 'composer-bar--dragover ring-2 ring-brand']"
      :data-expanded="expanded || undefined"
      @click="onBarClick"
      @dragenter.prevent="onDragEnter"
      @dragover.prevent
      @dragleave="onDragLeave"
      @drop.prevent="onDrop"
    >
      <ul v-if="chips.length > 0" data-unsent class="order-1 flex basis-full flex-wrap gap-1.5 px-1 pb-1" :aria-label="t('chat.composer.attach_files')">
        <li v-for="chip in chips" :key="chip.file.name + chip.file.size + chip.file.lastModified" class="flex h-9 max-w-full items-center gap-2 rounded-full bg-surface-2 pr-1 pl-2 ring-1 ring-line">
          <img v-if="chip.preview" :src="chip.preview" alt="" class="h-6 w-6 shrink-0 rounded-sm object-cover" />
          <Icon v-else name="lucide:file-text" class="h-4 w-4 shrink-0 text-brand" />
          <span class="min-w-0 max-w-40 truncate text-meta text-ink">{{ chip.file.name }}</span>
          <span class="shrink-0 text-2xs text-ink-secondary tabular-nums">{{ formatBytes(chip.file.size) }}</span>
          <button
            type="button"
            data-haptic
            data-keep-keyboard
            class="ada-inline-action pointer-coarse:h-9 pointer-coarse:w-9"
            :title="t('chat.composer.remove_attachment', { name: chip.file.name })"
            :aria-label="t('chat.composer.remove_attachment', { name: chip.file.name })"
            @click="detach(chip)"
          >
            <Icon name="lucide:x" class="h-3.5 w-3.5" />
          </button>
        </li>
      </ul>
      <p v-if="uploadError" role="alert" class="order-1 basis-full px-2 pb-1 text-xs leading-[1.45] text-danger-ink">{{ uploadError }}</p>
      <p v-if="dragging" class="order-1 basis-full px-2 pb-1 text-xs text-brand-ink">{{ t('chat.composer.drop_files') }}</p>
      <p v-if="dictating" role="status" data-dictation class="order-1 flex basis-full flex-wrap items-center gap-x-2 px-2 pb-1 text-xs leading-[1.45] text-ink-secondary">
        <template v-if="dictation.state.value === 'transcribing'">{{ t('chat.composer.dictation.transcribing') }}</template>
        <template v-else>
          <span class="h-2 w-2 shrink-0 animate-pulse rounded-full bg-danger" aria-hidden="true" />
          <span class="tabular-nums">{{ t('chat.composer.dictation.recording', { elapsed: formatDuration(dictation.seconds.value), max: formatDuration(dictation.maxSeconds.value) }) }}</span>
          <span v-if="dictation.external.value">{{ t('chat.composer.dictation.external') }}</span>
          <button type="button" data-keep-keyboard class="ml-auto font-medium text-ink underline underline-offset-2" @click="dictation.cancel()">{{ t('common.cancel') }}</button>
        </template>
      </p>

      <!-- max-h is the growth cap: 6.5rem / 12.5rem are 4 / 8 lines of leading-6 plus py-1 at either root size -->
      <textarea
        ref="textarea"
        v-model="text"
        :rows="rows"
        :disabled="loading"
        :placeholder="placeholder"
        :class="['placeholder-ink-tertiary max-h-[6.5rem] min-w-0 outline-none bg-transparent px-2 py-1 leading-6 text-body text-ink resize-none md:max-h-[12.5rem]', expanded ? 'order-2 basis-full' : 'order-3 flex-1']"
        @keydown="onKeydown"
        @paste="onPaste"
      />

      <!-- open: the controls get their own row, sharing one with the textarea left ~160px of input on a phone.
           folded: `contents` dissolves the row so attach, input and send sit on one line -->
      <div :class="['order-3 items-center gap-1.5', expanded ? 'flex basis-full' : 'contents']">
        <input ref="picker" type="file" multiple hidden :accept="ACCEPT" @change="onPick" @cancel="pickerDone" />
        <Button v-if="canAttach" variant="ghost" size="icon" compact data-haptic data-keep-keyboard :title="t('chat.composer.attach_files')" :aria-label="t('chat.composer.attach_files')" class="order-2 rounded-full pointer-coarse:h-9 pointer-coarse:w-9" @click="openPicker">
          <Icon name="lucide:paperclip" class="h-4 w-4" />
        </Button>

        <div :class="['order-4 flex shrink-0 items-center gap-1.5', expanded && 'ml-auto']">
          <Button
            v-if="dictation.supported.value && !loading"
            :variant="dictation.state.value === 'recording' ? 'danger' : 'ghost'"
            size="icon"
            compact
            data-haptic
            data-keep-keyboard
            data-dictate
            :aria-pressed="dictation.state.value === 'recording'"
            :disabled="dictation.state.value === 'starting' || dictation.state.value === 'transcribing'"
            :title="t(dictation.state.value === 'recording' ? 'chat.composer.dictation.stop' : 'chat.composer.dictation.start')"
            :aria-label="t(dictation.state.value === 'recording' ? 'chat.composer.dictation.stop' : 'chat.composer.dictation.start')"
            class="rounded-full pointer-coarse:h-9 pointer-coarse:w-9"
            @click="dictation.toggle()"
          >
            <Icon :name="dictation.state.value === 'transcribing' ? 'lucide:loader-circle' : dictation.state.value === 'recording' ? 'lucide:square' : 'lucide:mic'" :class="['h-4 w-4', dictation.state.value === 'transcribing' && 'animate-spin']" />
          </Button>
          <Button v-if="showSend" size="icon" compact type="submit" data-haptic="success" data-keep-keyboard :title="t('chat.composer.send')" :disabled="!hasContent" class="rounded-full pointer-coarse:h-9 pointer-coarse:w-9 relative before:absolute before:-inset-1 before:content-[''] disabled:bg-fill-strong disabled:text-ink-tertiary disabled:opacity-100 disabled:shadow-none">
            <Icon name="lucide:arrow-up" class="h-4 w-4" />
          </Button>
          <Button v-if="showStop" size="icon" compact data-haptic data-keep-keyboard :title="t('chat.composer.stop')" class="rounded-full pointer-coarse:h-9 pointer-coarse:w-9 relative before:absolute before:-inset-1 before:content-['']" @click="emit('stop')">
            <Icon name="lucide:square" class="h-3.5 w-3.5" />
          </Button>
        </div>
      </div>
    </div>

    <!-- under the bar, like Claude: what is asked of the model, off the input's own row -->
    <div v-show="expanded" class="flex min-h-8 items-center justify-between gap-2 px-1 pt-1">
      <div class="flex min-w-0 items-center gap-2 pl-2">
        <!-- discreet, not hidden: the honest counterpart to the tier menu's privacy badge -->
        <span v-if="(withheld ?? 0) > 0" class="inline-flex shrink-0 items-center gap-1 text-xs font-medium text-warning-ink" :title="t('chat.composer.withheld_hint', { count: withheld })">
          <Icon name="lucide:lock" class="h-3 w-3" />{{ withheld }}
        </span>
        <span v-if="hint" class="min-w-0 truncate text-xs text-ink-secondary">{{ hint }}</span>
      </div>

      <Skeleton v-if="loading" data-skeleton-signature class="h-7 w-24 rounded-md" />
      <template v-else-if="hasTierChoice || hasReasoningChoice">
        <button
          v-if="narrow"
          type="button"
          aria-haspopup="dialog"
          data-keep-keyboard
          :aria-expanded="sheetOpen"
          :aria-label="t('chat.composer.model_and_reasoning')"
          :title="t('chat.composer.model_and_reasoning')"
          :class="[signature, 'press ml-auto transition-colors hover:bg-hover']"
          @click="openSheet()"
        >
          <ModelSignature :label="currentTier?.label ?? tier ?? ''" :mode="hasReasoningChoice ? currentMode?.label : null" chevron />
        </button>
        <Menu v-else ref="modelMenu" panel-width="model-menu w-[26rem]" :placement="menuPlacement" class="ml-auto min-w-0" :label="t('chat.composer.model_and_reasoning')">
          <template #trigger>
            <MenuTrigger :aria-label="t('chat.composer.model_and_reasoning')" :title="t('chat.composer.model_and_reasoning')" :class="[signature, 'w-full transition-colors hover:bg-hover']">
              <ModelSignature :label="currentTier?.label ?? tier ?? ''" :mode="hasReasoningChoice ? currentMode?.label : null" chevron />
            </MenuTrigger>
          </template>
          <ModelPicker variant="menu" :tier="tier" :reasoning="reasoning" @update:tier="selectTier" @update:reasoning="selectReasoning" />
        </Menu>
      </template>
      <!-- with nothing to choose the signature stays, so the answer's model is still named -->
      <span v-else :class="[signature, 'ml-auto']">
        <ModelSignature :label="currentTier?.label ?? tier ?? ''" />
      </span>
    </div>
    <Sheet v-if="narrow" ref="sheet" v-model:open="sheetOpen" :title="t('chat.composer.model_and_reasoning')">
      <ModelPicker variant="sheet" :tier="tier" :reasoning="reasoning" @update:tier="selectTier" @update:reasoning="selectReasoning" />
    </Sheet>
  </form>
</template>
