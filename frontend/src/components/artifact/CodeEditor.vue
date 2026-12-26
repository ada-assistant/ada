<script setup lang="ts">
import { HighlightStyle, syntaxHighlighting } from '@codemirror/language'
import { Compartment, EditorState } from '@codemirror/state'
import { EditorView } from '@codemirror/view'
import { tags } from '@lezer/highlight'
import { basicSetup } from 'codemirror'
import { onBeforeUnmount, onMounted, useTemplateRef, watch } from 'vue'
import { useTrans } from '@/composables/useTrans'
import { codeLanguage } from '@/lib/codeLanguage'
import { log } from '@/lib/log'

/**
 * The source of an artifact, edited when it is code (a script, a page, an svg, a diagram) or only read (`readonly`).
 * It only ever holds text: what is typed here runs nowhere but in the isolated frame, once saved.
 */
const props = defineProps<{ content: string; type: string; name?: string; readonly?: boolean }>()
const emit = defineEmits<{ change: [] }>()
const { t } = useTrans()
const host = useTemplateRef<HTMLElement>('host')
let view: EditorView | null = null

// the app's tokens, so the editor follows the theme like every other surface
const theme = EditorView.theme({
  '&': { height: '100%', color: 'var(--color-ink)', backgroundColor: 'var(--color-surface)', fontSize: '13px' },
  '.cm-scroller': { fontFamily: 'ui-monospace, SFMono-Regular, Menlo, monospace', lineHeight: '1.55' },
  '.cm-content': { caretColor: 'var(--color-ink)', padding: '12px 0' },
  '.cm-gutters': { backgroundColor: 'var(--color-surface)', color: 'var(--color-ink-tertiary)', border: 'none' },
  '.cm-activeLine, .cm-activeLineGutter': { backgroundColor: 'var(--color-fill)' },
  '&.cm-focused': { outline: 'none' },
  '&.cm-focused .cm-selectionBackground, .cm-selectionBackground, ::selection': { backgroundColor: 'var(--color-brand-focus)' },
  '.cm-cursor': { borderLeftColor: 'var(--color-ink)' },
})
const highlight = HighlightStyle.define([
  { tag: [tags.tagName, tags.keyword], color: 'var(--color-brand-ink)' },
  { tag: [tags.attributeName, tags.propertyName], color: 'var(--color-info-ink)' },
  { tag: [tags.string, tags.attributeValue], color: 'var(--color-success-ink)' },
  { tag: [tags.comment], color: 'var(--color-ink-tertiary)', fontStyle: 'italic' },
  { tag: [tags.number, tags.bool, tags.atom], color: 'var(--color-warning-ink)' },
])
// code says its language by its file name, the other sources by their type
const filename = () => (props.type === 'code' ? (props.name ?? '') : `source.${props.type}`)
const language = new Compartment()

async function highlightAs(name: string): Promise<void> {
  try {
    const extension = await codeLanguage(name)
    if (name === filename()) view?.dispatch({ effects: language.reconfigure(extension) })
  } catch (error) {
    // the source stays readable as plain text
    log.warn('Loading a code grammar failed', {}, error)
  }
}

onMounted(() => {
  view = new EditorView({
    parent: host.value!,
    state: EditorState.create({
      doc: props.content,
      extensions: [
        basicSetup,
        language.of([]),
        theme,
        syntaxHighlighting(highlight),
        EditorView.lineWrapping,
        EditorState.readOnly.of(props.readonly === true),
        EditorView.editable.of(props.readonly !== true),
        EditorView.contentAttributes.of({ 'aria-label': t('editor.source'), ...(props.readonly ? { 'aria-readonly': 'true', tabindex: '0' } : {}) }),
        EditorView.updateListener.of((update) => update.docChanged && emit('change')),
      ],
    }),
  })
  void highlightAs(filename())
})
onBeforeUnmount(() => {
  view?.destroy()
  view = null
})
watch(filename, (name) => void highlightAs(name))

// a source being read follows the version shown; one being edited is the user's until it is saved
watch(
  () => props.content,
  (content) => {
    if (props.readonly && view && content !== view.state.doc.toString()) view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: content } })
  },
)

defineExpose({ value: (): string => view?.state.doc.toString() ?? props.content })
</script>

<template>
  <div ref="host" class="code-editor min-h-0 flex-1 overflow-hidden" />
</template>
