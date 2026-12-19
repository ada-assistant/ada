import type { ComputedRef, InjectionKey } from 'vue'
import type { ArtifactRef, Step } from '@/lib/events'

/** How a message opens an artifact, provided by whatever shows the panel around it. */
export const ARTIFACT_PANEL: InjectionKey<{ openId: ComputedRef<string | null>; open: (id: string) => Promise<void> }> = Symbol('artifact-panel')

export type ArtifactType = 'document' | 'slides' | 'html' | 'svg' | 'diagram'

const ICONS: Record<string, string> = {
  document: 'lucide:file-text',
  slides: 'lucide:presentation',
  html: 'lucide:app-window',
  svg: 'lucide:image',
  diagram: 'lucide:workflow',
  // what the library lists beside artifacts: the kinds of a generated file
  image: 'lucide:image',
  audio: 'lucide:audio-lines',
  video: 'lucide:film',
  file: 'lucide:file-down',
}

export const artifactIcon = (type: string): string => ICONS[type] ?? 'lucide:file'

/** What a source is highlighted as when shown as code. */
export const sourceLanguage = (type: string): string => ({ html: 'html', svg: 'xml', diagram: 'mermaid' })[type] ?? 'markdown'

// a type whose source runs in the isolated frame rather than in the app
export const isFramed = (type: string): boolean => type === 'html' || type === 'diagram'

/** The artifacts a turn wrote, each once, at the last version that turn left it. */
export function artifactsOf(steps: Step[]): ArtifactRef[] {
  const latest = new Map<string, ArtifactRef>()
  for (const step of steps) {
    if (step.artifact) latest.set(step.artifact.id, step.artifact)
  }
  return [...latest.values()]
}

const base = (id: string): string => `/api/web/artifacts/${encodeURIComponent(id)}`

export const frameUrl = (id: string, version: number, dark: boolean): string => `${base(id)}/frame?version=${version}&theme=${dark ? 'dark' : 'light'}`
export const sourceUrl = (id: string, version: number, download = false): string => `${base(id)}/source?version=${version}${download ? '&download=1' : ''}`

/** The files a type exports to, made by the server on request. */
export const exportFormats = (type: string): string[] => ({ document: ['pdf', 'docx'], slides: ['pdf', 'pptx'] })[type] ?? []
export const exportUrl = (id: string, version: number, format: string): string => `${base(id)}/export?version=${version}&format=${format}`

/** A fenced block no run of backticks inside the source can close. */
export function fenced(source: string, language: string): string {
  // counted one by one: a source of half a megabyte may hold more runs than a call takes arguments
  let longest = 2
  for (const run of source.matchAll(/`+/g)) longest = Math.max(longest, run[0].length)
  const fence = '`'.repeat(longest + 1)
  return `${fence}${language}\n${source}\n${fence}`
}
