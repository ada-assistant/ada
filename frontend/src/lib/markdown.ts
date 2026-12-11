import DOMPurify from 'dompurify'
import MarkdownIt from 'markdown-it'
import { type CitationEnv, citations } from './markdownCitations'

// html: false escapes raw HTML (mirror of commonmark's html_input: escape); markdown-it's own
// validateLink already refuses javascript:, vbscript: and non-image data: URLs
const md = new MarkdownIt({ html: false, linkify: false, breaks: false }).use(citations)

const defaultLinkOpen = md.renderer.rules.link_open ?? ((tokens, idx, options, _env, self) => self.renderToken(tokens, idx, options))
md.renderer.rules.link_open = (tokens, idx, options, env, self) => {
  const href = String(tokens[idx].attrGet('href') ?? '')
  if (/^https?:\/\//i.test(href)) {
    tokens[idx].attrSet('target', '_blank')
    tokens[idx].attrSet('rel', 'noopener noreferrer')
  }
  return defaultLinkOpen(tokens, idx, options, env, self)
}

// the CSP's img-src refuses remote hosts: a remote image is a tracking beacon the model could plant, so it is shown as a link
const defaultImage = md.renderer.rules.image ?? ((tokens, idx, options, _env, self) => self.renderToken(tokens, idx, options))
md.renderer.rules.image = (tokens, idx, options, env, self) => {
  const src = String(tokens[idx].attrGet('src') ?? '')
  if (!/^(https?:)?\/\//i.test(src)) {
    return defaultImage(tokens, idx, options, env, self)
  }
  const label = md.utils.escapeHtml(tokens[idx].content || src)
  return `<a href="${md.utils.escapeHtml(src)}" target="_blank" rel="noopener noreferrer">${label}</a>`
}

// a code block gets a frame and a header naming its language; Markdown.vue puts the copy button there (the sanitizer refuses a <button>)
for (const rule of ['fence', 'code_block'] as const) {
  const render = md.renderer.rules[rule]
  if (!render) continue
  md.renderer.rules[rule] = (tokens, idx, options, env, self) => {
    const language = md.utils.escapeHtml(tokens[idx].info.trim().split(/\s+/)[0])
    return `<div class="code-block"><div class="code-block__head"><span>${language}</span></div>${render(tokens, idx, options, env, self)}</div>`
  }
}

// the second line of defense: whatever the parser lets through is sanitized again before v-html
export function renderMarkdown(source: string, citationEnv: CitationEnv = {}): string {
  return DOMPurify.sanitize(md.render(source, { ...citationEnv }), {
    USE_PROFILES: { html: true },
    ADD_ATTR: ['target'],
    FORBID_TAGS: ['style', 'form', 'input', 'button', 'iframe', 'object', 'embed'],
  })
}
