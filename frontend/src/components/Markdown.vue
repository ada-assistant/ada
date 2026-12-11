<script setup lang="ts">
import { computed, nextTick, onMounted, useTemplateRef, watch } from 'vue'
import { useTrans } from '@/composables/useTrans'
import { renderMarkdown } from '@/lib/markdown'
import type { CitationSource } from '@/lib/markdownCitations'

const props = defineProps<{ source: string; streaming?: boolean; sources?: Map<number, CitationSource> }>()
const emit = defineEmits<{ cite: [numbers: number[]]; preview: [n: number | null, anchor?: DOMRect] }>()
const { t } = useTrans()
const root = useTemplateRef<HTMLElement>('root')

// the only v-html of the app: the string comes out of DOMPurify, and the cursor is a constant
const html = computed(() => renderMarkdown(props.source, { sources: props.sources, label: (numbers, site) => (numbers.length > 1 ? t('chat.assistant.cite_group', { site, count: numbers.length - 1 }) : t('chat.assistant.cite_site', { site })) }) + (props.streaming ? '<span class="typing-cursor" aria-hidden="true"></span>' : ''))

const COPY = '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="14" height="14" x="8" y="8" rx="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/></svg>'
const CHECK = '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>'

async function enhance(): Promise<void> {
  const blocks = root.value?.querySelectorAll<HTMLElement>('.code-block:not([data-enhanced])')
  if (!blocks?.length) return
  const { default: hljs } = await import('highlight.js/lib/common')
  for (const block of blocks) {
    const code = block.querySelector<HTMLElement>('pre code')
    const head = block.querySelector<HTMLElement>('.code-block__head')
    // two runs can overlap on the import above: the second finds the block already done
    if (!code || !head || block.dataset.enhanced !== undefined) continue
    block.dataset.enhanced = ''
    hljs.highlightElement(code)
    const button = document.createElement('button')
    button.type = 'button'
    button.className = 'hljs-copy-btn'
    button.title = t('js.code.copy')
    button.setAttribute('aria-label', t('js.code.copy'))
    button.innerHTML = COPY
    button.addEventListener('click', () => {
      void navigator.clipboard.writeText(code.textContent ?? '').then(() => {
        button.classList.add('copied')
        button.innerHTML = CHECK
        setTimeout(() => {
          button.classList.remove('copied')
          button.innerHTML = COPY
        }, 2000)
      })
    })
    head.appendChild(button)
  }
}

// citation tokens live inside v-html: one delegated listener rather than one per token
function onClick(event: MouseEvent): void {
  const cite = (event.target as HTMLElement).closest<HTMLElement>('a.cite')
  // a chip that links straight to its page is left to the browser
  if (!cite || cite.getAttribute('href') !== '#') return
  event.preventDefault()
  emit('cite', (cite.dataset.cite ?? '').split(',').map(Number))
}

const citeOf = (target: EventTarget | null) => (target instanceof Element ? target.closest<HTMLElement>('a.cite') : null)

// a pointer that hovers, or the keyboard: a finger has the tap, which follows the link
function onEnter(event: MouseEvent | FocusEvent): void {
  const cite = citeOf(event.target)
  // a chip standing for several sources has no single card to show
  if (!cite || cite.dataset.cite?.includes(',') || (event.type === 'mouseover' && !window.matchMedia('(hover: hover)').matches)) return
  emit('preview', Number(cite.dataset.cite), cite.getBoundingClientRect())
}

function onLeave(event: MouseEvent | FocusEvent): void {
  const cite = citeOf(event.target)
  if (cite && citeOf(event.relatedTarget) !== cite) emit('preview', null)
}

onMounted(enhance)
watch(html, () => void nextTick(enhance), { flush: 'post' })
</script>

<template>
  <div ref="root" class="chat-markdown prose max-w-none break-words" aria-live="polite" aria-atomic="false" @click="onClick" @mouseover="onEnter" @mouseout="onLeave" @focusin="onEnter" @focusout="onLeave" v-html="html" />
</template>
