import { defineStore } from 'pinia'
import { ref } from 'vue'
import { mercure } from '@/composables/useMercure'
import type { MercureEvent } from '@/lib/events'

export type RunningRun = { runId: number; conversationId: number | null }

/**
 * The scheduled runs in progress, from the task_run events: a listing shows a card as running, a task
 * page its button, without a reload. A page seeds it from what it fetched (a run that began before the
 * page opened), and the events take over; an end with no known start is simply a no-op.
 */
export const useTaskRunsStore = defineStore('taskRuns', () => {
  const running = ref(new Map<number, RunningRun>())
  // bumped at every end, so a page watching it reloads what a run changed
  const finished = ref(0)

  function apply(event: MercureEvent): void {
    if (event.type !== 'task_run') return
    if (event.status === 'running') {
      running.value = new Map(running.value).set(event.task_id, { runId: event.run_id, conversationId: event.conversation_id })
      return
    }
    const next = new Map(running.value)
    // an old run that ends after a new one began must not clear the new one
    if (next.get(event.task_id)?.runId === event.run_id || !next.has(event.task_id)) next.delete(event.task_id)
    running.value = next
    finished.value++
  }

  function seed(tasks: { id?: number | null; running_run_id?: number | null; latest_run?: { conversation_id?: number | null } | null }[]): void {
    const next = new Map(running.value)
    for (const task of tasks) {
      if (task.id == null) continue
      if (task.running_run_id != null) next.set(task.id, { runId: task.running_run_id, conversationId: task.latest_run?.conversation_id ?? null })
      else next.delete(task.id)
    }
    running.value = next
  }

  mercure.subscribe(apply)

  return { running, finished, apply, seed }
})
