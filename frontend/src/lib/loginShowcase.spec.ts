import { describe, expect, it } from 'vitest'
import { cycleDuration, FADE_MS, locate, opacityAt, scenes, stateAt, visibleText } from './loginShowcase'

const [chat, task, cli] = scenes as [(typeof scenes)[number], (typeof scenes)[number], (typeof scenes)[number]]

describe('stateAt', () => {
  it('starts empty', () => {
    expect(stateAt(chat, 0)).toEqual({ prompt: 0, steps: ['hidden', 'hidden', 'hidden'], reply: 0, final: false })
  })

  it('types the prompt, then runs the steps one after the other', () => {
    expect(stateAt(chat, 1150).prompt).toBeCloseTo(0.5)
    expect(stateAt(chat, 2500).steps).toEqual(['running', 'hidden', 'hidden'])
    expect(stateAt(chat, 3500).steps).toEqual(['done', 'running', 'hidden'])
  })

  it('streams the reply once the steps are done', () => {
    expect(stateAt(chat, 5000).reply).toBe(0)
    expect(stateAt(chat, 6550).reply).toBeCloseTo(0.5)
    expect(stateAt(chat, chat.duration).reply).toBe(1)
  })

  it('shows the notification of a scheduled task only after its steps', () => {
    expect(stateAt(task, 5000).final).toBe(false)
    expect(stateAt(task, task.final! + 1).final).toBe(true)
    expect(stateAt(task, 5000).reply).toBe(0)
  })

  it('ends every scene with all its steps done', () => {
    for (const scene of scenes) expect(stateAt(scene, scene.duration).steps.every((step) => step === 'done')).toBe(true)
    expect(stateAt(cli, cli.duration).reply).toBe(1)
  })
})

describe('locate', () => {
  it('walks the scenes in order and wraps around the cycle', () => {
    expect(locate(0).scene.id).toBe('chat')
    expect(locate(chat.duration).scene.id).toBe('task')
    expect(locate(chat.duration + task.duration + 10)).toMatchObject({ index: 2, local: 10 })
    expect(locate(cycleDuration + 5)).toMatchObject({ index: 0, local: 5 })
  })
})

describe('opacityAt', () => {
  it('fades a scene in and out at its edges', () => {
    expect(opacityAt(chat, 0)).toBe(0)
    expect(opacityAt(chat, FADE_MS / 2)).toBeCloseTo(0.5)
    expect(opacityAt(chat, 4000)).toBe(1)
    expect(opacityAt(chat, chat.duration - FADE_MS / 2)).toBeCloseTo(0.5)
  })
})

describe('visibleText', () => {
  it('reveals a text in proportion to the typing progress', () => {
    expect(visibleText('hello', 0)).toBe('')
    expect(visibleText('hello', 0.5)).toBe('hel')
    expect(visibleText('hello', 1)).toBe('hello')
  })
})
