import { Editor, type Extensions } from '@tiptap/core'
import { TableKit } from '@tiptap/extension-table'
import { Markdown } from '@tiptap/markdown'
import StarterKit from '@tiptap/starter-kit'

/**
 * The rich editor of documents and slides. Markdown stays the one stored form: the editor reads it and
 * writes it back, and only what both can express survives. A link is kept as text with its address but is
 * never followed from the editor; nothing here ever renders raw HTML.
 */
export const richExtensions = (): Extensions => [
  StarterKit.configure({ link: { openOnClick: false, autolink: false } }),
  TableKit.configure({ table: { resizable: false } }),
  Markdown.configure({ markedOptions: { gfm: true } }),
]

export function createRichEditor(options: { element?: HTMLElement; content: string; onUpdate?: () => void }): Editor {
  return new Editor({
    element: options.element,
    extensions: richExtensions(),
    content: options.content,
    contentType: 'markdown',
    onUpdate: options.onUpdate,
  })
}

/** What the editor would store for this Markdown, untouched: the form a save writes. */
export function roundTrip(markdown: string): string {
  const editor = createRichEditor({ content: markdown })
  try {
    return editor.getMarkdown()
  } finally {
    editor.destroy()
  }
}
