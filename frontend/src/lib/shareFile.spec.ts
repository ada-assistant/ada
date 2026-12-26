import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useToastStore } from '@/stores/toasts'
import { shareFile } from './shareFile'

const confirmed = vi.fn()
vi.mock('@/composables/useConfirm', () => ({ confirm: (...args: unknown[]) => confirmed(...args) }))
vi.mock('@/composables/useTrans', () => ({ trans: (key: string) => key }))
vi.mock('./log', () => ({ log: { warn: vi.fn() } }))

const share = vi.fn()
const canShare = vi.fn()

function serve(body: string, headers: Record<string, string>, status = 200): void {
  vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(new Response(body, { status, headers }))))
}

const shared = (): File => share.mock.calls[0][0].files[0]
const errors = () => useToastStore().items.map((toast) => toast.message)
const refusal = (name: string) => Object.assign(new Error(name), { name })

describe('shareFile', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    confirmed.mockReset()
    share.mockReset().mockResolvedValue(undefined)
    canShare.mockReset().mockReturnValue(true)
    Object.assign(navigator, { share, canShare })
  })
  afterEach(() => vi.unstubAllGlobals())

  it('shares the file under the name the server gives it', async () => {
    serve('echo ok', { 'Content-Type': 'text/plain', 'Content-Disposition': "attachment; filename=releve.sh; filename*=utf-8''relev%C3%A9.sh" })
    await shareFile('/api/web/artifacts/a/source', '')

    expect(shared().name).toBe('relevé.sh')
    expect(await shared().text()).toBe('echo ok')
  })

  it('reads a plain name, else the one of the link', async () => {
    serve('x', { 'Content-Disposition': 'attachment; filename="my report.pdf"' })
    await shareFile('/f', 'other.pdf')
    expect(shared().name).toBe('my report.pdf')

    share.mockClear()
    serve('x', { 'Content-Disposition': "attachment; filename*=utf-8''%E0%A4%A" })
    await shareFile('/f', 'other.pdf')
    expect(shared().name).toBe('other.pdf')
  })

  it('gives a sound served without a name an extension', async () => {
    serve('x', { 'Content-Type': 'audio/mpeg' })
    await shareFile('/f', '')

    expect(shared().name).toBe('file.mp3')
  })

  it('says nothing when the sheet is closed', async () => {
    serve('x', {})
    share.mockRejectedValue(refusal('AbortError'))
    await shareFile('/f', 'a.txt')

    expect(errors()).toEqual([])
  })

  it('asks for another tap when the first one is too old', async () => {
    serve('x', {})
    share.mockRejectedValueOnce(refusal('NotAllowedError'))
    confirmed.mockResolvedValue(true)
    await shareFile('/f', 'a.txt')

    expect(confirmed).toHaveBeenCalledOnce()
    expect(share).toHaveBeenCalledTimes(2)
  })

  it('stops there when the other tap is refused', async () => {
    serve('x', {})
    share.mockRejectedValue(refusal('NotAllowedError'))
    confirmed.mockResolvedValue(false)
    await shareFile('/f', 'a.txt')

    expect(share).toHaveBeenCalledOnce()
    expect(errors()).toEqual([])
  })

  it('says why the server refused, or that it failed', async () => {
    serve('{"detail":"Too many exports."}', { 'Content-Type': 'application/problem+json' }, 429)
    await shareFile('/f', 'a.pdf')
    serve('oops', {}, 500)
    await shareFile('/f', 'a.pdf')

    expect(errors()).toEqual(['Too many exports.', 'download.failed'])
    expect(share).not.toHaveBeenCalled()
  })

  it('says so when the device cannot share the file, or the request fails', async () => {
    serve('x', {})
    canShare.mockReturnValue(false)
    await shareFile('/f', 'a.bin')
    vi.stubGlobal('fetch', vi.fn(() => Promise.reject(new TypeError('offline'))))
    await shareFile('/f', 'a.bin')

    expect(errors()).toEqual(['download.unsupported', 'download.failed'])
  })
})
