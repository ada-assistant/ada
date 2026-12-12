import { reactive } from 'vue'
import { ApiError } from '@/api/client'

/** Thrown by `withReauth` when the person closed the dialog instead of confirming. */
export class ReauthCancelled extends Error {
  constructor() {
    super('Re-authentication cancelled')
  }
}

/** The one place that knows what the API answers when a recent sign-in is missing. */
export const isReauthRequired = (e: unknown): boolean => e instanceof ApiError && e.status === 403 && e.code === 'reauth_required'

// `mounted` flips once and stays: the dialog is a lazy chunk, loaded the first time it is needed
export const reauthState = reactive({ open: false, mounted: false })

let pending: Promise<boolean> | null = null
let settle: ((confirmed: boolean) => void) | null = null

/** Opens the dialog; callers that ask while it is open share its answer. */
export function confirmIdentity(): Promise<boolean> {
  pending ??= new Promise<boolean>((resolve) => {
    settle = resolve
    reauthState.mounted = true
    reauthState.open = true
  })
  return pending
}

/** Called by the dialog: true once the identity was proven, false when it was closed. */
export function answerReauth(confirmed: boolean): void {
  reauthState.open = false
  const resolve = settle
  settle = null
  pending = null
  resolve?.(confirmed)
}

/**
 * Runs `action`; when the API wants a recent sign-in, asks for it in a dialog and runs `action` once more.
 * A second refusal is the caller's to handle, so a failing confirmation never loops.
 */
export async function withReauth<T>(action: () => Promise<T>): Promise<T> {
  try {
    return await action()
  } catch (e) {
    if (!isReauthRequired(e)) throw e
  }
  if (!(await confirmIdentity())) throw new ReauthCancelled()
  return action()
}
