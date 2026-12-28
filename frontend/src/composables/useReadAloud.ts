import { computed, ref } from 'vue'
import { ApiError, api, call } from '@/api/client'
import { confirm } from '@/composables/useConfirm'
import { useTrans } from '@/composables/useTrans'
import type { ChatMessage } from '@/lib/conversationReducer'
import { useAuthStore } from '@/stores/auth'
import { useConversationStore } from '@/stores/conversation'
import { useTiersStore } from '@/stores/tiers'
import { useToastStore } from '@/stores/toasts'

// conversations whose owner already agreed to send a private answer to an external voice, for this page load
const agreed = new Set<string>()

/** Reads an answer aloud: the server makes the audio once and serves it for an hour. */
export function useReadAloud(message: () => ChatMessage) {
  const { t } = useTrans()
  const auth = useAuthStore()
  const conversation = useConversationStore()
  const speech = ref<{ url: string; truncated: boolean } | null>(null)
  const preparing = ref(false)

  const available = computed(() => {
    const m = message()
    return auth.session?.features?.read_aloud === true && m.id !== null && !m.streaming && !m.error && m.content.trim() !== ''
  })

  async function toggle(): Promise<void> {
    const uuid = conversation.detail?.uuid
    const id = message().id
    if (preparing.value || !uuid || id === null) return
    if (speech.value) {
      speech.value = null
      return
    }

    // the text of an answer a private model wrote is about to leave the instance: said once per conversation
    if (auth.session?.features?.read_aloud_external && useTiersStore().byName(message().model)?.privacy === 'private' && !agreed.has(uuid)) {
      if (!(await confirm(t('chat.assistant.read_aloud_confirm'), { variant: 'neutral', label: t('chat.assistant.read_aloud') }))) return
      agreed.add(uuid)
    }

    preparing.value = true
    try {
      speech.value = await call(api.POST('/api/web/conversations/{uuid}/messages/{id}/speech', { params: { path: { uuid, id: String(id) } } }))
    } catch (e) {
      const reason = e instanceof ApiError && e.code === 'quota_exceeded' ? 'quota' : e instanceof ApiError && e.status === 429 ? 'busy' : e instanceof ApiError && e.code === 'nothing_to_read' ? 'nothing' : 'failed'
      useToastStore().error(t(`chat.assistant.read_aloud_error.${reason}`))
    } finally {
      preparing.value = false
    }
  }

  return { available, speech, preparing, toggle }
}
