import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useArtifactPanel } from './useArtifactPanel'

const ID = '019b2f6e-1d2c-7abc-8def-0123456789ab'
const replace = vi.fn()
let query: Record<string, unknown> = {}
vi.mock('vue-router', () => ({ useRoute: () => ({ query }), useRouter: () => ({ replace }) }))
const keepScroll = vi.fn()
vi.mock('@/lib/pageScroll', () => ({ keepScroll: () => keepScroll() }))

describe('useArtifactPanel', () => {
  beforeEach(() => {
    query = {}
    replace.mockClear()
    keepScroll.mockClear()
    localStorage.clear()
  })

  it('reads the open artifact from the URL and ignores what is not an id', () => {
    query = { artifact: ID }
    expect(useArtifactPanel().openId.value).toBe(ID)

    query = { artifact: '../me' }
    expect(useArtifactPanel().openId.value).toBeNull()
  })

  it('opens and closes by changing the query only, keeping the rest and the scroll', () => {
    query = { tab: 'x' }
    useArtifactPanel().open(ID)
    expect(replace).toHaveBeenLastCalledWith({ query: { tab: 'x', artifact: ID } })
    expect(keepScroll).toHaveBeenCalledTimes(1)

    query = { tab: 'x', artifact: ID }
    useArtifactPanel().close()
    expect(replace).toHaveBeenLastCalledWith({ query: { tab: 'x' } })
  })

  it('does not navigate to where it already is', () => {
    query = { artifact: ID }
    useArtifactPanel().open(ID)
    expect(replace).not.toHaveBeenCalled()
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
})
