import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { ApiError } from '@/api/client'
import { useConversationStore } from '@/stores/conversation'
import { useToastStore } from '@/stores/toasts'
import RunQuestion from './RunQuestion.vue'

async function setup(props: { runId: number; autofocus?: boolean } = { runId: 5 }) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { template: '<i />' } }, { path: '/chat/:uuid', component: { template: '<i />' } }] })
  await router.push('/')
  const wrapper = mount(RunQuestion, { props, global: { plugins: [router] }, attachTo: document.body })
  return { wrapper, router }
}

describe('RunQuestion', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('cannot send an empty question', async () => {
    const { wrapper } = await setup()
    expect(wrapper.find('[data-ask]').attributes('disabled')).toBeDefined()
    await wrapper.find('input').setValue('  ')
    expect(wrapper.find('[data-ask]').attributes('disabled')).toBeDefined()
  })

  it('opens a conversation that quotes the run, on the run\'s own tier, and goes to it', async () => {
    const send = vi.spyOn(useConversationStore(), 'send').mockResolvedValue('abc-uuid')
    const { wrapper, router } = await setup({ runId: 12 })

    await wrapper.find('input').setValue('Why did it drop?')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(send).toHaveBeenCalledWith({ message: 'Why did it drop?', tier: null, reasoning: null, taskRunId: 12 })
    expect(router.currentRoute.value.path).toBe('/chat/abc-uuid')
  })

  it('stays where it is and says why when the server refuses', async () => {
    vi.spyOn(useConversationStore(), 'send').mockRejectedValue(new ApiError(422, { detail: 'This run has no result.', code: 'invalid' }))
    const { wrapper, router } = await setup()

    await wrapper.find('input').setValue('Why?')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(router.currentRoute.value.path).toBe('/')
    expect(useToastStore().items.map((toast) => toast.message)).toContain('This run has no result.')
  })

  it('takes the focus when it is asked to', async () => {
    const { wrapper } = await setup({ runId: 5, autofocus: true })
    expect(document.activeElement).toBe(wrapper.find('input').element)
  })
})
