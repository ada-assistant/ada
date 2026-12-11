import { describe, expect, it } from 'vitest'
import { ACCEPT, addFiles, isImage, type UploadLimits } from './attachments'

const MB = 1024 * 1024
const limits: UploadLimits = { max_file_bytes: 2 * MB, max_files: 3, max_total_bytes: 4 * MB }
const file = (name: string, size: number, type = 'text/plain') => new File([new Uint8Array(size)], name, { type })

describe('addFiles', () => {
  it('appends what fits, in order', () => {
    const { files, rejection } = addFiles([file('a.txt', 10)], [file('b.pdf', 20, 'application/pdf'), file('c.png', 30, 'image/png')], limits, true)

    expect(files.map((f) => f.name)).toEqual(['a.txt', 'b.pdf', 'c.png'])
    expect(rejection).toBeNull()
  })

  it('refuses an image for a model that cannot see, and keeps the rest', () => {
    const { files, rejection } = addFiles([], [file('chart.png', 10, 'image/png'), file('notes.md', 10)], limits, false)

    expect(files.map((f) => f.name)).toEqual(['notes.md'])
    expect(rejection).toEqual({ key: 'attachment.error.no_vision', params: { name: 'chart.png' } })
  })

  it('refuses an image format the server would not read', () => {
    const { files, rejection } = addFiles([], [file('logo.svg', 10, 'image/svg+xml')], limits, true)

    expect(files).toEqual([])
    expect(rejection?.key).toBe('attachment.error.unsupported')
  })

  it('refuses an empty file', () => {
    expect(addFiles([], [file('empty.txt', 0)], limits, true).rejection).toEqual({ key: 'attachment.error.empty', params: { name: 'empty.txt' } })
  })

  it('refuses a file over the size limit and says the limit in MB', () => {
    expect(addFiles([], [file('big.txt', 3 * MB)], limits, true).rejection).toEqual({ key: 'attachment.error.too_large', params: { name: 'big.txt', max: 2 } })
  })

  it('stops at the number of files', () => {
    const current = [file('a', 1), file('b', 1), file('c', 1)]
    const { files, rejection } = addFiles(current, [file('d', 1)], limits, true)

    expect(files).toHaveLength(3)
    expect(rejection).toEqual({ key: 'attachment.error.too_many', params: { max: 3 } })
  })

  it('counts the files already attached against the total size', () => {
    const { files, rejection } = addFiles([file('a', 2 * MB), file('b', 1.5 * MB)], [file('c', MB)], limits, true)

    expect(files.map((f) => f.name)).toEqual(['a', 'b'])
    expect(rejection).toEqual({ key: 'attachment.error.total_too_large', params: { max: 4 } })
  })

  it('reports the first problem only', () => {
    const { rejection } = addFiles([], [file('empty.txt', 0), file('big.txt', 3 * MB)], limits, true)

    expect(rejection?.key).toBe('attachment.error.empty')
  })

  it('does not change the list it was given', () => {
    const current = [file('a', 1)]
    addFiles(current, [file('b', 1)], limits, true)

    expect(current).toHaveLength(1)
  })
})

describe('isImage', () => {
  it('knows the formats the server reads', () => {
    expect(['image/png', 'image/jpeg', 'image/webp', 'image/gif'].every((type) => isImage({ type }))).toBe(true)
    expect(isImage({ type: 'image/svg+xml' })).toBe(false)
    expect(isImage({ type: 'application/pdf' })).toBe(false)
  })
})

describe('ACCEPT', () => {
  it('offers the office documents the server reads', () => {
    expect(ACCEPT.split(',')).toEqual(expect.arrayContaining(['.docx', '.xlsx', '.pptx', '.odt', '.ods', 'application/pdf']))
  })
})
