import { beforeEach, describe, expect, it, vi } from 'vitest'
import { leaveEdit, unsavedEdit, useArtifactPanel } from './useArtifactPanel'

const ID = '019b2f6e-1d2c-7abc-8def-0123456789ab'
const replace = vi.fn()
let query: Record<string, unknown> = {}
vi.mock('vue-router', () => ({ useRoute: () => ({ query }), useRouter: () => ({ replace }) }))
const confirmed = vi.fn()
vi.mock('@/composables/useConfirm', () => ({ confirm: () => confirmed() }))
vi.mock('@/composables/useTrans', () => ({ trans: (key: string) => key }))
const keepScroll = vi.fn()
vi.mock('@/lib/pageScroll', () => ({ keepScroll: () => keepScroll() }))

describe('useArtifactPanel', () => {
  beforeEach(() => {
    query = {}
    replace.mockClear()
    keepScroll.mockClear()
    localStorage.clear()
    confirmed.mockReset()
    unsavedEdit.value = false
  })

  it('reads the open artifact from the URL and ignores what is not an id', () => {
    query = { artifact: ID }
    expect(useArtifactPanel().openId.value).toBe(ID)

    query = { artifact: '../me' }
    expect(useArtifactPanel().openId.value).toBeNull()
  })

  it('opens and closes by changing the query only, keeping the rest and the scroll', () => {
    query = { tab: 'x' }
    void useArtifactPanel().open(ID)
    expect(replace).toHaveBeenLastCalledWith({ query: { tab: 'x', artifact: ID } })
    expect(keepScroll).toHaveBeenCalledTimes(1)

    query = { tab: 'x', artifact: ID }
    useArtifactPanel().close()
    expect(replace).toHaveBeenLastCalledWith({ query: { tab: 'x' } })
  })

  it('does not navigate to where it already is', () => {
    query = { artifact: ID }
    void useArtifactPanel().open(ID)
    expect(replace).not.toHaveBeenCalled()
  })

  it('never takes the editor from under unsaved changes by itself, and asks when the user opens another artifact', async () => {
    unsavedEdit.value = true

    await useArtifactPanel().open(ID, true)
    expect(confirmed).not.toHaveBeenCalled()
    expect(replace).not.toHaveBeenCalled()

    confirmed.mockResolvedValue(false)
    await useArtifactPanel().open(ID)
    expect(replace).not.toHaveBeenCalled()
    expect(unsavedEdit.value).toBe(true)

    confirmed.mockResolvedValue(true)
    await useArtifactPanel().open(ID)
    expect(replace).toHaveBeenLastCalledWith({ query: { artifact: ID } })
    expect(unsavedEdit.value).toBe(false)
  })

  it('lets a page go at once when nothing is unsaved, and warns the tab closing while something is', async () => {
    expect(await leaveEdit()).toBe(true)
    expect(confirmed).not.toHaveBeenCalled()

    const closing = () => {
      const event = new Event('beforeunload', { cancelable: true })
      window.dispatchEvent(event)
      return event.defaultPrevented
    }
    expect(closing()).toBe(false)
    unsavedEdit.value = true
    await Promise.resolve()
    expect(closing()).toBe(true)
  })

  it('keeps the docked width within bounds and remembers it once the drag ends', () => {
    const panel = useArtifactPanel()

    panel.setWidth(0.95)
    expect(panel.width.value).toBe(0.7)
    expect(localStorage.getItem('artifact-panel-width')).toBeNull()

    panel.setWidth(0.1, true)
    expect(panel.width.value).toBe(0.3)
    expect(localStorage.getItem('artifact-panel-width')).toBe('0.3')
  })

  it('is no longer expanded once closed: the next artifact opens beside the thread', () => {
    query = { artifact: ID }
    const panel = useArtifactPanel()
    panel.expanded.value = true

    panel.close()
    expect(panel.expanded.value).toBe(false)
  })
})
