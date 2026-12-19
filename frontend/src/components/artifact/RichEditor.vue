<script setup lang="ts">
import { EditorContent, useEditor } from '@tiptap/vue-3'
import { onBeforeUnmount } from 'vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useTrans } from '@/composables/useTrans'
import { richExtensions } from '@/lib/richMarkdown'

/**
 * The editor of a document or of a deck's slides: what you see is the text, what is stored is Markdown.
 * In a deck a separator is the end of a slide.
 */
const props = defineProps<{ content: string; slides?: boolean }>()
const emit = defineEmits<{ change: [] }>()
const { t } = useTrans()

const editor = useEditor({
  extensions: richExtensions(),
  content: props.content,
  contentType: 'markdown',
  editorProps: { attributes: { class: 'chat-markdown prose max-w-none focus:outline-none', role: 'textbox', 'aria-multiline': 'true' } },
  onUpdate: () => emit('change'),
})
onBeforeUnmount(() => editor.value?.destroy())

const chain = () => editor.value!.chain().focus()
const TOOLS = [
  { id: 'bold', icon: 'lucide:bold', active: () => editor.value?.isActive('bold'), run: () => chain().toggleBold().run() },
  { id: 'italic', icon: 'lucide:italic', active: () => editor.value?.isActive('italic'), run: () => chain().toggleItalic().run() },
  { id: 'heading1', icon: 'lucide:heading-1', active: () => editor.value?.isActive('heading', { level: 1 }), run: () => chain().toggleHeading({ level: 1 }).run() },
  { id: 'heading2', icon: 'lucide:heading-2', active: () => editor.value?.isActive('heading', { level: 2 }), run: () => chain().toggleHeading({ level: 2 }).run() },
  { id: 'heading3', icon: 'lucide:heading-3', active: () => editor.value?.isActive('heading', { level: 3 }), run: () => chain().toggleHeading({ level: 3 }).run() },
  { id: 'bullet_list', icon: 'lucide:list', active: () => editor.value?.isActive('bulletList'), run: () => chain().toggleBulletList().run() },
  { id: 'ordered_list', icon: 'lucide:list-ordered', active: () => editor.value?.isActive('orderedList'), run: () => chain().toggleOrderedList().run() },
  { id: 'quote', icon: 'lucide:text-quote', active: () => editor.value?.isActive('blockquote'), run: () => chain().toggleBlockquote().run() },
  { id: 'code_block', icon: 'lucide:square-code', active: () => editor.value?.isActive('codeBlock'), run: () => chain().toggleCodeBlock().run() },
  { id: 'table', icon: 'lucide:table', active: () => false, run: () => chain().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run() },
  { id: 'rule', icon: 'lucide:minus', active: () => false, run: () => chain().setHorizontalRule().run() },
  { id: 'undo', icon: 'lucide:undo-2', active: () => false, run: () => chain().undo().run() },
  { id: 'redo', icon: 'lucide:redo-2', active: () => false, run: () => chain().redo().run() },
] as const

const label = (id: (typeof TOOLS)[number]['id']) => (id === 'rule' && props.slides ? t('editor.new_slide') : t(`editor.${id}`))

defineExpose({ markdown: (): string => editor.value?.getMarkdown() ?? props.content })
</script>

<template>
  <div :class="['rich-editor flex min-h-0 flex-1 flex-col', slides && 'rich-editor--slides']">
    <div class="flex shrink-0 flex-wrap items-center gap-0.5 border-b border-line px-3 py-1" role="toolbar" :aria-label="t('editor.toolbar')">
      <Button v-for="tool in TOOLS" :key="tool.id" variant="ghost" size="icon" compact :aria-pressed="tool.active() ?? false" :aria-label="label(tool.id)" :title="label(tool.id)" :class="tool.active() && 'bg-selected text-ink'" @click="tool.run()">
        <Icon :name="tool.icon" class="h-4 w-4" />
      </Button>
    </div>
    <EditorContent :editor="editor" class="min-h-0 flex-1 overflow-auto px-5 py-6 sm:px-8" />
  </div>
</template>
