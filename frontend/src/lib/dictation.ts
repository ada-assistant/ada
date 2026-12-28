import { api, call } from '@/api/client'

export type DictationFailure = 'denied' | 'no_microphone' | 'failed'

export class DictationError extends Error {
  constructor(readonly reason: DictationFailure) {
    super(reason)
  }
}

export interface Recording {
  /** Ends the recording and hands it over. */
  stop(): Promise<Blob>
  /** Ends it and throws it away. */
  cancel(): void
}

// Safari records no WebM; both are what the transcription endpoint reads
const TYPES = ['audio/webm;codecs=opus', 'audio/mp4']

const FAILURES: Record<string, DictationFailure> = {
  NotAllowedError: 'denied',
  SecurityError: 'denied',
  NotFoundError: 'no_microphone',
  OverconstrainedError: 'no_microphone',
}

export async function startRecording(): Promise<Recording> {
  let stream: MediaStream
  try {
    stream = await navigator.mediaDevices.getUserMedia({ audio: true })
  } catch (e) {
    throw new DictationError(FAILURES[(e as { name?: string } | null)?.name ?? ''] ?? 'failed')
  }

  // the tracks are stopped as soon as the recording ends: the system's microphone indicator goes off with them
  const release = () => stream.getTracks().forEach((track) => track.stop())
  let recorder: MediaRecorder
  try {
    const mimeType = TYPES.find((type) => MediaRecorder.isTypeSupported(type))
    // speech needs no more: two minutes stay under half a megabyte
    recorder = new MediaRecorder(stream, { ...(mimeType ? { mimeType } : {}), audioBitsPerSecond: 32000 })
    recorder.start()
  } catch {
    release()
    throw new DictationError('failed')
  }

  const chunks: Blob[] = []
  recorder.addEventListener('dataavailable', (event) => {
    if (event.data.size > 0) chunks.push(event.data)
  })

  return {
    stop: () =>
      new Promise((resolve) => {
        recorder.addEventListener(
          'stop',
          () => {
            release()
            resolve(new Blob(chunks, { type: recorder.mimeType }))
          },
          { once: true },
        )
        recorder.stop()
      }),
    cancel: () => {
      if (recorder.state !== 'inactive') recorder.stop()
      release()
    },
  }
}

export async function transcribe(audio: Blob): Promise<string> {
  const form = new FormData()
  form.append('audio', audio, 'dictation')
  const { text } = await call(api.POST('/api/web/transcriptions', { body: {} as never, bodySerializer: () => form }))
  return text
}
