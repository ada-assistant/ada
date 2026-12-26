import { flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { installDownloads } from './downloads'

const shareFile = vi.fn()
vi.mock('./shareFile', () => ({ shareFile: (...args: unknown[]) => shareFile(...args) }))

let installed = true
let uninstall: () => void

function click(html: string): MouseEvent {
  document.body.innerHTML = html
  const event = new MouseEvent('click', { bubbles: true, cancelable: true })
  document.body.querySelector('span')!.dispatchEvent(event)
  return event
}

describe('installDownloads', () => {
  beforeEach(() => {
    installed = true
    shareFile.mockReset()
    vi.stubGlobal('matchMedia', () => ({ matches: installed }))
    vi.stubGlobal('CSS', { supports: () => true })
    uninstall = installDownloads()
  })
  afterEach(() => {
    uninstall()
    vi.unstubAllGlobals()
    document.body.innerHTML = ''
  })

  it('shares what a download link of the installed iOS app points at, instead of leaving the app', async () => {
    const event = click('<a href="/api/web/media/f" download="run.sh"><span>Download</span></a>')
    await flushPromises()

    expect(event.defaultPrevented).toBe(true)
    expect(shareFile).toHaveBeenCalledWith(`${location.origin}/api/web/media/f`, 'run.sh')
  })

  it('leaves a browser to download by itself', async () => {
    installed = false
    const event = click('<a href="/api/web/media/f" download><span>Download</span></a>')
    await flushPromises()

    expect(event.defaultPrevented).toBe(false)
    expect(shareFile).not.toHaveBeenCalled()
  })

  it('leaves an ordinary link alone', async () => {
    const event = click('<a href="#elsewhere"><span>Open</span></a>')
    await flushPromises()

    expect(event.defaultPrevented).toBe(false)
    expect(shareFile).not.toHaveBeenCalled()
  })
})
