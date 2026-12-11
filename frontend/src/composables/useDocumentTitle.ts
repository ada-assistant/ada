import { onBeforeUnmount, shallowRef, watchEffect } from 'vue'
import { useRoute } from 'vue-router'
import { useInboxStore } from '@/stores/inbox'
import { useSidebarStore } from '@/stores/sidebar'
import { trans } from './useTrans'

// a view that knows a livelier name than its route's (the open conversation's title)
const override = shallowRef<string | null>(null)

export function composeTitle(page: string | null, unread: number): string {
  return `${unread > 0 ? `(${unread}) ` : ''}${page ? `${page} · ` : ''}Ada`
}

export function useDocumentTitle(): void {
  const route = useRoute()
  const sidebar = useSidebarStore()
  const inbox = useInboxStore()
  watchEffect(() => {
    const key = route.meta.titleKey
    document.title = composeTitle(override.value ?? (key ? trans(key) : null), sidebar.unreadTotal + inbox.unread)
  })
}

export function usePageTitle(source: () => string | null): void {
  watchEffect(() => {
    override.value = source()
  })
  onBeforeUnmount(() => {
    override.value = null
  })
}
