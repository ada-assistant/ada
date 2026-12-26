// the touch callout property exists on ios webkit only
export function installedIos(): boolean {
  return matchMedia('(display-mode: standalone)').matches && CSS.supports('-webkit-touch-callout', 'none')
}
