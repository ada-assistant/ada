import { confirm } from '@/composables/useConfirm'
import { trans } from '@/composables/useTrans'
import { useToastStore } from '@/stores/toasts'
import { log } from './log'

function filenameOf(response: Response, fallback: string): string {
  const header = response.headers.get('Content-Disposition') ?? ''
  const encoded = header.match(/filename\*=utf-8''([^;]+)/i)?.[1]
  if (encoded) {
    try {
      return decodeURIComponent(encoded)
    } catch {
      // a malformed name: the plain one beside it will do
    }
  }
  return header.match(/filename="?([^";]+)"?/i)?.[1] ?? (fallback || 'file')
}

// a sound or a picture is served without a name: without an extension no app would offer to open it
function withExtension(name: string, type: string): string {
  const [kind, subtype = ''] = type.split(';')[0].split('/')
  if (/\.[a-z0-9]{1,5}$/i.test(name) || !['audio', 'image', 'video'].includes(kind)) return name
  return `${name}.${subtype === 'mpeg' ? 'mp3' : subtype.split('+')[0]}`
}

async function problem(response: Response): Promise<string | null> {
  try {
    const { detail } = (await response.json()) as { detail?: unknown }
    return typeof detail === 'string' ? detail : null
  } catch {
    return null
  }
}

const named = (error: unknown, name: string): boolean => error instanceof Error && error.name === name

async function share(file: File): Promise<void> {
  try {
    await navigator.share({ files: [file] })
  } catch (error) {
    // closing the sheet is a choice
    if (named(error, 'AbortError')) return
    // the tap that asked for the file is too old once it has been fetched: ask for another one
    if (!named(error, 'NotAllowedError')) throw error
    if (await confirm(trans('download.ready', { name: file.name }), { variant: 'neutral', label: trans('download.share') })) await share(file)
  }
}

/** Fetches a file of the app and hands it to the system share sheet, which is where it gets saved or opened. */
export async function shareFile(url: string, fallbackName: string): Promise<void> {
  const toasts = useToastStore()
  try {
    const response = await fetch(url)
    if (!response.ok) {
      toasts.error((await problem(response)) ?? trans('download.failed'))
      return
    }
    const blob = await response.blob()
    const file = new File([blob], withExtension(filenameOf(response, fallbackName), blob.type), { type: blob.type })
    if (!navigator.canShare?.({ files: [file] })) {
      toasts.error(trans('download.unsupported'))
      return
    }
    await share(file)
  } catch (error) {
    log.warn('Sharing a file failed', {}, error)
    toasts.error(trans('download.failed'))
  }
}
