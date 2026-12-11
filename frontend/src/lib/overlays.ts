// the palette broadcasts this so the drawer and the sources panel put themselves away
export const DISMISS_OVERLAYS = 'ada:dismiss-overlays'

export function dismissOverlays(): void {
  window.dispatchEvent(new CustomEvent(DISMISS_OVERLAYS))
}
