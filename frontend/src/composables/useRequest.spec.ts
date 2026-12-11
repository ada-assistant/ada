import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { defineComponent, h } from 'vue'
import { ApiError } from '@/api/client'
import { useRequest } from './useRequest'

function host<T>(load: () => Promise<T>) {
  let result!: ReturnType<typeof useRequest<T>>
  mount(defineComponent({ setup: () => ((result = useRequest(load)), () => h('div')) }))
  return result
}

describe('useRequest', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('stays loading until the first response, then exposes the data', async () => {
    let resolve!: (value: string) => void
    const request = host(() => new Promise<string>((r) => (resolve = r)))
    expect(request.loading.value).toBe(true)
    expect(request.data.value).toBeNull()
    resolve('ok')
    await flushPromises()
    expect(request.loading.value).toBe(false)
    expect(request.data.value).toBe('ok')
  })

  it('stops loading when the request fails, keeping the error', async () => {
    const error = new ApiError(500, { title: 'boom' } as never)
    const request = host(() => Promise.reject(error))
    await flushPromises()
    expect(request.loading.value).toBe(false)
    expect(request.data.value).toBeNull()
    expect(request.error.value).toBe(error)
  })

  it('retry goes back to loading until the new answer lands, and clears the error', async () => {
    let attempt = 0
    const request = host(async () => {
      if (++attempt === 1) throw new ApiError(500, null)
      return 'ok'
    })
    await flushPromises()
    expect(request.error.value).not.toBeNull()
    const retrying = request.retry()
    expect(request.loading.value).toBe(true)
    await retrying
    expect(request.loading.value).toBe(false)
    expect(request.error.value).toBeNull()
    expect(request.data.value).toBe('ok')
  })

  it('reloads silently: loading does not flip back, so a refresh never flashes a skeleton', async () => {
    let calls = 0
    const request = host(async () => ++calls)
    await flushPromises()
    await request.reload()
    expect(request.data.value).toBe(2)
    expect(request.loading.value).toBe(false)
  })
})
