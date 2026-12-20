import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { useTaskRunsStore } from './taskRuns'

const event = (status: string, taskId = 1, runId = 5, conversationId: number | null = 9) => ({ type: 'task_run' as const, task_id: taskId, run_id: runId, status, conversation_id: conversationId })

describe('taskRuns store', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('knows a run from its start to its end', () => {
    const store = useTaskRunsStore()
    store.apply(event('running'))
    expect(store.running.get(1)).toEqual({ runId: 5, conversationId: 9 })

    store.apply(event('success'))
    expect(store.running.has(1)).toBe(false)
    expect(store.finished).toBe(1)
  })

  it('an end with no known start (a page opened mid-run) is harmless', () => {
    const store = useTaskRunsStore()
    store.apply(event('failure', 4, 12))
    expect(store.running.size).toBe(0)
    expect(store.finished).toBe(1)
  })

  it('an old run that ends after a newer one began leaves the newer one running', () => {
    const store = useTaskRunsStore()
    store.apply(event('running', 1, 5))
    store.apply(event('running', 1, 6))
    store.apply(event('failure', 1, 5))
    expect(store.running.get(1)?.runId).toBe(6)
  })

  it('seeds what a page fetched, and drops what it says is no longer running', () => {
    const store = useTaskRunsStore()
    store.seed([{ id: 1, running_run_id: 7, latest_run: { conversation_id: 3 } }, { id: 2, running_run_id: null }])
    expect(store.running.get(1)).toEqual({ runId: 7, conversationId: 3 })
    expect(store.running.has(2)).toBe(false)

    store.seed([{ id: 1, running_run_id: null }])
    expect(store.running.size).toBe(0)
  })

  it('ignores the events of other kinds', () => {
    const store = useTaskRunsStore()
    store.apply({ type: 'notification', unread: 1, badge: 1 })
    expect(store.finished).toBe(0)
  })
})
