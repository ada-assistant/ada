import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { DictationError, startRecording, transcribe } from './dictation'

const post = vi.hoisted(() => vi.fn())
vi.mock('@/api/client', () => ({ api: { POST: post }, call: (request: Promise<unknown>) => request }))

class FakeRecorder extends EventTarget {
  static supported = ['audio/mp4']
  static last: FakeRecorder | null = null
  static isTypeSupported = (type: string) => FakeRecorder.supported.includes(type)
  state = 'inactive'
  mimeType: string
  constructor(
    readonly stream: unknown,
    readonly options: { mimeType?: string; audioBitsPerSecond?: number },
  ) {
    super()
    this.mimeType = options.mimeType ?? ''
    FakeRecorder.last = this
  }
  start() {
    this.state = 'recording'
  }
  stop() {
    this.state = 'inactive'
    this.dispatchEvent(Object.assign(new Event('dataavailable'), { data: new Blob(['sound']) }))
    this.dispatchEvent(new Event('stop'))
  }
}

const track = { stop: vi.fn() }
const getUserMedia = vi.fn()

beforeEach(() => {
  track.stop.mockClear()
  getUserMedia.mockReset().mockResolvedValue({ getTracks: () => [track] })
  vi.stubGlobal('MediaRecorder', FakeRecorder)
  vi.stubGlobal('navigator', { mediaDevices: { getUserMedia } })
})
afterEach(() => vi.unstubAllGlobals())

describe('startRecording', () => {
  it('records speech in a format the browser has, and frees the microphone once stopped', async () => {
    const recording = await startRecording()

    expect(getUserMedia).toHaveBeenCalledWith({ audio: true })
    expect(FakeRecorder.last?.options).toEqual({ mimeType: 'audio/mp4', audioBitsPerSecond: 32000 })
    expect(track.stop).not.toHaveBeenCalled()

    const audio = await recording.stop()

    expect(audio.type).toBe('audio/mp4')
    expect(await audio.text()).toBe('sound')
    expect(track.stop).toHaveBeenCalledOnce()
  })

  it('frees the microphone when the recording is thrown away', async () => {
    const recording = await startRecording()

    recording.cancel()

    expect(FakeRecorder.last?.state).toBe('inactive')
    expect(track.stop).toHaveBeenCalled()
  })

  it.each([
    ['NotAllowedError', 'denied'],
    ['NotFoundError', 'no_microphone'],
    ['AbortError', 'failed'],
  ])('says why the microphone could not be opened (%s)', async (name, reason) => {
    getUserMedia.mockRejectedValue(Object.assign(new Error('no'), { name }))

    const error = await startRecording().catch((e: unknown) => e)

    expect(error).toBeInstanceOf(DictationError)
    expect((error as DictationError).reason).toBe(reason)
  })

  it('frees the microphone when the browser cannot record', async () => {
    vi.stubGlobal(
      'MediaRecorder',
      class extends FakeRecorder {
        start() {
          throw new Error('unsupported')
        }
      },
    )

    await expect(startRecording()).rejects.toMatchObject({ reason: 'failed' })
    expect(track.stop).toHaveBeenCalledOnce()
  })
})

describe('transcribe', () => {
  it('sends the recording as a form and returns what was said', async () => {
    post.mockResolvedValue({ text: 'Bonjour' })
    const audio = new Blob(['sound'], { type: 'audio/webm' })

    expect(await transcribe(audio)).toBe('Bonjour')

    const [path, options] = post.mock.calls[0] as [string, { bodySerializer: () => FormData }]
    expect(path).toBe('/api/web/transcriptions')
    expect(options.bodySerializer().get('audio')).toBeInstanceOf(Blob)
  })
})
