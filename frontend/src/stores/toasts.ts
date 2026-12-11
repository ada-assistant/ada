import { defineStore } from 'pinia'
import { ref } from 'vue'

export interface ToastItem {
  id: number
  variant: 'success' | 'error' | 'info'
  message: string
  icon?: string
}

export const useToastStore = defineStore('toasts', () => {
  const items = ref<ToastItem[]>([])
  let next = 1

  function push(variant: ToastItem['variant'], message: string, icon?: string): void {
    items.value.push({ id: next++, variant, message, icon })
  }

  function dismiss(id: number): void {
    items.value = items.value.filter((t) => t.id !== id)
  }

  return {
    items,
    push,
    dismiss,
    success: (message: string) => push('success', message),
    error: (message: string) => push('error', message),
  }
})
