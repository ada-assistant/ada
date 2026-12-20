<script setup lang="ts">
import type { Editor } from '@tiptap/core'
import { EditorContent, useEditor } from '@tiptap/vue-3'
import { onBeforeUnmount, ref, useTemplateRef } from 'vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import Menu from '@/components/ui/Menu.vue'
import MenuOption from '@/components/ui/menu/MenuOption.vue'
import MenuTrigger from '@/components/ui/menu/MenuTrigger.vue'
import { useTrans } from '@/composables/useTrans'
import { wordCount, type Heading } from '@/lib/documentText'
import { richExtensions } from '@/lib/richMarkdown'
import DocumentStatus from './DocumentStatus.vue'
import '@/styles/artifact.css'

/**
 * The editor of a document or of a deck's slides: the same sheet the document is read on, under a ribbon.
 * What you see is the text, what is stored is Markdown. In a deck a separator is the end of a slide.
 */
const props = defineProps<{ content: string; slides?: boolean }>()
const emit = defineEmits<{ change: [] }>()
const { t } = useTrans()

const stage = useTemplateRef<HTMLElement>('stage')
const zoom = ref(1)
const words = ref(0)
const headings = ref<Heading[]>([])

// what the status bar says, read from the text being edited rather than from the last save
function survey(editor: Editor): void {
  words.value = wordCount(editor.getText())
  const found: Heading[] = []
  editor.state.doc.forEach((node) => {
    const level = node.attrs.level as number
    if (node.type.name === 'heading' && level <= 3 && node.textContent.trim() !== '') found.push({ level: level as Heading['level'], text: node.textContent.trim() })
  })
  headings.value = found
}

const editor = useEditor({
  extensions: richExtensions(),
  content: props.content,
  contentType: 'markdown',
  editorProps: { attributes: { class: 'chat-markdown prose doc-prose max-w-none focus:outline-none', role: 'textbox', 'aria-multiline': 'true' } },
  onCreate: ({ editor }) => survey(editor),
  onUpdate: ({ editor }) => {
    survey(editor)
    emit('change')
  },
})
onBeforeUnmount(() => editor.value?.destroy())

const chain = () => editor.value!.chain().focus()
const active = (name: string, attributes?: Record<string, unknown>) => editor.value?.isActive(name, attributes) ?? false

interface Tool {
  id: string
  icon: string
  active?: () => boolean
  disabled?: () => boolean
  run: () => void
}

const GROUPS: Tool[][] = [
  [
    { id: 'undo', icon: 'lucide:undo-2', disabled: () => !editor.value?.can().undo(), run: () => chain().undo().run() },
    { id: 'redo', icon: 'lucide:redo-2', disabled: () => !editor.value?.can().redo(), run: () => chain().redo().run() },
  ],
  [
    { id: 'bold', icon: 'lucide:bold', active: () => active('bold'), run: () => chain().toggleBold().run() },
    { id: 'italic', icon: 'lucide:italic', active: () => active('italic'), run: () => chain().toggleItalic().run() },
    { id: 'strike', icon: 'lucide:strikethrough', active: () => active('strike'), run: () => chain().toggleStrike().run() },
    { id: 'code', icon: 'lucide:code', active: () => active('code'), run: () => chain().toggleCode().run() },
  ],
  [
    { id: 'bullet_list', icon: 'lucide:list', active: () => active('bulletList'), run: () => chain().toggleBulletList().run() },
    { id: 'ordered_list', icon: 'lucide:list-ordered', active: () => active('orderedList'), run: () => chain().toggleOrderedList().run() },
    { id: 'quote', icon: 'lucide:text-quote', active: () => active('blockquote'), run: () => chain().toggleBlockquote().run() },
  ],
  [
    { id: 'code_block', icon: 'lucide:square-code', active: () => active('codeBlock'), run: () => chain().toggleCodeBlock().run() },
    { id: 'table', icon: 'lucide:table', run: () => chain().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run() },
    { id: 'rule', icon: props.slides ? 'lucide:between-horizontal-end' : 'lucide:minus', run: () => chain().setHorizontalRule().run() },
  ],
]

