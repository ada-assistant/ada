import { reactive } from 'vue'

export interface ConfirmRequest {
  open: boolean
  message: string
  variant: 'danger' | 'neutral'
  label: string | null
  resolve: ((accepted: boolean) => void) | null
}

export const confirmState = reactive<ConfirmRequest>({ open: false, message: '', variant: 'danger', label: null, resolve: null })

/** Replaces window.confirm(): resolves true when the user accepts. */
export function confirm(message: string, options: { variant?: 'danger' | 'neutral'; label?: string } = {}): Promise<boolean> {
  return new Promise((resolve) => {
    confirmState.message = message
    confirmState.variant = options.variant ?? 'danger'
    confirmState.label = options.label ?? null
    confirmState.resolve = resolve
    confirmState.open = true
  })
}
