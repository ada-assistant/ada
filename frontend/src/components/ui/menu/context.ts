import type { InjectionKey, Ref } from 'vue'

export interface MenuContext {
  open: Ref<boolean>
  openSub: Ref<string | null>
  subStyle: Ref<Record<string, string>>
  toggle: () => void
  close: () => void
  closeSub: () => void
  toggleSub: (id: string) => void
  openSubOnHover: (id: string) => void
  closeSubOnHover: (row: HTMLElement) => void
  registerTrigger: (el: HTMLElement | null) => void
  registerSubTrigger: (id: string, el: HTMLElement | null) => void
  registerSubPanel: (id: string, el: HTMLElement | null) => void
}

export const MENU_KEY: InjectionKey<MenuContext> = Symbol('menu')
