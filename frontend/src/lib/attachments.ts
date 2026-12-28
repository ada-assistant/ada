// what the composer lets through before sending: the server checks again, from the bytes
export interface UploadLimits {
  max_file_bytes: number
  max_files: number
  max_total_bytes: number
}

export interface Rejection {
  key: string
  params: Record<string, string | number>
}

export const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif']

// what the file picker offers; anything else is still refused by the server, never trusted from its name
const OFFICE_EXTENSIONS = ['docx', 'xlsx', 'pptx', 'odt', 'ods']

/** What an import into the library takes: a document, never an image. */
export const DOCUMENT_ACCEPT = [
  'application/pdf',
  ...OFFICE_EXTENSIONS.map((ext) => `.${ext}`),
  'text/*',
  ...['csv', 'tsv', 'txt', 'md', 'json', 'yaml', 'yml', 'toml', 'ini', 'xml', 'html', 'css', 'sql', 'sh', 'log', 'js', 'ts', 'jsx', 'tsx', 'vue', 'py', 'php', 'rb', 'go', 'rs', 'java', 'kt', 'swift', 'c', 'h', 'cpp', 'cs'].map((ext) => `.${ext}`),
].join(',')

export const ACCEPT = [...IMAGE_TYPES, DOCUMENT_ACCEPT].join(',')

const megabytes = (bytes: number) => Math.round(bytes / 1024 / 1024)

export function isImage(file: Pick<File, 'type'>): boolean {
  return IMAGE_TYPES.includes(file.type)
}

/** Appends the files that fit; the first one that does not is reported and skipped. */
export function addFiles(current: File[], incoming: File[], limits: UploadLimits, vision: boolean): { files: File[]; rejection: Rejection | null } {
  const files = [...current]
  let total = files.reduce((sum, f) => sum + f.size, 0)
  let rejection: Rejection | null = null
  const reject = (key: string, params: Rejection['params']) => (rejection ??= { key: `attachment.error.${key}`, params })

  for (const file of incoming) {
    const name = file.name
    if (file.size === 0) reject('empty', { name })
    else if (file.type.startsWith('image/') && !isImage(file)) reject('unsupported', { name })
    else if (isImage(file) && !vision) reject('no_vision', { name })
    else if (file.size > limits.max_file_bytes) reject('too_large', { name, max: megabytes(limits.max_file_bytes) })
    else if (files.length >= limits.max_files) reject('too_many', { max: limits.max_files })
    else if (total + file.size > limits.max_total_bytes) reject('total_too_large', { max: megabytes(limits.max_total_bytes) })
    else {
      files.push(file)
      total += file.size
    }
  }

  return { files, rejection }
}

/** The multipart body of a message with files: the fields as the JSON one carries them, then one `attachments[]` part per file. */
export function toFormData(fields: Record<string, string | number | boolean | null | undefined>, files: File[]): FormData {
  const form = new FormData()
  for (const [name, value] of Object.entries(fields)) {
    if (typeof value === 'boolean') form.append(name, value ? '1' : '0')
    else if (value !== null && value !== undefined) form.append(name, String(value))
  }
  for (const file of files) form.append('attachments[]', file)

  return form
}

/** What the sent message shows until the server's own copies arrive; the URLs are the browser's. */
export function localPreviews(files: File[], prefix: string): Array<{ id: string; kind: string; url: string; filename: string; size: number }> {
  return files.map((file, index) => ({
    id: `${prefix}-${index}`,
    kind: isImage(file) ? 'image' : 'file',
    url: URL.createObjectURL(file),
    filename: file.name,
    size: file.size,
  }))
}