// only while the caret is in a table: the rows and columns around it
const TABLE: Tool[] = [
  { id: 'row_add', icon: 'lucide:between-horizontal-start', run: () => chain().addRowAfter().run() },
  { id: 'column_add', icon: 'lucide:between-vertical-start', run: () => chain().addColumnAfter().run() },
  { id: 'row_delete', icon: 'lucide:rows-3', run: () => chain().deleteRow().run() },
  { id: 'column_delete', icon: 'lucide:columns-3', run: () => chain().deleteColumn().run() },
  { id: 'table_delete', icon: 'lucide:trash-2', run: () => chain().deleteTable().run() },
]

const STYLES = [
  { id: 'paragraph', level: 0 },
  { id: 'heading1', level: 1 },
  { id: 'heading2', level: 2 },
  { id: 'heading3', level: 3 },
] as const

// read at each render, like every tool: the editor's state is not reactive, its transactions re-render
const style = () => STYLES.find((option) => option.level > 0 && active('heading', { level: option.level })) ?? STYLES[0]

function setStyle(level: number): void {
  if (level === 0) chain().setParagraph().run()
  else chain().setHeading({ level: level as 1 | 2 | 3 }).run()
}

const label = (id: string) => (id === 'rule' && props.slides ? t('editor.new_slide') : t(`editor.${id}`))

function go(index: number): void {
  stage.value?.querySelectorAll('.ProseMirror > :is(h1, h2, h3)')[index]?.scrollIntoView({ block: 'start', behavior: 'smooth' })
}

defineExpose({ markdown: (): string => editor.value?.getMarkdown() ?? props.content })
</script>

<template>
  <div :class="['rich-editor flex min-h-0 flex-1 flex-col', slides && 'rich-editor--slides']">
    <div class="doc-ribbon" role="toolbar" :aria-label="t('editor.toolbar')">
      <template v-for="(group, index) in GROUPS" :key="index">
        <span v-if="index > 0" class="doc-ribbon__rule" aria-hidden="true" />
        <Menu v-if="index === 1" :label="t('editor.style')" align="start" panel-width="w-[200px]">
          <template #trigger>
            <MenuTrigger class="doc-ribbon__style" :aria-label="t('editor.style')" :title="t('editor.style')">
              <span class="min-w-0 flex-1 truncate text-left">{{ t(`editor.${style().id}`) }}</span>
              <Icon name="lucide:chevron-down" class="h-3.5 w-3.5 shrink-0" />
            </MenuTrigger>
          </template>
          <MenuOption v-for="option in STYLES" :key="option.id" :label="t(`editor.${option.id}`)" :selected="style().id === option.id" :class="`doc-style doc-style--${option.level}`" @click="setStyle(option.level)" />
        </Menu>
        <Button v-for="tool in group" :key="tool.id" variant="ghost" size="icon" compact :disabled="tool.disabled?.() ?? false" :aria-pressed="tool.active ? tool.active() : undefined" :aria-label="label(tool.id)" :title="label(tool.id)" :class="tool.active?.() && 'bg-selected text-ink'" @click="tool.run()">
          <Icon :name="tool.icon" class="h-4 w-4" />
        </Button>
      </template>
      <template v-if="active('table')">
        <span class="doc-ribbon__rule" aria-hidden="true" />
        <Button v-for="tool in TABLE" :key="tool.id" variant="ghost" size="icon" compact :aria-label="t(`editor.${tool.id}`)" :title="t(`editor.${tool.id}`)" @click="tool.run()">
          <Icon :name="tool.icon" class="h-4 w-4" />
        </Button>
      </template>
    </div>
    <div ref="stage" class="doc-stage min-h-0 flex-1 overflow-auto" @click.self="chain().run()">
      <div class="doc-sheet" :style="{ zoom }">
        <EditorContent :editor="editor" />
      </div>
    </div>
    <DocumentStatus v-model:zoom="zoom" :words="words" :headings="headings" @go="go" />
  </div>
</template>
