import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { ApiError } from '@/api/client'
import ErrorState from './ErrorState.vue'

describe('ErrorState', () => {
  it('says what failed and asks to retry', async () => {
    const wrapper = mount(ErrorState, { props: { error: new ApiError(500, { detail: 'Database down' }) }, global: { stubs: { Icon: true } } })
    expect(wrapper.text()).toContain('common.load_error')
    expect(wrapper.text()).toContain('Database down')
    await wrapper.find('button').trigger('click')
    expect(wrapper.emitted('retry')).toHaveLength(1)
  })
})
