import { computed, onBeforeUnmount, ref } from 'vue'
import { ApiError } from '@/api/client'
import type { Recording } from '@/lib/dictation'
import { useAuthStore } from '@/stores/auth'

export type DictationState = 'idle' | 'starting' | 'recording' | 'transcribing'

// the keys of `chat.composer.dictation.error.*`
function reasonOf(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.code === 'quota_exceeded') return 'quota'
    if (error.status === 429) return 'busy'
    if (error.status === 413) return 'too_long'
    return 'failed'
  }
  const reason = (error as { reason?: unknown } | null)?.reason
  return typeof reason === 'string' ? reason : 'failed'
}

/**
 * Dictation in the composer: record, transcribe on the server, hand the text over. Nothing is sent as a
 * message: `onText` inserts it for the user to read.
 */
export function useDictation(onText: (text: string) => void, onError: (reason: string | null) => void) {
  const auth = useAuthStore()
  const state = ref<DictationState>('idle')
  const seconds = ref(0)
  const features = computed(() => auth.session?.features)
  const maxSeconds = computed(() => features.value?.dictation_max_seconds ?? 120)
  // an instance served over plain http has no microphone: the button is not offered
  const supported = computed(() => features.value?.dictation === true && typeof MediaRecorder !== 'undefined' && typeof navigator.mediaDevices?.getUserMedia === 'function')

  let recording: Recording | null = null
  let timer: ReturnType<typeof setInterval> | undefined
  // a start still waiting for the permission prompt when the user cancels must not record once it is granted
  let attempt = 0

  function reset(): void {
    clearInterval(timer)
    recording = null
    state.value = 'idle'
  }

  async function start(): Promise<void> {
    if (state.value !== 'idle') return
    const mine = ++attempt
    state.value = 'starting'
    onError(null)
    try {
      // its own chunk: the recorder is loaded by the first dictation, not by the chat
      const started = await (await import('@/lib/dictation')).startRecording()
      if (mine !== attempt) return started.cancel()
      recording = started
    } catch (e) {
      if (mine !== attempt) return
      reset()
      return onError(reasonOf(e))
    }
    seconds.value = 0
    state.value = 'recording'
    timer = setInterval(() => {
      if (++seconds.value >= maxSeconds.value) void stop()
    }, 1000)
  }

  async function stop(): Promise<void> {
    if (state.value !== 'recording' || !recording) return
    const mine = attempt
    clearInterval(timer)
    state.value = 'transcribing'
    try {
      const audio = await recording.stop()
      const text = audio.size > 0 ? (await (await import('@/lib/dictation')).transcribe(audio)).trim() : ''
      if (mine !== attempt) return
      reset()
      if (text === '') onError('empty')
      else onText(text)
    } catch (e) {
      if (mine !== attempt) return
      reset()
      onError(reasonOf(e))
    }
  }

  function cancel(): void {
    attempt++
    recording?.cancel()
    reset()
  }

  onBeforeUnmount(cancel)

  return {
    state,
    seconds,
    maxSeconds,
    supported,
    external: computed(() => features.value?.dictation_external === true),
    toggle: () => (state.value === 'recording' ? stop() : start()),
    cancel,
  }
}
