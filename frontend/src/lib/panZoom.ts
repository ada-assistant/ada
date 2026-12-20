/**
 * The geometry of a canvas one drags and zooms: where a piece of content of a known size sits in a stage.
 * `x`/`y` is the content's top-left corner in the stage, `scale` what its natural size is multiplied by.
 */
export interface View {
  x: number
  y: number
  scale: number
}

export interface Size {
  width: number
  height: number
}

export interface Point {
  x: number
  y: number
}

const MIN_SCALE = 0.05
const MAX_SCALE = 64
// past this a zoomed frame is a surface the browser no longer paints in one piece
const MAX_SIDE = 16384
const STEPS = [0.05, 0.1, 0.25, 0.5, 0.75, 1, 1.5, 2, 3, 4, 6, 8, 12, 16, 24, 32, 48, 64]
// what must stay in the stage however far the content is dragged
const KEEP_VISIBLE = 48

export function clampScale(scale: number, content: Size): number {
  const max = Math.max(1, Math.min(MAX_SCALE, MAX_SIDE / Math.max(content.width, content.height, 1)))
  return Math.min(max, Math.max(MIN_SCALE, scale))
}

export function centered(content: Size, stage: Size, scale: number): View {
  return { scale, x: (stage.width - content.width * scale) / 2, y: (stage.height - content.height * scale) / 2 }
}

/** The whole content in the stage, with air around it; `maxScale` keeps a small drawing from being blown up. */
export function fit(content: Size, stage: Size, padding = 32, maxScale = Infinity): View {
  const room = { width: Math.max(1, stage.width - padding * 2), height: Math.max(1, stage.height - padding * 2) }
  const scale = Math.min(room.width / Math.max(content.width, 1), room.height / Math.max(content.height, 1), maxScale)
  return centered(content, stage, clampScale(scale, content))
}

/** A new scale that leaves the point under the cursor where it is. */
export function zoomAt(view: View, scale: number, point: Point, content: Size): View {
  const next = clampScale(scale, content)
  const ratio = next / view.scale
  return { scale: next, x: point.x - (point.x - view.x) * ratio, y: point.y - (point.y - view.y) * ratio }
}

/** The next round figure above or below the current scale. */
export function stepScale(scale: number, direction: 1 | -1): number {
  const near = (step: number) => Math.abs(step - scale) < scale * 0.01
  if (direction === 1) return STEPS.find((step) => step > scale && !near(step)) ?? STEPS[STEPS.length - 1]
  return [...STEPS].reverse().find((step) => step < scale && !near(step)) ?? STEPS[0]
}

/** Dragged out of sight is lost: a strip of the content always stays in the stage. */
export function keepInStage(view: View, content: Size, stage: Size): View {
  const width = content.width * view.scale
  const height = content.height * view.scale
  const keepX = Math.min(KEEP_VISIBLE, width)
  const keepY = Math.min(KEEP_VISIBLE, height)
  return {
    scale: view.scale,
    x: Math.min(stage.width - keepX, Math.max(keepX - width, view.x)),
    y: Math.min(stage.height - keepY, Math.max(keepY - height, view.y)),
  }
}

const LENGTH = /^\s*(\d+(?:\.\d+)?)(px)?\s*$/

/** The size an svg source declares: its width and height in pixels, else its viewBox. */
export function svgSize(source: string): Size | null {
  const tag = /<svg\b[^>]*>/i.exec(source)?.[0]
  if (!tag) return null
  const attribute = (name: string) => new RegExp(`\\s${name}\\s*=\\s*["']([^"']*)["']`, 'i').exec(tag)?.[1] ?? null
  const width = LENGTH.exec(attribute('width') ?? '')?.[1]
  const height = LENGTH.exec(attribute('height') ?? '')?.[1]
  if (width && height && Number(width) > 0 && Number(height) > 0) return { width: Number(width), height: Number(height) }

  const box = (attribute('viewBox') ?? '').trim().split(/[\s,]+/).map(Number)
  if (box.length === 4 && box.every(Number.isFinite) && box[2] > 0 && box[3] > 0) return { width: box[2], height: box[3] }
  return null
}
