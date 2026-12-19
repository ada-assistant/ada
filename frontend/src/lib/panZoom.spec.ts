import { describe, expect, it } from 'vitest'
import { centered, clampScale, fit, keepInStage, stepScale, svgSize, zoomAt } from './panZoom'

const STAGE = { width: 800, height: 600 }

describe('fit', () => {
  it('shows the whole content, centred, with air around it', () => {
    expect(fit({ width: 1472, height: 536 }, STAGE)).toEqual({ scale: 0.5, x: 32, y: 166 })
  })

  it('enlarges a small drawing unless told how far it may go', () => {
    const icon = { width: 24, height: 24 }

    expect(fit(icon, STAGE).scale).toBeCloseTo(536 / 24)
    expect(fit(icon, STAGE, 32, 2)).toEqual({ scale: 2, x: 376, y: 276 })
  })

  it('survives a stage that has no room yet', () => {
    expect(fit({ width: 100, height: 100 }, { width: 0, height: 0 }).scale).toBeGreaterThan(0)
  })
})

describe('clampScale', () => {
  it('keeps a scale between its bounds', () => {
    expect(clampScale(0.001, { width: 100, height: 100 })).toBe(0.05)
    expect(clampScale(1000, { width: 100, height: 100 })).toBe(64)
  })

  it('never makes a large content larger than a browser paints', () => {
    expect(clampScale(8, { width: 8192, height: 400 })).toBe(2)
    // a content already past that size is still shown at its own
    expect(clampScale(8, { width: 40000, height: 400 })).toBe(1)
  })
})

describe('zoomAt', () => {
  it('leaves the point under the cursor where it is', () => {
    const view = centered({ width: 400, height: 300 }, STAGE, 1)
    const zoomed = zoomAt(view, 2, { x: 300, y: 200 }, { width: 400, height: 300 })

    // the content point that was under the cursor
    const before = { x: (300 - view.x) / view.scale, y: (200 - view.y) / view.scale }
    expect(zoomed.x + before.x * zoomed.scale).toBeCloseTo(300)
    expect(zoomed.y + before.y * zoomed.scale).toBeCloseTo(200)
    expect(zoomed.scale).toBe(2)
  })
})

describe('stepScale', () => {
  it('goes to the next round figure', () => {
    expect(stepScale(0.83, 1)).toBe(1)
    expect(stepScale(0.83, -1)).toBe(0.75)
    expect(stepScale(1, 1)).toBe(1.5)
    expect(stepScale(1, -1)).toBe(0.75)
  })

  it('stops at both ends', () => {
    expect(stepScale(64, 1)).toBe(64)
    expect(stepScale(0.05, -1)).toBe(0.05)
  })
})

describe('keepInStage', () => {
  it('leaves a view alone while the content is in sight', () => {
    const view = { x: 100, y: 100, scale: 1 }
    expect(keepInStage(view, { width: 400, height: 300 }, STAGE)).toEqual(view)
  })

  it('keeps a strip of the content in the stage', () => {
    const content = { width: 400, height: 300 }

    expect(keepInStage({ x: 5000, y: 5000, scale: 1 }, content, STAGE)).toEqual({ x: 752, y: 552, scale: 1 })
    expect(keepInStage({ x: -5000, y: -5000, scale: 1 }, content, STAGE)).toEqual({ x: -352, y: -252, scale: 1 })
  })
})

describe('svgSize', () => {
  it('reads the declared size in pixels', () => {
    expect(svgSize('<svg xmlns="http://www.w3.org/2000/svg" width="120" height="80px" viewBox="0 0 24 24">')).toEqual({ width: 120, height: 80 })
  })

  it('falls back on the viewBox', () => {
    expect(svgSize('<?xml version="1.0"?>\n<svg viewBox="0 0 240 160"><rect width="10" height="10"/></svg>')).toEqual({ width: 240, height: 160 })
    expect(svgSize('<svg width="100%" height="100%" viewBox="0,0,24,24">')).toEqual({ width: 24, height: 24 })
  })

  it('knows nothing of a source that says nothing', () => {
    expect(svgSize('<svg xmlns="http://www.w3.org/2000/svg">')).toBeNull()
    expect(svgSize('not an image')).toBeNull()
    expect(svgSize('<svg viewBox="0 0 0 10">')).toBeNull()
  })
})
