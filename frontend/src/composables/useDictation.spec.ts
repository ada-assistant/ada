import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { useDictation } from './useDictation'

const recorder = vi.hoisted(() => ({ startRecording: vi.fn(), transcribe: vi.fn() }))
vi.mock('@/lib/dictation', () => recorder)
vi.mock('@/api/client', () => ({
  ApiError: class extends Error {
    constructor(
      readonly status: number,
      readonly code: string | null = null,
    ) {
      super('api')
    }
  },
}))

const onText = vi.fn()
const onError = vi.fn()
const recording = { stop: vi.fn(), cancel: vi.fn() }

function setup(features: Record<string, unknown> = { dictation: true, dictation_max_seconds: 5, dictation_external: false }) {
  setActivePinia(createPinia())
  useAuthStore().session = { features } as never
  let api!: ReturnType<typeof useDictation>
  const wrapper = mount(
    defineComponent({
      setup() {
        api = useDictation(onText, onError)
        return () => h('div')
      },
    }),
  )
  return { api, wrapper }
}

// the dynamic import and the promises behind it
const settle = async () => {
  for (let i = 0; i < 20; i++) await Promise.resolve()
}

beforeEach(() => {
  vi.useFakeTimers()
  vi.clearAllMocks()
  recording.stop.mockResolvedValue(new Blob(['sound']))
  recorder.startRecording.mockResolvedValue(recording)
  recorder.transcribe.mockResolvedValue(' Bonjour à tous. ')
  vi.stubGlobal('MediaRecorder', class {})
  vi.stubGlobal('navigator', { mediaDevices: { getUserMedia: vi.fn() } })
})
afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

describe('useDictation', () => {
  it('is offered only when the instance transcribes and the browser records', () => {
    expect(setup().api.supported.value).toBe(true)
    expect(setup({ dictation: false }).api.supported.value).toBe(false)

    // plain http on a local network: no mediaDevices
    vi.stubGlobal('navigator', {})
    expect(setup().api.supported.value).toBe(false)
  })

  it('records, transcribes and hands the text over without sending anything', async () => {
    const { api } = setup()

    await api.toggle()
    expect(api.state.value).toBe('recording')
    expect(onError).toHaveBeenLastCalledWith(null)

    vi.advanceTimersByTime(2000)
    expect(api.seconds.value).toBe(2)

    await api.toggle()
    await settle()

    expect(recording.stop).toHaveBeenCalledOnce()
    expect(recorder.transcribe).toHaveBeenCalledOnce()
    expect(onText).toHaveBeenCalledWith('Bonjour à tous.')
    expect(api.state.value).toBe('idle')
  })

  it('stops by itself at the longest recording the instance allows', async () => {
    const { api } = setup()
    await api.toggle()

    vi.advanceTimersByTime(5000)
    await settle()

    expect(recording.stop).toHaveBeenCalledOnce()
    expect(onText).toHaveBeenCalledWith('Bonjour à tous.')
  })

  it('says so when the microphone is refused, and stays usable', async () => {
    recorder.startRecording.mockRejectedValueOnce({ reason: 'denied' })
    const { api } = setup()

    await api.toggle()

    expect(onError).toHaveBeenLastCalledWith('denied')
    expect(api.state.value).toBe('idle')

    await api.toggle()
    expect(api.state.value).toBe('recording')
  })

  it('says so when nothing was heard', async () => {
    recorder.transcribe.mockResolvedValue('  ')
    const { api } = setup()
    await api.toggle()

    await api.toggle()
    await settle()

    expect(onText).not.toHaveBeenCalled()
    expect(onError).toHaveBeenLastCalledWith('empty')
  })

  it.each([
    [429, 'quota_exceeded', 'quota'],
    [429, 'too_many_requests', 'busy'],
    [413, 'audio_too_large', 'too_long'],
    [502, 'transcription_failed', 'failed'],
  ])('names what the server refused (%i %s)', async (status, code, reason) => {
    const { ApiError } = await import('@/api/client')
    recorder.transcribe.mockRejectedValue(new (ApiError as never as new (status: number, code: string) => Error)(status, code))
    const { api } = setup()
    await api.toggle()

    await api.toggle()
    await settle()

    expect(onError).toHaveBeenLastCalledWith(reason)
    expect(api.state.value).toBe('idle')
  })

  it('throws a cancelled recording away, even one whose transcription is on its way', async () => {
    const { api } = setup()
    await api.toggle()

    api.cancel()

    expect(recording.cancel).toHaveBeenCalledOnce()
    expect(api.state.value).toBe('idle')
    vi.advanceTimersByTime(10000)
    await settle()
    expect(recorder.transcribe).not.toHaveBeenCalled()
    expect(onText).not.toHaveBeenCalled()
  })

  it('never records after a start that was cancelled while the permission was asked', async () => {
    let grant!: (value: typeof recording) => void
    recorder.startRecording.mockReturnValue(new Promise((resolve) => (grant = resolve)))
    const { api } = setup()

    const starting = api.toggle()
    await settle()
    api.cancel()
    grant(recording)
    await starting

    expect(recording.cancel).toHaveBeenCalled()
    expect(api.state.value).toBe('idle')
  })

  it('frees the microphone when the composer goes away', async () => {
    const { api, wrapper } = setup()
    await api.toggle()

    wrapper.unmount()

    expect(recording.cancel).toHaveBeenCalledOnce()
  })
})
