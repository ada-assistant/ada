export type SceneId = 'chat' | 'task' | 'cli'
export type StepStatus = 'hidden' | 'running' | 'done'

interface Span {
  from: number
  to: number
}

interface Step {
  icon: string
  // a translation key, or the literal output of the CLI (which is not translated)
  key?: string
  text?: string
  at: number
  doneAt: number
}

export interface Scene {
  id: SceneId
  label: string
  duration: number
  prompt: Span & { key: string }
  steps: Step[]
  reply?: Span & { key: string }
  // the instant the closing element appears (the notification of a scheduled task)
  final?: number
}

export interface SceneState {
  prompt: number
  steps: StepStatus[]
  reply: number
  final: boolean
}

export const FADE_MS = 500

export const scenes: Scene[] = [
  {
    id: 'chat',
    label: 'login.showcase.surface.chat',
    duration: 9000,
    prompt: { key: 'login.showcase.chat.prompt', from: 400, to: 1900 },
    steps: [
      { icon: 'lucide:brain', key: 'login.showcase.chat.step.memory', at: 2200, doneAt: 3100 },
      { icon: 'lucide:calendar', key: 'login.showcase.chat.step.calendar', at: 3100, doneAt: 4000 },
      { icon: 'lucide:globe', key: 'login.showcase.chat.step.web', at: 4000, doneAt: 4900 },
    ],
    reply: { key: 'login.showcase.chat.reply', from: 5100, to: 8000 },
  },
  {
    id: 'task',
    label: 'login.showcase.surface.task',
    duration: 8000,
    prompt: { key: 'login.showcase.task.prompt', from: 400, to: 1800 },
    steps: [
      { icon: 'lucide:rss', key: 'login.showcase.task.step.feeds', at: 2300, doneAt: 3200 },
      { icon: 'lucide:brain', key: 'login.showcase.task.step.memory', at: 3200, doneAt: 4100 },
      { icon: 'lucide:pen-line', key: 'login.showcase.task.step.write', at: 4100, doneAt: 5000 },
    ],
    final: 5600,
  },
  {
    id: 'cli',
    label: 'login.showcase.surface.cli',
    duration: 8500,
    prompt: { key: 'login.showcase.cli.prompt', from: 400, to: 1900 },
    steps: [
      { icon: 'lucide:search', text: 'fs_search  tests/', at: 2200, doneAt: 3000 },
      { icon: 'lucide:git-fork', text: 'sub-task · 6 calls · 3.1 s', at: 3000, doneAt: 4800 },
      { icon: 'lucide:pencil', text: 'fs_write  src/Cart.php', at: 4800, doneAt: 5600 },
    ],
    reply: { key: 'login.showcase.cli.reply', from: 5900, to: 7200 },
  },
]

export const cycleDuration = scenes.reduce((sum, scene) => sum + scene.duration, 0)

const progress = (elapsed: number, span: Span): number => Math.min(1, Math.max(0, (elapsed - span.from) / (span.to - span.from)))

export function stateAt(scene: Scene, elapsed: number): SceneState {
  return {
    prompt: progress(elapsed, scene.prompt),
    steps: scene.steps.map((step) => (elapsed >= step.doneAt ? 'done' : elapsed >= step.at ? 'running' : 'hidden')),
    reply: scene.reply ? progress(elapsed, scene.reply) : 0,
    final: scene.final !== undefined && elapsed >= scene.final,
  }
}

// the scene playing `elapsed` ms into the cycle, and how far into it
export function locate(elapsed: number): { scene: Scene; index: number; local: number } {
  let rest = ((elapsed % cycleDuration) + cycleDuration) % cycleDuration
  for (const [index, scene] of scenes.entries()) {
    if (rest < scene.duration) return { scene, index, local: rest }
    rest -= scene.duration
  }
  return { scene: scenes[0]!, index: 0, local: 0 }
}

export const opacityAt = (scene: Scene, local: number): number => Math.min(1, local / FADE_MS, (scene.duration - local) / FADE_MS)

// how much of a translated text is visible at a typing progress
export const visibleText = (text: string, typed: number): string => text.slice(0, Math.ceil(text.length * typed))
