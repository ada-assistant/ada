import { beforeEach, describe, expect, it, vi } from 'vitest'

const update = vi.fn(async () => undefined)
let callbacks: { onNeedRefresh?: () => void; onRegisteredSW?: (url: string, reg: unknown) => void } = {}

vi.mock('virtual:pwa-register', () => ({
  registerSW: (options: typeof callbacks) => {
    callbacks = options
    return update
  },
}))

beforeEach(() => {
  vi.clearAllMocks()
  vi.stubEnv('PROD', true)
})

describe('useSwUpdate', () => {
  it('flags an available update, activates the waiting worker on reload and hides on dismiss', async () => {
    const { useSwUpdate, useUpdatePrompt } = await import('./useSwUpdate')
    const prompt = useUpdatePrompt()
    useSwUpdate()
    expect(prompt.available.value).toBe(false)

    callbacks.onNeedRefresh?.()
    expect(prompt.available.value).toBe(true)

    await prompt.reload()
    expect(update).toHaveBeenCalledWith(true)

    prompt.dismiss()
    expect(prompt.available.value).toBe(false)
  })

  it('looks for a new build when the app returns after a long stay in the background', async () => {
    vi.useFakeTimers()
    const registration = { update: vi.fn(async () => undefined) }
    const { useSwUpdate } = await import('./useSwUpdate')
    useSwUpdate()
    callbacks.onRegisteredSW?.('/sw.js', registration)

    const visibility = (state: string) => {
      Object.defineProperty(document, 'visibilityState', { value: state, configurable: true })
      document.dispatchEvent(new Event('visibilitychange'))
    }
    visibility('hidden')
    vi.advanceTimersByTime(10_000)
    visibility('visible')
    expect(registration.update).not.toHaveBeenCalled()

    visibility('hidden')
    vi.advanceTimersByTime(61_000)
    visibility('visible')
    expect(registration.update).toHaveBeenCalledTimes(1)
    vi.useRealTimers()
  })
})
