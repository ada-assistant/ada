import { installedIos } from './installedIos'
import { log } from './log'

function onClick(event: MouseEvent): void {
  if (event.defaultPrevented || !installedIos()) return
  const link = (event.target as Element | null)?.closest?.('a[download]') as HTMLAnchorElement | null
  if (!link) return
  event.preventDefault()
  // the sheet and its translations are only worth their weight once a file is asked for
  void import('./shareFile').then(
    ({ shareFile }) => shareFile(link.href, link.getAttribute('download') ?? ''),
    (error: unknown) => log.error('Loading the file sharing failed', {}, error),
  )
}

/**
 * In the installed iOS app a download link replaces the app with the system "open with" page, which has no way
 * back: every one of them goes through the share sheet instead.
 */
export function installDownloads(): () => void {
  document.addEventListener('click', onClick)
  return () => document.removeEventListener('click', onClick)
}
